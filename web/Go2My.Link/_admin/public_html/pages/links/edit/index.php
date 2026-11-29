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
 * ✏️ Go2My.Link — Edit Link (Admin Dashboard)
 * ============================================================================
 *
 * Edit an existing short link. Ownership-checked — only the creator can edit.
 * Short code is read-only; all other fields are editable. A link that staff
 * have switched off (#325) cannot be switched on here. Switching a link back on
 * is refused at the limit on switched-on links (#327): the other changes are
 * saved and the link stays off.
 *
 * @package    Go2My.Link
 * @subpackage ComponentA_Admin
 * @version    0.5.0
 * @since      Phase 4
 * ============================================================================
 */

if (function_exists('__')) {
    $pageTitle = __('edit_link.title');
} else {
    $pageTitle = 'Edit Link';
}
if (function_exists('__')) {
    $pageDesc = __('edit_link.description');
} else {
    $pageDesc = 'Edit your short link settings.';
}

$currentUser = getCurrentUser();
$userUID     = $currentUser['userUID'];

// Load shorturl_create.php if not already loaded — this page does not
// normally need it, but SAVING a change now runs the same shared destination
// check createShortURL() uses (#205), so g2ml_validateLinkDestination() must
// be available. Five levels up from this folder is web/Go2My.Link/.
$shorturlPath = dirname(__DIR__, 5) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'shorturl_create.php';

if (file_exists($shorturlPath) && !function_exists('g2ml_validateLinkDestination'))
{
    require_once $shorturlPath;
}

// ============================================================================
// Load the link
// ============================================================================

$shortCode = g2ml_sanitiseInput($_GET['id'] ?? '');
$linkData  = null;
$loadError = '';

if ($shortCode === '')
{
    $loadError = 'No link specified.';
}
else
{
    // Used again after a save, to show what is really stored.
    $linkSQL = "SELECT s.urlUID, s.shortCode, s.destinationURL, s.title,
                s.urlNotes AS notes, s.categoryID, s.startDate, s.endDate,
                s.isActive, s.createdAt, s.clickCount, s.orgHandle,
                s.`staffDisabledAt`
         FROM tblShortURLs s
         WHERE s.shortCode = ? AND s.createdByUserUID = ?
         LIMIT 1";

    $linkData = dbSelectOne($linkSQL, 'si', [$shortCode, $userUID]);

    if ($linkData === null || $linkData === false)
    {
        $loadError = 'Link not found or you do not have permission to edit it.';
        $linkData  = null;
    }
}

// Fetch categories for dropdown
$categories = dbSelect(
    "SELECT categoryID, categoryName FROM tblCategories WHERE orgHandle = ? ORDER BY categoryName ASC",
    's',
    [$currentUser['orgHandle']]
);

if ($categories === false)
{
    $categories = [];
}

// ============================================================================
// Process form submission
// ============================================================================

$formError   = '';
// A refused destination, shown under that field too (#293).
$destinationError = '';
$formSuccess = !empty($GLOBALS['_g2ml_saved']['saved']);

if ($linkData !== null && $_SERVER['REQUEST_METHOD'] === 'POST')
{
    $csrfToken = $_POST['_csrf_token'] ?? '';

    if (!g2ml_validateCSRFToken($csrfToken, 'edit_link_form'))
    {
        $formError = 'Your session has expired. Please reload the page and try again.';
    }
    else
    {
        $destinationURL = trim($_POST['destination_url'] ?? '');
        $title          = trim(g2ml_sanitiseInput($_POST['title'] ?? ''));
        $notes          = trim(g2ml_sanitiseInput($_POST['notes'] ?? ''));
        $categoryID     = g2ml_sanitiseInput($_POST['category_id'] ?? '');
        $startDate      = g2ml_sanitiseInput($_POST['start_date'] ?? '');
        $endDate        = g2ml_sanitiseInput($_POST['end_date'] ?? '');
        if (isset($_POST['is_active'])) {
            $isActive = 1;
        } else {
            $isActive = 0;
        }
        // 1 when the person saw a working Active switch and left it off. On a
        // link staff blocked since the form was opened, that means it stays off
        // when the block is removed (#325, D-026). A disabled switch posts
        // nothing, and is not a choice.
        if ($isActive === 0 && isset($_POST['active_switch_shown'])) {
            $ownerSwitchedOff = 1;
        } else {
            $ownerSwitchedOff = 0;
        }
        // A form opened during a staff block has no working switch, so it says
        // nothing about the link being on or off: the stored state is kept, even
        // if the block has been removed since.
        if ($isActive === 1 || isset($_POST['active_switch_shown'])) {
            $switchSubmitted = 1;
        } else {
            $switchSubmitted = 0;
        }

        // Validate destination URL — the shared check (#205): sanitise it,
        // refuse it if it points at one of our own short domains (or a
        // subdomain of one), and refuse it if it points at an internal or
        // cloud-metadata host. Before #205 this page ran only the first of
        // those checks, so an existing link could be EDITED to point
        // somewhere its own CREATION would have refused — see
        // g2ml_validateLinkDestination() in shorturl_create.php.
        $destinationCheck = g2ml_validateLinkDestination($destinationURL);

        if ($destinationCheck['ok'] === false)
        {
            // errorCode is always one of 'invalid_url', 'own_domain' or
            // 'blocked_destination' here (never '', which only comes back on
            // success) — seed 059 carries a links.error_destination_<code>
            // translation for each. __() itself falls back to the English
            // text on a locale gap; this fallback is only for a CLI/test
            // context where the translation layer is not loaded at all.
            if (function_exists('__')) {
                $formError = __('links.error_destination_' . $destinationCheck['errorCode']);
            } else {
                $formError = $destinationCheck['error'];
            }

            $destinationError = $formError;
        }
        else
        {
            $sanitisedURL = $destinationCheck['url'];

            if ($title !== '') {
                $titleVal = $title;
            } else {
                $titleVal = null;
            }
            if ($notes !== '') {
                $notesVal = $notes;
            } else {
                $notesVal = null;
            }
            if (empty($categories)) {
                // The form had no category field, so it says nothing about the
                // category: keep the stored one (#293).
                $categoryIDVal = $linkData['categoryID'];
            } elseif ($categoryID !== '') {
                $categoryIDVal = $categoryID;
            } else {
                $categoryIDVal = null;
            }
            if ($startDate !== '') {
                $startDateVal = $startDate;
            } else {
                $startDateVal = null;
            }
            if ($endDate !== '') {
                $endDateVal = $endDate;
            } else {
                $endDateVal = null;
            }

            // Switching a link back on needs a free place under the limit
            // (#327, link_limit.php). The switch is changed to "on" only when
            // this check says so; otherwise the stored state is kept.
            $switchGate = null;
            $limitError = '';

            if ($isActive === 1)
            {
                $switchGate = g2ml_linkLimitOpenForSwitchOn((int) $linkData['urlUID']);

                if ($switchGate['switchOn'] === false)
                {
                    $switchSubmitted = 0;
                }

                if ($switchGate['allowed'] === false)
                {
                    $limitError = g2ml_linkLimitMessage($switchGate, 'switch_on');
                }
            }

            // urlUID as well as the code: one person can own the same code in
            // two organisations, and only the link that was checked may change.
            $result = dbUpdate(
                "UPDATE `tblShortURLs` SET
                    `destinationURL` = ?, `title` = ?, `urlNotes` = ?, `categoryID` = ?,
                    `startDate` = ?, `endDate` = ?,
                    `isActive` = IF(`staffDisabledAt` IS NOT NULL, 0, IF(? = 1, ?, `isActive`)),
                    `staffPreviousIsActive` = IF(`staffDisabledAt` IS NOT NULL AND ? = 1, 0, `staffPreviousIsActive`)
                 WHERE `shortCode` = ? AND `createdByUserUID` = ? AND `urlUID` = ?",
                'ssssssiiisii',
                [
                    $sanitisedURL,
                    $titleVal,
                    $notesVal,
                    $categoryIDVal,
                    $startDateVal,
                    $endDateVal,
                    $switchSubmitted,
                    $isActive,
                    $ownerSwitchedOff,
                    $shortCode,
                    $userUID,
                    (int) $linkData['urlUID'],
                ]
            );

            if ($switchGate !== null)
            {
                g2ml_linkLimitClose($switchGate);
            }

            if ($result !== false)
            {
                // Show what is really stored: staff may have blocked the link
                // since this page loaded it (#325).
                $savedData = dbSelectOne($linkSQL, 'si', [$shortCode, $userUID]);

                if (is_array($savedData)) {
                    $linkData = $savedData;
                }

                if ($limitError === '')
                {
                    $formSuccess = true;
                    $GLOBALS['_g2ml_after_save'] = ['saved' => true];
                }
                else
                {
                    $formError = $limitError;
                }

                logActivity('edit_link', 'success', 200, [
                    'userUID'   => $userUID,
                    'shortCode' => $shortCode,
                ]);
            }
            else
            {
                $formError = g2ml_words('errors.link_update', 'Your changes to the link were not saved. Please try again. If it keeps happening, contact us.');
            }
        }
    }
}

// Get default short domain for display
if (function_exists('getDefaultShortDomain')) {
    $shortDomain = getDefaultShortDomain($currentUser['orgHandle']);
} else {
    $shortDomain = 'g2my.link';
}
?>

<!-- ====================================================================== -->
<!-- Page Header                                                             -->
<!-- ====================================================================== -->
<section class="py-4" aria-labelledby="edit-heading">
    <div class="container">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <h1 id="edit-heading" class="h2 mb-0">
                <i class="fas fa-edit" aria-hidden="true"></i>
                <?php if (function_exists('__')) { echo __('edit_link.heading'); } else { echo 'Edit Link'; } ?>
            </h1>
            <a href="/links" class="btn btn-outline-secondary">
                <i class="fas fa-arrow-left" aria-hidden="true"></i> Back to Links
            </a>
        </div>

        <?php if ($loadError !== '') { ?>
        <div class="alert alert-danger" role="alert">
            <i class="fas fa-exclamation-circle" aria-hidden="true"></i>
            <?php echo g2ml_sanitiseOutput($loadError); ?>
        </div>

        <?php } elseif ($linkData !== null) { ?>
        <div class="row justify-content-center">
            <div class="col-lg-8">

                <?php if ($formSuccess) { ?>
                <div class="alert alert-success" role="status">
                    <i class="fas fa-check-circle" aria-hidden="true"></i>
                    Link updated successfully.
                </div>
                <?php } ?>

                <?php if ($formError !== '') { ?>
                <div class="alert alert-danger" role="alert">
                    <i class="fas fa-exclamation-circle" aria-hidden="true"></i>
                    <?php echo g2ml_sanitiseOutput($formError); ?>
                </div>
                <?php } ?>

                <?php if (!empty($linkData['staffDisabledAt'])) { ?>
                <div class="alert alert-warning" role="alert" id="staff-disabled-notice">
                    <i class="fas fa-ban" aria-hidden="true"></i>
                    <?php if (function_exists('__')) { echo __('edit_link.staff_disabled_notice'); } else { echo 'Go2My.Link staff have switched this link off, so it does not redirect. You cannot switch it back on. If you think this is a mistake, please contact us.'; } ?>
                </div>
                <?php } ?>

                <div class="card shadow-sm">
                    <div class="card-body p-4">
                        <!-- Read-only short code display -->
                        <div class="mb-3">
                            <label for="short-url-display" class="form-label fw-bold">Short URL</label>
                            <div class="input-group">
                                <input type="text" class="form-control" id="short-url-display" readonly
                                       value="<?php echo g2ml_sanitiseOutput('https://' . $shortDomain . '/' . $linkData['shortCode']); ?>">
                                <span class="input-group-text">
                                    <?php
                                    // A plan with a statistics window sees only the
                                    // clicks inside it, not the all-time counter (#259).
                                    $windowDays = g2ml_analyticsWindowDays((string) $currentUser['orgHandle'], (int) $userUID);
                                    if ($windowDays === null)
                                    {
                                        $clicksLabel = number_format((int) $linkData['clickCount']) . ' clicks';
                                    }
                                    else
                                    {
                                        $windowClicks = g2ml_analyticsLinkClicksSince([(int) $linkData['urlUID']], g2ml_analyticsEarliestAllowed($windowDays, time()));
                                        $shownClicks  = number_format($windowClicks[(int) $linkData['urlUID']] ?? 0);
                                        if (function_exists('__')) {
                                            $clicksLabel = __('edit_link.clicks_window', ['count' => $shownClicks, 'days' => $windowDays]);
                                        } else {
                                            $clicksLabel = $shownClicks . ' clicks in the last ' . $windowDays . ' days';
                                        }
                                    }
                                    ?>
                                    <span class="badge bg-secondary" id="link-click-count"><?php echo g2ml_sanitiseOutput($clicksLabel); ?></span>
                                </span>
                            </div>
                        </div>

                        <form action="/links/edit?id=<?php echo urlencode($shortCode); ?>" method="POST" id="edit-link-form" novalidate>
                            <?php echo g2ml_csrfField('edit_link_form'); ?>

                            <?php
                            echo formField([
                                'id'          => 'destination-url',
                                'error'       => $destinationError,
                                'name'        => 'destination_url',
                                'label'       => 'Destination URL',
                                'type'        => 'url',
                                'placeholder' => 'https://example.com/your-long-url',
                                'required'    => true,
                                'value'       => $linkData['destinationURL'],
                            ]);

                            echo formField([
                                'id'          => 'link-title',
                                'name'        => 'title',
                                'label'       => 'Title (Optional)',
                                'type'        => 'text',
                                'placeholder' => 'My Link',
                                'required'    => false,
                                'value'       => $linkData['title'] ?? '',
                            ]);

                            echo formField([
                                'id'          => 'link-notes',
                                'name'        => 'notes',
                                'label'       => 'Notes (Optional)',
                                'type'        => 'textarea',
                                'placeholder' => 'Internal notes about this link...',
                                'required'    => false,
                                'rows'        => 3,
                                'value'       => $linkData['notes'] ?? '',
                            ]);
                            ?>

                            <?php
                            // Shown only when there is something to choose.
                            // Nothing on the site creates categories yet; some
                            // arrive with the old data (#293).
                            if (!empty($categories)) { ?>
                            <!-- Category Dropdown -->
                            <div class="mb-3">
                                <label for="category-id" class="form-label">Category (Optional)</label>
                                <select class="form-select" id="category-id" name="category_id">
                                    <option value="">No category</option>
                                    <?php foreach ($categories as $cat) { ?>
                                    <option value="<?php echo g2ml_sanitiseOutput($cat['categoryID']); ?>"
                                        <?php if (($linkData['categoryID'] === $cat['categoryID'])) { echo 'selected'; } ?>>
                                        <?php echo g2ml_sanitiseOutput($cat['categoryName']); ?>
                                    </option>
                                    <?php } ?>
                                </select>
                            </div>
                            <?php } ?>

                            <!-- Date Range -->
                            <div class="row">
                                <div class="col-md-6">
                                    <?php
                                    if (!empty($linkData['startDate'])) {
                                        $startVal = date('Y-m-d\TH:i', strtotime($linkData['startDate']));
                                    } else {
                                        $startVal = '';
                                    }
                                    echo formField([
                                        'id'       => 'start-date',
                                        'name'     => 'start_date',
                                        'label'    => 'Start Date (Optional)',
                                        'type'     => 'datetime-local',
                                        'required' => false,
                                        'value'    => $startVal,
                                    ]);
                                    ?>
                                </div>
                                <div class="col-md-6">
                                    <?php
                                    if (!empty($linkData['endDate'])) {
                                        $endVal = date('Y-m-d\TH:i', strtotime($linkData['endDate']));
                                    } else {
                                        $endVal = '';
                                    }
                                    echo formField([
                                        'id'       => 'end-date',
                                        'name'     => 'end_date',
                                        'label'    => 'End Date (Optional)',
                                        'type'     => 'datetime-local',
                                        'required' => false,
                                        'value'    => $endVal,
                                    ]);
                                    ?>
                                </div>
                            </div>

                            <!-- Active Toggle -->
                            <div class="form-check form-switch mb-3">
                                <?php if (empty($linkData['staffDisabledAt'])) { ?>
                                <input type="hidden" name="active_switch_shown" value="1">
                                <?php } ?>
                                <input class="form-check-input" type="checkbox" id="is-active" name="is_active" value="1"
                                    <?php if ((int) $linkData['isActive']) { echo 'checked'; } ?>
                                    <?php if (!empty($linkData['staffDisabledAt'])) { echo 'disabled="disabled" aria-describedby="staff-disabled-notice"'; } ?>>
                                <label class="form-check-label" for="is-active">Active</label>
                            </div>

                            <div class="d-grid">
                                <button type="submit" class="btn btn-primary btn-lg">
                                    <i class="fas fa-save" aria-hidden="true"></i> Save Changes
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
        <?php } ?>
    </div>
</section>
