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
 * Go2My.Link — Staff: Who May Use the Test Sites (#357, D-087)
 * ============================================================================
 *
 * GlobalAdmin-only page. Lists, for alpha, beta and release-candidate, the
 * people named for that test copy; adds a person by the e-mail address of
 * their account, and removes one. Global administrators may always use every
 * test copy and need no name here. Every change is written to the activity
 * log. Works without JavaScript.
 *
 * Below the names, one block per test site sets how people sign in there
 * (#158, D-057, D-072, D-111): its own sign-in (the default), sign in on
 * go2my.link, or one sign-in shared with go2my.link. Anything but the default
 * shows a warning and is saved only with the "I understand" box ticked, which
 * the server checks. Each change is written to the activity log.
 *
 * The test copies share the live database (D-029), so a copy that is not the
 * live one only shows the list: every change is refused there, as on the
 * Timed Jobs page (D-058).
 *
 * @package    Go2My.Link
 * @subpackage ComponentA_Admin
 * @since      #357
 * ============================================================================
 */

// Signed in (the dashboard's front controller checks this too).
requireAuth('User'); // Send away anyone not signed in.

// dirname() six levels up is the web folder.
require_once dirname(__DIR__, 6) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'test_gate.php'; // The list's functions.

// The signed-in person's role.
$staffUserRole = 'User'; // Assume the lowest role.

if (isset($_SESSION['user_role'])) // The session holds a role.
{
    $staffUserRole = $_SESSION['user_role']; // Their role.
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

    $pageTitle = g2ml_testGateText('test_access.denied_heading', 'Access Denied'); // The tab title.

    g2ml_renderAccessDenied(g2ml_testGateText('test_access.denied_text', 'You do not have permission to see this page.')); // The refusal inside the dashboard.

    return; // Stop here.
}

// People's addresses: never cached.
header('Cache-Control: no-store, private'); // No browser or proxy keeps a copy.
header('Pragma: no-cache'); // The same for old proxies.

$pageTitle = g2ml_testGateText('test_access.title', 'Who may use the test sites'); // The tab title.
$pageDesc  = g2ml_testGateText('test_access.description', 'Staff only: name the people who may use the alpha, beta and release-candidate test sites.'); // The page description.

// Only the live copy may change anything.
$isLiveCopy = g2ml_cleanupAllowed(); // True only on the live copy.

// The names of the copies, as people know them.
$copyLabels = [ // copy => words.
    'alpha' => g2ml_testGateText('test_access.copy_alpha', 'Alpha'), // alpha.go2my.link.
    'beta'  => g2ml_testGateText('test_access.copy_beta', 'Beta'), // beta.go2my.link.
    'rc'    => g2ml_testGateText('test_access.copy_rc', 'Release candidate'), // rc.go2my.link.
];

$actionSuccess = ''; // Notice after a change.
$actionError   = ''; // Notice when something went wrong.

// ============================================================================
// A change asked for
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') // A form was sent.
{
    $csrfToken    = g2ml_postedText('_csrf_token'); // The form's token.
    $postedChange = g2ml_postedText('change'); // 'add' or 'remove'.
    $postedCopy   = g2ml_postedText('copy'); // Which copy.

    // Refused before the form token is looked at, whatever was sent.
    if (!$isLiveCopy) // A test copy.
    {
        http_response_code(403); // This copy does not allow changes.
        $actionError = g2ml_testGateText('test_access.error_test_copy', 'Nothing changed. This is not the live copy of the site, so the list can only be read here. Make changes on the live site.'); // Say why.
    }
    elseif (!isset($copyLabels[$postedCopy]) || ($postedChange !== 'add' && $postedChange !== 'remove' && $postedChange !== 'signin')) // Not a known copy or change.
    {
        $actionError = g2ml_testGateText('test_access.error_invalid', 'That change is not known.'); // Say so.
    }
    else
    {
        $currentUser = getCurrentUser(); // The signed-in account.
        $staffUID    = (int) $currentUser['userUID']; // Its number.

        if ($postedChange === 'signin') // The test site's sign-in choice (#158, D-057, D-072, D-111).
        {
            if (!g2ml_validateCSRFToken($csrfToken, 'test_signin_' . $postedCopy)) // Old or forged form.
            {
                $actionError = g2ml_testGateText('test_access.error_session', 'Your session has expired. Please try again.'); // Say so.
            }
            else
            {
                $currentMode = g2ml_testSignInModeRead($postedCopy); // The choice in force, or null when it cannot be read.

                if ($currentMode === null) // Not known (#380).
                {
                    $currentMode = 'unknown'; // Never equal to a choice, so any choice is saved, and "stay" ends the sign-ins.
                }

                $postedMode  = g2ml_postedText('signin_mode'); // The choice sent.
                $check       = g2ml_testSignInChangeCheck($postedCopy, $postedMode, g2ml_postedText('understood'), $currentMode); // May it be saved?

                if ($check === 'ok') // Yes.
                {
                    if (g2ml_testSignInSave($postedCopy, $postedMode, $currentMode, $staffUID)) // Saved and recorded.
                    {
                        $actionSuccess = g2ml_testGateText('test_signin.staff_saved', 'The sign-in choice for {copy} is now: {choice}.', ['copy' => $copyLabels[$postedCopy], 'choice' => g2ml_testSignInModeWords($postedMode)['label']]); // Say so.

                        $signInsEnded = null; // Whether sign-ins were ended (#380).

                        if (isset($GLOBALS['_g2ml_test_signin_ended'])) // Set by the save.
                        {
                            $signInsEnded = $GLOBALS['_g2ml_test_signin_ended']; // How many, or false.
                        }

                        if (is_int($signInsEnded)) // Back to its own sign-in: everyone there was signed out.
                        {
                            $actionSuccess .= ' ' . g2ml_testGateText('test_access.signin_ended', 'Sign-ins ended on {copy}: {count}. Everyone signs in again with the test site\'s own form.', ['copy' => $copyLabels[$postedCopy], 'count' => (string) $signInsEnded]); // Say how many.
                        }
                        elseif ($signInsEnded === false) // They could not be ended.
                        {
                            $actionError = g2ml_testGateText('test_access.signin_end_failed', 'The choice is saved, but the sign-ins on {copy} could not be ended, so people who came in through go2my.link stay signed in until each sign-in runs out. The reason is in the server\'s error log.', ['copy' => $copyLabels[$postedCopy]]); // Say so.
                        }
                    }
                    else
                    {
                        $actionError = g2ml_testGateText('test_signin.staff_failed', 'The choice could not be saved. Please try again.'); // The database refused.
                    }
                }
                elseif ($check === 'unchanged') // Nothing to do.
                {
                    $actionSuccess = g2ml_testGateText('test_signin.staff_unchanged', 'Nothing changed: {copy} was already set that way.', ['copy' => $copyLabels[$postedCopy]]); // Say so.
                }
                elseif ($check === 'not_confirmed') // The box was not ticked.
                {
                    $actionError = g2ml_testGateText('test_signin.staff_error_confirm', 'Nothing changed. Choosing anything other than the test site\'s own sign-in needs the box ticked. Read the warning, tick the box and save again.'); // Say what to do.
                }
                else
                {
                    $actionError = g2ml_testGateText('test_access.error_invalid', 'That change is not known.'); // Not a known choice.
                }
            }
        }
        elseif ($postedChange === 'add') // Add a name.
        {
            $formName = 'test_access_add_' . $postedCopy; // One form per copy.

            if (!g2ml_validateCSRFToken($csrfToken, $formName)) // Old or forged form.
            {
                $actionError = g2ml_testGateText('test_access.error_session', 'Your session has expired. Please try again.'); // Say so.
            }
            else
            {
                $result = g2ml_testAccessGrant($postedCopy, g2ml_postedText('email'), $staffUID); // Add them.

                if ($result === 'added') // Done.
                {
                    $actionSuccess = g2ml_testGateText('test_access.success_added', 'The person was added to {copy}.', ['copy' => $copyLabels[$postedCopy]]); // Say so.
                }
                elseif ($result === 'already') // Nothing to do.
                {
                    $actionSuccess = g2ml_testGateText('test_access.already', 'That person was already named for {copy}.', ['copy' => $copyLabels[$postedCopy]]); // Say so.
                }
                elseif ($result === 'no_account') // Unknown address.
                {
                    $actionError = g2ml_testGateText('test_access.error_no_account', 'No account uses that e-mail address. The person must have an account first.'); // Say so.
                }
                elseif ($result === 'invalid') // Empty or too long.
                {
                    $actionError = g2ml_testGateText('test_access.error_email', 'Type the e-mail address of the person\'s account.'); // Say so.
                }
                else
                {
                    $actionError = g2ml_testGateText('test_access.error_failed', 'The list could not be changed. Check that migration 057 has been applied, then try again.'); // The database refused.
                }
            }
        }
        else
        {
            $postedUID = (int) g2ml_postedText('user_uid'); // Whom to remove.
            $formName  = 'test_access_remove_' . $postedCopy . '_' . $postedUID; // One form per name.

            if (!g2ml_validateCSRFToken($csrfToken, $formName)) // Old or forged form.
            {
                $actionError = g2ml_testGateText('test_access.error_session', 'Your session has expired. Please try again.'); // Say so.
            }
            else
            {
                $result = g2ml_testAccessRevoke($postedCopy, $postedUID, $staffUID); // Remove them.

                if ($result === 'removed') // Done.
                {
                    $actionSuccess = g2ml_testGateText('test_access.success_removed', 'The person was removed from {copy}.', ['copy' => $copyLabels[$postedCopy]]); // Say so.
                }
                elseif ($result === 'not_named') // Nothing to do.
                {
                    $actionSuccess = g2ml_testGateText('test_access.not_named', 'That person was not named for {copy}.', ['copy' => $copyLabels[$postedCopy]]); // Say so.
                }
                else
                {
                    $actionError = g2ml_testGateText('test_access.error_failed', 'The list could not be changed. Check that migration 057 has been applied, then try again.'); // The database refused.
                }
            }
        }
    }
}

$list = g2ml_testAccessList(); // Everyone named, by copy; false when unreadable.

$signInModes = []; // copy => the choice in force, or null when it cannot be read (#158).

foreach ($copyLabels as $copy => $copyLabel) // Each test site.
{
    $signInModes[$copy] = g2ml_testSignInModeRead($copy); // From the live settings.
}
?>

<section class="py-4" aria-labelledby="staff-test-access-heading">
    <div class="container">
        <h1 id="staff-test-access-heading" class="h2 mb-2">
            <i class="fas fa-user-lock me-2" aria-hidden="true"></i><?php echo g2ml_sanitiseOutput($pageTitle); // The title. ?>
        </h1>
        <p class="text-body-secondary mb-2"><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_access.intro', 'Staff only. The test sites work on the live data, so only the people named here, and every global administrator, may use them.')); // What the page is. ?></p>
        <p class="text-body-secondary mb-4"><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_access.intro_keys', 'The same list decides whose API keys work on each test site.')); // API keys too. ?></p>

        <?php if (!$isLiveCopy) { // A test copy: say so. ?>
        <div class="alert alert-info" role="note"><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_access.test_copy_notice', 'This is not the live copy of the site. The list can be read here, but not changed.')); // Why there are no buttons. ?></div>
        <?php } // End of the notice. ?>
        <?php if (g2ml_testGateCurrentCopy() !== null && g2ml_testGateStaticRuleMissing(g2ml_testGateRoot(), (string) g2ml_testGateCurrentCopy())) { // This test copy's plain files are open. ?>
        <div class="alert alert-warning" role="alert"><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_gate.static_open', 'This test site\'s pictures, styles and scripts are open to anyone: the rule that protects them is missing or out of date. Only the upload script writes it. Run the upload for this test site again.')); // Say what to do. ?></div>
        <?php } // End of the warning. ?>
        <?php if ($actionSuccess !== '') { // A change was made. ?>
        <div class="alert alert-success" role="status"><?php echo g2ml_sanitiseOutput($actionSuccess); // Which. ?></div>
        <?php } // End of success. ?>
        <?php if ($actionError !== '') { // Something went wrong. ?>
        <div class="alert alert-danger" role="alert"><?php echo g2ml_sanitiseOutput($actionError); // What. ?></div>
        <?php } // End of error. ?>

        <?php if ($list === false) { // The list cannot be read. ?>
        <div class="alert alert-danger" role="alert"><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_access.error_unreadable', 'The list cannot be read. Check that migration 057 has been applied to the database. Until then only global administrators may use the test sites.')); // Say why it may be. ?></div>
        <?php } else { // One card per copy. ?>
        <?php foreach ($copyLabels as $copy => $copyLabel) { // Each test copy. ?>
        <section class="card shadow-sm mb-4" aria-labelledby="test-access-<?php echo $copy; // Fixed words. ?>">
            <div class="card-body">
                <h2 id="test-access-<?php echo $copy; // Fixed words. ?>" class="h5"><?php echo g2ml_sanitiseOutput($copyLabel); // The copy. ?></h2>
                <?php if (count($list[$copy]) === 0) { // Nobody named. ?>
                <p class="mb-3"><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_access.empty', 'Nobody is named. Only global administrators may use this test site.')); // The empty list. ?></p>
                <?php } else { // The names. ?>
                <ul class="list-group mb-3">
                    <?php foreach ($list[$copy] as $row) { // One entry per name. ?>
                    <?php
                    $namedUID = (int) $row['userUID']; // Their number.
                    $grantedBy = (string) $row['grantedByEmail']; // Who added them, if known.

                    if ($grantedBy === '') // Unknown or erased.
                    {
                        $grantedBy = g2ml_testGateText('test_access.granted_by_unknown', 'an account that no longer exists'); // Said plainly.
                    }
                    ?>
                    <li class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <span class="text-break">
                            <span class="d-block fw-semibold"><?php echo g2ml_sanitiseOutput((string) $row['email']); // Escaped. ?></span>
                            <span class="d-block small"><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_access.granted', 'Added on {date} by {who}', ['date' => g2ml_userDateTime((string) $row['grantedAt']), 'who' => $grantedBy])); // When and by whom. ?></span>
                            <?php if ((int) $row['isActive'] !== 1 || (int) $row['isSuspended'] !== 0) { // A closed account. ?>
                            <span class="badge bg-secondary text-wrap"><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_access.account_closed', 'Account closed or suspended: cannot sign in')); // Why it does nothing. ?></span>
                            <?php } // End of the badge. ?>
                        </span>
                        <?php if ($isLiveCopy) { // The button, on the live copy only. ?>
                        <form action="/staff/test-access" method="POST">
                            <?php echo g2ml_csrfField('test_access_remove_' . $copy . '_' . $namedUID); // This form's token. ?>
                            <input type="hidden" name="change" value="remove">
                            <input type="hidden" name="copy" value="<?php echo $copy; // Fixed words. ?>">
                            <input type="hidden" name="user_uid" value="<?php echo $namedUID; // A number. ?>">
                            <button type="submit" class="btn btn-outline-danger btn-sm"><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_access.remove', 'Remove')); // Do it. ?><span class="visually-hidden"> <?php echo g2ml_sanitiseOutput((string) $row['email']); // Whom, for screen readers. ?></span></button>
                        </form>
                        <?php } // End of the button. ?>
                    </li>
                    <?php } // End of the names. ?>
                </ul>
                <?php } // End of the list. ?>

                <?php if ($isLiveCopy) { // The add form, on the live copy only. ?>
                <form action="/staff/test-access" method="POST" class="row g-2 align-items-end">
                    <?php echo g2ml_csrfField('test_access_add_' . $copy); // This form's token. ?>
                    <input type="hidden" name="change" value="add">
                    <input type="hidden" name="copy" value="<?php echo $copy; // Fixed words. ?>">
                    <div class="col-sm-8">
                        <label for="test-access-email-<?php echo $copy; // Fixed words. ?>" class="form-label"><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_access.label_email', 'E-mail address of the account to add')); // The label. ?></label>
                        <input type="email" class="form-control" id="test-access-email-<?php echo $copy; // Fixed words. ?>" name="email" autocomplete="off" required maxlength="320">
                    </div>
                    <div class="col-sm-4">
                        <button type="submit" class="btn btn-primary w-100"><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_access.add', 'Add')); // Do it. ?></button>
                    </div>
                </form>
                <?php } // End of the add form. ?>
            </div>
        </section>
        <?php } // End of the copies. ?>
        <?php } // End of what is shown. ?>

        <?php // How people sign in on each test site (#158, D-057, D-072, D-111). ?>
        <h2 id="test-signin-heading" class="h4 mt-5 mb-2"><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_signin.staff_heading', 'How people sign in on each test site')); // The heading. ?></h2>
        <p class="text-body-secondary mb-4"><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_signin.staff_intro', 'Choose, for each test site, whether people sign in on the test site itself or with their go2my.link sign-in. Either way, only the people named above and global administrators get in.')); // What this part is. ?></p>

        <?php foreach ($copyLabels as $copy => $copyLabel) { // Each test site. ?>
        <?php
        $modeNow   = $signInModes[$copy]; // The choice in force, or null.
        $modeShown = 'stay'; // The choice the form starts on.

        if ($modeNow !== null) // Readable.
        {
            $modeShown = $modeNow; // The choice in force.
        }

        // After a refused change to this site, the choice sent stays picked,
        // so it need not be chosen again (WCAG 3.3.7).
        $refusedHere = ($actionError !== '' && $_SERVER['REQUEST_METHOD'] === 'POST' && g2ml_postedText('change') === 'signin' && g2ml_postedText('copy') === $copy && in_array(g2ml_postedText('signin_mode'), g2ml_testSignInModes(), true));

        if ($refusedHere) // That is this site.
        {
            $modeShown = g2ml_postedText('signin_mode'); // The choice sent.
        }
        ?>
        <section class="card shadow-sm mb-4" aria-labelledby="test-signin-<?php echo $copy; // Fixed words. ?>">
            <div class="card-body">
                <h3 id="test-signin-<?php echo $copy; // Fixed words. ?>" class="h5"><?php echo g2ml_sanitiseOutput($copyLabel); // The test site. ?></h3>

                <?php if ($modeNow === null) { // Cannot be read. ?>
                <p class="mb-3"><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_access.signin_unreadable', 'The choice cannot be read just now. Until it can, this test site lets nobody sign in, and go2my.link cannot open it.')); // Said plainly (#380: it no longer falls back to its own sign-in). ?></p>
                <?php } else { // The choice in force. ?>
                <p class="mb-3"><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_signin.staff_current', 'In use now: {choice}', ['choice' => g2ml_testSignInModeWords($modeNow)['label']])); // Which. ?></p>
                <?php } // End of the choice in force. ?>

                <?php if ($isLiveCopy) { // The form, on the live copy only. ?>
                <form action="/staff/test-access" method="POST">
                    <?php echo g2ml_csrfField('test_signin_' . $copy); // This form's token. ?>
                    <input type="hidden" name="change" value="signin">
                    <input type="hidden" name="copy" value="<?php echo $copy; // Fixed words. ?>">
                    <fieldset class="mb-3">
                        <legend class="form-label fs-6"><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_signin.staff_legend', 'Sign-in for {copy}', ['copy' => $copyLabel])); // The group's name. ?></legend>
                        <?php foreach (g2ml_testSignInModes() as $modeOption) { // Each choice. ?>
                        <?php $modeWords = g2ml_testSignInModeWords($modeOption); // Its name and what it does. ?>
                        <div class="form-check mb-2">
                            <input type="radio" class="form-check-input" id="test-signin-<?php echo $copy . '-' . $modeOption; // Fixed words. ?>" name="signin_mode" value="<?php echo $modeOption; // Fixed words. ?>" aria-describedby="test-signin-<?php echo $copy . '-' . $modeOption; // Fixed words. ?>-help" required<?php if ($modeOption === $modeShown) { echo ' checked'; } // The one in force, or the one just sent. ?>>
                            <label class="form-check-label" for="test-signin-<?php echo $copy . '-' . $modeOption; // Fixed words. ?>"><?php echo g2ml_sanitiseOutput($modeWords['label']); // Its name. ?></label>
                            <div id="test-signin-<?php echo $copy . '-' . $modeOption; // Fixed words. ?>-help" class="form-text"><?php echo g2ml_sanitiseOutput($modeWords['help']); // What it does. ?></div>
                        </div>
                        <?php } // End of the choices. ?>
                    </fieldset>
                    <div id="test-signin-<?php echo $copy; // Fixed words. ?>-warning" class="alert alert-warning" role="note"><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_signin.staff_warning', 'Warning: with either go2my.link choice, a go2my.link sign-in opens this test site, which works on the live data, and the test site\'s own sign-in form is switched off. With the shared sign-in, anyone using a browser that is signed in on go2my.link can open it with one press.')); // What the other choices risk (D-057). ?></div>
                    <div class="form-check mb-3">
                        <input type="checkbox" class="form-check-input" id="test-signin-<?php echo $copy; // Fixed words. ?>-understood" name="understood" value="1" aria-describedby="test-signin-<?php echo $copy; // Fixed words. ?>-warning"<?php if ($refusedHere) { echo ' aria-invalid="true"'; } // Marked after a refusal. ?>>
                        <label class="form-check-label" for="test-signin-<?php echo $copy; // Fixed words. ?>-understood"><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_signin.staff_confirm', 'Only needed for a choice other than the test site\'s own sign-in: I have read the warning and understand what this choice does.')); // The tick. ?></label>
                    </div>
                    <button type="submit" class="btn btn-primary"><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_signin.staff_save', 'Save the choice for {copy}', ['copy' => $copyLabel])); // Do it. ?></button>
                </form>
                <?php } // End of the form. ?>
            </div>
        </section>
        <?php } // End of the test sites. ?>
    </div>
</section>
