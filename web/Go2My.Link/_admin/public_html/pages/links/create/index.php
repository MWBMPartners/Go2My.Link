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
 * ✨ Go2My.Link — Create Link (Admin Dashboard)
 * ============================================================================
 *
 * Full link creation form for authenticated users. Includes title, notes,
 * category, date range, and active toggle (options not available to
 * anonymous users on the homepage).
 *
 * @package    Go2My.Link
 * @subpackage ComponentA_Admin
 * @version    0.5.0
 * @since      Phase 4
 * ============================================================================
 */

// Use the translated page title and description when translation is available, otherwise plain ones.
if (function_exists('__')) {
    $pageTitle = __('create_link.title');
} else {
    $pageTitle = 'Create Link';
}
if (function_exists('__')) {
    $pageDesc = __('create_link.description');
} else {
    $pageDesc = 'Create a new short link with full options.';
}

// Find the signed-in person.
$currentUser = getCurrentUser();

// Load the shorturl_create.php if not already loaded. Five levels up from
// this folder is web/Go2My.Link/. Four landed in _admin/, where the file does
// not exist, so every new link failed with "service unavailable" (#277).
$shorturlPath = dirname(__DIR__, 5) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'shorturl_create.php';

// Load the link maker only when its file exists and createShortURL is not already there.
if (file_exists($shorturlPath) && !function_exists('createShortURL'))
{
    require_once $shorturlPath;
}

// Fetch categories for dropdown
$categories = dbSelect(
    "SELECT categoryID, categoryName FROM tblCategories WHERE orgHandle = ? ORDER BY categoryName ASC",
    's',
    [$currentUser['orgHandle']]
);

// If the query failed, offer no categories.
if ($categories === false)
{
    $categories = [];
}

// ============================================================================
// Process form submission
// ============================================================================

$formError   = '';
// The same problem shown under the field it belongs to (#293).
$destinationError = '';
$aliasError       = '';
// Problems with the two date boxes (#353).
$startDateError = '';
$endDateError   = ''; // Nothing wrong with the end date yet.
// The zone the date boxes are read in: the profile's, unless a posted form says otherwise.
$formZone       = g2ml_userZoneName();
// What to put back in the date boxes when the form is shown again.
$startDateShown = ''; // Empty on a first visit.
$endDateShown   = ''; // Empty on a first visit.
// Filled after the redirect that follows a link being made (#293).
$formSuccess = isset($GLOBALS['_g2ml_saved']['url']);
$resultURL   = '';
if (isset($GLOBALS['_g2ml_saved']['url']))
{
    $resultURL = (string) $GLOBALS['_g2ml_saved']['url']; // The address of the link just made.
}
$resultCode  = '';
if (isset($GLOBALS['_g2ml_saved']['code']))
{
    $resultCode = (string) $GLOBALS['_g2ml_saved']['code']; // The code of the link just made.
}

// The form's fields that may be put back after a refusal (D-094).
$refillFields = ['destination_url', 'title', 'notes', 'category_id', 'custom_code', 'start_date', 'end_date', 'tags', 'is_active', 'date_zone'];
// True once typed values have been put back in this request.
$formRefilled = false;

// When a form was sent, handle it.
if ($_SERVER['REQUEST_METHOD'] === 'POST')
{
    // The security token sent with the form, or an empty one when none was sent.
    $csrfToken = '';
    if (isset($_POST['_csrf_token']))
    {
        $csrfToken = $_POST['_csrf_token']; // Checked below.
    }

    if (!g2ml_validateCSRFToken($csrfToken, 'create_link_form'))
    {
        // Put back what passes the checks in form_refill.php; remove the rest.
        $formRefilled = g2ml_formRefillPosted($refillFields);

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
        // Each field as sent, or an empty one when it was not sent.
        $postedDestination = '';
        if (isset($_POST['destination_url']))
        {
            $postedDestination = $_POST['destination_url']; // Trimmed just below.
        }
        $postedTitle = '';
        if (isset($_POST['title']))
        {
            $postedTitle = $_POST['title']; // Tags and blanks removed just below.
        }
        $postedNotes = '';
        if (isset($_POST['notes']))
        {
            $postedNotes = $_POST['notes']; // Tags and blanks removed just below.
        }
        $postedCategoryID = '';
        if (isset($_POST['category_id']))
        {
            $postedCategoryID = $_POST['category_id']; // Tags and blanks removed just below.
        }
        $postedStartDate = '';
        if (isset($_POST['start_date']))
        {
            $postedStartDate = $_POST['start_date']; // Tags and blanks removed just below.
        }
        $postedEndDate = '';
        if (isset($_POST['end_date']))
        {
            $postedEndDate = $_POST['end_date']; // Tags and blanks removed just below.
        }
        $postedCustomCode = '';
        if (isset($_POST['custom_code']))
        {
            $postedCustomCode = $_POST['custom_code']; // Tags and blanks removed just below.
        }
        $postedTags = '';
        if (isset($_POST['tags']))
        {
            $postedTags = $_POST['tags']; // Tags and blanks removed just below.
        }
        $destinationURL = trim($postedDestination);
        $title          = trim(g2ml_sanitiseInput($postedTitle));
        $notes          = trim(g2ml_sanitiseInput($postedNotes));
        $categoryID     = g2ml_sanitiseInput($postedCategoryID);
        $startDate      = g2ml_sanitiseInput($postedStartDate);
        $endDate        = g2ml_sanitiseInput($postedEndDate);
        // FG-001: optional custom alias (authenticated dashboard only). Empty
        // means "generate a random code"; full validation lives server-side in
        // createShortURL().
        $customCode     = trim(g2ml_sanitiseInput($postedCustomCode));
        // FG-002: optional comma-separated tags (authenticated dashboard only).
        // Normalisation (slug/name/dedupe/cap) and storage happen server-side in
        // createShortURL(); we pass the raw comma-separated string through.
        $tags           = trim(g2ml_sanitiseInput($postedTags));
        if (isset($_POST['is_active'])) {
            $isActive = 1;
        } else {
            $isActive = 0;
        }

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
        if ($categoryID !== '') {
            $categoryIDVal = $categoryID;
        } else {
            $categoryIDVal = null;
        }
        // The zone the form was drawn with (#353).
        if (isset($_POST['date_zone'])) { // Sent by the form's hidden box.
            $formZone = g2ml_userFormZone($_POST['date_zone']); // Used only if it is a real zone.
        }
        // Typed in that zone, stored in UTC.
        $startTime      = g2ml_userTimeFromInput($startDate, $formZone); // The start, converted.
        $endTime        = g2ml_userTimeFromInput($endDate, $formZone); // The end, converted.
        $startDateVal   = $startTime['utc']; // UTC, or null for none.
        $endDateVal     = $endTime['utc']; // UTC, or null for none.
        // Shown back exactly as typed if the form returns.
        $startDateShown = $startDate; // For the start box.
        $endDateShown   = $endDate; // For the end box.
        // The words for a start date that cannot be used.
        if ($startTime['problem'] === 'gap') { // The clocks skipped it.
            // The message names the zone.
            $startDateError = g2ml_words('links.start_time_gap', 'Start date: that time does not exist in {zone}, because the clocks go forward. Choose a different time.', ['zone' => $formZone]);
        } elseif ($startTime['problem'] === 'invalid') { // Not a date and time at all.
            // The message for that.
            $startDateError = g2ml_words('links.start_time_invalid', 'Start date: that is not a date and time we can read.');
        }
        // The words for an end date that cannot be used.
        if ($endTime['problem'] === 'gap') { // The clocks skipped it.
            // The message names the zone.
            $endDateError = g2ml_words('links.end_time_gap', 'End date: that time does not exist in {zone}, because the clocks go forward. Choose a different time.', ['zone' => $formZone]);
        } elseif ($endTime['problem'] === 'invalid') { // Not a date and time at all.
            // The message for that.
            $endDateError = g2ml_words('links.end_time_invalid', 'End date: that is not a date and time we can read.');
        }
        if ($customCode !== '') {
            $customCodeVal = $customCode;
        } else {
            $customCodeVal = null;
        }

        // The settings for the new link, passed to createShortURL together with the destination address.
        $options = [
            'userUID'    => $currentUser['userUID'],
            'orgHandle'  => $currentUser['orgHandle'],
            'title'      => $titleVal,
            'notes'      => $notesVal,
            'categoryID' => $categoryIDVal,
            'startDate'  => $startDateVal,
            'endDate'    => $endDateVal,
            'customCode' => $customCodeVal,
            'tags'       => $tags,
            'isActive'   => $isActive,
        ];

        if ($startDateError !== '' || $endDateError !== '') // Either box is unusable.
        {
            // No link is made while a date cannot be used (#353).
            $formError = trim($startDateError . ' ' . $endDateError);
        }
        elseif (function_exists('createShortURL')) // The dates are good: make the link.
        {
            $result = createShortURL($destinationURL, $options);

            if ($result['success'])
            {
                // isActive is bound directly into the INSERT by createShortURL()
                // (SEC-RECHECK-01). No post-insert UPDATE — an UPDATE scoped only
                // by shortCode would deactivate another org's link that shares the
                // same code (UQ_shortcode_org is per-org).
                $formSuccess = true;
                $resultURL   = ''; // The address, or an empty one when none came back.
                if (isset($result['shortURL']))
                {
                    $resultURL = $result['shortURL']; // The new link's address.
                }
                $resultCode  = ''; // The code, or an empty one when none came back.
                if (isset($result['shortCode']))
                {
                    $resultCode = $result['shortCode']; // The new link's code.
                }
                $GLOBALS['_g2ml_after_save'] = ['url' => $resultURL, 'code' => $resultCode];
            }
            else
            {
                // Use the reason that came back, or the usual words when none did.
                if (isset($result['error']))
                {
                    $formError = $result['error']; // The reason given.
                }
                else
                {
                    $formError = g2ml_words('errors.link_create', 'Your link was not created. Please try again. If it keeps happening, contact us.');
                }

                // Which field the problem belongs to, and its code; each empty when not given.
                $resultField = '';
                if (isset($result['field']))
                {
                    $resultField = $result['field']; // The field named.
                }
                $resultErrorCode = '';
                if (isset($result['errorCode']))
                {
                    $resultErrorCode = $result['errorCode']; // The code given.
                }

                // Show the problem under the field it belongs to.
                if ($resultField === 'custom_code')
                {
                    $aliasError = $formError;
                }
                elseif (in_array($resultErrorCode, ['invalid_url', 'own_domain', 'blocked_destination'], true) || $destinationURL === '')
                {
                    $destinationError = $formError;
                }
            }
        }
        else
        {
            $formError = 'Link creation service unavailable. Please try again later.';
        }
    }
}

// A visit after signing in again: what was typed when the sign-in ran out is
// put back, once, for the same account (form_refill.php, D-094). Nothing is
// saved: the person checks it and presses the button again.
if ($_SERVER['REQUEST_METHOD'] === 'GET' && !$formSuccess)
{
    $formRefilled = g2ml_formRefillPosted($refillFields);

    if ($formRefilled) // Put back: say so.
    {
        $formError = g2ml_formRefillNotice();
    }
}

// Values put back: the date boxes and the zone they were typed in, too.
if ($formRefilled)
{
    $startDateShown = g2ml_postedText('start_date'); // As typed.
    $endDateShown   = g2ml_postedText('end_date'); // As typed.

    if (g2ml_postedText('date_zone') !== '') // The zone the form was drawn with.
    {
        $formZone = g2ml_userFormZone(g2ml_postedText('date_zone')); // Used only if it is a real zone.
    }
}
?>

<!-- ====================================================================== -->
<!-- Page Header                                                             -->
<!-- ====================================================================== -->
<section class="py-4" aria-labelledby="create-heading">
    <div class="container">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <h1 id="create-heading" class="h2 mb-0">
                <i class="fas fa-plus-circle" aria-hidden="true"></i>
                <?php if (function_exists('__')) { echo __('create_link.heading'); } else { echo 'Create a New Link'; } // The page heading, translated when possible. ?>
            </h1>
            <a href="/links" class="btn btn-outline-secondary">
                <i class="fas fa-arrow-left" aria-hidden="true"></i> Back to Links
            </a>
        </div>

        <div class="row justify-content-center">
            <div class="col-lg-8">

                <?php if ($formSuccess) { ?>
                <!-- Success Result -->
                <div class="card shadow-sm border-success">
                    <div class="card-body p-4 text-center">
                        <i class="fas fa-check-circle fa-3x text-success mb-3" aria-hidden="true"></i>
                        <h2 class="h4 mb-3">Link Created!</h2>
                        <div class="input-group input-group-lg mb-3 mx-auto" style="max-width:500px;">
                            <input type="text" class="form-control text-center fw-bold" id="result-url"
                                   value="<?php echo g2ml_sanitiseOutput($resultURL); ?>" readonly
                                   aria-label="<?php if (function_exists('__')) { echo __('create_link.result_url'); } else { echo 'Created short URL'; } ?>">
                            <?php // After a click the button's words change to "Copied!", so its accessible name (aria-label) is changed to match. ?>
                            <button class="btn btn-primary" type="button" id="copy-btn"
                                    aria-label="<?php if (function_exists('__')) { echo __('create_link.copy_url'); } else { echo 'Copy short URL to clipboard'; } ?>"
                                    data-copied-text="<?php if (function_exists('__')) { echo htmlspecialchars(__('common.copied'), ENT_QUOTES, 'UTF-8'); } else { echo 'Copied!'; } ?>"
                                    onclick="navigator.clipboard.writeText(document.getElementById('result-url').value).then(function(){var b=document.getElementById('copy-btn');var t=b.getAttribute('data-copied-text');b.textContent='\u2713 '+t;b.setAttribute('aria-label',t);var s=document.getElementById('global-status');if(s){s.textContent='URL copied to clipboard';}}).catch(function(){var s=document.getElementById('global-status');if(s){s.textContent='Failed to copy. Please select and copy manually.';}})">
                                <i class="fas fa-copy" aria-hidden="true"></i> Copy
                            </button>
                        </div>
                        <div class="d-flex justify-content-center gap-2">
                            <a href="/links/create" class="btn btn-outline-primary">
                                <i class="fas fa-plus" aria-hidden="true"></i> Create Another
                            </a>
                            <a href="/links" class="btn btn-outline-secondary">
                                <i class="fas fa-list" aria-hidden="true"></i> View All Links
                            </a>
                        </div>
                    </div>
                </div>

                <?php } else { // No link was made yet, so show the form. ?>
                <!-- Create Form -->
                <div class="card shadow-sm">
                    <div class="card-body p-4">

                        <?php if ($formError !== '') { // Show the error when there is one. ?>
                        <div class="alert alert-danger" role="alert">
                            <i class="fas fa-exclamation-circle" aria-hidden="true"></i>
                            <?php echo g2ml_sanitiseOutput($formError); ?>
                        </div>
                        <?php } ?>

                        <form action="/links/create" method="POST" id="create-link-form" novalidate>
                            <?php echo g2ml_csrfField('create_link_form'); // The form's security token. ?>

                            <?php
                                // The destination address as sent, shown again after a refused save.
                                if (isset($_POST['destination_url']) && is_string($_POST['destination_url'])) {
                                    $fieldValue = $_POST['destination_url'];
                                } else {
                                    $fieldValue = '';
                                }
                            echo formField([
                                'id'          => 'destination-url',
                                'error'       => $destinationError,
                                'name'        => 'destination_url',
                                'label'       => 'Destination URL',
                                'type'        => 'url',
                                'placeholder' => 'https://example.com/your-long-url',
                                'required'    => true,
                                'helpText'    => 'The URL you want to shorten. Must start with http:// or https://.',
                                'value' => $fieldValue,
                            ]);

                                // The title as sent, shown again after a refused save.
                                if (isset($_POST['title']) && is_string($_POST['title'])) {
                                    $fieldValue = $_POST['title'];
                                } else {
                                    $fieldValue = '';
                                }
                            echo formField([
                                'id'          => 'link-title',
                                'name'        => 'title',
                                'label'       => 'Title (Optional)',
                                'type'        => 'text',
                                'placeholder' => 'My Link',
                                'required'    => false,
                                'helpText'    => 'A descriptive title for your own reference.',
                                'value' => $fieldValue,
                            ]);

                                // FG-001: optional custom alias. Authenticated
                                // users may pick their own short code instead of
                                // a random one. Re-display the submitted value on
                                // error so the user does not have to retype it.
                                if (isset($_POST['custom_code']) && is_string($_POST['custom_code'])) {
                                    $fieldValue = $_POST['custom_code'];
                                } else {
                                    $fieldValue = '';
                                }
                            echo formField([
                                'id'          => 'custom-code',
                                'error'       => $aliasError,
                                'name'        => 'custom_code',
                                'label'       => 'Custom alias (optional)',
                                'type'        => 'text',
                                'placeholder' => 'my-campaign',
                                'required'    => false,
                                'helpText'    => 'Choose your own short code instead of a random one: 3 to 50 characters, using only letters, numbers, hyphens (-), and underscores (_). Leave blank for a random code.',
                                'value' => $fieldValue,
                            ]);

                                // FG-002: optional comma-separated tags. Server
                                // side normalises, de-duplicates, and caps them
                                // (see createShortURL). Re-display the submitted
                                // value on error so the user need not retype it.
                                if (isset($_POST['tags']) && is_string($_POST['tags'])) {
                                    $fieldValue = $_POST['tags'];
                                } else {
                                    $fieldValue = '';
                                }
                            echo formField([
                                'id'          => 'link-tags',
                                'name'        => 'tags',
                                'label'       => 'Tags (optional)',
                                'type'        => 'text',
                                'placeholder' => 'marketing, q3',
                                'required'    => false,
                                'helpText'    => 'Comma-separated, e.g. marketing, q3. Up to 10 tags per link.',
                                'value' => $fieldValue,
                            ]);

                            echo formField([
                                'id'          => 'link-notes',
                                'name'        => 'notes',
                                'label'       => 'Notes (Optional)',
                                'type'        => 'textarea',
                                'placeholder' => 'Internal notes about this link...',
                                'required'    => false,
                                'rows'        => 3,
                                'value'       => g2ml_postedText('notes'), // Kept after a refused save (#337).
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
                                        <?php if (g2ml_postedText('category_id') === (string) $cat['categoryID']) { echo 'selected'; } // Kept after a refused save (#337). ?>>
                                        <?php echo g2ml_sanitiseOutput($cat['categoryName']); ?>
                                    </option>
                                    <?php } ?>
                                </select>
                            </div>
                            <?php } ?>

                            <!-- Date Range -->
                            <input type="hidden" name="date_zone" value="<?php echo g2ml_sanitiseOutput($formZone); // The zone the dates are typed in (#353). ?>">
                            <div class="row">
                                <div class="col-md-6">
                                    <?php
                                    echo formField([
                                        'id'       => 'start-date',
                                        'name'     => 'start_date',
                                        'label'    => 'Start Date (Optional)',
                                        'type'     => 'datetime-local',
                                        'required' => false,
                                        'helpText' => g2ml_words('links.start_help_zone', 'Link won\'t be active before this date and time. Time zone: {zone}.', ['zone' => $formZone]), // Says which clock (#353).
                                        'value'    => $startDateShown, // What was typed, if the form came back.
                                        'error'    => $startDateError, // Why it could not be used.
                                    ]);
                                    ?>
                                </div>
                                <div class="col-md-6">
                                    <?php
                                    echo formField([
                                        'id'       => 'end-date',
                                        'name'     => 'end_date',
                                        'label'    => 'End Date (Optional)',
                                        'type'     => 'datetime-local',
                                        'required' => false,
                                        'helpText' => g2ml_words('links.end_help_zone', 'Link will expire after this date and time. Time zone: {zone}.', ['zone' => $formZone]), // Says which clock (#353).
                                        'value'    => $endDateShown, // What was typed, if the form came back.
                                        'error'    => $endDateError, // Why it could not be used.
                                    ]);
                                    ?>
                                </div>
                            </div>

                            <!-- Active Toggle -->
                            <div class="form-check form-switch mb-3">
                                <input class="form-check-input" type="checkbox" id="is-active" name="is_active" value="1"<?php if (($_SERVER['REQUEST_METHOD'] !== 'POST' && !$formRefilled) || isset($_POST['is_active'])) { echo ' checked'; } // On at first; a refused or put-back form keeps the choice (#337). ?>>
                                <label class="form-check-label" for="is-active">Active</label>
                            </div>

                            <div class="d-grid">
                                <button type="submit" class="btn btn-primary btn-lg">
                                    <i class="fas fa-plus" aria-hidden="true"></i> Create Short Link
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
                <?php } ?>

            </div>
        </div>
    </div>
</section>
