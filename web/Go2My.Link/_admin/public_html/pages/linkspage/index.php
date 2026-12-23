<?php
/**
 * Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * ============================================================================
 * 📄 Go2My.Link — LinksPage Overview (Admin Dashboard, Component C.2 — #48)
 * ============================================================================
 *
 * Lists the current user's own LinksPages (published/draft status, public
 * URL, edit/delete/publish actions). Creation happens on the dedicated
 * /linkspage/create form (entitlement-gated there); item management lives
 * inside /linkspage/edit?id=... alongside the page's own settings.
 *
 * Every mutation here (delete, publish toggle) is delegated to the
 * ownership-enforced backend in web/_functions/linkspage_manage.php — this
 * page only handles the form/CSRF/rendering plumbing, modelled on
 * web/Go2My.Link/_admin/public_html/pages/links/index.php and pages/api-keys/index.php.
 *
 * @package    Go2My.Link
 * @subpackage ComponentA_Admin
 * @version    1.0.0
 * @since      v1.2.0 — Phase 8 (#48)
 *
 * 📖 References:
 *     - Backend:     web/_functions/linkspage_manage.php (#48)
 *     - Schema:      web/_sql/schema/032_linkspage.sql
 *     - Modelled on: web/Go2My.Link/_admin/public_html/pages/links/index.php
 * ============================================================================
 */

// Use the translated page title and description when translation is available, otherwise plain ones.
if (function_exists('__')) {
    $pageTitle = __('linkspage.title');
} else {
    $pageTitle = 'LinksPage';
}
if (function_exists('__')) {
    $pageDesc = __('linkspage.description');
} else {
    $pageDesc = 'Manage your LinksPage listing pages and their links.';
}

// Find the signed-in person, their user number and their organisation.
$currentUser = getCurrentUser();
$userUID     = $currentUser['userUID'];
$orgHandle   = $currentUser['orgHandle'];

// The message to show after a change that worked (kept across the redirect), and no error yet.
$actionSuccess = '';
if (isset($GLOBALS['_g2ml_saved']['message']))
{
    $actionSuccess = (string) $GLOBALS['_g2ml_saved']['message']; // Left by the redirect that followed a change that worked.
}
$actionError   = '';

// ============================================================================
// Handle POST actions (delete / publish-toggle quick actions)
// ============================================================================

// Handle a form sent by one of the row buttons.
if ($_SERVER['REQUEST_METHOD'] === 'POST')
{
    // The security token, the action and the page number as sent; each is empty (or 0) when not sent.
    $csrfToken = '';
    if (isset($_POST['_csrf_token']))
    {
        $csrfToken = $_POST['_csrf_token']; // Checked below.
    }
    $actionType = '';
    if (isset($_POST['action_type']))
    {
        $actionType = $_POST['action_type']; // Compared with the known actions below.
    }
    $pageUID = 0;
    if (isset($_POST['page_uid']))
    {
        $pageUID = (int) $_POST['page_uid']; // Made a whole number.
    }

    // 🔒 Each row on this list renders its OWN publish/unpublish/delete form,
    // and g2ml_generateCSRFToken() keeps only the newest few tokens for a
    // given form name (see security.php) — so a form name shared across
    // every row would leave only the last few rows' tokens valid. The
    // form name is therefore namespaced by pageUID + action, matching
    // exactly what g2ml_csrfField() below is called with when the form was
    // rendered, so every row's own token stays independently valid.
    if ($actionType === 'delete_page')
    {
        $csrfFormName = 'linkspage_page_delete_' . $pageUID;
    }
    else
    {
        $csrfFormName = 'linkspage_page_status_' . $pageUID;
    }

    // Refuse the action when the form's security token is not valid.
    if (!g2ml_validateCSRFToken($csrfToken, $csrfFormName))
    {
        $actionError = 'Your session has expired. Please reload the page and try again.';
    }
    else
    {
        switch ($actionType)
        {
            case 'delete_page':

                // Ask the shared code to delete the page; it checks that this person owns it.
                $deleteResult = g2ml_linkspageManageDeletePage($userUID, $pageUID);

                // Report success, or the reason it failed.
                if ($deleteResult['success'] === true)
                {
                    $actionSuccess = 'LinksPage deleted.';
                }
                else
                {
                    $actionError = $deleteResult['error'];
                }
                break;

            // Publish a page.
            case 'publish_page':

                // Ask the shared code to publish the page; it checks that this person owns it.
                $publishResult = g2ml_linkspageManageSetPublished($userUID, $pageUID, true);

                // Report success, or the reason it failed.
                if ($publishResult['success'] === true)
                {
                    $actionSuccess = 'LinksPage published.';
                }
                else
                {
                    $actionError = $publishResult['error'];
                }
                break;

            // Unpublish a page, so visitors can no longer see it.
            case 'unpublish_page':

                // Ask the shared code to unpublish the page; it checks that this person owns it.
                $unpublishResult = g2ml_linkspageManageSetPublished($userUID, $pageUID, false);

                // Report success, or the reason it failed.
                if ($unpublishResult['success'] === true)
                {
                    $actionSuccess = 'LinksPage unpublished.';
                }
                else
                {
                    $actionError = $unpublishResult['error'];
                }
                break;

            // Any other action is not recognised: change nothing and say so.
            default:
                $actionError = g2ml_words('errors.unknown_action', 'That action was not recognised, so nothing was changed. Reload the page and try again.');
                break;
        }
    }
}

// The change worked: redirect, so a reload does not send the form again (#293).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $actionSuccess !== '' && $actionError === '')
{
    $GLOBALS['_g2ml_after_save'] = ['message' => $actionSuccess];
}

// ============================================================================
// Load data
// ============================================================================

// Load this person's pages.
$pages = g2ml_linkspageManageListPagesForUser($userUID);

// Count their active pages, then check that count against the plan's limit for LinksPages.
$currentPageCount = g2ml_linkspageManageCountActivePagesForUser($userUID);
$limitStatus      = g2ml_checkLimit($orgHandle, 'maxLinksPages', $currentPageCount);

// ============================================================================
// ❓ Confirm box for "Unpublish" (#286)
// ============================================================================
// Unpublishing takes a page off the internet, so it asks first, the same way
// "Delete" does. The text is the same for every row, so it is
// built once here. It sits inside a JavaScript string inside an HTML
// attribute: json_encode() makes it a safe JavaScript string (the JSON_HEX
// flags turn quotes, angle brackets and ampersands into escapes), and
// htmlspecialchars() then makes the whole handler safe for the attribute.
if (function_exists('__')) {
    $unpublishConfirmText = __('linkspage.unpublish_confirm');
} else {
    $unpublishConfirmText = 'Unpublish this LinksPage? Visitors will no longer be able to see it at its public address. You can publish it again later.';
}

// Turn the confirm text into a safe JavaScript string.
$unpublishConfirmJson = json_encode(
    $unpublishConfirmText,
    JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE
);

// If that failed, use an empty JavaScript string.
if ($unpublishConfirmJson === false)
{
    $unpublishConfirmJson = '""';
}

// Make the whole confirm handler safe to put inside an HTML attribute.
$unpublishConfirmAttr = htmlspecialchars('return confirm(' . $unpublishConfirmJson . ');', ENT_QUOTES, 'UTF-8');
?>

<section class="py-4" aria-labelledby="linkspage-heading">
    <div class="container">

        <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
            <h1 id="linkspage-heading" class="h2 mb-0">
                <i class="fas fa-address-card" aria-hidden="true"></i>
                <?php if (function_exists('__')) { echo __('linkspage.heading'); } else { echo 'LinksPage'; } // The page heading, translated when possible. ?>
                <span class="badge bg-secondary fs-6"><?php echo count($pages); ?></span>
            </h1>

            <?php if ($limitStatus['allowed'] === true) { // The plan allows another page, so show the create button. ?>
            <a href="/linkspage/create" class="btn btn-primary">
                <i class="fas fa-plus" aria-hidden="true"></i>
                <?php if (function_exists('__')) { echo __('linkspage.create_new'); } else { echo 'Create LinksPage'; } ?>
            </a>
            <?php } else { ?>
            <button type="button" class="btn btn-secondary" disabled title="Plan limit reached">
                <i class="fas fa-lock" aria-hidden="true"></i>
                <?php if (function_exists('__')) { echo __('linkspage.create_new'); } else { echo 'Create LinksPage'; } ?>
            </button>
            <?php } ?>
        </div>

        <?php if ($actionSuccess !== '') { // Show the success message when there is one. ?>
        <div class="alert alert-success alert-dismissible fade show" role="status">
            <i class="fas fa-check-circle" aria-hidden="true"></i>
            <?php echo g2ml_sanitiseOutput($actionSuccess); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
        <?php } ?>

        <?php if ($actionError !== '') { // Show the error message when there is one. ?>
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <i class="fas fa-exclamation-circle" aria-hidden="true"></i>
            <?php echo g2ml_sanitiseOutput($actionError); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
        <?php } ?>

        <?php if ($limitStatus['allowed'] === false) { ?>
        <div class="alert alert-warning" role="status">
            <i class="fas fa-triangle-exclamation" aria-hidden="true"></i>
            <?php if (function_exists('__')) { echo __('linkspage.limit_reached_v2'); } else { echo 'You have reached your plan\'s LinksPage limit. To make room, delete a LinksPage you no longer need. Paid plans are coming and cannot be bought yet.'; } ?>
            <?php if (function_exists('g2ml_testCopyLiveNote')) { echo g2ml_sanitiseOutput(g2ml_testCopyLiveNote('maxLinksPages')); } // A test copy says when live refused (D-086). ?>
        </div>
        <?php } ?>

        <!-- ================================================================ -->
        <!-- LinksPages Table                                                  -->
        <!-- ================================================================ -->
        <div class="card shadow-sm">
            <div class="card-header">
                <h2 class="h5 mb-0">Your LinksPages (<?php echo count($pages); // How many pages the person has. ?>)</h2>
            </div>

            <?php if (count($pages) === 0) { // No pages yet, so say so. ?>
            <div class="card-body text-center text-body-secondary py-4">
                <i class="fas fa-address-card fa-2x mb-2" aria-hidden="true"></i>
                <p class="mb-0">
                    <?php if (function_exists('__')) { echo __('linkspage.no_pages'); } else { echo 'You have not created a LinksPage yet.'; } ?>
                </p>
            </div>
            <?php } else { ?>
            <div class="table-responsive">
                <table class="table table-hover mb-0" aria-label="Your LinksPages">
                    <thead>
                        <tr>
                            <th scope="col">Title</th>
                            <th scope="col">Public URL</th>
                            <th scope="col">Status</th>
                            <th scope="col">Updated</th>
                            <th scope="col" class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($pages as $pageRow) { ?>
                        <?php
                        $publicURL = g2ml_currentSiteURL('linkspage', '/' . $pageRow['slug']);

                        if ((int) $pageRow['isPublished'] === 1)
                        {
                            $statusBadgeClass = 'bg-success';
                            $statusLabel      = 'Published';
                        }
                        else
                        {
                            $statusBadgeClass = 'bg-secondary';
                            $statusLabel      = 'Draft';
                        }
                        ?>
                        <tr>
                            <td>
                                <strong><?php echo g2ml_sanitiseOutput($pageRow['pageTitle']); ?></strong>
                            </td>
                            <td>
                                <?php if ((int) $pageRow['isPublished'] === 1) { ?>
                                <a href="<?php echo g2ml_sanitiseOutput($publicURL); ?>" target="_blank" rel="noopener noreferrer" class="text-break">
                                    <?php echo g2ml_sanitiseOutput('lnks.page/' . $pageRow['slug']); ?><?php echo newTabNotice(); ?>
                                </a>
                                <?php } else { ?>
                                <span class="text-body-secondary"><?php echo g2ml_sanitiseOutput('lnks.page/' . $pageRow['slug']); ?></span>
                                <?php } ?>
                            </td>
                            <td>
                                <span class="badge <?php echo $statusBadgeClass; ?>"><?php echo $statusLabel; ?></span>
                            </td>
                            <td>
                                <time datetime="<?php echo g2ml_sanitiseOutput(g2ml_userTimeAttribute((string) $pageRow['updatedAt'])); // UTC, marked as UTC. ?>">
                                    <?php echo g2ml_sanitiseOutput(g2ml_userDate((string) $pageRow['updatedAt'])); // In the person's time zone (#353). ?>
                                </time>
                            </td>
                            <td class="text-end">
                                <a href="/linkspage/preview?id=<?php echo (int) $pageRow['pageUID']; ?>"
                                   class="btn btn-sm btn-outline-primary"
                                   title="<?php if (function_exists('__')) { echo __('linkspage.preview_link'); } else { echo 'Preview'; } ?>"
                                   aria-label="<?php if (function_exists('__')) { echo __('linkspage.preview_link'); } else { echo 'Preview'; } ?> <?php echo g2ml_sanitiseOutput($pageRow['pageTitle']); ?>">
                                    <i class="fas fa-eye" aria-hidden="true"></i>
                                </a>

                                <a href="/linkspage/edit?id=<?php echo (int) $pageRow['pageUID']; // The page's number. ?>"
                                   class="btn btn-sm btn-outline-primary"
                                   title="Edit" aria-label="Edit <?php echo g2ml_sanitiseOutput($pageRow['pageTitle']); ?>">
                                    <i class="fas fa-edit" aria-hidden="true"></i>
                                </a>

                                <?php
                                // 🔒 See the file header note above the POST handler: each
                                // row's forms are namespaced by pageUID + action so they do
                                // not clobber one another's CSRF token.
                                $rowStatusFormName = 'linkspage_page_status_' . (int) $pageRow['pageUID'];
                                $rowDeleteFormName = 'linkspage_page_delete_' . (int) $pageRow['pageUID'];
                                ?>

                                <?php if ((int) $pageRow['isPublished'] === 1) { // A published page offers Unpublish; a draft offers Publish. ?>
                                <form action="/linkspage" method="POST" class="d-inline"
                                      onsubmit="<?php echo $unpublishConfirmAttr; ?>">
                                    <?php echo g2ml_csrfField($rowStatusFormName); ?>
                                    <input type="hidden" name="action_type" value="unpublish_page">
                                    <input type="hidden" name="page_uid" value="<?php echo (int) $pageRow['pageUID']; ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-secondary"
                                            title="Unpublish" aria-label="Unpublish <?php echo g2ml_sanitiseOutput($pageRow['pageTitle']); ?>">
                                        <i class="fas fa-eye-slash" aria-hidden="true"></i>
                                    </button>
                                </form>
                                <?php } else { ?>
                                <form action="/linkspage" method="POST" class="d-inline">
                                    <?php echo g2ml_csrfField($rowStatusFormName); ?>
                                    <input type="hidden" name="action_type" value="publish_page">
                                    <input type="hidden" name="page_uid" value="<?php echo (int) $pageRow['pageUID']; ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-success"
                                            title="Publish" aria-label="Publish <?php echo g2ml_sanitiseOutput($pageRow['pageTitle']); ?>">
                                        <i class="fas fa-eye" aria-hidden="true"></i>
                                    </button>
                                </form>
                                <?php } ?>

                                <form action="/linkspage" method="POST" class="d-inline"
                                      onsubmit="return confirm('Delete this LinksPage and all of its links? This cannot be undone.');">
                                    <?php echo g2ml_csrfField($rowDeleteFormName); // This row's security token for the delete form. ?>
                                    <input type="hidden" name="action_type" value="delete_page">
                                    <input type="hidden" name="page_uid" value="<?php echo (int) $pageRow['pageUID']; ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger"
                                            title="Delete" aria-label="Delete <?php echo g2ml_sanitiseOutput($pageRow['pageTitle']); ?>">
                                        <i class="fas fa-trash" aria-hidden="true"></i>
                                    </button>
                                </form>
                            </td>
                        </tr>
                        <?php } ?>
                    </tbody>
                </table>
            </div>
            <?php } ?>
        </div>

    </div>
</section>
