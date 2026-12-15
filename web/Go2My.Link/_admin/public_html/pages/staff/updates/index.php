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
 * Go2My.Link — Staff: Updates (#384, U8; D-103, D-123 to D-129, D-139)
 * ============================================================================
 *
 * GlobalAdmin-only page at /staff/updates. It shows what this copy of the site
 * runs, what the daily check found, and lets a global administrator check
 * again, prepare a release, install it, or put the earlier version back.
 *
 * Every action needs the form's token AND the administrator's password typed
 * again (wrong tries are counted and lock the screen for a while). The install
 * button is OFF until it is switched on for this copy, and only signed
 * releases can ever be installed. Database changes are never run here: after
 * an install they wait in the setup wizard (D-129).
 *
 * The rules are in web/_functions/update_admin.php (and U5, U6 and U7 below it).
 * Nothing in a request can choose U7's options or the page prober: this file
 * never passes them. The escape hatch's one-time code is printed once, in the
 * answer to the install, and is never kept, logged or e-mailed.
 *
 * About the page after an install: the site's own code has just been swapped,
 * so the page header, menu and footer are made BEFORE the swap and every word
 * the result needs is read before it too. The rest of the answer then uses
 * only code that was already loaded, never a file of the new release.
 *
 * @package    Go2My.Link
 * @subpackage ComponentA_Admin
 * @since      #384 (U8)
 * ============================================================================
 */

requireAuth('User'); // Signed in (the dashboard's front controller checks this too).

// dirname() six levels up is the web folder: https://www.php.net/manual/en/function.dirname.php
require_once dirname(__DIR__, 6) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'update_admin.php'; // The rules.
require_once dirname(__DIR__, 6) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'version.php'; // The running version and the build note.

// The signed-in person's role.
$updatesUserRole = 'User'; // Assume the lowest role.

if (isset($_SESSION['user_role'])) // The session holds a role.
{
    $updatesUserRole = $_SESSION['user_role']; // Their role, read again from the account on this request.
}

// GlobalAdmin only, refused inside the dashboard's own page with a 403.
// Nothing below this block runs for anyone else.
if (!hasMinimumRole($updatesUserRole, 'GlobalAdmin')) // Anyone below GlobalAdmin.
{
    $updatesRefusedUID = null; // Unknown until read.

    if (isset($_SESSION['user_uid'])) // The session holds a number.
    {
        $updatesRefusedUID = $_SESSION['user_uid']; // Their number.
    }

    logActivity('auth', 'insufficient_role', 403, [ // Record the refusal.
        'userUID' => $updatesRefusedUID, // Who.
        'logData' => ['required' => 'GlobalAdmin', 'actual' => $updatesUserRole], // What was needed and what they had.
    ]);

    $pageTitle = g2ml_words('updates.denied_heading', 'Access Denied'); // The tab title.

    g2ml_renderAccessDenied(g2ml_words('updates.denied_text', 'You do not have permission to see this page.')); // The refusal inside the dashboard, with a 403.

    return; // Stop here.
}

// Updates: never cached.
header('Cache-Control: no-store, private'); // No browser or proxy keeps a copy.
header('Pragma: no-cache'); // The same for old proxies.

/**
 * Words for the page, escaped for HTML. The English after the key is shown
 * when no translation is stored; seed 131 holds the same English.
 */
$say = function (string $key, string $english, array $replacements = array()): string
{
    return g2ml_sanitiseOutput(g2ml_words($key, $english, $replacements)); // Words, escaped.
};

/**
 * Words for the page, not escaped (for a value that is escaped where it is printed).
 */
$sayPlain = function (string $key, string $english, array $replacements = array()): string
{
    return g2ml_words($key, $english, $replacements); // Words.
};

$pageTitle = $sayPlain('updates.title', 'Updates'); // The tab title.
$pageDesc  = $sayPlain('updates.description', 'Staff only: the version this copy runs, whether a newer release is waiting, and the buttons to prepare, install or go back.'); // The page description.

$copyRoot = constant('G2ML_ROOT'); // This copy's top folder (set by page_init.php, which the dashboard always loads first).
$userUID  = 0; // Who is acting.

if (isset($_SESSION['user_uid'])) // The session holds a number.
{
    $userUID = (int) $_SESSION['user_uid']; // Their number.
}

$updatesSuccess = ''; // Notice after an action that worked.
$updatesError   = ''; // Notice when something went wrong.
$updatesNotice  = ''; // A neutral notice (an unfinished download).

// A message kept from the action just made (the redirect after saving, #293).
if (isset($GLOBALS['_g2ml_saved']['message']) && is_string($GLOBALS['_g2ml_saved']['message'])) // There is one.
{
    $updatesSuccess = $GLOBALS['_g2ml_saved']['message']; // Shown once.
}

$updatesInstalled     = null; // Set only by an install that worked: what to show in the answer.
$updatesChromeTop     = ''; // The page header and menu, made before a swap.
$updatesChromeBottom  = ''; // The page footer, made before a swap.
$updatesChromeUsed    = false; // Whether they were made early.
$updatesDoneWords     = array(); // The words of the answer after an install or rollback, read before the swap.
$updatesAdminBase     = g2ml_currentSiteURL('admin'); // The dashboard's address, for the escape hatch's address.

// The actions the page knows. Anything else sent is refused.
$updatesActions = array('check', 'prepare', 'install', 'rollback', 'route_on', 'route_off', 'journal');

// ============================================================================
// An action asked for
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') // A form was sent.
{
    $updatesAction = g2ml_postedText('action'); // Which button.
    $updatesNow    = time(); // The time of this request.

    if (!in_array($updatesAction, $updatesActions, true)) // Not one of ours.
    {
        http_response_code(400); // A bad request.
        $updatesError = $sayPlain('updates.error_unknown_action', 'Nothing changed. That button is not known to this page.'); // Say so.
    }
    elseif (!g2ml_validateCSRFToken(g2ml_postedText('_csrf_token'), 'updates_' . $updatesAction)) // Old or forged form.
    {
        $updatesError = $sayPlain('updates.error_session', 'Nothing changed, because this form was open too long or was not sent from this page. Please try again.'); // Say so.
    }
    else
    {
        // The password typed again, for every action.
        $updatesAuth = g2ml_updateAdminReauthFromDatabase($copyRoot, $userUID, g2ml_postedText('current_password'), $updatesNow); // Checked, and wrong tries counted.

        if (!$updatesAuth['ok']) // Not proved.
        {
            if ($updatesAuth['reason'] === 'locked') // Too many wrong passwords lately.
            {
                $updatesError = $sayPlain('updates.error_locked', 'Nothing changed. Too many wrong passwords were typed on this screen, so it is locked. Try again in {minutes} minutes.', ['minutes' => (int) ceil($updatesAuth['wait'] / 60)]); // Say how long.
            }
            elseif ($updatesAuth['reason'] === 'empty') // Nothing typed.
            {
                $updatesError = $sayPlain('updates.error_password_empty', 'Nothing changed. Type your password to confirm.'); // Say so.
            }
            elseif ($updatesAuth['reason'] === 'unavailable') // The count could not be kept.
            {
                $updatesError = $sayPlain('updates.error_password_unavailable', 'Nothing changed. The wrong-password count cannot be kept (the private folder _auth_keys cannot be written to), so no action is allowed here.'); // Say so.
            }
            else // Wrong.
            {
                $updatesError = $sayPlain('updates.error_password_wrong', 'Nothing changed. The password is not right.'); // Say so.
            }

            if ($updatesAuth['reason'] === 'wrong' || $updatesAuth['reason'] === 'locked') // Worth a record.
            {
                logActivity('update_action', 'wrong_password', 401, [ // Record it.
                    'userUID' => $userUID, // Who.
                    'logData' => ['action' => $updatesAction], // What they tried.
                ]);

                g2ml_updateAdminLog($copyRoot, 'refused', 'action=' . $updatesAction . ' reason=' . $updatesAuth['reason'], $userUID, $updatesNow); // The log file.
            }
        }
        else // Proved: do it.
        {
            // Preparing, installing and going back take longer than a normal page. A host may refuse the change, which is fine.
            // 📖 https://www.php.net/manual/en/function.set-time-limit.php
            if (function_exists('set_time_limit') && ($updatesAction === 'prepare' || $updatesAction === 'install' || $updatesAction === 'rollback')) // A long action.
            {
                @set_time_limit(120); // Two minutes.
            }

            $updatesContext = g2ml_updateContextForThisCopy(); // This copy's facts.
            $updatesResult  = null; // What the action answered.
            $updatesWhat    = ''; // The event word for the log.
            $updatesOk      = ''; // The words when it worked.

            if ($updatesAction === 'check') // Look for a newer release.
            {
                $updatesResult = g2ml_updateAdminCheckNow($copyRoot, $updatesNow); // Checked, at most every five minutes.
                $updatesWhat   = 'checked'; // For the log.
                $updatesOk     = $sayPlain('updates.ok_checked', 'The check ran. The answer is shown below.'); // Words.
            }
            elseif ($updatesAction === 'prepare') // Download and self-test.
            {
                $updatesResult = g2ml_updateAdminPrepare($copyRoot, $updatesContext); // U6, with the real downloader.
                $updatesWhat   = 'prepared'; // For the log.
                $updatesOk     = $sayPlain('updates.ok_prepared', 'The release is downloaded, unpacked and self-tested. Nothing on the live site has changed yet.'); // Words.

                if ($updatesResult['ok'] && (string) $updatesResult['message'] !== '') // U6's own answer says what was left behind.
                {
                    $updatesOk = g2ml_updateAdminCleanText((string) $updatesResult['message'], 1200); // Kept, so PHP files and server files not carried over are shown before Install.
                }
            }
            elseif ($updatesAction === 'install' || $updatesAction === 'rollback') // Swap the site's folders.
            {
                // Everything the answer needs is made BEFORE the swap (see the top of this file).
                $updatesDoneWords = array( // Plain words, read now.
                    'installed_heading' => $sayPlain('updates.done_installed_heading', 'The release is installed'), // Heading.
                    'rolled_heading'    => $sayPlain('updates.done_rolled_back_heading', 'The earlier version is back'), // Heading.
                    'database'          => $sayPlain('updates.done_database', 'The database was not changed. Open the setup wizard, sign in and run the steps it lists.'), // Words.
                    'wizard'            => $sayPlain('updates.done_wizard_link', 'Open the setup wizard'), // Link.
                    'back'              => $sayPlain('updates.done_back_link', 'Back to the Updates screen'), // Link.
                    'hatch_heading'     => $sayPlain('updates.hatch_heading', 'Escape hatch'), // Heading.
                    'hatch_intro'       => $sayPlain('updates.hatch_intro', 'If the new version will not open, this page puts the earlier version back without using the new code. It needs the one-time code below. Write both down now: they are shown only here and only once, and nothing keeps them.'), // Words.
                    'hatch_address'     => $sayPlain('updates.hatch_address', 'Address'), // Label.
                    'hatch_code'        => $sayPlain('updates.hatch_code', 'One-time code'), // Label.
                    'hatch_expires'     => $sayPlain('updates.hatch_expires', 'Works until {time} UTC, and once.', ['time' => '{time}']), // With a gap.
                    'previous'          => $sayPlain('updates.done_previous', 'The earlier version is kept, so "Roll back" on this screen can put it back.'), // Words.
                ); // The words.

                $updatesInstallAllowed = g2ml_updateAdminInstallState($copyRoot, g2ml_updateAdminSettingIsOn(), (bool) $updatesContext['sodium']); // May the button work here?

                if ($updatesAction === 'rollback' || $updatesInstallAllowed['allowed']) // Rollback is always allowed; an install only when switched on.
                {
                    // Header, menu and footer now, while the code that is running is complete.
                    ob_start(); // Catch the header and menu.
                    require_once G2ML_INCLUDES . DIRECTORY_SEPARATOR . 'header.php'; // The page start.
                    require_once G2ML_INCLUDES . DIRECTORY_SEPARATOR . 'nav.php'; // The menu.
                    $updatesChromeTop = (string) ob_get_clean(); // Kept.
                    ob_start(); // Catch the footer.
                    require_once G2ML_INCLUDES . DIRECTORY_SEPARATOR . 'footer.php'; // The page end.
                    $updatesChromeBottom = (string) ob_get_clean(); // Kept.
                    $updatesChromeUsed   = true; // This page prints them itself.
                }

                if ($updatesAction === 'install') // The install.
                {
                    $updatesResult = g2ml_updateAdminInstall($copyRoot, $updatesContext, g2ml_updateAdminSettingIsOn()); // U7, with the real prober and no options.
                    $updatesWhat   = 'installed'; // For the log.
                }
                else // The rollback.
                {
                    $updatesResult = g2ml_updateAdminRollback($copyRoot, $updatesContext); // U7, with the real prober and no options.
                    $updatesWhat   = 'rolled-back'; // For the log.
                }
            }
            elseif ($updatesAction === 'route_on' || $updatesAction === 'route_off') // Switch the install button for this copy.
            {
                $updatesResult = g2ml_updateAdminSetRoute($copyRoot, ($updatesAction === 'route_on')); // The marker and the setting.
                $updatesWhat   = 'route-off'; // For the log.
                $updatesOk     = $sayPlain('updates.ok_route_off', 'This copy is updated by the GitHub upload again.'); // Words.

                if ($updatesAction === 'route_on') // On.
                {
                    $updatesWhat = 'route-on'; // For the log.
                    $updatesOk   = $sayPlain('updates.ok_route_on', 'The install button is on for this copy. The GitHub upload now refuses to overwrite it.'); // Words.
                }
            }
            else // The set-aside journal.
            {
                if (g2ml_postedText('journal_checked') !== '1') // The box was not ticked.
                {
                    $updatesResult = g2ml_updateRefusal('not-confirmed', 'Tick the box to say the site\'s folders were checked first.'); // Refused.
                }
                else
                {
                    $updatesResult = g2ml_updateAdminDeleteJournal($copyRoot, g2ml_postedText('journal_name')); // Only a name the updater set aside.
                }

                $updatesWhat = 'journal-deleted'; // For the log.
                $updatesOk   = $sayPlain('updates.ok_journal', 'The set-aside journal was deleted. New updates may start again.'); // Words.
            }

            // What happened, in the log file, the activity log and (for the main events) an e-mail.
            $updatesFacts = array('reason' => $updatesResult['reason'], 'text' => g2ml_updateAdminCleanText($updatesResult['message'], 300), 'copy' => g2ml_updateAdminCopyName()); // Cleaned, and which copy it was.

            if ($updatesResult['ok'] && isset($updatesResult['data']['to']['version'])) // An install: the new version.
            {
                $updatesFacts['version'] = (string) $updatesResult['data']['to']['version']; // Cleaned in the report.
                $updatesFacts['build']   = (int) $updatesResult['data']['to']['build']; // A number.
            }
            elseif ($updatesResult['ok'] && $updatesWhat === 'rolled-back') // A rollback: U7 records the version now live.
            {
                $updatesLastNow = g2ml_updateSwitchStatus($copyRoot, time())['last']; // The record of the job just finished.

                if (is_array($updatesLastNow) && isset($updatesLastNow['to']['version'], $updatesLastNow['to']['build'])) // It names the version.
                {
                    $updatesFacts['version'] = (string) $updatesLastNow['to']['version']; // Cleaned in the report.
                    $updatesFacts['build']   = (int) $updatesLastNow['to']['build']; // A number.
                }
            }
            elseif ($updatesResult['ok'] && isset($updatesResult['data']['version'])) // A prepared release.
            {
                $updatesFacts['version'] = (string) $updatesResult['data']['version']; // Cleaned in the report.
                $updatesFacts['build']   = (int) $updatesResult['data']['build']; // A number.
            }

            if ($updatesResult['ok']) // It worked.
            {
                logActivity('update_action', 'success', 200, [ // Record it.
                    'userUID' => $userUID, // Who.
                    'logData' => ['action' => $updatesAction], // What.
                ]);

                $sendEmail = ($updatesWhat === 'prepared' || $updatesWhat === 'installed' || $updatesWhat === 'rolled-back'); // The main events are e-mailed.
                $mailAfterPage = ($updatesWhat === 'installed'); // The escape hatch code is on the screen before any mail is sent.
                g2ml_updateAdminReport($copyRoot, $updatesWhat, $userUID, $updatesFacts, $sendEmail, $mailAfterPage); // Log file now, e-mail (after the page for an install).

                if ($updatesWhat === 'installed' || $updatesWhat === 'rolled-back') // The site's code changed.
                {
                    $updatesInstalled = array('kind' => $updatesWhat, 'data' => $updatesResult['data'], 'message' => g2ml_updateAdminCleanText((string) $updatesResult['message'], 400)); // Shown in the answer, once.
                }
                else // Nothing swapped: the usual redirect.
                {
                    $GLOBALS['_g2ml_after_save'] = ['message' => $updatesOk]; // Redirect, so a reload does not send the form again (#293).
                    $updatesSuccess = $updatesOk; // Shown if the redirect is not used.
                }
            }
            elseif ($updatesResult['reason'] === 'download-incomplete') // Not a failure: press again.
            {
                $updatesNotice = $sayPlain('updates.notice_download', 'The download is not finished. Press "Prepare" again to carry on from where it stopped.'); // Say so.
            }
            else // Failed or refused.
            {
                logActivity('update_action', 'failed', 500, [ // Record it.
                    'userUID' => $userUID, // Who.
                    'logData' => ['action' => $updatesAction, 'reason' => (string) $updatesResult['reason']], // What and why.
                ]);

                $failedEvent = $updatesWhat . '-failed'; // For the log.

                if ($updatesWhat === 'installed') // The words differ.
                {
                    $failedEvent = 'install-failed'; // For the log.
                }
                elseif ($updatesWhat === 'rolled-back') // The words differ.
                {
                    $failedEvent = 'rollback-failed'; // For the log.
                }
                elseif ($updatesWhat === 'prepared') // The words differ.
                {
                    $failedEvent = 'prepare-failed'; // For the log.
                }

                $sendFailedEmail = ($updatesWhat === 'installed' || $updatesWhat === 'rolled-back' || $updatesWhat === 'prepared'); // The three big actions.

                if ($updatesResult['reason'] === 'install-off' || $updatesResult['reason'] === 'busy' || $updatesResult['reason'] === 'too-soon') // Nothing was tried.
                {
                    $sendFailedEmail = false; // No e-mail for a plain refusal.
                }

                g2ml_updateAdminReport($copyRoot, $failedEvent, $userUID, $updatesFacts, $sendFailedEmail); // Log file and e-mail.

                // The words, then the reason in the updater's own plain English (cleaned, and escaped where printed).
                $updatesError = $sayPlain('updates.error_nothing_changed', 'It did not work.') . ' ' . g2ml_updateAdminCleanText((string) $updatesResult['message'], 600); // Say so.
            }
        }
    }
}

// ============================================================================
// What the screen shows
// ============================================================================
// After an install or rollback that worked, the answer is all that is shown, so
// nothing more is read from the site's files (they were just swapped).
$updatesOffer   = array('state' => 'never', 'answer' => null, 'checkedAt' => 0, 'reason' => ''); // Not read after a swap.
$updatesStatus  = array('inProgress' => false, 'damaged' => array(), 'last' => null, 'lastAttempt' => null, 'rollbackAvailable' => false, 'hatchExpires' => 0, 'staged' => null); // Not read after a swap.
$updatesStamp   = array('via' => ''); // Not read after a swap.
$updatesInstall = array('allowed' => false, 'reason' => 'setting-off', 'route' => 'github-upload'); // Not read after a swap.
$updatesContext = array('currentVersion' => '', 'currentBuild' => 0, 'copyChannel' => ''); // Not read after a swap.
$updatesBusy    = true; // Nothing is offered after a swap.

if ($updatesInstalled === null) // The usual screen.
{
    $updatesContext = g2ml_updateContextForThisCopy(); // This copy's facts (read again after any action).
    $updatesOffer   = g2ml_updateAdminOffer($copyRoot, $updatesContext); // What the daily check found.
    $updatesStatus  = g2ml_updateSwitchStatus($copyRoot, time()); // The work folder's state.
    $updatesStamp   = g2ml_buildStampRead($copyRoot); // How the code arrived.
    $updatesInstall = g2ml_updateAdminInstallState($copyRoot, g2ml_updateAdminSettingIsOn(), (bool) $updatesContext['sodium']); // May the button work here?
    $updatesBusy    = ($updatesStatus['inProgress'] || count($updatesStatus['damaged']) > 0); // A swap is running, or one was set aside.
}

/**
 * A time as text for the page, in UTC.
 */
$updatesTime = function (int $when): string
{
    return gmdate('Y-m-d H:i', $when) . ' UTC'; // For example 2026-12-15 10:30 UTC.
};

if ($updatesChromeUsed) // The header and menu were made early.
{
    echo $updatesChromeTop; // Printed here, because the front controller's own copy is already used.
}
?>

<section class="py-4" aria-labelledby="staff-updates-heading">
    <div class="container">
        <h1 id="staff-updates-heading" class="h2 mb-2">
            <i class="fas fa-cloud-arrow-down me-2" aria-hidden="true"></i><?php echo g2ml_sanitiseOutput($pageTitle); // The title. ?>
        </h1>
        <p class="text-body-secondary mb-4"><?php echo $say('updates.intro', 'This screen can replace the site\'s own files with a newer, signed release. The normal way to update is still the automatic upload from GitHub. Database changes are never run from here: after an install they wait in the setup wizard.'); // What the page is for. ?></p>

        <?php if ($updatesSuccess !== '') { // An action worked. ?>
        <div class="alert alert-success" role="status"><?php echo g2ml_sanitiseOutput($updatesSuccess); // What. ?></div>
        <?php } // End of success. ?>
        <?php if ($updatesNotice !== '') { // A neutral notice. ?>
        <div class="alert alert-info" role="status"><?php echo g2ml_sanitiseOutput($updatesNotice); // What. ?></div>
        <?php } // End of the notice. ?>
        <?php if ($updatesError !== '') { // Something went wrong. ?>
        <div class="alert alert-danger" role="alert"><?php echo g2ml_sanitiseOutput($updatesError); // What. ?></div>
        <?php } // End of error. ?>

        <?php if ($updatesInstalled !== null) { // An install or rollback worked: this answer is all that is shown. ?>
        <?php echo g2ml_updateAdminDoneHtml($updatesInstalled['kind'], $updatesInstalled['data'], $updatesInstalled['message'], $updatesDoneWords, $updatesAdminBase); // Already escaped; made only from code that was loaded before the swap. ?>
        <?php } else { // The usual screen. ?>

        <section class="card shadow-sm mb-4" aria-labelledby="updates-status-heading">
            <div class="card-body">
                <h2 id="updates-status-heading" class="h5"><?php echo $say('updates.status_heading', 'This copy now'); // The card's heading. ?></h2>
                <dl class="row mb-0">
                    <dt class="col-sm-4"><?php echo $say('updates.label_version', 'Installed version'); // The name. ?></dt>
                    <dd class="col-sm-8"><?php echo g2ml_sanitiseOutput(g2ml_updateAdminCleanText((string) $updatesContext['currentVersion'], 80)); // The version. ?>, <?php echo $say('updates.label_build', 'build'); // The word. ?> <?php echo (int) $updatesContext['currentBuild']; // A number. ?></dd>
                    <dt class="col-sm-4"><?php echo $say('updates.label_channel', 'Channel'); // The name. ?></dt>
                    <dd class="col-sm-8"><?php echo g2ml_sanitiseOutput(g2ml_updateAdminCleanText((string) $updatesContext['copyChannel'], 40)); // The copy's channel. ?></dd>
                    <?php if (isset($updatesStamp['via']) && $updatesStamp['via'] !== '') { // The note says how the code arrived. ?>
                    <dt class="col-sm-4"><?php echo $say('updates.label_arrived', 'Arrived by'); // The name. ?></dt>
                    <dd class="col-sm-8"><?php echo g2ml_sanitiseOutput(g2ml_updateAdminCleanText((string) $updatesStamp['via'], 40)); // The way. ?></dd>
                    <?php } // End of how it arrived. ?>
                    <dt class="col-sm-4"><?php echo $say('updates.label_found', 'Newest release for this copy'); // The name. ?></dt>
                    <dd class="col-sm-8">
                        <?php if ($updatesOffer['state'] === 'found') { // A newer release. ?>
                        <?php echo $say('updates.found', 'Version {version}, build {build}', ['version' => g2ml_updateAdminCleanText((string) $updatesOffer['answer']['version'], 80), 'build' => (int) $updatesOffer['answer']['build']]); // The release. ?>
                        <?php } elseif ($updatesOffer['state'] === 'none') { // Nothing newer. ?>
                        <?php echo $say('updates.found_none', 'None. This copy is up to date.'); // Words. ?>
                        <?php } elseif ($updatesOffer['state'] === 'refused') { // Found, but not for this copy. ?>
                        <?php if ($updatesOffer['reason'] === 'wrong-channel') { // For another kind of copy. ?>
                        <?php echo $say('updates.found_refused_channel', 'A release was found, but it is meant for a different kind of copy, so this copy does not take it.'); // Words. ?>
                        <?php } elseif ($updatesOffer['reason'] === 'already-installed') { // Same version and build. ?>
                        <?php echo $say('updates.found_refused_same', 'None. The newest release is the one this copy already runs.'); // Words. ?>
                        <?php } elseif ($updatesOffer['reason'] === 'build-not-newer' || $updatesOffer['reason'] === 'older-version') { // Not newer. ?>
                        <?php echo $say('updates.found_refused_older', 'A release was found, but it is not newer than the one this copy runs, so it is not offered.'); // Words. ?>
                        <?php } else { // Anything else. ?>
                        <?php echo $say('updates.found_refused', 'A release was found, but this copy cannot take it.'); // Words. ?>
                        <?php } // End of the reason. ?>
                        <?php } elseif ($updatesOffer['state'] === 'failed') { // The check failed. ?>
                        <?php echo $say('updates.found_failed', 'The last check could not tell (GitHub could not be reached, or its answer failed a check).'); // Words. ?>
                        <?php } else { // Never checked. ?>
                        <?php echo $say('updates.found_never', 'Not checked yet.'); // Words. ?>
                        <?php } // End of the answer. ?>
                    </dd>
                    <dt class="col-sm-4"><?php echo $say('updates.label_checked', 'Last checked'); // The name. ?></dt>
                    <dd class="col-sm-8">
                        <?php if ($updatesOffer['checkedAt'] > 0) { // Checked at least once. ?>
                        <?php echo g2ml_sanitiseOutput($updatesTime((int) $updatesOffer['checkedAt'])); // When. ?>
                        <?php } else { // Never. ?>
                        <?php echo $say('updates.checked_never', 'Never'); // Words. ?>
                        <?php } // End of the time. ?>
                    </dd>
                    <dt class="col-sm-4"><?php echo $say('updates.label_prepared', 'Prepared release'); // The name. ?></dt>
                    <dd class="col-sm-8">
                        <?php if ($updatesStatus['staged'] !== null) { // One is ready. ?>
                        <?php echo $say('updates.prepared', 'Version {version}, build {build}, downloaded and self-tested', ['version' => g2ml_updateAdminCleanText((string) $updatesStatus['staged']['version'], 80), 'build' => (int) $updatesStatus['staged']['build']]); // The release. ?>
                        <?php } else { // None. ?>
                        <?php echo $say('updates.prepared_none', 'None'); // Words. ?>
                        <?php } // End of the prepared release. ?>
                    </dd>
                    <?php if (is_array($updatesStatus['last']) && isset($updatesStatus['last']['from']['version'], $updatesStatus['last']['to']['version'])) { // An earlier install or rollback. ?>
                    <dt class="col-sm-4"><?php echo $say('updates.label_last', 'Last change made here'); // The name. ?></dt>
                    <dd class="col-sm-8"><?php echo $say('updates.last_change', 'From {from} to {to}', ['from' => g2ml_updateAdminCleanText((string) $updatesStatus['last']['from']['version'], 80), 'to' => g2ml_updateAdminCleanText((string) $updatesStatus['last']['to']['version'], 80)]); // What. ?></dd>
                    <?php } // End of the last change. ?>
                    <dt class="col-sm-4"><?php echo $say('updates.label_install_button', 'Install button'); // The name. ?></dt>
                    <dd class="col-sm-8">
                        <?php if ($updatesInstall['allowed']) { // On. ?>
                        <?php echo $say('updates.button_on', 'On for this copy. Only signed releases can be installed.'); // Words. ?>
                        <?php } elseif ($updatesInstall['reason'] === 'setting-off') { // The safe default. ?>
                        <?php echo $say('updates.button_off_setting', 'Off. It is off until it is switched on below. This copy is updated by the GitHub upload.'); // Words. ?>
                        <?php } elseif ($updatesInstall['reason'] === 'route-upload') { // This copy takes the upload. ?>
                        <?php echo $say('updates.button_off_route', 'Off for this copy, which is updated by the GitHub upload.'); // Words. ?>
                        <?php } elseif ($updatesInstall['reason'] === 'sodium') { // No signature check. ?>
                        <?php echo $say('updates.button_off_sodium', 'Off, because this server cannot check signatures (the PHP sodium extension is missing).'); // Words. ?>
                        <?php } else { // The marker cannot be read. ?>
                        <?php echo $say('updates.button_off_unknown', 'Off, because the note that says how this copy is updated could not be read. Switch the install button off and on again below.'); // Words. ?>
                        <?php } // End of the state. ?>
                    </dd>
                    <dt class="col-sm-4"><?php echo $say('updates.label_hatch', 'Escape hatch'); // The name. ?></dt>
                    <dd class="col-sm-8">
                        <?php if ((int) $updatesStatus['hatchExpires'] > time()) { // Still working. ?>
                        <?php echo $say('updates.hatch_active', 'Active until {time}. Its address and code were shown once, after the install.', ['time' => $updatesTime((int) $updatesStatus['hatchExpires'])]); // Words. ?>
                        <?php } else { // None. ?>
                        <?php echo $say('updates.hatch_none', 'None is active.'); // Words. ?>
                        <?php } // End of the hatch. ?>
                    </dd>
                </dl>
            </div>
        </section>

        <?php if ($updatesStatus['inProgress'] || count($updatesStatus['damaged']) > 0) { // A swap is running, or one was set aside. ?>
        <div class="alert alert-warning" role="alert"><?php echo $say('updates.busy', 'An earlier swap of the site\'s folders was left part-way. No new update starts until it is put right. Check the site\'s folders by hand (docs/DEPLOYMENT.md, "If the update button stops part-way").'); // Words. ?></div>
        <?php } // End of the warning. ?>

        <section class="card shadow-sm mb-4" aria-labelledby="updates-check-heading">
            <div class="card-body">
                <h2 id="updates-check-heading" class="h5"><?php echo $say('updates.check_heading', 'Check for a newer release'); // The card's heading. ?></h2>
                <p class="small"><?php echo $say('updates.check_help', 'The site also checks by itself once a day. This asks GitHub now; it can be used once every five minutes.'); // Words. ?></p>
                <form action="/staff/updates" method="POST" novalidate="novalidate">
                    <?php echo g2ml_csrfField('updates_check'); // This form's token. ?>
                    <input type="hidden" name="action" value="check">
                    <div class="mb-3">
                        <label for="updates-password-check" class="form-label"><?php echo $say('updates.label_password_check', 'Your password, to check for a newer release'); // The label names the action. ?></label>
                        <input type="password" class="form-control" id="updates-password-check" name="current_password" autocomplete="current-password" required="required">
                    </div>
                    <button type="submit" class="btn btn-primary"><?php echo $say('updates.button_check', 'Check now'); // Do it. ?></button>
                </form>
            </div>
        </section>

        <?php if ($updatesOffer['state'] === 'found' && !$updatesBusy) { // Something to prepare. ?>
        <section class="card shadow-sm mb-4" aria-labelledby="updates-prepare-heading">
            <div class="card-body">
                <h2 id="updates-prepare-heading" class="h5"><?php echo $say('updates.prepare_heading', 'Prepare the release'); // The card's heading. ?></h2>
                <p class="small"><?php echo $say('updates.prepare_help', 'Downloads the release, checks its signature, unpacks it beside the site and tests it. The live site is not changed. A big download may need more than one press.'); // Words. ?></p>
                <form action="/staff/updates" method="POST" novalidate="novalidate">
                    <?php echo g2ml_csrfField('updates_prepare'); // This form's token. ?>
                    <input type="hidden" name="action" value="prepare">
                    <div class="mb-3">
                        <label for="updates-password-prepare" class="form-label"><?php echo $say('updates.label_password_prepare', 'Your password, to prepare the release'); // The label names the action. ?></label>
                        <input type="password" class="form-control" id="updates-password-prepare" name="current_password" autocomplete="current-password" required="required">
                    </div>
                    <button type="submit" class="btn btn-primary"><?php echo $say('updates.button_prepare', 'Prepare'); // Do it. ?></button>
                </form>
            </div>
        </section>
        <?php } // End of the prepare card. ?>

        <?php if ($updatesStatus['staged'] !== null && $updatesInstall['allowed'] && !$updatesBusy) { // Ready, and the button is on. ?>
        <section class="card shadow-sm mb-4" aria-labelledby="updates-install-heading">
            <div class="card-body">
                <h2 id="updates-install-heading" class="h5"><?php echo $say('updates.install_heading', 'Install the prepared release'); // The card's heading. ?></h2>
                <p class="small"><?php echo $say('updates.install_help', 'The main site and the dashboard are closed for a moment while the files are swapped, then the site checks itself. If anything is wrong the old files are put back. You will be shown an escape hatch address and a one-time code once: write them down. The database is not changed.'); // Words. ?></p>
                <p id="updates-install-confirm" class="fw-semibold"><?php echo $say('updates.install_confirm', 'Pressing Install will replace the site\'s files with version {version}, build {build}, and the site will be closed for a moment while this happens.', ['version' => g2ml_updateAdminCleanText((string) $updatesStatus['staged']['version'], 80), 'build' => (int) $updatesStatus['staged']['build']]); // What will happen. ?></p>
                <form action="/staff/updates" method="POST" novalidate="novalidate">
                    <?php echo g2ml_csrfField('updates_install'); // This form's token. ?>
                    <input type="hidden" name="action" value="install">
                    <div class="mb-3">
                        <label for="updates-password-install" class="form-label"><?php echo $say('updates.label_password_install', 'Your password, to install the release'); // The label names the action. ?></label>
                        <input type="password" class="form-control" id="updates-password-install" name="current_password" autocomplete="current-password" required="required" aria-describedby="updates-install-confirm">
                    </div>
                    <button type="submit" class="btn btn-danger" aria-describedby="updates-install-confirm"><?php echo $say('updates.button_install', 'Install'); // Do it. ?></button>
                </form>
            </div>
        </section>
        <?php } elseif ($updatesStatus['staged'] !== null && !$updatesInstall['allowed']) { // Ready, but the button is off. ?>
        <p class="text-body-secondary"><?php echo $say('updates.install_off_note', 'A release is prepared, but the install button is off, so it cannot be installed from here.'); // Words. ?></p>
        <?php } // End of the install card. ?>

        <?php if ($updatesStatus['rollbackAvailable'] && !$updatesBusy) { // An earlier version is kept. ?>
        <section class="card shadow-sm mb-4" aria-labelledby="updates-rollback-heading">
            <div class="card-body">
                <h2 id="updates-rollback-heading" class="h5"><?php echo $say('updates.rollback_heading', 'Roll back to the earlier version'); // The card's heading. ?></h2>
                <p class="small"><?php echo $say('updates.rollback_help', 'Puts the kept earlier version of the site\'s files back. The database is never rolled back; its changes only add things, so the earlier files still work.'); // Words. ?></p>
                <p id="updates-rollback-confirm" class="fw-semibold"><?php echo $say('updates.rollback_confirm', 'Pressing Roll back will replace the site\'s files with the earlier version that was kept, and the site will be closed for a moment while this happens.'); // What will happen. ?></p>
                <form action="/staff/updates" method="POST" novalidate="novalidate">
                    <?php echo g2ml_csrfField('updates_rollback'); // This form's token. ?>
                    <input type="hidden" name="action" value="rollback">
                    <div class="mb-3">
                        <label for="updates-password-rollback" class="form-label"><?php echo $say('updates.label_password_rollback', 'Your password, to roll back to the earlier version'); // The label names the action. ?></label>
                        <input type="password" class="form-control" id="updates-password-rollback" name="current_password" autocomplete="current-password" required="required" aria-describedby="updates-rollback-confirm">
                    </div>
                    <button type="submit" class="btn btn-warning" aria-describedby="updates-rollback-confirm"><?php echo $say('updates.button_rollback', 'Roll back'); // Do it. ?></button>
                </form>
            </div>
        </section>
        <?php } // End of the rollback card. ?>

        <?php if (count($updatesStatus['damaged']) > 0) { // A journal was set aside. ?>
        <section class="card shadow-sm mb-4" aria-labelledby="updates-journal-heading">
            <div class="card-body">
                <h2 id="updates-journal-heading" class="h5"><?php echo $say('updates.journal_heading', 'A swap was set aside'); // The card's heading. ?></h2>
                <p class="small"><?php echo $say('updates.journal_help', 'The updater could not put an earlier swap right, so it kept its notes in a file and stopped. Check the site\'s folders by hand first (docs/DEPLOYMENT.md, "If the update button stops part-way"). Then delete the file here so new updates can start.'); // Words. ?></p>
                <form action="/staff/updates" method="POST" novalidate="novalidate">
                    <?php echo g2ml_csrfField('updates_journal'); // This form's token. ?>
                    <input type="hidden" name="action" value="journal">
                    <div class="mb-3">
                        <label for="updates-journal-name" class="form-label"><?php echo $say('updates.label_journal', 'File to delete'); // The label. ?></label>
                        <select class="form-select" id="updates-journal-name" name="journal_name">
                            <?php foreach ($updatesStatus['damaged'] as $updatesJournalName) { // Each file set aside. ?>
                            <option value="<?php echo g2ml_sanitiseOutput((string) $updatesJournalName); // Escaped. ?>"><?php echo g2ml_sanitiseOutput((string) $updatesJournalName); // Escaped. ?></option>
                            <?php } // End of the files. ?>
                        </select>
                    </div>
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" id="updates-journal-checked" name="journal_checked" value="1">
                        <label class="form-check-label" for="updates-journal-checked"><?php echo $say('updates.label_journal_checked', 'I have checked the site\'s folders by hand'); // The label. ?></label>
                    </div>
                    <div class="mb-3">
                        <label for="updates-password-journal" class="form-label"><?php echo $say('updates.label_password_journal', 'Your password, to delete the set-aside file'); // The label names the action. ?></label>
                        <input type="password" class="form-control" id="updates-password-journal" name="current_password" autocomplete="current-password" required="required">
                    </div>
                    <button type="submit" class="btn btn-warning"><?php echo $say('updates.button_journal', 'Delete the file'); // Do it. ?></button>
                </form>
            </div>
        </section>
        <?php } // End of the journal card. ?>

        <section class="card shadow-sm mb-4" aria-labelledby="updates-route-heading">
            <div class="card-body">
                <h2 id="updates-route-heading" class="h5"><?php echo $say('updates.route_heading', 'How this copy is updated'); // The card's heading. ?></h2>
                <?php if ($updatesInstall['route'] === 'install-button') { // This copy uses the button. ?>
                <p class="small"><?php echo $say('updates.route_help_on', 'This copy is marked as updated by the install button, so the GitHub upload refuses to overwrite it. Switch back if you want the GitHub upload to update it again.'); // Words. ?></p>
                <?php } else { // This copy takes the upload. ?>
                <p class="small"><?php echo $say('updates.route_help_off', 'This copy is updated by the GitHub upload, the normal way. Switching the install button on marks the copy so that the upload refuses to overwrite it, and allows the Install button above. It also saves the install setting as on. On the live copy that is the live setting; a test copy keeps its own value unless it follows the live one, so each copy is switched on by its own button.'); // Words. ?></p>
                <?php } // End of the help. ?>
                <form action="/staff/updates" method="POST" novalidate="novalidate">
                    <?php if ($updatesInstall['route'] === 'install-button') { // Offer switching back. ?>
                    <?php echo g2ml_csrfField('updates_route_off'); // This form's token. ?>
                    <input type="hidden" name="action" value="route_off">
                    <?php } else { // Offer switching on. ?>
                    <?php echo g2ml_csrfField('updates_route_on'); // This form's token. ?>
                    <input type="hidden" name="action" value="route_on">
                    <?php } // End of the choice. ?>
                    <div class="mb-3">
                        <label for="updates-password-route" class="form-label"><?php if ($updatesInstall['route'] === 'install-button') { // Switching back. ?><?php echo $say('updates.label_password_route_off', 'Your password, to go back to the GitHub upload'); // The label names the action. ?><?php } else { // Switching on. ?><?php echo $say('updates.label_password_route_on', 'Your password, to switch the install button on for this copy'); // The label names the action. ?><?php } // End of the label. ?></label>
                        <input type="password" class="form-control" id="updates-password-route" name="current_password" autocomplete="current-password" required="required">
                    </div>
                    <?php if ($updatesInstall['route'] === 'install-button') { // Switch back. ?>
                    <button type="submit" class="btn btn-outline-secondary"><?php echo $say('updates.button_route_off', 'Go back to the GitHub upload'); // Do it. ?></button>
                    <?php } else { // Switch on. ?>
                    <button type="submit" class="btn btn-outline-danger"><?php echo $say('updates.button_route_on', 'Switch the install button on for this copy'); // Do it. ?></button>
                    <?php } // End of the button. ?>
                </form>
            </div>
        </section>
        <?php } // End of the usual screen. ?>
    </div>
</section>
<?php
if ($updatesChromeUsed) // The footer was made early.
{
    echo $updatesChromeBottom; // Printed here, for the same reason.
}
