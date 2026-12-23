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
 * ✨ Go2My.Link — Create LinksPage (Admin Dashboard, Component C.2 — #48)
 * ============================================================================
 *
 * Full LinksPage creation form: slug, title, description, avatar, template,
 * theme/background colour, font family, social links, and published state.
 * Every field is a discrete, validated, structured value — there is no raw
 * HTML/CSS field here (WYSIWYG editing is C.6 / #49, deliberately not built).
 *
 * The template field is a visual PICKER (Component C.3, #47): a gallery of
 * the active system templates as selectable cards, each with a LIVE-rendered
 * thumbnail (the Component C renderer, reused not reimplemented — see
 * g2ml_linkspageManageRenderTemplateCardThumbnail()). Selecting a card sets
 * the same `template_uid` radio value the old plain <select> submitted.
 *
 * Gated by the maxLinksPages entitlement (web/_functions/entitlements.php,
 * #146) via g2ml_linkspageManageCreatePage() — an over-limit submission is
 * rejected server-side with no insert, regardless of what this form allows
 * the user to attempt.
 *
 * @package    Go2My.Link
 * @subpackage ComponentA_Admin
 * @version    1.1.0
 * @since      v1.2.0 — Phase 8 (#48; template picker added by #47)
 *
 * 📖 References:
 *     - Backend:     web/_functions/linkspage_manage.php (#48, picker helpers #47)
 *     - Renderer:    web/Lnks.page/_functions/linkspage_renderer.php (#45, reused for picker thumbnails)
 *     - Modelled on: web/Go2My.Link/_admin/public_html/pages/links/create/index.php
 * ============================================================================
 */

// ============================================================================
// 🎨 Load the Component C LinksPage renderer (#45) for the template picker's
// live-render thumbnails (#47) — REUSED, never reimplemented. Component A
// Admin and Component C (Lnks.Page) are channel-split only for their
// public_html/ web roots; everything else (including Lnks.page/_functions)
// deploys to the SAME remote root (see .github/workflows/sftp-deploy.yml),
// so this relative require is deploy-safe. Guarded so a missing file (e.g. a
// stripped-down local checkout) degrades gracefully to the thumbnail-image/
// placeholder fallback in g2ml_linkspageManageRenderTemplateCardThumbnail()
// rather than a fatal error.
// ============================================================================

// Work out where the LinksPage renderer file is (six folders up, in the Lnks.Page site's folder).
$linkspageRendererPath = dirname(__DIR__, 6)
    . DIRECTORY_SEPARATOR . 'Lnks.page'
    . DIRECTORY_SEPARATOR . '_functions'
    . DIRECTORY_SEPARATOR . 'linkspage_renderer.php';

// Load the renderer only when its file exists and it is not already loaded.
if (file_exists($linkspageRendererPath) && !function_exists('g2ml_renderLinksPage'))
{
    require_once $linkspageRendererPath;
}

// Use the translated page title and description when translation is available, otherwise plain ones.
if (function_exists('__')) {
    $pageTitle = __('linkspage.create_title');
} else {
    $pageTitle = 'Create LinksPage';
}
if (function_exists('__')) {
    $pageDesc = __('linkspage.create_description');
} else {
    $pageDesc = 'Set up a new LinksPage listing page.';
}

// 🌍 #221/#273 (LP-10): this field's help text used to be the hard-coded
// English hint "Link to any hosted image — for example your profile
// picture URL.", which did not mention https at all. It now goes through
// __(), seeded in web/_sql/seeds/064_linkspage_avatar_icon_translations.sql,
// with the new wording "Must start with https://". Most other labels and
// help texts on this page (the slug, title and colour fields, for instance)
// are still hard-coded English — that full translation pass is #232
// (LP-23), not this fix. The new wording is a deliberate, matching pair
// with the server-side check in _g2ml_linkspageManageValidateFields()
// (web/_functions/linkspage_manage.php), which is tightened in this same
// change to REFUSE an http:// avatar address on save, so the new text and
// the new check land together and always agree (#273 was raised in review
// against an earlier, uncommitted draft of this fix, where the two
// disagreed — that draft never reached this repository's history).
if (function_exists('__')) {
    $avatarUrlHelpText = __('linkspage.avatar_url_help');
} else {
    $avatarUrlHelpText = 'Must start with https://';
}

// Find the signed-in person, their user number and their organisation.
$currentUser = getCurrentUser();
$userUID     = $currentUser['userUID'];
$orgHandle   = $currentUser['orgHandle'];

// Load the page templates and the list of social networks to choose from.
$systemTemplates = g2ml_linkspageManageListSystemTemplates();
$socialNetworks  = G2ML_LINKSPAGE_MANAGE_SOCIAL_NETWORKS;

// Count their active pages, then check that count against the plan's limit for LinksPages.
$currentPageCount = g2ml_linkspageManageCountActivePagesForUser($userUID);
$limitStatus      = g2ml_checkLimit($orgHandle, 'maxLinksPages', $currentPageCount);

$formError   = '';
// Filled after the redirect that follows a page being made (#293).
$formSuccess = isset($GLOBALS['_g2ml_saved']['slug']);
$createdSlug = '';
if (isset($GLOBALS['_g2ml_saved']['slug']))
{
    $createdSlug = (string) $GLOBALS['_g2ml_saved']['slug']; // The slug of the page just made.
}
$createdUID  = 0;
if (isset($GLOBALS['_g2ml_saved']['pageUID']))
{
    $createdUID = (int) $GLOBALS['_g2ml_saved']['pageUID']; // The number of the page just made.
}

// Sticky form values (repopulated on a validation failure, or defaulted for
// a first GET render).
$formSlug             = '';
$formPageTitle        = '';
$formPageDescription  = '';
$formAvatarPath       = '';
$formTemplateUID      = '';
$formThemeColour      = '';
$formBackgroundColour = '';
$formFontFamily       = '';
$formShowSocialIcons  = true;
$formSocialValues     = [];
$formIsPublished      = false;

if ($_SERVER['REQUEST_METHOD'] === 'GET')
{
    // Convenience default: prefill the avatar with the user's own already-set
    // profile avatar, if any (there is no separate file-upload pipeline for
    // LinksPage avatars — both are plain, scheme-validated image URLs).
    if (isset($currentUser['avatar']) && is_string($currentUser['avatar']) && trim($currentUser['avatar']) !== '')
    {
        $formAvatarPath = $currentUser['avatar'];
    }
}

// The form's fields that may be put back after a refusal (D-094).
$refillFields = ['slug', 'page_title', 'page_description', 'avatar_path', 'template_uid', 'theme_colour', 'background_colour', 'font_family', 'show_social_icons', 'is_published', 'social'];
// True once typed values have been put back in this request.
$formRefilled = false;

// A visit after signing in again: what was typed when the sign-in ran out is
// put back, once, for the same account (form_refill.php, D-094). It is read
// by the block below; nothing is made until the button is pressed again.
if ($_SERVER['REQUEST_METHOD'] === 'GET' && !$formSuccess)
{
    $formRefilled = g2ml_formRefillPosted($refillFields);

    if ($formRefilled) // Put back: say so.
    {
        $formError = g2ml_formRefillNotice();
    }
}

// The token is checked first now, so that a refused form is cut down to what
// may be put back BEFORE the boxes are filled from it (D-094).
$csrfIsValid = false;

// When a form was sent, read its security token and check it first.
if ($_SERVER['REQUEST_METHOD'] === 'POST')
{
    // The security token sent with the form, or an empty one when none was sent.
    $csrfToken = '';
    if (isset($_POST['_csrf_token']))
    {
        $csrfToken = $_POST['_csrf_token']; // Checked just below.
    }
    $csrfIsValid = g2ml_validateCSRFToken($csrfToken, 'linkspage_create_form');

    if (!$csrfIsValid) // Refused: keep only what passes the checks.
    {
        $formRefilled = g2ml_formRefillPosted($refillFields);
    }
}

// The boxes are filled from what was sent, or from what was put back.
if ($_SERVER['REQUEST_METHOD'] === 'POST' || $formRefilled)
{
    // Each box as sent, or an empty one when it was not sent.
    $postedSlug = '';
    if (isset($_POST['slug']))
    {
        $postedSlug = $_POST['slug']; // Trimmed just below.
    }
    $postedPageTitle = '';
    if (isset($_POST['page_title']))
    {
        $postedPageTitle = $_POST['page_title']; // Trimmed just below.
    }
    $postedPageDescription = '';
    if (isset($_POST['page_description']))
    {
        $postedPageDescription = $_POST['page_description']; // Trimmed just below.
    }
    $postedAvatarPath = '';
    if (isset($_POST['avatar_path']))
    {
        $postedAvatarPath = $_POST['avatar_path']; // Trimmed just below.
    }
    $postedTemplateUID = '';
    if (isset($_POST['template_uid']))
    {
        $postedTemplateUID = $_POST['template_uid']; // Trimmed just below.
    }
    $postedThemeColour = '';
    if (isset($_POST['theme_colour']))
    {
        $postedThemeColour = $_POST['theme_colour']; // Trimmed just below.
    }
    $postedBackgroundColour = '';
    if (isset($_POST['background_colour']))
    {
        $postedBackgroundColour = $_POST['background_colour']; // Trimmed just below.
    }
    $postedFontFamily = '';
    if (isset($_POST['font_family']))
    {
        $postedFontFamily = $_POST['font_family']; // Trimmed just below.
    }
    // Fill the boxes with those values, trimmed of surrounding blanks.
    $formSlug = trim($postedSlug);
    $formPageTitle = trim($postedPageTitle);
    $formPageDescription = trim($postedPageDescription);
    $formAvatarPath = trim($postedAvatarPath);
    $formTemplateUID = trim($postedTemplateUID);
    $formThemeColour = trim($postedThemeColour);
    $formBackgroundColour = trim($postedBackgroundColour);
    $formFontFamily = trim($postedFontFamily);

    // Show the social icons only when that box was ticked.
    if (isset($_POST['show_social_icons']))
    {
        $formShowSocialIcons = true;
    }
    else
    {
        $formShowSocialIcons = false;
    }

    // Publish at once only when that box was ticked.
    if (isset($_POST['is_published']))
    {
        $formIsPublished = true;
    }
    else
    {
        $formIsPublished = false;
    }

    // Start with no social links.
    $formSocialValues = [];

    // Take each network's address that was sent as text, with surrounding blanks removed.
    if (isset($_POST['social']) && is_array($_POST['social']))
    {
        foreach ($socialNetworks as $networkKey => $networkLabel)
        {
            if (isset($_POST['social'][$networkKey]) && is_string($_POST['social'][$networkKey]))
            {
                $formSocialValues[$networkKey] = trim($_POST['social'][$networkKey]);
            }
        }
    }

}

if ($_SERVER['REQUEST_METHOD'] === 'POST')
{
    if (!$csrfIsValid)
    {
        if ($formRefilled) // Put back: say so.
        {
            $formError = g2ml_formRefillNotice();
        }
        else // Not put back: the usual words.
        {
            $formError = g2ml_words('form.error_session', 'Your session has expired. Please reload the page and try again.');
        }
    }
    else
    {
        $createResult = g2ml_linkspageManageCreatePage($userUID, $orgHandle, [
            'slug'             => $formSlug,
            'pageTitle'        => $formPageTitle,
            'pageDescription'  => $formPageDescription,
            'avatarPath'       => $formAvatarPath,
            'templateUID'      => $formTemplateUID,
            'themeColour'      => $formThemeColour,
            'backgroundColour' => $formBackgroundColour,
            'fontFamily'       => $formFontFamily,
            'showSocialIcons'  => $formShowSocialIcons,
            'socialLinks'      => $formSocialValues,
            'isPublished'      => $formIsPublished,
        ]);

        // Remember the new page's slug and number when it was made; otherwise show why not.
        if ($createResult['success'] === true)
        {
            $formSuccess = true;
            $createdSlug = $formSlug;
            $createdUID  = $createResult['pageUID'];
            $GLOBALS['_g2ml_after_save'] = ['slug' => $createdSlug, 'pageUID' => $createdUID];
        }
        else
        {
            $formError = $createResult['error'];
        }
    }
}
?>

<link rel="stylesheet" href="/css/linkspage-picker.css">

<section class="py-4" aria-labelledby="linkspage-create-heading">
    <div class="container">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <h1 id="linkspage-create-heading" class="h2 mb-0">
                <i class="fas fa-plus-circle" aria-hidden="true"></i>
                <?php if (function_exists('__')) { echo __('linkspage.create_heading'); } else { echo 'Create LinksPage'; } // The page heading, translated when possible. ?>
            </h1>
            <a href="/linkspage" class="btn btn-outline-secondary">
                <i class="fas fa-arrow-left" aria-hidden="true"></i> Back to LinksPages
            </a>
        </div>

        <?php if ($formSuccess === true) { // A page was just made, so say so. ?>
        <div class="alert alert-success" role="status">
            <i class="fas fa-check-circle" aria-hidden="true"></i>
            LinksPage created at <strong>lnks.page/<?php echo g2ml_sanitiseOutput($createdSlug); ?></strong>.
            <a href="/linkspage/edit?id=<?php echo (int) $createdUID; ?>" class="alert-link">Add links now &raquo;</a>
        </div>
        <?php } else { ?>

        <?php if ($limitStatus['allowed'] === false) { ?>
        <div class="alert alert-warning" role="alert">
            <i class="fas fa-triangle-exclamation" aria-hidden="true"></i>
            <?php if (function_exists('__')) { echo __('linkspage.limit_reached_v2'); } else { echo 'You have reached your plan\'s LinksPage limit. To make room, delete a LinksPage you no longer need. Paid plans are coming and cannot be bought yet.'; } ?>
            <?php if (function_exists('g2ml_testCopyLiveNote')) { echo g2ml_sanitiseOutput(g2ml_testCopyLiveNote('maxLinksPages')); } // A test copy says when live refused (D-086). ?>
        </div>
        <?php } else { ?>

        <?php if ($formError !== '') { // Show the error when there is one. ?>
        <div class="alert alert-danger" role="alert">
            <i class="fas fa-exclamation-circle" aria-hidden="true"></i>
            <?php echo g2ml_sanitiseOutput($formError); ?>
        </div>
        <?php } ?>

        <div class="row justify-content-center">
            <div class="col-lg-8">
                <div class="card shadow-sm">
                    <div class="card-body p-4">
                        <form action="/linkspage/create" method="POST" novalidate>
                            <?php echo g2ml_csrfField('linkspage_create_form'); // The form's security token. ?>

                            <div class="input-group mb-3">
                                <span class="input-group-text">lnks.page/</span>
                                <?php
                                // 🐛 #220 (LP-12): formField() (web/_includes/accessibility.php)
                                // already escapes its 'value' with htmlspecialchars() before
                                // printing it into the HTML attribute. Passing an ALREADY-escaped
                                // value here used to double-escape it — a title with an apostrophe
                                // like "Jane's" was stored as "Jane&#039;s" and got worse on every
                                // save, and a URL containing "&" (common in image links) was
                                // corrupted the same way. Every formField() call on this page now
                                // passes the raw, unescaped stored/POSTed value — formField() stays
                                // the ONE place that escapes. Direct echoes into the HTML OUTSIDE
                                // formField() (attributes such as the colour inputs, and text such
                                // as the template-name labels below) still call
                                // g2ml_sanitiseOutput() themselves, since nothing else escapes
                                // those — that is the correct single escape, not a second one, and
                                // must not be removed.
                                echo formField([
                                    'id'          => 'slug',
                                    'name'        => 'slug',
                                    'label'       => 'URL Slug',
                                    'type'        => 'text',
                                    'required'    => true,
                                    'value'       => $formSlug,
                                    'placeholder' => 'your-name',
                                    'helpText'    => 'Letters, numbers, hyphens, and underscores only (1-100 characters).',
                                    'class'       => 'rounded-start-0',
                                ]);
                                ?>
                            </div>

                            <?php
                            // The page title box.
                            echo formField([
                                'id'       => 'page-title',
                                'name'     => 'page_title',
                                'label'    => 'Page Title',
                                'type'     => 'text',
                                'required' => true,
                                'value'    => $formPageTitle,
                            ]);

                            // The description box.
                            echo formField([
                                'id'       => 'page-description',
                                'name'     => 'page_description',
                                'label'    => 'Bio / Description (Optional)',
                                'type'     => 'textarea',
                                'rows'     => 3,
                                'required' => false,
                                'value'    => $formPageDescription,
                            ]);

                            // The avatar address box.
                            echo formField([
                                'id'          => 'avatar-path',
                                'name'        => 'avatar_path',
                                'label'       => 'Avatar Image URL (Optional)',
                                'type'        => 'url',
                                'required'    => false,
                                'value'       => $formAvatarPath,
                                'placeholder' => 'https://example.com/me.png',
                                'helpText'    => $avatarUrlHelpText,
                            ]);
                            ?>

                            <fieldset class="mb-4">
                                <legend class="form-label h6" id="template-picker-legend-create">
                                    <?php if (function_exists('__')) { echo __('linkspage.template_picker_legend'); } else { echo 'Choose a Template'; } // The legend, translated when possible. ?>
                                </legend>
                                <div class="form-text mb-2">
                                    <?php if (function_exists('__')) { echo __('linkspage.template_picker_help'); } else { echo 'Each preview uses sample content so you can compare styles before choosing.'; } ?>
                                </div>

                                <div class="row row-cols-2 row-cols-md-3 g-3" role="radiogroup" aria-labelledby="template-picker-legend-create">

                                    <div class="col">
                                        <input type="radio" class="visually-hidden lp-picker-radio" name="template_uid" id="template-uid-create-default" value=""
                                            <?php if ($formTemplateUID === '') { echo 'checked'; } // The site default is chosen when no template was picked. ?>>
                                        <label class="lp-picker-card" for="template-uid-create-default">
                                            <span class="lp-picker-thumb lp-picker-thumb-placeholder" aria-hidden="true">
                                                <i class="fas fa-wand-magic-sparkles" aria-hidden="true"></i>
                                            </span>
                                            <span class="lp-picker-name">
                                                <?php if (function_exists('__')) { echo __('linkspage.template_default_option'); } else { echo 'Site Default'; } ?>
                                            </span>
                                        </label>
                                    </div>

                                    <?php foreach ($systemTemplates as $templateRow) { // One choice for each system template. ?>
                                    <?php
                                    $pickerTemplateUID = (int) $templateRow['templateUID'];
                                    $pickerRadioID      = 'template-uid-create-' . $pickerTemplateUID;
                                    ?>
                                    <div class="col">
                                        <input type="radio" class="visually-hidden lp-picker-radio" name="template_uid" id="<?php echo $pickerRadioID; ?>" value="<?php echo $pickerTemplateUID; ?>"
                                            <?php if ($formTemplateUID === (string) $pickerTemplateUID) { echo 'checked'; } ?>>
                                        <label class="lp-picker-card" for="<?php echo $pickerRadioID; ?>">
                                            <?php echo g2ml_linkspageManageRenderTemplateCardThumbnail($templateRow); ?>
                                            <span class="lp-picker-name"><?php echo g2ml_sanitiseOutput($templateRow['templateName']); ?></span>
                                            <?php if (!empty($templateRow['templateDescription'])) { ?>
                                            <span class="lp-picker-desc"><?php echo g2ml_sanitiseOutput($templateRow['templateDescription']); ?></span>
                                            <?php } ?>
                                        </label>
                                    </div>
                                    <?php } ?>

                                </div>
                            </fieldset>

                            <div class="row">
                                <div class="col-md-6">
                                    <div class="mb-3">
                                        <label for="theme-colour" class="form-label">Theme Colour (Optional)</label>
                                        <input type="color" class="form-control form-control-color" id="theme-colour"
                                               name="theme_colour" value="<?php
                                                // Use the colour that was sent, or the default blue.
                                                if ($formThemeColour !== '') {
                                                    echo g2ml_sanitiseOutput($formThemeColour);
                                                } else {
                                                    echo '#1e88e5';
                                                }
                                               ?>" title="Choose the theme accent colour">
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="mb-3">
                                        <label for="background-colour" class="form-label">Background Colour (Optional)</label>
                                        <input type="color" class="form-control form-control-color" id="background-colour"
                                               name="background_colour" value="<?php
                                                if ($formBackgroundColour !== '') {
                                                    echo g2ml_sanitiseOutput($formBackgroundColour);
                                                } else {
                                                    echo '#ffffff';
                                                }
                                               ?>" title="Choose the page background colour">
                                    </div>
                                </div>
                            </div>

                            <?php
                            // The font family box.
                            echo formField([
                                'id'          => 'font-family',
                                'name'        => 'font_family',
                                'label'       => 'Font Family (Optional)',
                                'type'        => 'text',
                                'required'    => false,
                                'value'       => $formFontFamily,
                                'placeholder' => 'e.g. "Segoe UI", Roboto, sans-serif',
                                'helpText'    => 'Letters, numbers, spaces, commas, hyphens, and quotes only.',
                            ]);
                            ?>

                            <div class="form-check form-switch mb-3">
                                <input class="form-check-input" type="checkbox" id="show-social-icons" name="show_social_icons" value="1"
                                    <?php if ($formShowSocialIcons === true) { echo 'checked'; } // Ticked when the box was ticked. ?>>
                                <label class="form-check-label" for="show-social-icons">Show social icons</label>
                            </div>

                            <fieldset class="mb-3">
                                <legend class="form-label h6">Social Links (Optional)</legend>
                                <div class="row">
                                    <?php foreach ($socialNetworks as $networkKey => $networkLabel) { // One box for each social network. ?>
                                    <div class="col-md-6">
                                        <?php
                                        $socialInputID = 'social-' . $networkKey;
                                        $socialValue    = '';

                                        // Use the address typed for this network, when there is one.
                                        if (isset($formSocialValues[$networkKey]))
                                        {
                                            $socialValue = $formSocialValues[$networkKey];
                                        }

                                        // The address box for this network.
                                        echo formField([
                                            'id'          => $socialInputID,
                                            'name'        => 'social[' . $networkKey . ']',
                                            'label'       => $networkLabel,
                                            'type'        => 'url',
                                            'required'    => false,
                                            'value'       => $socialValue,
                                            'placeholder' => 'https://...',
                                        ]);
                                        ?>
                                    </div>
                                    <?php } ?>
                                </div>
                            </fieldset>

                            <div class="form-check form-switch mb-4">
                                <input class="form-check-input" type="checkbox" id="is-published" name="is_published" value="1"
                                    <?php if ($formIsPublished === true) { echo 'checked'; } // Ticked when the box was ticked. ?>>
                                <label class="form-check-label" for="is-published">Publish immediately</label>
                                <div class="form-text">You can leave this as a draft and publish it later from the LinksPage list.</div>
                            </div>

                            <div class="d-grid">
                                <button type="submit" class="btn btn-primary btn-lg">
                                    <i class="fas fa-save" aria-hidden="true"></i> Create LinksPage
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>

        <?php } ?>
        <?php } ?>
    </div>
</section>
