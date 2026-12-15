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
 * ⏰ Go2My.Link — Staff: Timed Jobs (#178, owner decision D-008)
 * ============================================================================
 *
 * GlobalAdmin-only page at https://admin.go2my.link/staff/timed-jobs. It shows
 * whether the timed jobs (account erasure and the clean-up of old records) are
 * running, and lets a global administrator:
 *
 *   - choose what starts them: a DreamHost Panel timer, a GitHub scheduled
 *     task or an outside web timer (D-008), with the steps for each;
 *   - make, replace or remove the secret token. A new token is shown once, in
 *     the answer to the form that made it, and stored only as a hash;
 *   - switch the jobs on and off, and move account erasure between
 *     report-only and really erasing;
 *   - set the account recorded as carrying out erasures, and the periods.
 *
 * Every switch and token change takes two steps and works without
 * JavaScript: choose the button, then confirm. The method, the recorded
 * account and the periods are saved in one step, except that while the
 * clean-up is on, shortening a deletion period asks for a confirmation with a
 * tick box first. A change that would let accounts really be erased also needs
 * a tick box and an active recorded account (replacing an existing token while
 * that account cannot be used needs neither, #342). The page warns when the
 * account is missing, not active or waiting to be erased. Every change is written to the
 * activity log with the staff member's account. The defaults are not changed
 * here: everything stays off until somebody switches it on. On a new
 * installation the clean-up is switched on only after the moved data has been
 * checked (D-064), and switching on one that would remove information from
 * activity records or delete old records needs a tick box too.
 *
 * The test copies share the live database (D-029), so on any copy that is not
 * the live one the page can only be looked at (D-058): every POST is refused
 * and the controls are hidden or disabled.
 *
 * @package    Go2My.Link
 * @subpackage ComponentA_Admin
 * @version    1.0.0
 * @since      #178
 * ============================================================================
 */

// 🔒 Signed in (the dashboard's front controller checks this too)
requireAuth('User');

// The timed jobs functions, loaded from the shared function folder.
require_once dirname(__DIR__, 6) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'timed_jobs.php';

// g2ml_serverLog(): the server's log, with e-mail addresses masked (#347).
require_once dirname(__DIR__, 6) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'log_redaction.php'; // Loaded here too.

// 🔒 GlobalAdmin only, refused inside the dashboard's own page with a 403, like
// the other staff pages. Nothing below this block runs for anyone else.
// The signed-in person's role; an ordinary user when the session holds none.
if (isset($_SESSION['user_role']))
{
    $timedJobsUserRole = $_SESSION['user_role']; // The role held.
}
else
{
    $timedJobsUserRole = 'User'; // None held.
}

// Anyone below GlobalAdmin is refused here.
if (!hasMinimumRole($timedJobsUserRole, 'GlobalAdmin'))
{
    // The signed-in person's number for the log; null when the session holds none.
    if (isset($_SESSION['user_uid']))
    {
        $timedJobsLogUserUID = $_SESSION['user_uid']; // The number held.
    }
    else
    {
        $timedJobsLogUserUID = null; // None held.
    }

    // Record the refused attempt in the activity log.
    logActivity('auth', 'insufficient_role', 403, [
        'userUID' => $timedJobsLogUserUID,
        'logData' => ['required' => 'GlobalAdmin', 'actual' => $timedJobsUserRole],
    ]);

    $pageTitle = g2ml_timedJobsText('access.denied_heading', 'Access Denied'); // The heading of the refusal page.

    // Show the 403 page inside the dashboard.
    g2ml_renderAccessDenied(g2ml_timedJobsText(
        'error.403_message',
        'You don\'t have permission to access this page. If you believe this is an error, please contact support.'
    ));

    return; // Stop here: nothing below runs for a refused person.
}

// A new token may be on this page, so it is never kept by a browser or a proxy.
header('Cache-Control: no-store, private');
header('Pragma: no-cache');

// The page's title and description for the header.
$pageTitle = g2ml_timedJobsText('timed_jobs.title', 'Timed Jobs');
$pageDesc  = g2ml_timedJobsText('timed_jobs.description', 'Staff only: see whether account erasure and the clean-up of old records are running, and choose what starts them.');

// Who is signed in, and the owner name under which a repeated form's result is kept.
$currentUser = getCurrentUser();
$staffUID    = (int) $currentUser['userUID'];
$resultOwner = 'timed_jobs:' . $staffUID;

// The messages shown above the page; all start empty.
$actionSuccess = '';
$actionWarning = '';
$actionError   = '';
// What was typed in a refused account or periods save (#337).
$keptActorEmail = ''; // No address yet.
$keptPeriods    = []; // No periods yet.
$newToken      = null;

// Shorter deletion periods waiting for a confirmation: every value sent, and
// those that would delete sooner.
$pendingPeriods   = []; // Nothing waiting yet.
$pendingShortened = []; // Nothing waiting yet.

// Only the live copy may change anything (D-058).
$isLiveCopy      = g2ml_cleanupAllowed();
$testCopyMessage = g2ml_timedJobsText('timed_jobs.error_test_copy', 'Nothing changed. This is not the live copy of the site, so this page can only be looked at here. Make changes on the live site.');

// A visit after signing in again: the address or periods typed when the
// sign-in ran out are put back, once, for the same account (D-094). Nothing
// is changed until the button is pressed again.
if ($_SERVER['REQUEST_METHOD'] === 'GET')
{
    $typedBack = g2ml_formTypedBack(['actor_email', 'action'], ['action' => 'actor']); // The account form.

    // Not the account form: try the periods form.
    if ($typedBack === null) // Not that form: perhaps the periods.
    {
        $typedBack = g2ml_formTypedBack(['period', 'action'], ['action' => 'periods']);
    }

    // Show what was typed again, with a notice saying what happened.
    if ($typedBack !== null) // Put back: say so.
    {
        $keptActorEmail = g2ml_formRefillText($typedBack, 'actor_email'); // As typed.

        if (isset($typedBack['period']) && is_array($typedBack['period'])) // The periods as typed.
        {
            $keptPeriods = $typedBack['period'];
        }

        $actionError = g2ml_formRefillNotice(); // Says what happened.
    }
}

// ============================================================================
// ✏️ A confirmed change
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST')
{
    // The security token, the kind of change and the change named, each as text from the form.
    $csrfToken = g2ml_postedText('_csrf_token');
    $postedAction = g2ml_postedText('action');
    $postedChange = g2ml_postedText('change');

    // An unknown kind of change is treated as none.
    if (!in_array($postedAction, ['change', 'method', 'actor', 'periods', 'periods_confirm'], true))
    {
        $postedAction = '';
    }

    // A "change" that names no known change is treated as none.
    if ($postedAction === 'change' && !in_array($postedChange, g2ml_timedJobsChangeNames(), true))
    {
        $postedAction = '';
    }

    // Refused before the form token is looked at, whatever was sent (D-058).
    if (!$isLiveCopy)
    {
        http_response_code(403); // This copy does not allow changes.
        $actionError = $testCopyMessage; // Say why, in plain words.
    }
    elseif ($postedAction === '')
    {
        $actionError = g2ml_timedJobsText('timed_jobs.error_invalid', 'That change is not known.');
    }
    else
    {
        // Each change has its own form name, so one form's token cannot be
        // used for another (#147).
        $csrfFormName = 'timed_jobs_' . $postedAction; // The usual form name.

        // A named change has a form name of its own.
        if ($postedAction === 'change')
        {
            $csrfFormName = 'timed_jobs_change_' . $postedChange;
        }

        // The confirmation of shorter periods has its own form name (checked
        // above), and from here on is an ordinary saving of the periods.
        if ($postedAction === 'periods_confirm')
        {
            $postedAction = 'periods'; // Saved the same way.
        }

        $outcome = null; // Nothing done yet.

        // A good token: carry out the change. Otherwise look for a repeat of a change just made.
        if (g2ml_validateCSRFToken($csrfToken, $csrfFormName))
        {
            $result = ['success' => false, 'errorCode' => 'invalid', 'logged' => false]; // Assume the worst until a change reports.

            // Carry out the kind of change that was sent.
            if ($postedAction === 'change')
            {
                $result = g2ml_timedJobsApplyChange($postedChange, $staffUID, g2ml_postedText('understood') === '1');
            }
            elseif ($postedAction === 'method')
            {
                $result = g2ml_timedJobsSetMethod(g2ml_postedText('method'), $staffUID);
            }
            elseif ($postedAction === 'actor')
            {
                $result = g2ml_timedJobsSetActor(g2ml_postedText('actor_email'), $staffUID, g2ml_postedText('understood') === '1'); // With the tick, if sent.
            }
            else
            {
                $postedPeriods = []; // No periods unless the form sent a list.

                // Take the periods when the form sent a list.
                if (isset($_POST['period']) && is_array($_POST['period']))
                {
                    $postedPeriods = $_POST['period'];
                }

                $result = g2ml_timedJobsSetPeriods($postedPeriods, $staffUID, g2ml_postedText('understood') === '1'); // With the tick, if sent.
            }

            // A refused save shows the typed address or periods again (#337, WCAG 3.3.7).
            if (!$result['success'] && $postedAction === 'actor') // The account form was refused.
            {
                $keptActorEmail = g2ml_postedText('actor_email'); // As typed.
            }
            elseif (!$result['success'] && $postedAction === 'periods' && isset($_POST['period']) && is_array($_POST['period'])) // The periods were refused.
            {
                $keptPeriods = $_POST['period']; // As typed.
            }

            // The change worked: keep what is needed to say so. Otherwise say why not.
            if ($result['success'])
            {
                $outcome = ['action' => $postedAction, 'change' => $postedChange, 'logged' => $result['logged'], 'repeat' => false];

                // A new secret token, when one was made, is shown once on this page.
                if (isset($result['token']))
                {
                    $newToken = $result['token'];
                }

                // Remembered for a second copy of this form (a double click),
                // which arrives with the same, now used, token (#291). The new
                // token itself is never remembered.
                if (!g2ml_csrfRememberResult($csrfToken, $csrfFormName, $resultOwner, (string) json_encode($outcome)))
                {
                    g2ml_serverLog('[Go2My.Link] WARNING: could not remember a timed jobs change for a repeated form (#178).');
                }
            }
            elseif ($result['errorCode'] === 'no_change')
            {
                $actionError = g2ml_timedJobsText('timed_jobs.error_no_change', 'Nothing changed: it was already set that way.');
            }
            elseif ($result['errorCode'] === 'not_confirmed')
            {
                $actionError = g2ml_timedJobsText('timed_jobs.error_not_confirmed', 'Tick the box to confirm that you understand accounts will be erased for good.');
            }
            elseif ($result['errorCode'] === 'cleanup_not_confirmed')
            {
                // The clean-up's own tick box was not ticked (#253).
                $actionError = g2ml_timedJobsText('timed_jobs.error_cleanup_delete_not_confirmed', 'Nothing changed. Tick the box to confirm that you understand information will be removed or old records deleted for good.');
            }
            elseif ($result['errorCode'] === 'periods_not_confirmed')
            {
                // Nothing is saved; the confirmation below sends the values again.
                $pendingPeriods   = $result['values']; // Every period sent.
                $pendingShortened = $result['shortened']; // Those that delete sooner.
                $actionError      = g2ml_timedJobsText('timed_jobs.error_periods_not_confirmed', 'Nothing has been saved. Confirm the shorter periods below and tick the box.');
            }
            elseif ($result['errorCode'] === 'actor_missing')
            {
                $actionError = g2ml_timedJobsText('timed_jobs.error_actor_missing', 'First set an active account as the one recorded as carrying out erasures, further down this page.');
            }
            elseif ($result['errorCode'] === 'token_create_failed')
            {
                $actionError = g2ml_timedJobsText('timed_jobs.error_token_create_failed', 'No new token could be made. A token set by hand may already have been cleared, so check what the "Secret token" part of this page says, then try again.');
            }
            elseif ($result['errorCode'] === 'token_remove_failed')
            {
                $actionError = g2ml_timedJobsText('timed_jobs.error_token_remove_failed', 'The token could not be removed, so timer calls may still be accepted. Try again. If it still fails, switch timed jobs off and tell whoever looks after the server.');
            }
            elseif ($postedAction === 'actor' && $result['errorCode'] === 'not_found')
            {
                $actionError = g2ml_timedJobsText('timed_jobs.error_actor_not_found', 'No active account has that e-mail address.');
            }
            elseif ($postedAction === 'periods' && $result['errorCode'] === 'invalid')
            {
                $badPeriod = G2ML_TIMED_JOBS_PERIODS[$result['field']]; // The period that was refused.

                // Say which period was wrong and what the allowed range is.
                $actionError = g2ml_timedJobsText('timed_jobs.error_period_invalid', 'Enter a whole number from {min} to {max} for: {label}', [
                    'min'   => (string) $badPeriod['min'],
                    'max'   => (string) $badPeriod['max'],
                    'label' => g2ml_timedJobsText($badPeriod['labelKey'], $badPeriod['label']),
                ]);
            }
            elseif ($result['errorCode'] === 'invalid')
            {
                $actionError = g2ml_timedJobsText('timed_jobs.error_invalid', 'That change is not known.');
            }
            else
            {
                $actionError = g2ml_timedJobsText('timed_jobs.error_save_failed', 'The change could not be saved. Please try again.');
            }
        }
        else
        {
            $recalled = g2ml_csrfRecallResult($csrfToken, $csrfFormName, $resultOwner); // The result of the first copy of this form, if it was kept.

            // A repeated form (a double click) gets the first copy's result.
            if ($recalled !== null)
            {
                $outcome = json_decode($recalled, true);
            }

            // No usable earlier result: nothing was done.
            if (!is_array($outcome) || !isset($outcome['action'], $outcome['change'], $outcome['logged']))
            {
                $outcome   = null;
                // Nothing was done: the address or periods typed are put
                // back, if they pass the checks in form_refill.php (D-094).
                $typedBack = null; // Nothing yet.

                if ($postedAction === 'actor') // The account form.
                {
                    $typedBack = g2ml_formTypedBack(['actor_email']);
                }
                elseif ($postedAction === 'periods') // The periods form.
                {
                    $typedBack = g2ml_formTypedBack(['period']);
                }

                // Show what was typed again, or the usual words when nothing could be put back.
                if ($typedBack !== null) // Put back: say so.
                {
                    $keptActorEmail = g2ml_formRefillText($typedBack, 'actor_email'); // As typed.

                    if (isset($typedBack['period']) && is_array($typedBack['period'])) // The periods as typed.
                    {
                        $keptPeriods = $typedBack['period'];
                    }

                    $actionError = g2ml_formRefillNotice(); // Says what happened.
                }
                else // Not put back: the usual words.
                {
                    $actionError = g2ml_timedJobsText('timed_jobs.error_session', 'Your session has expired. Please try again.');
                }
            }
            else
            {
                $outcome['repeat'] = true;
            }
        }

        // A change was made (now or by the first copy of the form): choose the words that say what happened.
        if ($outcome !== null)
        {
            // The success sentence for each kind of change.
            $successTexts = [
                'jobs_on'          => g2ml_timedJobsText('timed_jobs.success_jobs_on', 'Timed jobs are switched on. A timer that sends the right token can now start them.'),
                'jobs_off'         => g2ml_timedJobsText('timed_jobs.success_jobs_off', 'Timed jobs are switched off. Every timer call is now answered "not found".'),
                'retention_on'     => g2ml_timedJobsText('timed_jobs.success_retention_on', 'The clean-up of old records is switched on.'),
                'retention_off'    => g2ml_timedJobsText('timed_jobs.success_retention_off', 'The clean-up of old records is switched off.'),
                'deletion_on'      => g2ml_timedJobsText('timed_jobs.success_deletion_on', 'Account erasure is switched on.'),
                'deletion_off'     => g2ml_timedJobsText('timed_jobs.success_deletion_off', 'Account erasure is switched off.'),
                'deletion_live'    => g2ml_timedJobsText('timed_jobs.success_deletion_live', 'From the next run, account erasure really erases accounts.'),
                'deletion_dry_run' => g2ml_timedJobsText('timed_jobs.success_deletion_dry_run', 'Account erasure is back to report-only. Nothing is erased.'),
                'token_create'     => g2ml_timedJobsText('timed_jobs.success_token_create', 'A new token has been made. Copy it now: it is shown below only this once.'),
                'token_remove'     => g2ml_timedJobsText('timed_jobs.success_token_remove', 'The token is removed. Every timer call is now refused.'),
                'method'           => g2ml_timedJobsText('timed_jobs.success_method', 'The method is saved. Follow its steps below.'),
                'actor'            => g2ml_timedJobsText('timed_jobs.success_actor', 'The account is saved.'),
                'periods'          => g2ml_timedJobsText('timed_jobs.success_periods', 'The periods are saved.'),
            ];

            // "Really erases from the next run" is only true while timed jobs
            // and account erasure are both on.
            if (getSetting('cron.enabled', false) !== true || getSetting('gdpr.deletion_job_enabled', false) !== true)
            {
                $successTexts['deletion_live'] = g2ml_timedJobsText('timed_jobs.success_deletion_live_waiting', 'Report-only is switched off. Nothing is erased yet, because timed jobs, account erasure or both are switched off. Once both are on, accounts are really erased.'); // The true wording.
            }

            $successKey = $outcome['action']; // The kind of change, which names its sentence.

            // A named change uses its own name as the key.
            if ($successKey === 'change')
            {
                $successKey = $outcome['change'];
            }

            // A repeated "new token" form cannot show the token again, so it warns. Otherwise show the sentence.
            if ($successKey === 'token_create' && $outcome['repeat'] === true)
            {
                $actionWarning = g2ml_timedJobsText('timed_jobs.warning_token_repeat', 'This form was sent twice. The new token was shown only in answer to the first time and cannot be shown again. If you do not have it, make another one.');
            }
            elseif (isset($successTexts[$successKey]))
            {
                $actionSuccess = $successTexts[$successKey];
            }

            // Warn when the activity log could not be written (unless a warning is already shown).
            if ($outcome['logged'] !== true && $actionWarning === '')
            {
                $actionWarning = g2ml_timedJobsText('timed_jobs.warning_not_logged', 'The change was made, but it could not be written to the activity log. Tell whoever looks after the server.');
            }
        }
    }
}

// ============================================================================
// 📊 How things stand now (read after any change above)
// ============================================================================
// Read the current settings, now that any change above has been saved.
$jobsOn          = (getSetting('cron.enabled', false) === true);
$retentionOn     = (getSetting('retention.enforcement_enabled', false) === true);
$deletionEnabled = (getSetting('gdpr.deletion_job_enabled', false) === true);
$deletionLive    = (getSetting('gdpr.deletion_job_dry_run', true) === false);
$tokenState      = g2ml_timedJobsTokenState(getSetting('cron.dispatch_token_hash', null), getSetting('cron.dispatch_token', null));
$tokenCreatedAt  = getSetting('cron.dispatch_token_created_at', null);
$actor           = g2ml_timedJobsActorAccount();
$graceDays       = g2ml_cronEffectiveGraceDays(getSetting('compliance.data_deletion_grace_days', 30));
$warningHours    = g2ml_timedJobsWarningHours();
$periods         = g2ml_timedJobsAvailablePeriods();

// Added to every input on a copy that does not allow changes (D-058).
$disabledAttribute = ''; // Nothing is disabled on the live copy.

// A copy that is not the live one disables the inputs.
if (!$isLiveCopy) // A test copy, or a copy not marked live.
{
    $disabledAttribute = ' disabled="disabled"'; // Shown, but not usable.
}

$chosenMethod = getSetting('cron.trigger_method', null); // The method chosen, if any.

// A stored value that is not a known method counts as none chosen.
if (!is_string($chosenMethod) || !in_array($chosenMethod, G2ML_TIMED_JOBS_METHODS, true))
{
    $chosenMethod = '';
}

$runs         = g2ml_timedJobsRecentRuns(10); // The last ten runs; false when they cannot be read.
$runsReadable = true;

// Runs that cannot be read are shown as none, with a note.
if ($runs === false)
{
    $runs         = [];
    $runsReadable = false;
}

$lastRunAt     = null; // No run known yet.
$lastRunResult = null;
$lastRunSource = '';

// The newest run is the first one in the list.
if (count($runs) > 0)
{
    $lastRunAt     = (string) $runs[0]['startedAt'];
    $lastRunResult = (string) $runs[0]['runResult'];
    $lastRunSource = (string) $runs[0]['triggerSource'];
}

// Whether the jobs look healthy, from the settings and the last run.
$health = g2ml_timedJobsHealth($jobsOn, $lastRunAt, $lastRunResult, $warningHours, time());

// The words for each way of starting the jobs.
$methodLabels = [
    'dreamhost' => g2ml_timedJobsText('timed_jobs.method_dreamhost', 'DreamHost Panel timer'),
    'github'    => g2ml_timedJobsText('timed_jobs.method_github', 'GitHub scheduled task'),
    'webcron'   => g2ml_timedJobsText('timed_jobs.method_webcron', 'Outside web timer'),
];

// A short explanation of each way of starting the jobs.
$methodDescriptions = [
    'dreamhost' => g2ml_timedJobsText('timed_jobs.method_dreamhost_help', 'A cron job set up in the DreamHost panel, on the server that hosts this site.'),
    'github'    => g2ml_timedJobsText('timed_jobs.method_github_help', 'A scheduled task in this project\'s GitHub repository (the workflow file timed-jobs.yml).'),
    'webcron'   => g2ml_timedJobsText('timed_jobs.method_webcron_help', 'A web timer service, such as cron-job.org, that visits the address every hour.'),
];

// A run's source is named like a method, plus "not stated".
$sourceLabels = $methodLabels;
$sourceLabels['unspecified'] = g2ml_timedJobsText('timed_jobs.source_unspecified', 'Not stated');

// The badge colour and words for each result of a run.
$resultLabels = [
    'ok'      => ['bg-success', g2ml_timedJobsText('timed_jobs.result_ok', 'Finished')],
    'partial' => ['bg-warning text-dark', g2ml_timedJobsText('timed_jobs.result_partial', 'Stopped early: out of time, the rest is done next run')],
    'error'   => ['bg-danger', g2ml_timedJobsText('timed_jobs.result_error', 'Finished with a problem')],
    'skipped' => ['bg-secondary', g2ml_timedJobsText('timed_jobs.result_skipped', 'Not run: another run was still going')],
];

// The words for each job.
$jobLabels = [
    'all'       => g2ml_timedJobsText('timed_jobs.job_all', 'All jobs'),
    'deletion'  => g2ml_timedJobsText('timed_jobs.job_deletion', 'Account erasure only'),
    'retention' => g2ml_timedJobsText('timed_jobs.job_retention', 'Clean-up only'),
];

// Whether each change would do nothing, because things are already that way.
$changeIsAlready = [
    'jobs_on'          => $jobsOn,
    'jobs_off'         => !$jobsOn,
    'retention_on'     => $retentionOn,
    'retention_off'    => !$retentionOn,
    'deletion_on'      => $deletionEnabled,
    'deletion_off'     => !$deletionEnabled,
    'deletion_live'    => $deletionLive,
    'deletion_dry_run' => !$deletionLive,
    'token_create'     => false,
    'token_remove'     => ($tokenState === 'none'),
];

// ============================================================================
// ❓ A change waiting to be confirmed (GET only: it changes nothing)
// ============================================================================
$confirmChange = ''; // Nothing waiting for confirmation.

// Only a visit that names a known change asks for confirmation.
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && isset($_GET['confirm']) && is_string($_GET['confirm'])
    && in_array($_GET['confirm'], g2ml_timedJobsChangeNames(), true))
{
    // No confirmation is offered where nothing can be changed (D-058).
    if (!$isLiveCopy)
    {
        $actionError = $testCopyMessage; // Say why, in plain words.
    }
    elseif ($changeIsAlready[$_GET['confirm']])
    {
        $actionError = g2ml_timedJobsText('timed_jobs.error_no_change', 'Nothing changed: it was already set that way.');
    }
    else
    {
        $confirmChange = $_GET['confirm'];
    }
}

// For each change: the heading, the explanation, the button words and the button colour.
$confirmTexts = [
    'jobs_on' => [
        g2ml_timedJobsText('timed_jobs.confirm_jobs_on_heading', 'Switch timed jobs on?'),
        g2ml_timedJobsText('timed_jobs.confirm_jobs_on_text', 'From now on, a timer that sends the right token starts the jobs on this page that are switched on. Nothing runs until a timer calls.'),
        g2ml_timedJobsText('timed_jobs.confirm_jobs_on_button', 'Yes, switch timed jobs on'),
        'btn-primary',
    ],
    'jobs_off' => [
        g2ml_timedJobsText('timed_jobs.confirm_jobs_off_heading', 'Switch timed jobs off?'),
        g2ml_timedJobsText('timed_jobs.confirm_jobs_off_text', 'Every timer call will be answered "not found" and no job will run from a timer. Erasure requests that fall due will wait. The clean-up of old records still runs now and then on ordinary page visits, if it is switched on.'),
        g2ml_timedJobsText('timed_jobs.confirm_jobs_off_button', 'Yes, switch timed jobs off'),
        'btn-danger',
    ],
    'retention_on' => [
        g2ml_timedJobsText('timed_jobs.confirm_retention_on_heading', 'Switch the clean-up of old records on?'),
        g2ml_timedJobsText('timed_jobs.confirm_retention_on_text', 'On a new installation, switch this on only after the data moved from the old system has been checked (the launch checklist says how). It removes expired data download files and old sign-in sessions, and runs on each timer call and now and then on an ordinary page visit.'),
        g2ml_timedJobsText('timed_jobs.confirm_retention_on_button', 'Yes, switch the clean-up on'),
        'btn-primary',
    ],
    'retention_off' => [
        g2ml_timedJobsText('timed_jobs.confirm_retention_off_heading', 'Switch the clean-up of old records off?'),
        g2ml_timedJobsText('timed_jobs.confirm_retention_off_text', 'Expired data download files are no longer removed by it, and any number of days set for removing details from activity records, or for deleting them, is not applied until it is switched on again. Form attempt records are still removed after a day.'),
        g2ml_timedJobsText('timed_jobs.confirm_retention_off_button', 'Yes, switch the clean-up off'),
        'btn-danger',
    ],
    'deletion_on' => [
        g2ml_timedJobsText('timed_jobs.confirm_deletion_on_heading', 'Switch account erasure on?'),
        g2ml_timedJobsText('timed_jobs.confirm_deletion_on_text', 'Each run then looks for erasure requests whose waiting period is over. While it is set to report-only, it records which requests it would carry out and changes nothing.'),
        g2ml_timedJobsText('timed_jobs.confirm_deletion_on_button', 'Yes, switch account erasure on'),
        'btn-primary',
    ],
    'deletion_off' => [
        g2ml_timedJobsText('timed_jobs.confirm_deletion_off_heading', 'Switch account erasure off?'),
        g2ml_timedJobsText('timed_jobs.confirm_deletion_off_text', 'Erasure requests that fall due will wait, and the Privacy Policy says meanwhile that accounts are not being erased automatically. The law limits how long a request may wait, so do not leave it off for long.'),
        g2ml_timedJobsText('timed_jobs.confirm_deletion_off_button', 'Yes, switch account erasure off'),
        'btn-danger',
    ],
    'deletion_live' => [
        g2ml_timedJobsText('timed_jobs.confirm_deletion_live_heading', 'Start really erasing accounts?'),
        g2ml_timedJobsText('timed_jobs.confirm_deletion_live_text', 'From the next run, every erasure request that has waited its {days}-day waiting period is carried out: the person\'s details are removed for good. This cannot be undone. Look at the report-only results in the activity log first.', ['days' => (string) $graceDays]),
        g2ml_timedJobsText('timed_jobs.confirm_deletion_live_button', 'Yes, really erase accounts'),
        'btn-danger',
    ],
    'deletion_dry_run' => [
        g2ml_timedJobsText('timed_jobs.confirm_deletion_dry_run_heading', 'Go back to report-only?'),
        g2ml_timedJobsText('timed_jobs.confirm_deletion_dry_run_text', 'Runs will only record which requests are due. Nothing is erased, and requests that fall due will wait.'),
        g2ml_timedJobsText('timed_jobs.confirm_deletion_dry_run_button', 'Yes, go back to report-only'),
        'btn-primary',
    ],
    'token_create' => [
        g2ml_timedJobsText('timed_jobs.confirm_token_create_heading', 'Make a new secret token?'),
        g2ml_timedJobsText('timed_jobs.confirm_token_create_text', 'A new token is made and shown once, on the next page. If there is a token now, it stops working at once, and every timer must be given the new one or its calls will be refused.'),
        g2ml_timedJobsText('timed_jobs.confirm_token_create_button', 'Yes, make a new token'),
        'btn-primary',
    ],
    'token_remove' => [
        g2ml_timedJobsText('timed_jobs.confirm_token_remove_heading', 'Remove the secret token?'),
        g2ml_timedJobsText('timed_jobs.confirm_token_remove_text', 'Every timer call is refused from now on, until a new token is made.'),
        g2ml_timedJobsText('timed_jobs.confirm_token_remove_button', 'Yes, remove the token'),
        'btn-danger',
    ],
];

// Whether confirming would let accounts really be erased: it then needs the
// tick box and a recorded account (checked again when the form arrives).
$confirmErases = ($confirmChange !== '' && g2ml_timedJobsAllowsRealErasure($confirmChange, $deletionEnabled, $deletionLive, $jobsOn));

// Replacing a token while nobody can be erased starts nothing, so it asks for
// no tick and no account, and says why instead (#342).
$confirmReplaceOnly = ($confirmErases && g2ml_timedJobsReplacementOnly($confirmChange, $tokenState, g2ml_timedJobsActorUsable($actor)));

// Replacing a token only needs no tick box and no refusal.
if ($confirmReplaceOnly) // Only replacing a token.
{
    $confirmErases = false; // No tick box and no refusal.
}

// What is wrong with the recorded account, if anything (#342).
$actorWarnings = [];

// Really erasing, with no account that exists.
if ($actor === null && $deletionEnabled && $deletionLive)
{
    $actorWarnings[] = g2ml_timedJobsText('timed_jobs.warning_actor_missing', 'Account erasure is set to really erase, but no existing account is recorded as carrying it out. No account is erased until you record an active one further down this page.'); // No usable account.
}

// An account that is switched off or erased.
if ($actor !== null && !g2ml_timedJobsActorUsable($actor))
{
    $actorWarnings[] = g2ml_timedJobsText('timed_jobs.warning_actor_inactive', 'The account recorded as carrying out erasures ({email}) is not active, so no account can really be erased. Record another active account further down this page.', ['email' => $actor['email']]); // Switched off or erased.
}

// An account that has itself asked to be erased.
if ($actor !== null && g2ml_timedJobsActorErasurePending($actor['userUID']))
{
    $actorWarnings[] = g2ml_timedJobsText('timed_jobs.warning_actor_pending', 'The account recorded as carrying out erasures ({email}) has itself asked to be erased. Once that request is carried out, no other account can be erased. Record another active account further down this page now.', ['email' => $actor['email']]); // Waiting to be erased.
}

// The words beside the tick box.
$understoodLabel = g2ml_timedJobsText('timed_jobs.confirm_deletion_live_check', 'I understand that this erases accounts for good.');

// Whether switching report-only off would erase nothing yet.
$erasureWaiting = (!$jobsOn || !$deletionEnabled);

if ($erasureWaiting) // Say so instead of "from the next run".
{
    $confirmTexts['deletion_live'][0] = g2ml_timedJobsText('timed_jobs.confirm_deletion_live_waiting_heading', 'Switch report-only off?'); // Heading.
    $confirmTexts['deletion_live'][1] = g2ml_timedJobsText('timed_jobs.confirm_deletion_live_waiting_text', 'Nothing is erased yet, because timed jobs, account erasure or both are switched off. Once both are on, every erasure request that has waited its {days}-day waiting period is carried out: the person\'s details are removed for good. This cannot be undone.', ['days' => (string) $graceDays]); // What will happen.
    $confirmTexts['deletion_live'][2] = g2ml_timedJobsText('timed_jobs.confirm_deletion_live_waiting_button', 'Yes, switch report-only off'); // Button.

    if ($confirmChange === 'deletion_live') // The tick box says the same.
    {
        $understoodLabel = g2ml_timedJobsText('timed_jobs.confirm_deletion_live_waiting_check', 'I understand that once timed jobs and account erasure are both on, accounts are erased for good.'); // Tick box.
    }
}

// A change that lets accounts really be erased gets a red button.
if ($confirmErases)
{
    $confirmTexts[$confirmChange][3] = 'btn-danger';

    // Switching erasure on while it is not report-only says it will really erase.
    if ($confirmChange === 'deletion_on')
    {
        $confirmTexts[$confirmChange][1] = g2ml_timedJobsText('timed_jobs.confirm_deletion_on_live_text', 'Report-only is switched off, so account erasure will really erase. From the next timer call while timed jobs are on, every erasure request that has waited its {days}-day waiting period is carried out: the person\'s details are removed for good. This cannot be undone.', ['days' => (string) $graceDays]);
    }
}

// Whether switching the clean-up on would remove information or delete old
// records, which needs its own tick (checked again when the form arrives).
$confirmRemoves = ($confirmChange === 'retention_on' && g2ml_timedJobsCleanUpRemoves());

// What the clean-up would do to activity records, shown only when confirming it.
$cleanUpEffect = '';

// Only the confirmation of switching it on says this.
if ($confirmChange === 'retention_on')
{
    // Nothing is removed by age (the default, D-065).
    $cleanUpEffect = g2ml_timedJobsText('timed_jobs.confirm_retention_on_keeps_text', 'As the periods are set now, nothing is removed from activity records because of their age: records of clicks, sign-ups, sign-ins and the rest keep their IP address and browser details.');

    // An activity-record period is set, so something is removed from them.
    if (g2ml_timedJobsActivityCleanUpRemoves())
    {
        // The warning, with both numbers.
        $cleanUpEffect = g2ml_timedJobsText('timed_jobs.confirm_retention_on_removes_text', 'As the periods are set now, it also takes information out of activity records, and this cannot be undone. Days before IP addresses and browser details are removed: {ip_days}. Days before whole records are deleted: {purge_days}. 0 means never.', [
            'ip_days'    => (string) g2ml_cronClampInt(getSetting('retention.activity_log_anonymise_days', 0), 0, 3650, 0),
            'purge_days' => (string) g2ml_cronClampInt(getSetting('retention.activity_log_purge_days', 0), 0, 3650, 0),
        ]);
    }

    // Anything removed or deleted for good.
    if ($confirmRemoves)
    {
        // A red button, as for other changes that cannot be undone.
        $confirmTexts['retention_on'][3] = 'btn-danger';
    }
}

// Stray export files go even while the clean-up is off (#366, #371).
$strayExportText = g2ml_timedJobsText('timed_jobs.stray_export_files', 'Half-written data download files, and download files that no request points to, are removed once they are {hours} hours old, even with the clean-up off. This happens on timer calls and now and then on ordinary page visits.', ['hours' => (string) G2ML_RETENTION_STRAY_EXPORT_HOURS]);

// What switching the clean-up on or off means for the periods of #346 and #352.
$cleanUpDeletes = '';

// Switching it on starts deleting old records.
if ($confirmChange === 'retention_on')
{
    // The three periods, read as the job reads them.
    $cleanUpDeletes = g2ml_timedJobsText('timed_jobs.confirm_retention_on_deletes_text', 'It also deletes old records for good. Days fault records are kept: {error_days}. Days unaccepted invitations are kept after expiry: {invitation_days}. Years cookie choice records are kept: {consent_years}. 0 means never.', [
        'error_days'      => (string) g2ml_retentionPeriod(getSetting('retention.error_log_days', 0), G2ML_RETENTION_MAX_DAYS), // Fault records.
        'invitation_days' => (string) g2ml_retentionPeriod(getSetting('retention.dead_invitation_days', 0), G2ML_RETENTION_MAX_DAYS), // Invitations.
        'consent_years'   => (string) g2ml_retentionPeriod(getSetting('retention.consent_record_years', 0), G2ML_RETENTION_MAX_YEARS), // Cookie choices.
    ]);

    // And the saved contact messages (#352), added as its own sentence.
    $cleanUpDeletes .= ' ' . g2ml_timedJobsText('timed_jobs.confirm_retention_on_contact_text', 'Months saved contact form messages are kept: {contact_months}. 0 means never.', [
        'contact_months' => (string) g2ml_retentionPeriod(getSetting('retention.contact_message_months', 0), G2ML_RETENTION_MAX_MONTHS), // Messages.
    ]);
}
// Switching it off stops those deletions.
elseif ($confirmChange === 'retention_off')
{
    // Say that they stop too.
    $cleanUpDeletes = g2ml_timedJobsText('timed_jobs.confirm_retention_off_keeps_text', 'Old fault records, unaccepted invitations and cookie choice records are no longer deleted either.');
    // The same for saved contact messages (#352).
    $cleanUpDeletes .= ' ' . g2ml_timedJobsText('timed_jobs.confirm_retention_off_contact_text', 'Old saved contact form messages are no longer deleted either.');
    // What still goes (#371).
    $cleanUpDeletes .= ' ' . $strayExportText;
}

// The current mode, shown on the confirmation of any change to the main switch
// or to account erasure.
$confirmNow = '';

if (in_array($confirmChange, ['jobs_on', 'jobs_off', 'deletion_on', 'deletion_off', 'deletion_live', 'deletion_dry_run'], true)
    || ($confirmChange === 'token_create' && ($confirmErases || $confirmReplaceOnly))) // A token that restarts real erasure shows the mode too.
{
    // Start from the "off" and "report-only" words, then change each one that is not true.
    $jobsStateText     = g2ml_timedJobsText('timed_jobs.state_off', 'Off');
    $deletionStateText = g2ml_timedJobsText('timed_jobs.state_off', 'Off');
    $modeText          = g2ml_timedJobsText('timed_jobs.state_dry_run', 'Report-only');

    // Timed jobs are on.
    if ($jobsOn)
    {
        $jobsStateText = g2ml_timedJobsText('timed_jobs.state_on', 'On');
    }

    // Account erasure is on.
    if ($deletionEnabled)
    {
        $deletionStateText = g2ml_timedJobsText('timed_jobs.state_on', 'On');
    }

    // Account erasure really erases, rather than only reporting.
    if ($deletionLive)
    {
        $modeText = g2ml_timedJobsText('timed_jobs.state_live', 'Really erases');
    }

    // The sentence that gives all three.
    $confirmNow = g2ml_timedJobsText('timed_jobs.confirm_now', 'Now: timed jobs: {jobs}. Account erasure: {erasure}. Erasure mode: {mode}.', [
        'jobs'    => $jobsStateText,
        'erasure' => $deletionStateText,
        'mode'    => $modeText,
    ]);
}

// Whether changing the recorded account needs the tick box.
$actorNeedsTick = g2ml_timedJobsAllowsRealErasure('actor_change', $deletionEnabled, $deletionLive, $jobsOn);

// The address each method calls. Only the live address runs jobs (#158).
$jobsAddress = G2ML_TIMED_JOBS_ADDRESS . '?job=all&via=';
$cancelLink  = '/staff/timed-jobs';
?>

<section class="py-4" aria-labelledby="timed-jobs-heading">
    <div class="container">
        <h1 id="timed-jobs-heading" class="h2 mb-2">
            <i class="fas fa-clock me-2" aria-hidden="true"></i><?php echo g2ml_sanitiseOutput($pageTitle); // The page's heading. ?>
        </h1>
        <p class="text-body-secondary mb-4"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.intro', 'Staff only. Account erasure and the clean-up of old records run when a timer visits a secret address with the right token. This page shows whether that is happening, and sets it up.')); ?></p>

        <?php /* Show the success message only when there is one. */ if ($actionSuccess !== '') { ?>
        <div class="alert alert-success" role="status"><?php echo g2ml_sanitiseOutput($actionSuccess); ?></div>
        <?php } ?>
        <?php if ($actionWarning !== '') { ?>
        <div class="alert alert-warning" role="alert"><?php echo g2ml_sanitiseOutput($actionWarning); ?></div>
        <?php } ?>
        <?php if ($actionError !== '') { ?>
        <div class="alert alert-danger" role="alert"><?php echo g2ml_sanitiseOutput($actionError); ?></div>
        <?php } ?>

        <?php /* A new token is shown once, only when one was just made. */ if ($newToken !== null) { ?>
        <div class="card border-success shadow-sm mb-4">
            <div class="card-body">
                <h2 class="h4"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.new_token_heading', 'Your new token')); ?></h2>
                <label for="timed-jobs-new-token" class="form-label"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.new_token_label', 'Token')); ?></label>
                <input type="text" class="form-control font-monospace mb-2" id="timed-jobs-new-token" readonly="readonly"
                       autocomplete="off" spellcheck="false" aria-describedby="timed-jobs-new-token-help"
                       value="<?php echo g2ml_sanitiseOutput($newToken); ?>">
                <div id="timed-jobs-new-token-help" class="form-text"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.new_token_help', 'Copy it now and give it to the timer, following the steps for your method below. It is shown only this once: only a form of it that cannot be turned back into the token is kept. The old token, if there was one, has stopped working.')); ?></div>
            </div>
        </div>
        <?php } ?>

        <?php if ($confirmChange !== '') { ?>
        <div class="card border-warning shadow-sm mb-4" id="confirm">
            <div class="card-body">
                <h2 class="h4"><?php echo g2ml_sanitiseOutput($confirmTexts[$confirmChange][0]); ?></h2>
                <?php if ($confirmNow !== '') { ?>
                <p class="fw-semibold"><?php echo g2ml_sanitiseOutput($confirmNow); ?></p>
                <?php } ?>
                <p><?php echo g2ml_sanitiseOutput($confirmTexts[$confirmChange][1]); ?></p>
                <?php if ($cleanUpEffect !== '') { // What switching the clean-up on does to activity records. ?>
                <div class="alert alert-warning" role="note" id="timed-jobs-cleanup-warning"><?php echo g2ml_sanitiseOutput($cleanUpEffect); // Chosen above. ?></div>
                <?php } // End of the clean-up warning. ?>
                <?php if ($cleanUpDeletes !== '') { // The three periods of #346. ?>
                <div class="alert alert-warning" role="note" id="timed-jobs-cleanup-deletes"><?php echo g2ml_sanitiseOutput($cleanUpDeletes); // Chosen above. ?></div>
                <?php } // End of the #346 note. ?>
                <?php if ($confirmErases && $confirmChange === 'token_create') { // A new token restarts real erasure. ?>
                <div class="alert alert-danger" role="alert"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.confirm_token_create_live_text', 'Timed jobs and account erasure are on and really erase. A timer that is given the new token will really erase accounts: every erasure request that has waited its {days}-day waiting period is carried out, and this cannot be undone.', ['days' => (string) $graceDays])); // The warning. ?></div>
                <?php } // End of the new-token warning. ?>
                <?php if ($confirmReplaceOnly) { // Replacing while nobody can be erased. ?>
                <div class="alert alert-info" role="note"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.confirm_token_replace_idle_text', 'The account recorded as carrying out erasures is missing or not active, so no account is being erased, and a new token does not change that. Recording an active account further down this page starts real erasure again, and asks you to confirm it.')); // Why no tick is asked. ?></div>
                <?php } // End of the replacement note. ?>
                <?php if ($confirmErases && $confirmChange === 'jobs_on') { ?>
                <div class="alert alert-danger" role="alert"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.confirm_jobs_on_live_text', 'Account erasure is on and really erases. From the next timer call, every erasure request that has waited its {days}-day waiting period is carried out: the person\'s details are removed for good. This cannot be undone.', ['days' => (string) $graceDays])); ?></div>
                <?php } ?>
                <form action="/staff/timed-jobs" method="POST">
                    <?php echo g2ml_csrfField('timed_jobs_change_' . $confirmChange); ?>
                    <input type="hidden" name="action" value="change">
                    <input type="hidden" name="change" value="<?php echo g2ml_sanitiseOutput($confirmChange); ?>">
                    <?php if ($confirmErases) { ?>
                    <?php if (!g2ml_timedJobsActorUsable($actor)) { // No active account recorded. ?>
                    <div class="alert alert-danger" role="alert"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.error_actor_missing', 'First set an active account as the one recorded as carrying out erasures, further down this page.')); ?></div>
                    <?php } ?>
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="understood" value="1" id="timed-jobs-understood" required="required">
                        <label class="form-check-label" for="timed-jobs-understood"><?php echo g2ml_sanitiseOutput($understoodLabel); // Fits the current switches. ?></label>
                    </div>
                    <?php } ?>
                    <?php if ($confirmRemoves) { // The clean-up would remove information. ?>
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="understood" value="1" id="timed-jobs-cleanup-understood" aria-describedby="timed-jobs-cleanup-warning timed-jobs-cleanup-deletes" required="required">
                        <label class="form-check-label" for="timed-jobs-cleanup-understood"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.confirm_cleanup_check', 'I understand that this removes information or deletes old records for good, and that any data moved from the old system has been checked.')); // The tick's words. ?></label>
                    </div>
                    <?php } // End of the clean-up tick box. ?>
                    <div class="d-flex flex-wrap gap-2">
                        <button type="submit" class="btn <?php echo g2ml_sanitiseOutput($confirmTexts[$confirmChange][3]); ?>"><?php echo g2ml_sanitiseOutput($confirmTexts[$confirmChange][2]); ?></button>
                        <a class="btn btn-outline-secondary" href="<?php echo g2ml_sanitiseOutput($cancelLink); ?>"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.cancel', 'Cancel')); ?></a>
                    </div>
                </form>
            </div>
        </div>
        <?php } ?>

        <?php if (count($pendingShortened) > 0) { // Shorter deletion periods wait for a confirmation. ?>
        <div class="card border-warning shadow-sm mb-4" id="confirm-periods">
            <div class="card-body">
                <h2 class="h4"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.confirm_periods_heading', 'Delete old records sooner?')); // The question. ?></h2>
                <div id="timed-jobs-periods-warning" class="alert alert-danger" role="note">
                    <p><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.confirm_periods_text', 'The clean-up of old records is on. These shorter periods make it delete more records from its next run, and what is deleted cannot be brought back. 0 means never.')); // The warning. ?></p>
                    <ul class="mb-0">
                        <?php foreach ($pendingShortened as $shortID => $shortChange) { // Each shorter period. ?>
                        <li><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.confirm_periods_change', '{label}: now {from}, new {to}.', [
                            'label' => g2ml_timedJobsText(G2ML_TIMED_JOBS_PERIODS[$shortID]['labelKey'], G2ML_TIMED_JOBS_PERIODS[$shortID]['label']), // Which period.
                            'from'  => (string) $shortChange['from'], // The period now.
                            'to'    => (string) $shortChange['to'], // The period asked for.
                        ])); // Printed escaped. ?></li>
                        <?php } // End of the list. ?>
                    </ul>
                </div>
                <form action="/staff/timed-jobs" method="POST">
                    <?php echo g2ml_csrfField('timed_jobs_periods_confirm'); // This form's own token. ?>
                    <input type="hidden" name="action" value="periods_confirm">
                    <?php foreach ($pendingPeriods as $pendingID => $pendingValue) { // Send every value again. ?>
                    <input type="hidden" name="period[<?php echo g2ml_sanitiseOutput($pendingID); // The setting. ?>]" value="<?php echo (int) $pendingValue; // Its value. ?>">
                    <?php } // End of the values. ?>
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="understood" value="1" id="timed-jobs-periods-understood" aria-describedby="timed-jobs-periods-warning" required="required">
                        <label class="form-check-label" for="timed-jobs-periods-understood"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.confirm_periods_check', 'I understand that this deletes old records for good, and that any data moved from the old system has been checked.')); // The tick's words. ?></label>
                    </div>
                    <div class="d-flex flex-wrap gap-2">
                        <button type="submit" class="btn btn-danger"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.confirm_periods_button', 'Yes, save the shorter periods')); // The button. ?></button>
                        <a class="btn btn-outline-secondary" href="<?php echo g2ml_sanitiseOutput($cancelLink); // Back to the page. ?>"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.cancel', 'Cancel')); // Cancel. ?></a>
                    </div>
                </form>
            </div>
        </div>
        <?php } // End of the periods confirmation. ?>

        <?php /* A copy that is not the live one says it can only be looked at. */ if (!$isLiveCopy) { ?>
        <div class="alert alert-info" role="note"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.not_live_copy', 'This is not the live copy of the site, so timed jobs never run from here. The copies share one database, so this page can only be looked at here: make changes on the live site.')); ?></div>
        <?php } ?>

        <?php // ================================================================ ?>
        <?php // 📊 Are the jobs running? ?>
        <?php // ================================================================ ?>
        <section class="card shadow-sm mb-4" aria-labelledby="timed-jobs-status-heading">
            <div class="card-body">
                <h2 id="timed-jobs-status-heading" class="h4"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.status_heading', 'Are the jobs running?')); ?></h2>

                <?php /* Say so when the record of runs cannot be read. */ if (!$runsReadable) { ?>
                <div class="alert alert-danger" role="alert"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.runs_unreadable', 'The record of runs cannot be read. Apply migration 051 (web/_sql/migrations/051_scheduled_job_runs.sql) to the database.')); ?></div>
                <?php } ?>

                <?php foreach ($actorWarnings as $actorWarningText) { // Trouble with the recorded account. ?>
                <div class="alert alert-danger" role="alert"><?php echo g2ml_sanitiseOutput($actorWarningText); // Chosen above. ?></div>
                <?php } // End of the account warnings. ?>

                <?php /* The health note: one case for each state. */ if ($health === 'off') { ?>
                <div class="alert alert-secondary" role="status"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.health_off', 'Timed jobs are switched off. Every timer call is answered "not found", so nothing runs.')); ?></div>
                <?php } elseif ($health === 'never') { ?>
                <div class="alert alert-warning" role="status"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.health_never', 'Timed jobs are switched on, but no run has been recorded yet. Check the timer, following the steps for your method below.')); ?></div>
                <?php } elseif ($health === 'stale') { ?>
                <div class="alert alert-warning" role="status"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.health_stale', 'No run has been recorded for more than {hours} hours. The timer may have stopped: check it, and the token it sends.', ['hours' => (string) $warningHours])); ?></div>
                <?php } elseif ($health === 'error') { ?>
                <div class="alert alert-warning" role="status"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.health_error', 'The last run reported a problem. Open its counts below. If they mention actor_not_configured, set the account recorded as carrying out erasures.')); ?></div>
                <?php } else { ?>
                <div class="alert alert-success" role="status"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.health_ok', 'Running: a run has been recorded in the last {hours} hours.', ['hours' => (string) $warningHours])); ?></div>
                <?php } ?>

                <?php /* Say so when no method has been chosen yet. */ if ($chosenMethod === '') { ?>
                <p><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.no_method', 'No method has been chosen yet. Choose one below.')); ?></p>
                <?php } elseif ($lastRunSource !== '' && $lastRunSource !== 'unspecified' && $lastRunSource !== $chosenMethod) { ?>
                <div class="alert alert-warning" role="status"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.other_source', 'The last run was started by: {source}. The method chosen here is: {method}. If you have changed methods, switch the old timer off too, or two timers keep calling.', ['source' => $sourceLabels[$lastRunSource], 'method' => $methodLabels[$chosenMethod]])); ?></div>
                <?php } ?>

                <?php /* Say so when no run has been recorded. */ if (count($runs) === 0) { ?>
                <p class="mb-0"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.no_runs', 'No run has been recorded in the last 180 days.')); ?></p>
                <?php } else { ?>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <caption><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.runs_caption_zone', 'The last runs, newest first. Start times are in your time zone: {zone}. Anything dated inside the counts is in UTC.', ['zone' => g2ml_userZoneName()])); ?></caption>
                        <thead>
                            <tr>
                                <th scope="col"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.runs_started', 'Started')); ?></th>
                                <th scope="col"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.runs_source', 'Started by')); ?></th>
                                <th scope="col"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.runs_job', 'Jobs')); ?></th>
                                <th scope="col"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.runs_result', 'Result')); ?></th>
                                <th scope="col"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.runs_counts', 'Counts')); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($runs as $run) { ?>
                            <?php
                            $runSource = (string) $run['triggerSource']; // What started the run.

                            // A source with no words of its own is shown as "not stated".
                            if (!isset($sourceLabels[$runSource]))
                            {
                                $runSource = 'unspecified';
                            }

                            $runResult = (string) $run['runResult']; // How the run ended.

                            // A result with no words of its own is shown as a problem.
                            if (!isset($resultLabels[$runResult]))
                            {
                                $runResult = 'error';
                            }

                            $runJob = (string) $run['jobName']; // Which job the run did.

                            // A known job shows its words; any other shows its stored name.
                            if (isset($jobLabels[$runJob]))
                            {
                                $runJobText = $jobLabels[$runJob];
                            }
                            else
                            {
                                $runJobText = $runJob;
                            }

                            $runCounts = ''; // No counts unless the summary decodes to a list.
                            $decodedSummary = json_decode((string) $run['summary'], true); // The run's own summary of what it did.

                            // Show the counts, laid out for reading, when the summary was readable.
                            if (is_array($decodedSummary))
                            {
                                $runCounts = (string) json_encode($decodedSummary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                            }
                            ?>
                            <tr>
                                <td class="text-nowrap"><?php echo g2ml_sanitiseOutput(g2ml_userDateTime((string) $run['startedAt'])); // In the person's time zone (#353). ?></td>
                                <td><?php echo g2ml_sanitiseOutput($sourceLabels[$runSource]); ?></td>
                                <td><?php echo g2ml_sanitiseOutput($runJobText); ?></td>
                                <td><span class="badge <?php echo $resultLabels[$runResult][0]; ?> text-wrap"><?php echo g2ml_sanitiseOutput($resultLabels[$runResult][1]); ?></span></td>
                                <td>
                                    <?php if ($runCounts !== '') { ?>
                                    <details>
                                        <summary><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.runs_counts_show', 'Show counts')); ?></summary>
                                        <pre class="small mb-0"><?php echo g2ml_sanitiseOutput($runCounts); ?></pre>
                                    </details>
                                    <?php } ?>
                                </td>
                            </tr>
                            <?php } ?>
                        </tbody>
                    </table>
                </div>
                <?php } ?>
            </div>
        </section>

        <?php // ================================================================ ?>
        <?php // 🧭 What starts the jobs (D-008) ?>
        <?php // ================================================================ ?>
        <section class="card shadow-sm mb-4" aria-labelledby="timed-jobs-method-heading">
            <div class="card-body">
                <h2 id="timed-jobs-method-heading" class="h4"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.method_heading', 'What starts the jobs')); ?></h2>
                <form action="/staff/timed-jobs" method="POST" class="mb-4">
                    <?php echo g2ml_csrfField('timed_jobs_method'); ?>
                    <input type="hidden" name="action" value="method">
                    <fieldset class="mb-3">
                        <legend class="h6"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.method_legend', 'Choose one. Set up only that one, so the jobs are not started twice.')); ?></legend>
                        <?php foreach (G2ML_TIMED_JOBS_METHODS as $method) { ?>
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="radio" name="method" id="timed-jobs-method-<?php echo $method; ?>" value="<?php echo $method; ?>"<?php echo $disabledAttribute; // Not usable on a test copy. ?>
                                   aria-describedby="timed-jobs-method-<?php echo $method; ?>-help"<?php if ($chosenMethod === $method) { echo ' checked="checked"'; } ?> required="required">
                            <label class="form-check-label" for="timed-jobs-method-<?php echo $method; ?>"><?php echo g2ml_sanitiseOutput($methodLabels[$method]); ?></label>
                            <div id="timed-jobs-method-<?php echo $method; ?>-help" class="form-text mt-0"><?php echo g2ml_sanitiseOutput($methodDescriptions[$method]); ?></div>
                        </div>
                        <?php } ?>
                    </fieldset>
                    <?php if ($isLiveCopy) { // No save button on a test copy. ?>
                    <button type="submit" class="btn btn-primary"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.method_save', 'Save the method')); ?></button>
                    <?php } // End of the live-copy button. ?>
                </form>

                <h3 class="h5"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.steps_heading', 'Steps for each method')); // The heading of the steps. ?></h3>
                <p><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.steps_intro', 'Each one visits the same address once an hour and sends the token in a request header named {header}. Wherever a step says YOUR-TOKEN, put the token from the "Secret token" part of this page.', ['header' => G2ML_TIMED_JOBS_TOKEN_HEADER])); ?></p>

                <?php // DreamHost Panel timer ?>
                <details class="mb-3"<?php if ($chosenMethod === 'dreamhost') { echo ' open="open"'; } ?>>
                    <summary class="fw-semibold"><?php echo g2ml_sanitiseOutput($methodLabels['dreamhost']); ?></summary>
                    <ol class="mt-2">
                        <li><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.dreamhost_step1', 'In the DreamHost panel, check that there is a shell user (a login that may use SSH) on the server that hosts this site. The timer runs as that user.')); ?></li>
                        <li><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.dreamhost_step2', 'Sign in as that user over SSH or SFTP and make a file called .g2ml-cron-header in its home folder, holding exactly this one line:')); ?>
                            <pre class="mt-1"><code><?php echo g2ml_sanitiseOutput(G2ML_TIMED_JOBS_TOKEN_HEADER . ': YOUR-TOKEN'); ?></code></pre></li>
                        <li><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.dreamhost_step3', 'Let only that user read the file. Over SSH, run:')); ?>
                            <pre class="mt-1"><code>chmod 600 ~/.g2ml-cron-header</code></pre></li>
                        <li><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.dreamhost_step4', 'In the DreamHost panel, open Cron Jobs (search the panel for "Cron Jobs" if you cannot find it) and add a new cron job. Choose that shell user and give the job a name, such as Go2My.Link timed jobs.')); ?></li>
                        <li><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.dreamhost_step5', 'Put this in the command box, exactly as it is:')); ?>
                            <pre class="mt-1"><code><?php echo g2ml_sanitiseOutput('curl -fsS --max-time 120 -H @"$HOME/.g2ml-cron-header" "' . $jobsAddress . 'dreamhost" > /dev/null'); ?></code></pre></li>
                        <li><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.dreamhost_step6', 'Choose to run it every hour. Tick "use locking" if the panel offers it, so two runs never overlap. To be e-mailed when a run fails, give an e-mail address: only failures print anything. Save.')); ?></li>
                        <li><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.dreamhost_step7', 'Within the hour, reload this page. The newest run should say "Started by: DreamHost Panel timer".')); ?></li>
                    </ol>
                    <p class="small text-body-secondary"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.dreamhost_why_file', 'Why a file: the token then never appears in the panel\'s list of cron jobs, or to other programs on the server while the job runs.')); ?></p>
                </details>

                <?php // GitHub scheduled task ?>
                <details class="mb-3"<?php if ($chosenMethod === 'github') { echo ' open="open"'; } ?>>
                    <summary class="fw-semibold"><?php echo g2ml_sanitiseOutput($methodLabels['github']); ?></summary>
                    <ol class="mt-2">
                        <li><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.github_step1', 'On GitHub, open the repository\'s Settings, then Environments, and make a new environment named exactly:')); ?>
                            <pre class="mt-1"><code>timed-jobs</code></pre></li>
                        <li><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.github_step2', 'In that environment\'s deployment branches, choose selected branches only and add main, so that only the main branch can use the token.')); ?></li>
                        <li><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.github_step3', 'Still in that environment, add an environment secret. Its name is below; its value is your token.')); ?>
                            <pre class="mt-1"><code>G2ML_CRON_TOKEN</code></pre></li>
                        <li><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.github_step4', 'Open Settings, then Secrets and variables, then Actions, then the Variables tab, and add a repository variable with the name and value below. Without it, the scheduled task does nothing.')); ?>
                            <pre class="mt-1"><code>G2ML_TIMED_JOBS_METHOD = github</code></pre></li>
                        <li><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.github_step5', 'The task is the workflow file .github/workflows/timed-jobs.yml. GitHub runs it at 17 minutes past each hour, but only once that file is on the main branch, and it can start some minutes late.')); ?></li>
                        <li><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.github_step6', 'To try it at once, open Actions, choose "Timed jobs", then "Run workflow". Then reload this page: the newest run should say "Started by: GitHub scheduled task".')); ?></li>
                        <li><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.github_step7', 'If you later choose another method, delete the G2ML_TIMED_JOBS_METHOD variable or change its value, so that GitHub stops calling.')); ?></li>
                        <li><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.github_step8', 'GitHub switches off scheduled workflows in a public repository after 60 days with no repository activity. Account erasure could then stop without anyone being told. At least every few weeks, check that this page lists recent runs. If it does not, open Actions on GitHub, choose "Timed jobs" and, if GitHub says the workflow is switched off, switch it on again.')); ?></li>
                    </ol>
                </details>

                <?php // Outside web timer ?>
                <details class="mb-0"<?php if ($chosenMethod === 'webcron') { echo ' open="open"'; } ?>>
                    <summary class="fw-semibold"><?php echo g2ml_sanitiseOutput($methodLabels['webcron']); ?></summary>
                    <ol class="mt-2">
                        <li><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.webcron_step1', 'Choose a web timer service that can send a request header of its own, for example cron-job.org, and make an account.')); ?></li>
                        <li><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.webcron_step2', 'Make a new job that visits this address:')); ?>
                            <pre class="mt-1"><code><?php echo g2ml_sanitiseOutput($jobsAddress . 'webcron'); ?></code></pre></li>
                        <li><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.webcron_step3', 'Set it to run every hour.')); ?></li>
                        <li><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.webcron_step4', 'In the job\'s advanced or header settings, add a header. Its name is below; its value is your token.')); ?>
                            <pre class="mt-1"><code><?php echo g2ml_sanitiseOutput(G2ML_TIMED_JOBS_TOKEN_HEADER); ?></code></pre></li>
                        <li><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.webcron_step5', 'Switch on its e-mails about failed runs, if it has them, and save.')); ?></li>
                        <li><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.webcron_step6', 'Within the hour, reload this page. The newest run should say "Started by: Outside web timer".')); ?></li>
                    </ol>
                    <p class="small text-body-secondary mb-0"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.webcron_no_headers', 'If a service cannot send headers, it can send the token as a form field named token in a POST request instead. As a last resort, add &token=YOUR-TOKEN to the end of the address. That works, but the token is then written into the web server\'s access log and the service\'s own records, so prefer a header.')); ?></p>
                </details>
            </div>
        </section>

        <?php // ================================================================ ?>
        <?php // 🔑 The secret token ?>
        <?php // ================================================================ ?>
        <section class="card shadow-sm mb-4" aria-labelledby="timed-jobs-token-heading">
            <div class="card-body">
                <h2 id="timed-jobs-token-heading" class="h4"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.token_heading', 'Secret token')); ?></h2>
                <?php if ($tokenState === 'none') { ?>
                <p><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.token_none', 'There is no token, so every timer call is refused.')); ?></p>
                <?php } elseif ($tokenState === 'legacy') { ?>
                <p><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.token_legacy', 'A token set by hand in the database, the older way, is in use. Make a new token here to replace it: the new one is stored more safely, and the old one stops working.')); ?></p>
                <?php } elseif (is_string($tokenCreatedAt) && $tokenCreatedAt !== '') { ?>
                <p><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.token_screen_dated_zone', 'A token is in place, made on {date}. Only a form of it that cannot be turned back into the token is kept, so it cannot be shown again.', ['date' => g2ml_userDateTime($tokenCreatedAt)])); ?></p>
                <?php } else { ?>
                <p><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.token_screen', 'A token is in place. Only a form of it that cannot be turned back into the token is kept, so it cannot be shown again.')); ?></p>
                <?php } ?>
                <?php if ($isLiveCopy) { // No token buttons on a test copy. ?>
                <div class="d-flex flex-wrap gap-2">
                    <a class="btn btn-outline-primary" href="/staff/timed-jobs?confirm=token_create#confirm"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.token_create_button', 'Make a new token')); ?></a>
                    <?php if ($tokenState !== 'none') { ?>
                    <a class="btn btn-outline-danger" href="/staff/timed-jobs?confirm=token_remove#confirm"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.token_remove_button', 'Remove the token')); ?></a>
                    <?php } ?>
                </div>
                <?php } // End of the token buttons. ?>
            </div>
        </section>

        <?php // ================================================================ ?>
        <?php // 🎚️ Job switches ?>
        <?php // ================================================================ ?>
        <section class="card shadow-sm mb-4" aria-labelledby="timed-jobs-switches-heading">
            <div class="card-body">
                <h2 id="timed-jobs-switches-heading" class="h4"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.switches_heading', 'Switches')); ?></h2>
                <p><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.switches_intro', 'Everything starts switched off. Each switch asks you to confirm it first. The account below is saved at once.')); ?></p>

                <?php
                // The words "On" and "Off", used by every switch below.
                $onText  = g2ml_timedJobsText('timed_jobs.state_on', 'On');
                $offText = g2ml_timedJobsText('timed_jobs.state_off', 'Off');

                $switchRows = [
                    [
                        'id'      => 'jobs',
                        'heading' => g2ml_timedJobsText('timed_jobs.switch_jobs_heading', 'Timed jobs (the secret address)'),
                        'help'    => g2ml_timedJobsText('timed_jobs.switch_jobs_help', 'The main switch. While it is off, every call to the address is answered "not found" and no job runs from a timer.'),
                        'on'      => $jobsOn,
                    ],
                    [
                        'id'      => 'retention',
                        'heading' => g2ml_timedJobsText('timed_jobs.switch_retention_heading', 'Clean-up of old records'),
                        'help'    => g2ml_timedJobsText('timed_jobs.switch_retention_help', 'Removes expired data downloads and old sign-in sessions. Activity records are not changed because of their age unless a number of days has been set for that; none is set to start with. Form attempt records are removed after a day whatever this says.')
                            // Stray export files go too (#371).
                            . ' ' . $strayExportText,
                        'on'      => $retentionOn,
                        // A second sentence, added by #346.
                        // The #346 sentence first.
                        'more'    => g2ml_timedJobsText('timed_jobs.switch_retention_more', 'It also deletes old fault records, unaccepted invitations and cookie choice records, after the periods set further down this page.')
                            // And saved contact messages (#352).
                            . ' ' . g2ml_timedJobsText('timed_jobs.switch_retention_contact', 'It also deletes old saved contact form messages, after the period set there.'),
                    ],
                    [
                        'id'      => 'deletion',
                        'heading' => g2ml_timedJobsText('timed_jobs.switch_deletion_heading', 'Account erasure'),
                        'help'    => g2ml_timedJobsText('timed_jobs.switch_deletion_help', 'Carries out erasure requests once their {days}-day waiting period is over. Report-only records which requests it would carry out, in the activity log, and changes nothing.', ['days' => (string) $graceDays]),
                        'on'      => $deletionEnabled,
                    ],
                ];
                ?>

                <?php foreach ($switchRows as $switchRow) { ?>
                <?php
                if ($switchRow['on'])
                {
                    $stateClass  = 'bg-success';
                    $stateText   = $onText;
                    $switchTo    = $switchRow['id'] . '_off';
                    $buttonClass = 'btn-outline-danger';
                    $buttonText  = g2ml_timedJobsText('timed_jobs.button_switch_off', 'Switch off');
                }
                else
                {
                    $stateClass  = 'bg-secondary';
                    $stateText   = $offText;
                    $switchTo    = $switchRow['id'] . '_on';
                    $buttonClass = 'btn-outline-primary';
                    $buttonText  = g2ml_timedJobsText('timed_jobs.button_switch_on', 'Switch on');
                }
                ?>
                <div class="border-top pt-3 mt-3">
                    <h3 class="h6 mb-1"><?php echo g2ml_sanitiseOutput($switchRow['heading']); ?>
                        <span class="badge <?php echo $stateClass; ?> ms-2"><?php echo g2ml_sanitiseOutput($stateText); ?></span>
                        <?php if ($switchRow['id'] === 'deletion' && $switchRow['on'] && $deletionLive) { ?>
                        <span class="badge bg-danger ms-1"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.state_live', 'Really erases')); ?></span>
                        <?php } elseif ($switchRow['id'] === 'deletion' && $switchRow['on']) { ?>
                        <span class="badge bg-info text-dark ms-1"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.state_dry_run', 'Report-only')); ?></span>
                        <?php } ?>
                    </h3>
                    <p class="small text-body-secondary mb-2"><?php echo g2ml_sanitiseOutput($switchRow['help']); ?></p>
                    <?php if (isset($switchRow['more'])) { // Only the clean-up has a second sentence. ?>
                    <p class="small text-body-secondary mb-2"><?php echo g2ml_sanitiseOutput($switchRow['more']); // The sentence. ?></p>
                    <?php } // End of the second sentence. ?>
                    <?php if ($isLiveCopy) { // No switch buttons on a test copy. ?>
                    <div class="d-flex flex-wrap gap-2">
                        <a class="btn btn-sm <?php echo $buttonClass; ?>" href="/staff/timed-jobs?confirm=<?php echo $switchTo; ?>#confirm"><?php echo g2ml_sanitiseOutput($buttonText); ?>
                            <span class="visually-hidden"><?php echo g2ml_sanitiseOutput(': ' . $switchRow['heading']); ?></span></a>
                        <?php if ($switchRow['id'] === 'deletion') { ?>
                        <?php if ($deletionLive) { ?>
                        <a class="btn btn-sm btn-outline-primary" href="/staff/timed-jobs?confirm=deletion_dry_run#confirm"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.button_dry_run', 'Go back to report-only')); ?></a>
                        <?php } else { ?>
                        <?php
                        $liveButtonText = g2ml_timedJobsText('timed_jobs.button_live', 'Start really erasing'); // While both switches are on.

                        if ($erasureWaiting) // Nothing would be erased yet.
                        {
                            $liveButtonText = g2ml_timedJobsText('timed_jobs.button_live_waiting', 'Switch report-only off'); // The true wording.
                        }
                        ?>
                        <a class="btn btn-sm btn-outline-danger" href="/staff/timed-jobs?confirm=deletion_live#confirm"><?php echo g2ml_sanitiseOutput($liveButtonText); // Chosen above. ?></a>
                        <?php } ?>
                        <?php } ?>
                    </div>
                    <?php } // End of the switch buttons. ?>
                </div>
                <?php } ?>

                <form action="/staff/timed-jobs" method="POST" class="border-top pt-3 mt-3">
                    <?php echo g2ml_csrfField('timed_jobs_actor'); ?>
                    <input type="hidden" name="action" value="actor">
                    <label for="timed-jobs-actor" class="form-label fw-semibold"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.actor_label', 'E-mail address of the account recorded as carrying out erasures')); ?></label>
                    <input type="email" class="form-control mb-2" id="timed-jobs-actor" name="actor_email" maxlength="255" required="required"
                           value="<?php echo g2ml_sanitiseOutput($keptActorEmail); // Kept after a refused save (#337). ?>"
                           autocomplete="off" spellcheck="false" aria-describedby="timed-jobs-actor-help"<?php echo $disabledAttribute; // Not usable on a test copy. ?>>
                    <div id="timed-jobs-actor-help" class="form-text mb-2"><?php
                    if ($actor !== null && !g2ml_timedJobsActorUsable($actor)) // Recorded, but switched off.
                    {
                        echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.actor_inactive', 'Now: {email}. This account is not active, so real erasure cannot start.', ['email' => $actor['email']])); // Say so.
                    }
                    elseif ($actor !== null)
                    {
                        echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.actor_now', 'Now: {email}.', ['email' => $actor['email']]));
                    }
                    else
                    {
                        echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.actor_none', 'Not set yet, so real erasure cannot start.'));
                    }

                    echo ' ' . g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.actor_help', 'Use a staff account kept for this, not a personal one. It must be an active account.'));
                    ?></div>
                    <?php if ($isLiveCopy && $actorNeedsTick) { // Changing the account now needs the tick. ?>
                    <div class="alert alert-danger" role="note" id="timed-jobs-actor-warning"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.confirm_actor_live_text', 'Timed jobs and account erasure are on and really erase. Once you save an active account here, the next timer call really erases every erasure request that has waited its {days}-day waiting period, and records it against that account. This cannot be undone.', ['days' => (string) $graceDays])); // The warning. ?></div>
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="understood" value="1" id="timed-jobs-actor-understood" aria-describedby="timed-jobs-actor-warning" required="required">
                        <label class="form-check-label" for="timed-jobs-actor-understood"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.confirm_deletion_live_check', 'I understand that this erases accounts for good.')); // The same words as the switches. ?></label>
                    </div>
                    <?php } // End of the tick box. ?>
                    <?php if ($isLiveCopy) { // No save button on a test copy. ?>
                    <button type="submit" class="btn btn-sm btn-primary"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.actor_save', 'Save the account')); ?></button>
                    <?php } // End of the live-copy button. ?>
                </form>
            </div>
        </section>

        <?php // ================================================================ ?>
        <?php // ⏳ Periods ?>
        <?php // ================================================================ ?>
        <?php if (count($periods) > 0) { ?>
        <section class="card shadow-sm mb-4" aria-labelledby="timed-jobs-periods-heading">
            <div class="card-body">
                <h2 id="timed-jobs-periods-heading" class="h4"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.periods_heading', 'Periods')); ?></h2>
                <form action="/staff/timed-jobs" method="POST">
                    <?php echo g2ml_csrfField('timed_jobs_periods'); ?>
                    <input type="hidden" name="action" value="periods">
                    <?php foreach ($periods as $periodID => $period) { ?>
                    <?php $periodFieldID = 'timed-jobs-period-' . str_replace(['.', '_'], '-', $periodID); ?>
                    <div class="mb-3">
                        <label for="<?php echo g2ml_sanitiseOutput($periodFieldID); ?>" class="form-label"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText($period['labelKey'], $period['label'])); ?></label>
                        <input type="number" class="form-control" style="max-width: 10rem;" id="<?php echo g2ml_sanitiseOutput($periodFieldID); ?>"
                               name="period[<?php echo g2ml_sanitiseOutput($periodID); ?>]" min="<?php echo (int) $period['min']; ?>" max="<?php echo (int) $period['max']; ?>"
                               step="1" required="required" inputmode="numeric" aria-describedby="<?php echo g2ml_sanitiseOutput($periodFieldID); ?>-help"
                               value="<?php if (isset($keptPeriods[$periodID]) && is_string($keptPeriods[$periodID])) { echo g2ml_sanitiseOutput($keptPeriods[$periodID]); } else { echo (int) $period['value']; } // As typed after a refused save, otherwise stored. ?>"<?php echo $disabledAttribute; // Not usable on a test copy. ?>>
                        <div id="<?php echo g2ml_sanitiseOutput($periodFieldID); ?>-help" class="form-text"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText($period['helpKey'], $period['help'])); ?></div>
                    </div>
                    <?php } ?>
                    <?php if ($isLiveCopy) { // No save button on a test copy. ?>
                    <button type="submit" class="btn btn-primary"><?php echo g2ml_sanitiseOutput(g2ml_timedJobsText('timed_jobs.periods_save', 'Save the periods')); ?></button>
                    <?php } // End of the live-copy button. ?>
                </form>
            </div>
        </section>
        <?php } ?>
    </div>
</section>
