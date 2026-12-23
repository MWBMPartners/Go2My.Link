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

// Use the translated page title and description when translation is available, otherwise plain ones.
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

// Find the signed-in person and keep their user number for the queries below.
$currentUser = getCurrentUser();
$userUID     = $currentUser['userUID'];

// Load shorturl_create.php if not already loaded — this page does not
// normally need it, but SAVING a change now runs the same shared destination
// check createShortURL() uses (#205), so g2ml_validateLinkDestination() must
// be available. Five levels up from this folder is web/Go2My.Link/.
$shorturlPath = dirname(__DIR__, 5) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'shorturl_create.php';

// Load the shared destination check only when its file exists and it is not already loaded.
if (file_exists($shorturlPath) && !function_exists('g2ml_validateLinkDestination'))
{
    require_once $shorturlPath;
}

// ============================================================================
// Load the link
// ============================================================================

$askedId = ''; // The link's code from the address, if any.
if (isset($_GET['id']))
{
    $askedId = $_GET['id']; // Tags and surrounding blanks are removed just below.
}
$shortCode = g2ml_sanitiseInput($askedId);
// Which link, when one person owns this code in two organisations (D-140).
// 0 means the address named none, as in an older bookmark.
$askedUrlUID = 0;

if (isset($_GET['uid']))
{
    $askedUrlUID = (int) $_GET['uid']; // A whole number only.
}

// No link loaded yet, and no load error yet.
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
         WHERE s.shortCode = ? AND s.createdByUserUID = ? AND (? = 0 OR s.urlUID = ?)
         ORDER BY s.urlUID
         LIMIT 1";

    // Find the link by its code and owner, and by its link number when the address gave one.
    $linkData = dbSelectOne($linkSQL, 'siii', [$shortCode, $userUID, $askedUrlUID, $askedUrlUID]);

    // If no row was found or the database failed, show a load error and keep no link.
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

// If the query failed, offer no categories.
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
// Problems with the two date boxes (#353).
$startDateError = '';
$endDateError   = ''; // Nothing wrong with the end date yet.
// The zone the date boxes are read in: the profile's, unless a posted form says otherwise.
$formZone       = g2ml_userZoneName();
$formSuccess = !empty($GLOBALS['_g2ml_saved']['saved']);
// True when a save was refused, so the boxes keep what was typed (#337, WCAG 3.3.7).
$keepTyped = false; // Nothing to keep.
// The two date boxes as typed; set from the form whenever a refused save keeps what was typed.
$startDate = ''; // Empty until typed.
$endDate   = ''; // Empty until typed.
// The form's fields that may be put back after a refusal (D-094).
$refillFields = ['destination_url', 'title', 'notes', 'category_id', 'start_date', 'end_date', 'is_active', 'active_switch_shown', 'date_zone'];
// True once typed values have been put back in this request.
$formRefilled = false;

// When a form was sent for a link that was loaded, handle it.
if ($linkData !== null && $_SERVER['REQUEST_METHOD'] === 'POST')
{
    // The security token sent with the form, or an empty one when none was sent.
    $csrfToken = '';
    if (isset($_POST['_csrf_token']))
    {
        $csrfToken = $_POST['_csrf_token']; // Checked below.
    }

    if (!g2ml_validateCSRFToken($csrfToken, 'edit_link_form'))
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
        // The token is good, so what was sent is this person's own typing; keep it until a save works.
        $keepTyped = true; // Switched on.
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
        $destinationURL = trim($postedDestination);
        $title          = trim(g2ml_sanitiseInput($postedTitle));
        $notes          = trim(g2ml_sanitiseInput($postedNotes));
        $categoryID     = g2ml_sanitiseInput($postedCategoryID);
        $startDate      = g2ml_sanitiseInput($postedStartDate);
        $endDate        = g2ml_sanitiseInput($postedEndDate);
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

        // The zone the form was drawn with (#353).
        if (isset($_POST['date_zone'])) { // Sent by the form's hidden box.
            $formZone = g2ml_userFormZone($_POST['date_zone']); // Used only if it is a real zone.
        }
        // Typed in that zone, stored in UTC. A box left as it was keeps the stored value.
        $startTime = g2ml_userTimeFromInput($startDate, $formZone, $linkData['startDate']); // The start, converted.
        $endTime   = g2ml_userTimeFromInput($endDate, $formZone, $linkData['endDate']); // The end, converted.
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
        elseif ($startDateError !== '' || $endDateError !== '') // Either box is unusable.
        {
            // Nothing is saved while a date cannot be used (#353).
            $formError = trim($startDateError . ' ' . $endDateError);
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
            // The UTC values worked out above (null for an empty box).
            $startDateVal = $startTime['utc']; // The start to store.
            $endDateVal   = $endTime['utc']; // The end to store.

            // Switching a link back on needs a free place under the limit
            // (#327, link_limit.php). The switch is changed to "on" only when
            // this check says so; otherwise the stored state is kept.
            $switchGate = null;
            $limitError = '';

            // When the link is being switched on, ask whether the plan's limit allows it.
            if ($isActive === 1)
            {
                $switchGate = g2ml_linkLimitOpenForSwitchOn((int) $linkData['urlUID']);

                // If the check says the switch may not go on, keep the stored state.
                if ($switchGate['switchOn'] === false)
                {
                    $switchSubmitted = 0;
                }

                // If the check refuses, prepare the message about the limit.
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

            // Release the limit check, if one was made.
            if ($switchGate !== null)
            {
                g2ml_linkLimitClose($switchGate);
            }

            if ($result !== false)
            {
                // Saved, so the boxes show what is stored.
                $keepTyped = false; // Nothing to keep.
                // Show what is really stored: staff may have blocked the link
                // since this page loaded it (#325).
                $savedData = dbSelectOne($linkSQL, 'siii', [$shortCode, $userUID, (int) $linkData['urlUID'], (int) $linkData['urlUID']]);

                // Show the stored values when they were read back.
                if (is_array($savedData)) {
                    $linkData = $savedData;
                }

                // Show success only when the limit did not stop the switch-on; otherwise show the limit message.
                if ($limitError === '')
                {
                    $formSuccess = true;
                    $GLOBALS['_g2ml_after_save'] = ['saved' => true];
                }
                else
                {
                    $formError = $limitError;
                }

                // Record the edit in the activity log.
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

// A visit after signing in again: what was typed when the sign-in ran out is
// put back, once, for the same account (form_refill.php, D-094). Nothing is
// saved: the person checks it and presses Save again.
if ($linkData !== null && $_SERVER['REQUEST_METHOD'] === 'GET' && !$formSuccess)
{
    $formRefilled = g2ml_formRefillPosted($refillFields);

    if ($formRefilled) // Put back: say so.
    {
        $formError = g2ml_formRefillNotice();
    }
}

// Values put back: the boxes show them, like after a refused save.
if ($formRefilled)
{
    $keepTyped = true; // The boxes show what was typed.
    $startDate = g2ml_postedText('start_date'); // As typed.
    $endDate   = g2ml_postedText('end_date'); // As typed.

    if (g2ml_postedText('date_zone') !== '') // The zone the form was drawn with.
    {
        $formZone = g2ml_userFormZone(g2ml_postedText('date_zone')); // Used only if it is a real zone.
    }
}

// ============================================================================
// What the boxes show (#337, WCAG 3.3.7 Redundant Entry)
// ============================================================================
// Normally the stored link. After a refused save, what the person typed, so
// that nothing has to be typed again. The text is passed on unescaped:
// formField() and the template escape it once.
$shown = []; // The values for the boxes.

if ($linkData !== null) // There is a link to edit.
{
    $shown['destinationURL'] = (string) $linkData['destinationURL']; // The stored address.
    $shown['title']          = (string) $linkData['title']; // An empty text when none is stored.
    $shown['notes']          = (string) $linkData['notes']; // An empty text when none are stored.
    $shown['categoryID']     = (string) $linkData['categoryID']; // As text, to compare with the list.
    $shown['isActive']       = ((int) $linkData['isActive'] === 1); // Whether the switch is on.

    if ($keepTyped) // A refused save.
    {
        $shown['destinationURL'] = g2ml_postedText('destination_url'); // As typed.
        $shown['title']          = g2ml_postedText('title'); // As typed.
        $shown['notes']          = g2ml_postedText('notes'); // As typed.

        if (isset($_POST['category_id'])) // The list was on the form.
        {
            $shown['categoryID'] = g2ml_postedText('category_id'); // The choice made.
        }

        if (isset($_POST['active_switch_shown'])) // The switch could be used.
        {
            $shown['isActive'] = isset($_POST['is_active']); // An unticked box sends nothing.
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
                <?php if (function_exists('__')) { echo __('edit_link.heading'); } else { echo 'Edit Link'; } // The page heading, translated when possible. ?>
            </h1>
            <a href="/links" class="btn btn-outline-secondary">
                <i class="fas fa-arrow-left" aria-hidden="true"></i> Back to Links
            </a>
        </div>

        <?php if ($loadError !== '') { // Show the load error when the link could not be loaded. ?>
        <div class="alert alert-danger" role="alert">
            <i class="fas fa-exclamation-circle" aria-hidden="true"></i>
            <?php echo g2ml_sanitiseOutput($loadError); ?>
        </div>

        <?php } elseif ($linkData !== null) { // Otherwise show the form for the loaded link. ?>
        <div class="row justify-content-center">
            <div class="col-lg-8">

                <?php if ($formSuccess) { // Say so when the change was saved. ?>
                <div class="alert alert-success" role="status">
                    <i class="fas fa-check-circle" aria-hidden="true"></i>
                    Link updated successfully.
                </div>
                <?php } ?>

                <?php if ($formError !== '') { // Show the error when there is one. ?>
                <div class="alert alert-danger" role="alert">
                    <i class="fas fa-exclamation-circle" aria-hidden="true"></i>
                    <?php echo g2ml_sanitiseOutput($formError); ?>
                </div>
                <?php } ?>

                <?php if (!empty($linkData['staffDisabledAt'])) { // Warn when staff have switched this link off. ?>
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
                                       value="<?php echo g2ml_sanitiseOutput('https://' . $shortDomain . '/' . $linkData['shortCode']); /* nosemgrep: php.lang.security.injection.tainted-url-host.tainted-url-host -- the address is the organisation's own short domain, and it is escaped */ ?>">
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
                                        // The clicks found for this link, or 0 when none were found.
                                        $shownClickKey   = (int) $linkData['urlUID']; // The link number, worked out once.
                                        $shownClickCount = 0;
                                        if (isset($windowClicks[$shownClickKey]))
                                        {
                                            $shownClickCount = $windowClicks[$shownClickKey]; // The clicks inside the window.
                                        }
                                        $shownClicks  = number_format($shownClickCount);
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

                        <form action="/links/edit?id=<?php echo urlencode($shortCode); // The link's code. ?>&amp;uid=<?php echo (int) $linkData['urlUID']; ?>" method="POST" id="edit-link-form" novalidate>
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
                                'value'       => $shown['destinationURL'], // Stored, or as typed.
                            ]);

                            echo formField([
                                'id'          => 'link-title',
                                'name'        => 'title',
                                'label'       => 'Title (Optional)',
                                'type'        => 'text',
                                'placeholder' => 'My Link',
                                'required'    => false,
                                'value'       => $shown['title'], // Stored, or as typed.
                            ]);

                            echo formField([
                                'id'          => 'link-notes',
                                'name'        => 'notes',
                                'label'       => 'Notes (Optional)',
                                'type'        => 'textarea',
                                'placeholder' => 'Internal notes about this link...',
                                'required'    => false,
                                'rows'        => 3,
                                'value'       => $shown['notes'], // Stored, or as typed.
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
                                        <?php if ($shown['categoryID'] === (string) $cat['categoryID']) { echo 'selected'; } // Stored, or as chosen. ?>>
                                        <?php echo g2ml_sanitiseOutput($cat['categoryName']); ?>
                                    </option>
                                    <?php } ?>
                                </select>
                            </div>
                            <?php } ?>

                            <!-- Date Range -->
                            <?php
                            // After any refused save, both boxes show what was typed, in the zone it was typed in (#353, #337).
                            if ($keepTyped) { // A refused save.
                                $boxZone = $formZone; // The zone it was typed in.
                                $startVal = $startDate; // As typed.
                                $endVal   = $endDate; // As typed.
                            } else {
                                // Otherwise the stored values, on the profile's clock.
                                $boxZone  = g2ml_userZoneName(); // The profile's zone.
                                $startVal = g2ml_userTimeInputValue($linkData['startDate'], $boxZone); // Empty when none is stored.
                                $endVal   = g2ml_userTimeInputValue($linkData['endDate'], $boxZone); // Empty when none is stored.
                            }
                            ?>
                            <input type="hidden" name="date_zone" value="<?php echo g2ml_sanitiseOutput($boxZone); // The zone the dates are typed in. ?>">
                            <div class="row">
                                <div class="col-md-6">
                                    <?php
                                    echo formField([
                                        'id'       => 'start-date',
                                        'name'     => 'start_date',
                                        'label'    => 'Start Date (Optional)',
                                        'type'     => 'datetime-local',
                                        'required' => false,
                                        'value'    => $startVal,
                                        'helpText' => g2ml_words('links.start_help_zone', 'Link won\'t be active before this date and time. Time zone: {zone}.', ['zone' => $boxZone]), // Says which clock (#353).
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
                                        'value'    => $endVal,
                                        'helpText' => g2ml_words('links.end_help_zone', 'Link will expire after this date and time. Time zone: {zone}.', ['zone' => $boxZone]), // Says which clock (#353).
                                        'error'    => $endDateError, // Why it could not be used.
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
                                    <?php if ($shown['isActive']) { echo 'checked'; } // Stored, or as left. ?>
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
