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
 * Go2My.Link — Staff: How Long Sign-ins Last (#368, D-099, D-101)
 * ============================================================================
 *
 * GlobalAdmin-only page. Sets two lengths:
 *
 *   - security.signin_lifetime_days: how many days a sign-in made with "Keep
 *     me signed in" ticked lasts after its last use (D-099; 1 to 365, starting
 *     at 30);
 *   - security.signin_lifetime_admin_hours: global administrators' own,
 *     shorter length, ticked or not (D-101; 1 to 720 hours, starting at 24).
 *
 * The unticked length (security.session_lifetime) is shown, not changed here.
 * A shorter length applies at once to sign-ins already running
 * (g2ml_signInApplyShorterLength()). Every change is written to the activity
 * log. Works without JavaScript.
 *
 * The test copies share the live database (D-029), so a copy that is not the
 * live one only shows the lengths: every change is refused there, as on the
 * test-site access page (#357).
 *
 * @package    Go2My.Link
 * @subpackage ComponentA_Admin
 * @since      #368
 * ============================================================================
 */

// Signed in (the dashboard's front controller checks this too).
requireAuth('User'); // Send away anyone not signed in.

// The signed-in person's role.
$staffUserRole = 'User'; // Assume the lowest role.

if (isset($_SESSION['user_role'])) // The session holds a role.
{
    $staffUserRole = $_SESSION['user_role']; // Their role, read again from the account on this request.
}

// GlobalAdmin only, refused inside the dashboard's own page with a 403.
// Nothing below this block runs for anyone else.
if (!hasMinimumRole($staffUserRole, 'GlobalAdmin')) // Anyone below GlobalAdmin.
{
    $refusedUID = null; // Unknown until read.

    if (isset($_SESSION['user_uid'])) // The session holds a number.
    {
        $refusedUID = $_SESSION['user_uid']; // Their number.
    }

    logActivity('auth', 'insufficient_role', 403, [ // Record the refusal.
        'userUID' => $refusedUID, // Who.
        'logData' => ['required' => 'GlobalAdmin', 'actual' => $staffUserRole], // What was needed and what they had.
    ]);

    $pageTitle = g2ml_words('signin_length.denied_heading', 'Access Denied'); // The tab title.

    g2ml_renderAccessDenied(g2ml_words('signin_length.denied_text', 'You do not have permission to see this page.')); // The refusal inside the dashboard, with a 403.

    return; // Stop here.
}

// Staff settings: never cached.
header('Cache-Control: no-store, private'); // No browser or proxy keeps a copy.
header('Pragma: no-cache'); // The same for old proxies.

$pageTitle = g2ml_words('signin_length.title', 'How long sign-ins last'); // The tab title.
$pageDesc  = g2ml_words('signin_length.description', 'Staff only: how long a sign-in lasts when "Keep me signed in" is ticked, for everyone and for global administrators.'); // The page description.

// Only the live copy may change anything.
$isLiveCopy = g2ml_cleanupAllowed(); // True only on the live copy.

// The lengths in force now, each checked (a bad stored value shows its default).
$currentDays       = g2ml_signInDaysFrom(getSetting('security.signin_lifetime_days', G2ML_SIGNIN_DEFAULT_DAYS)); // Everyone else.
$currentAdminHours = g2ml_signInAdminHoursFrom(getSetting('security.signin_lifetime_admin_hours', G2ML_SIGNIN_DEFAULT_ADMIN_HOURS)); // Global administrators.
$untickedSeconds   = g2ml_signInUntickedSecondsFrom(getSetting('security.session_lifetime', G2ML_SIGNIN_DEFAULT_UNTICKED_SECONDS)); // Without the tick.

// The unticked length in words: whole hours when it is a whole number of hours.
if ($untickedSeconds % 3600 === 0) // For example 86,400 seconds.
{
    $untickedWords = g2ml_words('signin_length.length_hours', '{hours} hours', ['hours' => intdiv($untickedSeconds, 3600)]); // In hours.
}
else
{
    $untickedWords = g2ml_words('signin_length.length_minutes', '{minutes} minutes', ['minutes' => intdiv($untickedSeconds, 60)]); // In minutes.
}

$actionSuccess = ''; // Notice after a change.
$actionError   = ''; // Notice when something went wrong.

// A message kept from the change just made (the redirect after saving, #293).
if (isset($GLOBALS['_g2ml_saved']['message']) && is_string($GLOBALS['_g2ml_saved']['message'])) // There is one.
{
    $actionSuccess = $GLOBALS['_g2ml_saved']['message']; // Shown once.
}

// What the boxes show: the values in force, or what was just sent.
$shownDays       = (string) $currentDays; // Days box.
$shownAdminHours = (string) $currentAdminHours; // Hours box.

// ============================================================================
// A change asked for
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') // A form was sent.
{
    $csrfToken   = g2ml_postedText('_csrf_token'); // The form's token.
    $postedDays  = g2ml_postedText('days'); // As typed.
    $postedHours = g2ml_postedText('admin_hours'); // As typed.

    // What was typed goes back into the boxes if it is refused.
    $shownDays       = $postedDays; // Days box.
    $shownAdminHours = $postedHours; // Hours box.

    // Refused before the form token is looked at, whatever was sent.
    if (!$isLiveCopy) // A test copy.
    {
        http_response_code(403); // This copy does not allow changes.
        $actionError = g2ml_words('signin_length.error_test_copy', 'Nothing changed. This is not the live copy of the site, so the lengths can only be read here. Make changes on the live site.'); // Say why.
    }
    elseif (!g2ml_validateCSRFToken($csrfToken, 'signin_length')) // Old or forged form.
    {
        $actionError = g2ml_words('signin_length.error_session', 'Nothing changed, because this form was open too long or was not sent from this page. Please try again.'); // Say so.
    }
    else
    {
        // Each value checked strictly: 0 means "not a whole number in range".
        $newDays  = g2ml_signInWholeNumber($postedDays, 1, G2ML_SIGNIN_MAX_DAYS, 0); // 1 to 365.
        $newHours = g2ml_signInWholeNumber($postedHours, 1, G2ML_SIGNIN_MAX_ADMIN_HOURS, 0); // 1 to 720.

        $problems = []; // Every problem, so both are reported at once.

        if ($newDays === 0) // Days refused.
        {
            $problems[] = g2ml_words('signin_length.error_days', 'Days must be a whole number from 1 to 365.'); // Say why.
        }

        if ($newHours === 0) // Hours refused.
        {
            $problems[] = g2ml_words('signin_length.error_admin_hours', 'Hours must be a whole number from 1 to 720.'); // Say why.
        }

        if (count($problems) > 0) // Something was wrong.
        {
            $actionError = g2ml_words('signin_length.error_nothing_changed', 'Nothing changed.') . ' ' . implode(' ', $problems); // Nothing is saved.
        }
        elseif ($newDays === $currentDays && $newHours === $currentAdminHours) // The same as now.
        {
            // Running sign-ins are brought within the lengths again. This only
            // ever shortens, so it is harmless, and it is how an earlier save
            // whose shortening failed is retried.
            $daysCut  = g2ml_signInApplyShorterLength(false, $newDays * 86400); // Everyone else.
            $hoursCut = g2ml_signInApplyShorterLength(true, $newHours * 3600); // Global administrators.

            if ($daysCut === false || $hoursCut === false) // The database refused.
            {
                $actionError = g2ml_words('signin_length.error_shorten_failed', 'The new lengths were saved, but sign-ins already running could not be shortened, so some may last longer than the new length until they are next used. Save again to retry.'); // Still not done.
            }
            else
            {
                $actionSuccess = g2ml_words('signin_length.unchanged', 'Nothing to change: those are the lengths already set.'); // Say so.
            }
        }
        else
        {
            $staffUID = (int) $_SESSION['user_uid']; // Who is changing them.
            $saved     = true; // Until a save fails.
            $shortened = 0; // Sign-ins cut back.
            $cutFailed = false; // Until shortening running sign-ins fails.

            if ($newDays !== $currentDays) // Days changed.
            {
                $saved = setSetting('security.signin_lifetime_days', $newDays, 'System'); // Saved.

                if ($saved && $newDays < $currentDays) // Shorter: applies at once.
                {
                    $cut = g2ml_signInApplyShorterLength(false, $newDays * 86400); // Everyone else's ticked sign-ins.

                    if ($cut === false) // The database refused.
                    {
                        $cutFailed = true; // Reported, not "Saved".
                    }
                    else
                    {
                        $shortened += $cut; // Counted.
                    }
                }
            }

            if ($saved && $newHours !== $currentAdminHours) // Hours changed.
            {
                $saved = setSetting('security.signin_lifetime_admin_hours', $newHours, 'System'); // Saved.

                if ($saved && $newHours < $currentAdminHours) // Shorter: applies at once.
                {
                    $cut = g2ml_signInApplyShorterLength(true, $newHours * 3600); // Global administrators' sign-ins.

                    if ($cut === false) // The database refused.
                    {
                        $cutFailed = true; // Reported, not "Saved".
                    }
                    else
                    {
                        $shortened += $cut; // Counted.
                    }
                }
            }

            // How the change went, for the record.
            $logStatus = 'failed'; // Until both saved.
            $logCode   = 500; // Until both saved.

            if ($saved && !$cutFailed) // Both saved, and running sign-ins shortened.
            {
                $logStatus = 'success'; // Worked.
                $logCode   = 200; // Worked.
            }
            elseif ($saved) // Saved, but sign-ins already running were not shortened.
            {
                $logStatus = 'shorten_failed'; // Only partly worked.
            }

            // Every change is recorded, including one that only half worked.
            logActivity('signin_length_changed', $logStatus, $logCode, [
                'userUID' => $staffUID, // Who made the change.
                'logData' => [
                    'daysFrom'       => $currentDays,       // Before.
                    'daysTo'         => $newDays,           // Asked for.
                    'adminHoursFrom' => $currentAdminHours, // Before.
                    'adminHoursTo'   => $newHours,          // Asked for.
                    'shortened'      => $shortened,         // Sign-ins cut back at once.
                    'shortenFailed'  => $cutFailed,         // Whether cutting them back failed.
                ],
            ]);

            if ($saved && $cutFailed) // Saved, but running sign-ins keep their old expiry.
            {
                $actionError = g2ml_words('signin_length.error_shorten_failed', 'The new lengths were saved, but sign-ins already running could not be shortened, so some may last longer than the new length until they are next used. Save again to retry.'); // Say so, not "Saved".
            }
            elseif ($saved) // Both saved.
            {
                $actionSuccess = g2ml_words('signin_length.saved', 'Saved. Everyone else: {days} days. Global administrators: {hours} hours.', ['days' => $newDays, 'hours' => $newHours]); // Say so.
                $GLOBALS['_g2ml_after_save'] = ['message' => $actionSuccess]; // Redirect, so a reload does not send the form again (#293).
            }
            else
            {
                $actionError = g2ml_words('signin_length.error_failed', 'The lengths could not all be saved. Check the values shown and try again.'); // Say so.
                $shownDays       = (string) g2ml_signInDaysFrom(getSetting('security.signin_lifetime_days', G2ML_SIGNIN_DEFAULT_DAYS)); // What is in force now.
                $shownAdminHours = (string) g2ml_signInAdminHoursFrom(getSetting('security.signin_lifetime_admin_hours', G2ML_SIGNIN_DEFAULT_ADMIN_HOURS)); // What is in force now.
            }
        }
    }
}

// Without migration 058 the tick cannot be stored.
$columnsMissing = !g2ml_signInColumnsExist(); // True until it is applied.
?>

<section class="py-4" aria-labelledby="staff-signin-length-heading">
    <div class="container">
        <h1 id="staff-signin-length-heading" class="h2 mb-2">
            <i class="fas fa-user-clock me-2" aria-hidden="true"></i><?php echo g2ml_sanitiseOutput($pageTitle); // The title. ?>
        </h1>
        <p class="text-body-secondary mb-2"><?php echo g2ml_sanitiseOutput(g2ml_words('signin_length.intro', 'When someone ticks "Keep me signed in", they stay signed in on that browser until they sign out or stop using the site for the length set here. Using the site renews it, at most once a day.')); // What the page is for. ?></p>
        <p class="text-body-secondary mb-2"><?php echo g2ml_sanitiseOutput(g2ml_words('signin_length.intro_admins', 'Global administrators have their own length, ticked or not. It applies to every global administrator, including someone made one while signed in.')); // D-101. ?></p>
        <p class="text-body-secondary mb-4"><?php echo g2ml_sanitiseOutput(g2ml_words('signin_length.intro_unticked', 'Without the tick, a sign-in ends when the browser is closed, or {length} after signing in, whichever comes first. That time is the setting security.session_lifetime and is not changed here.', ['length' => $untickedWords])); // The unticked length. ?></p>

        <?php if (!$isLiveCopy) { // A test copy: say so. ?>
        <div class="alert alert-info" role="note"><?php echo g2ml_sanitiseOutput(g2ml_words('signin_length.test_copy_notice', 'This is not the live copy of the site. The lengths can be read here, but not changed.')); // Why there is no button. ?></div>
        <?php } // End of the notice. ?>
        <?php if ($columnsMissing) { // Migration 058 not applied. ?>
        <div class="alert alert-warning" role="alert"><?php echo g2ml_sanitiseOutput(g2ml_words('signin_length.no_columns', 'The database does not have migration 058 yet, so "Keep me signed in" works as if it were not ticked. Apply migration 058.')); // Say what to do. ?></div>
        <?php } // End of the warning. ?>
        <?php if ($actionSuccess !== '') { // A change was made. ?>
        <div class="alert alert-success" role="status"><?php echo g2ml_sanitiseOutput($actionSuccess); // What. ?></div>
        <?php } // End of success. ?>
        <?php if ($actionError !== '') { // Something went wrong. ?>
        <div class="alert alert-danger" role="alert"><?php echo g2ml_sanitiseOutput($actionError); // What. ?></div>
        <?php } // End of error. ?>

        <section class="card shadow-sm mb-4" aria-labelledby="signin-length-form-heading">
            <div class="card-body">
                <h2 id="signin-length-form-heading" class="h5"><?php echo g2ml_sanitiseOutput(g2ml_words('signin_length.form_heading', 'Lengths with "Keep me signed in"')); // The card's heading. ?></h2>
                <?php if ($isLiveCopy) { // The form, on the live copy only. ?>
                <form action="/staff/sign-in-length" method="POST" novalidate="novalidate">
                    <?php echo g2ml_csrfField('signin_length'); // This form's token. ?>
                    <div class="mb-3">
                        <label for="signin-length-days" class="form-label"><?php echo g2ml_sanitiseOutput(g2ml_words('signin_length.label_days', 'Everyone else: days')); // The label. ?></label>
                        <input type="number" class="form-control" id="signin-length-days" name="days" min="1" max="365" step="1" inputmode="numeric" required="required" aria-describedby="signin-length-days-help" value="<?php echo g2ml_sanitiseOutput($shownDays); // Escaped. ?>">
                        <div id="signin-length-days-help" class="form-text"><?php echo g2ml_sanitiseOutput(g2ml_words('signin_length.help_days', 'A whole number of days, from 1 to 365. Starting value: 30.')); // The limits. ?></div>
                    </div>
                    <div class="mb-3">
                        <label for="signin-length-admin-hours" class="form-label"><?php echo g2ml_sanitiseOutput(g2ml_words('signin_length.label_admin_hours', 'Global administrators: hours')); // The label. ?></label>
                        <input type="number" class="form-control" id="signin-length-admin-hours" name="admin_hours" min="1" max="720" step="1" inputmode="numeric" required="required" aria-describedby="signin-length-admin-hours-help" value="<?php echo g2ml_sanitiseOutput($shownAdminHours); // Escaped. ?>">
                        <div id="signin-length-admin-hours-help" class="form-text"><?php echo g2ml_sanitiseOutput(g2ml_words('signin_length.help_admin_hours', 'A whole number of hours, from 1 to 720 (30 days). Starting value: 24.')); // The limits. ?></div>
                    </div>
                    <p class="small mb-3"><?php echo g2ml_sanitiseOutput(g2ml_words('signin_length.note_shorter', 'A shorter length applies at once: sign-ins already running end no later than their last use plus the new length. A longer one applies to each sign-in the next time it is renewed.')); // What happens to running sign-ins. ?></p>
                    <button type="submit" class="btn btn-primary"><?php echo g2ml_sanitiseOutput(g2ml_words('signin_length.save', 'Save')); // Do it. ?></button>
                </form>
                <?php } else { // A test copy: the values only. ?>
                <dl class="row mb-0">
                    <dt class="col-sm-6"><?php echo g2ml_sanitiseOutput(g2ml_words('signin_length.label_days', 'Everyone else: days')); // The name. ?></dt>
                    <dd class="col-sm-6"><?php echo (int) $currentDays; // A number. ?></dd>
                    <dt class="col-sm-6"><?php echo g2ml_sanitiseOutput(g2ml_words('signin_length.label_admin_hours', 'Global administrators: hours')); // The name. ?></dt>
                    <dd class="col-sm-6"><?php echo (int) $currentAdminHours; // A number. ?></dd>
                </dl>
                <?php } // End of the form. ?>
            </div>
        </section>
    </div>
</section>
