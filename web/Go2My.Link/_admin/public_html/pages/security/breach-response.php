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
 * 🚨 Go2My.Link — Admin: Breach Response
 * ============================================================================
 *
 * GlobalAdmin-only page to trigger a mass credential reset in the event
 * of a security breach. Invalidates all passwords, revokes all sessions,
 * optionally rotates ENCRYPTION_SALT, and sends notification emails.
 *
 * On any copy but the live one (or local development) the page can only be
 * looked at: every POST is refused and the form is disabled (D-075).
 *
 * @package    Go2My.Link
 * @subpackage Admin
 * @version    1.0.0
 * @since      Phase 7
 * ============================================================================
 */

// 🔒 Signed in (the dashboard's front controller checks this too)
requireAuth('User');

// 🔒 GlobalAdmin only. Anyone else is refused inside the dashboard's own
// page, with a 403, like the organisation pages. Asking requireAuth() for
// GlobalAdmin would print a bare page with no menu instead (#306).
// The signed-in person's role; an ordinary user when the session holds none.
if (isset($_SESSION['user_role']))
{
    $breachUserRole = $_SESSION['user_role']; // The role held.
}
else
{
    $breachUserRole = 'User'; // None held.
}

// Anyone below GlobalAdmin is refused here.
if (!hasMinimumRole($breachUserRole, 'GlobalAdmin'))
{
    // The signed-in person's number for the log; null when the session holds none.
    if (isset($_SESSION['user_uid']))
    {
        $breachLogUserUID = $_SESSION['user_uid']; // The number held.
    }
    else
    {
        $breachLogUserUID = null; // None held.
    }

    // Record the refused attempt in the activity log.
    logActivity('auth', 'insufficient_role', 403, [
        'userUID' => $breachLogUserUID,
        'logData' => ['required' => 'GlobalAdmin', 'actual' => $breachUserRole],
    ]);

    // The heading of the refusal page, translated when possible.
    if (function_exists('__'))
    {
        $pageTitle = __('access.denied_heading');
    }
    else
    {
        $pageTitle = 'Access Denied';
    }

    // The refusal message, translated when possible.
    if (function_exists('__'))
    {
        $breachDeniedMessage = __('error.403_message');
    }
    else
    {
        $breachDeniedMessage = 'You don\'t have permission to access this page. If you believe this is an error, please contact support.';
    }

    g2ml_renderAccessDenied($breachDeniedMessage); // Show the 403 page inside the dashboard.

    return; // Stop here: nothing below runs for a refused person.
}

// 🛡️ Prevent caching of this sensitive page (salt may be displayed)
header('Cache-Control: no-store, private');
header('Pragma: no-cache');

// ============================================================================
// 📝 Page metadata
// ============================================================================
$pageTitle       = 'Breach Response';
$pageDescription = 'Emergency mass credential reset for security incidents.';
// header.php reads $pageDesc for the page's description (#288).
$pageDesc        = $pageDescription;

// ============================================================================
// 📋 Process form submission
// ============================================================================
$formSuccess = false;
$formError   = '';
$formStats   = null;
// The steps that failed, when the response ran but did not complete.
$formFailedSteps = [];
// Set when the waiting time before a second run was removed.
$formWaitLifted = false;
// Set only once the form token has been checked, so only then is a sent value trusted.
$formTokenAccepted = false;

// Only the live copy, or local development, may run the response (D-075).
$breachAllowed = g2ml_breachResponseAllowed();
// Added to the form's fields on a copy that may not run it.
$breachDisabledAttribute = '';

if (!$breachAllowed) // A test copy, or a copy nothing identifies.
{
    $breachDisabledAttribute = ' disabled="disabled"'; // Shown, but not usable.
}

// The reason typed, put back after a refusal or a sign-in that ran out (D-094).
// The new salt is a secret and is never put back.
$keptBreachReason = ''; // Nothing typed.

// A visit after signing in again: the reason typed when the sign-in ran out
// is put back, once, for the same account (D-094). Nothing runs.
if ($breachAllowed && $_SERVER['REQUEST_METHOD'] === 'GET')
{
    $typedBack = g2ml_formTypedBack(['breach_reason'], ['form_type' => 'breach_response']);

    if ($typedBack !== null) // Put back: say so.
    {
        $keptBreachReason = g2ml_formRefillText($typedBack, 'breach_reason'); // As typed.
        $formError        = g2ml_formRefillNotice(); // Says what happened.
    }
}

// Refused before anything sent is looked at (D-075).
if (!$breachAllowed && $_SERVER['REQUEST_METHOD'] === 'POST')
{
    http_response_code(403); // This copy does not allow it; the message below says why.
}
elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['form_type']) && $_POST['form_type'] === 'breach_response')
{
    // Validate CSRF token
    // Take the security token from the form; an empty one will fail the check below.
    if (isset($_POST['_csrf_token']))
    {
        $csrfToken = $_POST['_csrf_token']; // The token the form carried.
    }
    else
    {
        $csrfToken = ''; // The form carried none.
    }

    // Refuse the run when the token is wrong or missing.
    if (!function_exists('g2ml_validateCSRFToken') || !g2ml_validateCSRFToken($csrfToken, 'breach_response_form'))
    {
        // Put back the reason, if it passes the checks in form_refill.php (D-094).
        $typedBack = g2ml_formTypedBack(['breach_reason'], ['form_type' => 'breach_response']);

        if ($typedBack !== null) // Put back: say so.
        {
            $keptBreachReason = g2ml_formRefillText($typedBack, 'breach_reason'); // As typed.
            $formError        = g2ml_formRefillNotice(); // Says what happened.
        }
        else // Not put back: the usual words.
        {
            $formError = g2ml_words('form.error_session', 'Your session has expired. Please reload the page and try again.');
        }
    }
    else
    {
        // The form came from this page.
        $formTokenAccepted = true;

        // Validate confirmation checkbox
        $confirmed = isset($_POST['confirm_breach']);

        if (!$confirmed)
        {
            $formError = 'You must confirm that you understand the consequences of this action.';
        }
        else
        {
            // Get form inputs
            // The reason typed; blank when none was sent.
            if (isset($_POST['breach_reason']))
            {
                $postedBreachReason = $_POST['breach_reason']; // As sent.
            }
            else
            {
                $postedBreachReason = ''; // Not sent.
            }

            // The salt typed or shown in the form; blank when none was sent.
            if (isset($_POST['new_salt']))
            {
                $postedNewSalt = $_POST['new_salt']; // As sent.
            }
            else
            {
                $postedNewSalt = ''; // Not sent.
            }

            $reason     = trim($postedBreachReason); // Blank characters trimmed off both ends.
            $rotateSalt = isset($_POST['rotate_salt']);
            $newSalt    = trim($postedNewSalt); // Blank characters trimmed off both ends.

            // 🛡️ Enforce length limit on reason (prevent abuse via mass emails)
            if (mb_strlen($reason) > 500)
            {
                $reason = mb_substr($reason, 0, 500);
            }

            // 🛡️ Sanitise reason (strip HTML tags for defense-in-depth)
            if (function_exists('g2ml_sanitiseInput'))
            {
                $reason = g2ml_sanitiseInput($reason);
            }
            else
            {
                $reason = strip_tags($reason);
            }

            if ($reason === '')
            {
                $formError = 'A reason for the breach response is required.';
            }
            else
            {
                // A salt is never made up after the button is pressed: the
                // administrator must have seen it first, so it cannot be lost
                // if this page never finishes (#344).
                if ($rotateSalt && $newSalt === '')
                {
                    // Say so; nothing is run.
                    $formError = g2ml_words('breach.error_salt_required', 'To change the ENCRYPTION_SALT, keep the value shown in the form or enter your own. Nothing was run.');
                }
                // Validate salt format if provided
                elseif ($rotateSalt && !preg_match('/^[0-9a-fA-F]{64}$/', $newSalt))
                {
                    $formError = 'The new ENCRYPTION_SALT must be exactly 64 hexadecimal characters.';
                }
                else
                {
                    $currentUser = getCurrentUser();
                    $adminUID    = $currentUser['userUID'];

                    // Execute the breach response
                    if ($rotateSalt)
                    {
                        $saltForBreachResponse = $newSalt;
                    }
                    else
                    {
                        $saltForBreachResponse = null;
                    }

                    // Run the breach response; this is the step that resets credentials.
                    $result = g2ml_breachResponse(
                        $adminUID,
                        $reason,
                        $saltForBreachResponse
                    );

                    // Did the response run but leave steps undone?
                    if (isset($result['failed_steps']) && count($result['failed_steps']) > 0)
                    {
                        // Keep them for the result panel.
                        $formFailedSteps = $result['failed_steps'];
                    }

                    // Was the waiting time removed?
                    if (isset($result['wait_lifted']) && $result['wait_lifted'] === true)
                    {
                        // Remember it for the result panel.
                        $formWaitLifted = true;
                    }

                    // Show the result panel when it ran, whether or not it worked.
                    if ($result['success'] || count($formFailedSteps) > 0)
                    {
                        $formSuccess = $result['success'];
                        $formStats   = $result['stats'];

                        // Show the new salt only when the settings really were
                        // re-encrypted with it (admin must update auth_creds.php)
                        if ($rotateSalt && $formStats['salt_rotated'])
                        {
                            $formStats['new_salt'] = $newSalt;
                        }
                    }
                    else
                    {
                        $formError = $result['error'];
                    }
                }
            }
        }
    }
}

// The salt offered in the form, shown before the run so it can be kept.
$formSuggestedSalt = '';

// Keep a well-shaped value that was already sent, so a copy already taken stays right.
if ($formTokenAccepted && isset($_POST['new_salt']) && is_string($_POST['new_salt']) && preg_match('/^[0-9a-fA-F]{64}$/', trim($_POST['new_salt'])) === 1)
{
    // The same value again.
    $formSuggestedSalt = trim($_POST['new_salt']);
}
else
{
    // A new random value: 32 bytes written as 64 hexadecimal characters.
    $formSuggestedSalt = bin2hex(random_bytes(32));
}

// The words for each step that can fail: what failed, what is still exposed,
// and what to do. Seed 095 holds the same sentences.
$breachFailureWords = [
    'passwords' => [
        g2ml_words('breach.failed_passwords_what', 'Cancelling passwords FAILED.'),
        g2ml_words('breach.failed_passwords_exposed', 'Old passwords and older reset links still work, and API keys are not paused.'),
        g2ml_words('breach.failed_passwords_todo', 'Before running the database command below, check that e-mail sending works: the command also cancels your own password and sends no reset e-mail, so you will have to use the "Forgot password" page to sign in again. Then ask whoever runs the database to check the error log and to run: UPDATE `tblUsers` SET `passwordHash` = \'[INVALIDATED]\', `forcePasswordReset` = 1, `passwordResetToken` = NULL, `passwordResetExpiry` = NULL'),
    ],
    'sessions' => [
        g2ml_words('breach.failed_sessions_what', 'Ending signed-in sessions FAILED.'),
        g2ml_words('breach.failed_sessions_exposed', 'Everyone already signed in, including an intruder, is still signed in.'),
        g2ml_words('breach.failed_sessions_todo', 'Ask whoever runs the database to check the error log and to run: UPDATE `tblUserSessions` SET `isActive` = 0'),
    ],
    // Cancelling the organisation-choice links (#351).
    'org_links' => [
        // What failed.
        g2ml_words('breach.failed_org_links_what', 'Cancelling e-mailed organisation-choice links FAILED.'),
        // What that leaves open.
        g2ml_words('breach.failed_org_links_exposed', 'Some or all of those links, which need no sign-in, may still work.'),
        // What to do.
        g2ml_words('breach.failed_org_links_todo', 'Ask whoever runs the database to check the error log and to run these two statements in order, the second only if the first worked. First: UPDATE `tblDataDeletionRequests` AS `r` INNER JOIN `tblUsers` AS `u` ON `u`.`userUID` = `r`.`userUID` SET `r`.`orgChoiceTokenHash` = NULL, `r`.`orgChoiceSendFailedAt` = NULL WHERE `r`.`orgChoiceTokenHash` IS NOT NULL AND `r`.`requestType` = \'deletion\' AND `r`.`status` = \'pending\' AND `u`.`email` NOT LIKE \'%@anonymised.go2my.link\' ; Second: UPDATE `tblDataDeletionRequests` SET `orgChoiceTokenHash` = NULL WHERE `orgChoiceTokenHash` IS NOT NULL'),
    ],
    'salt' => [
        g2ml_words('breach.failed_salt_what', 'Changing the ENCRYPTION_SALT FAILED.'),
        g2ml_words('breach.failed_salt_exposed', 'Sensitive settings are still protected by the old ENCRYPTION_SALT.'),
        g2ml_words('breach.failed_salt_todo', 'Do not change auth_creds.php. Check the error log and fix the cause. Running the response again also cancels every password and sends every e-mail a second time, and is only allowed an hour later.'),
    ],
    'emails' => [
        g2ml_words('breach.failed_emails_what', 'Sending some or all notification e-mails FAILED.'),
        g2ml_words('breach.failed_emails_exposed', 'Some people have not been told and have no reset link.'),
        g2ml_words('breach.failed_emails_todo', 'Check the error log and the e-mail settings. Tell those people to use the "Forgot password" page.'),
    ],
    'cooldown' => [
        // What failed.
        g2ml_words('breach.failed_cooldown_what', 'Saving the time of this run FAILED.'),
        // What that leaves open.
        g2ml_words('breach.failed_cooldown_exposed', 'The waiting time between runs may not apply.'),
        // What to do.
        g2ml_words('breach.failed_cooldown_todo', 'Do not run the response again only to clear this: that cancels every password and sends every e-mail again. Check the error log.'),
    ],
    'emails_not_sent' => [
        g2ml_words('breach.failed_unsent_what', 'No notification e-mails were sent, because passwords were not cancelled.'),
        g2ml_words('breach.failed_unsent_exposed', 'Nobody has been told about the breach.'),
        g2ml_words('breach.failed_unsent_todo', 'Fix the cause, then run the breach response again: it sends the e-mails. If you cancelled the passwords by hand, first set your own new password with the "Forgot password" page, so that you can sign in.'),
    ],
];

// The word shown in place of a count when its step failed.
$breachFailedWord = g2ml_words('breach.result_failed', 'FAILED');

// What to show for each count: the number, unless the step failed.
$breachShown = [];

// Only after a run.
if ($formStats !== null)
{
    // Start with the numbers.
    $breachShown = [
        'passwords' => (string) (int) $formStats['passwords_invalidated'],
        'sessions'  => (string) (int) $formStats['sessions_revoked'],
    ];

    // Replace each failed one with the word.
    foreach (['passwords', 'sessions'] as $breachStep)
    {
        // Did this step fail?
        if (in_array($breachStep, $formFailedSteps, true))
        {
            // Show the word.
            $breachShown[$breachStep] = $breachFailedWord;
        }
    }
}

// The panel is green only when everything worked.
if ($formSuccess)
{
    // Success colour.
    $breachPanelClass = 'alert alert-success';
    // Read out politely.
    $breachPanelRole  = 'status';
    // Success heading.
    $breachPanelTitle = 'Breach Response Completed';
    // Success icon.
    $breachPanelIcon  = 'fas fa-check-circle me-2';
}
else
{
    // Danger colour.
    $breachPanelClass = 'alert alert-danger';
    // Read out at once.
    $breachPanelRole  = 'alert';
    // Failure heading.
    $breachPanelTitle = g2ml_words('breach.result_failed_heading', 'Breach Response FAILED: not everything is secured');
    // Warning icon.
    $breachPanelIcon  = 'fas fa-exclamation-triangle me-2';
}
?>

<section class="py-4" aria-labelledby="breach-response-heading">
    <div class="container">
        <h1 id="breach-response-heading" class="h2 mb-2">
            <i class="fas fa-shield-alt text-danger me-2" aria-hidden="true"></i>
            <?php echo g2ml_sanitiseOutput($pageTitle); // The page's heading. ?>
        </h1>
        <p class="text-body-secondary mb-4">
            <?php echo g2ml_sanitiseOutput($pageDescription); ?>
        </p>

        <?php if ($formStats !== null) { ?>
        <!-- ============================================================ -->
        <!-- 📋 Result of the run -->
        <!-- ============================================================ -->
        <div class="<?php echo $breachPanelClass; ?>" role="<?php echo $breachPanelRole; ?>">
            <h5 class="alert-heading">
                <i class="<?php echo $breachPanelIcon; ?>" aria-hidden="true"></i>
                <?php echo g2ml_sanitiseOutput($breachPanelTitle); ?>
            </h5>
            <hr>
            <?php
            // List every failed step: what failed, what is exposed, what to do.
            if (count($formFailedSteps) > 0)
            {
                // Open the list.
                echo '<ul>';

                // One item for each failed step.
                foreach ($formFailedSteps as $breachStep)
                {
                    // The three sentences for this step.
                    $breachWords = $breachFailureWords[$breachStep];
                    // What failed, then the exposure, then the action.
                    echo '<li><strong>' . g2ml_sanitiseOutput($breachWords[0]) . '</strong> ' . g2ml_sanitiseOutput($breachWords[1]) . ' ' . g2ml_sanitiseOutput($breachWords[2]) . '</li>';
                }

                // Close the list.
                echo '</ul>';
                // Say whether a second run is possible now.
                if ($formWaitLifted)
                {
                    // Nothing was e-mailed, so the waiting time was removed.
                    $breachWaitWords = g2ml_words('breach.failed_wait_lifted', 'No e-mails were sent, so the waiting time has been removed: you can run the breach response again once the cause is fixed. Do not wait to deal with the items above.');
                }
                elseif (in_array('cooldown', $formFailedSteps, true))
                {
                    // The item above already says the waiting time may not apply.
                    $breachWaitWords = '';
                }
                else
                {
                    // The waiting time still applies.
                    $breachWaitWords = g2ml_words('breach.failed_wait', 'This screen refuses a second run until the waiting time (normally one hour) has passed. Do not wait to deal with the items above.');
                }

                // Only when there is something true to say.
                if ($breachWaitWords !== '')
                {
                    // Show the sentence.
                    echo '<p>' . g2ml_sanitiseOutput($breachWaitWords) . '</p>';
                }
            }
            ?>
            <div class="row">
                <div class="col-md-6">
                    <p class="mb-1"><strong>Passwords invalidated:</strong> <?php echo g2ml_sanitiseOutput($breachShown['passwords']); ?></p>
                    <p class="mb-1"><strong>Sessions revoked:</strong> <?php echo g2ml_sanitiseOutput($breachShown['sessions']); ?></p>
                    <p class="mb-1"><strong>Emails sent:</strong> <?php echo (int) $formStats['emails_sent']; ?></p>
                    <p class="mb-1"><strong>Emails failed:</strong> <?php echo (int) $formStats['emails_failed']; ?></p>
                </div>
                <div class="col-md-6">
                    <p class="mb-1"><strong>SALT rotated:</strong> <?php
                    if ($formStats['salt_rotated'])
                    {
                        echo 'Yes';
                    }
                    elseif (in_array('salt', $formFailedSteps, true))
                    {
                        // Asked for, and it did not work.
                        echo g2ml_sanitiseOutput($breachFailedWord);
                    }
                    else
                    {
                        echo 'No';
                    }
                    ?></p>
                    <p class="mb-1"><strong>Started:</strong> <?php echo g2ml_sanitiseOutput(g2ml_userDateTime($formStats['started_at'])); // In the person's time zone (#353). ?></p>
                    <p class="mb-1"><strong>Completed:</strong> <?php echo g2ml_sanitiseOutput(g2ml_userDateTime($formStats['completed_at'])); // In the person's time zone (#353). ?></p>
                </div>
            </div>

            <?php
            // Only say keys are paused when passwords really were cancelled.
            if ((int) $formStats['passwords_invalidated'] > 0)
            {
                // The pause follows from the cancelled passwords (#344).
                echo '<p class="mb-0 mt-2">' . g2ml_sanitiseOutput(g2ml_words('breach.result_keys_paused', 'API keys are paused. Each person\'s keys work again after that person sets a new password.')) . '</p>';
            }
            ?>

            <?php
            // What happened to the organisation-choice links, when there were any (#351).
            if (isset($formStats['org_links_resend'], $formStats['org_links_lapsing']) && ($formStats['org_links_resend'] + $formStats['org_links_lapsing']) > 0)
            {
                // The two counts and what each means.
                echo '<p class="mb-0 mt-2">' . g2ml_sanitiseOutput(g2ml_words('breach.result_org_links', 'Organisation-choice links cancelled. To be sent again when that erasure is next tried: {resend}. Cannot be sent again, so the details are removed when the waiting time ends: {lapsing}.', ['resend' => (string) (int) $formStats['org_links_resend'], 'lapsing' => (string) (int) $formStats['org_links_lapsing']])) . '</p>';
            }
            ?>

            <?php /* Show the new salt only when the run produced one. */ if (!empty($formStats['new_salt'])) { ?>
            <hr>
            <div class="alert alert-warning mb-0" role="alert">
                <h6 class="alert-heading">
                    <i class="fas fa-exclamation-triangle me-2" aria-hidden="true"></i>
                    Action Required: Update auth_creds.php
                </h6>
                <p class="mb-1">
                    The ENCRYPTION_SALT has been rotated. You <strong>must</strong> update the
                    <code>ENCRYPTION_SALT</code> constant in your <code>auth_creds.php</code> file
                    to the new value below, or encrypted settings will become unreadable on the
                    next server restart.
                </p>
                <p class="mb-0">
                    <strong>New ENCRYPTION_SALT:</strong>
                    <code class="user-select-all"><?php echo g2ml_sanitiseOutput($formStats['new_salt']); ?></code>
                </p>
            </div>
            <?php } ?>
        </div>

        <?php
        // The administrator's own session ended whenever that step worked,
        // whatever happened to the other steps (#344).
        if (!in_array('sessions', $formFailedSteps, true))
        {
            // What to expect about the password depends on the other steps.
            if (in_array('passwords', $formFailedSteps, true))
            {
                // Nothing was cancelled.
                $breachNoteWords = g2ml_words('breach.note_password_kept', 'Your password was not cancelled, so your old password still works.');
            }
            elseif (in_array('emails', $formFailedSteps, true))
            {
                // The e-mail may not have gone.
                $breachNoteWords = g2ml_words('breach.note_password_forgot', 'You will need a new password. If no reset e-mail reaches you, use the "Forgot password" page.');
            }
            else
            {
                // The e-mail went.
                $breachNoteWords = g2ml_words('breach.note_password_new', 'You will need a new password. A reset e-mail has been sent to your e-mail address.');
            }

            // Open the note.
            echo '<div class="alert alert-info" role="status"><i class="fas fa-info-circle me-2" aria-hidden="true"></i>';
            // The heading word and the fact about the session.
            echo '<strong>' . g2ml_sanitiseOutput(g2ml_words('breach.note_label', 'Note:')) . '</strong> ' . g2ml_sanitiseOutput(g2ml_words('breach.note_session_ended', 'Your own session has been invalidated. You will need to sign in again.'));
            // The password sentence, then close the note.
            echo ' ' . g2ml_sanitiseOutput($breachNoteWords) . '</div>';
        }
        ?>

        <?php /* No result to show yet: show the form. */ } else { ?>
        <!-- ============================================================ -->
        <!-- 📋 Breach Response Form -->
        <!-- ============================================================ -->

        <?php if (!$breachAllowed) { /* Why nothing can be run here (D-075). */ ?>
        <div class="alert alert-warning" role="alert">
            <i class="fas fa-lock me-2" aria-hidden="true"></i>
            <?php /* The plain reason. */ echo g2ml_sanitiseOutput(g2ml_words('breach.error_not_live', 'Nothing was run. This is not the live copy of the site, so the breach response can only be looked at here. Run it from the live site. If this is the live site, its marker file web/.g2ml-channel is missing or does not say live: put the single word live in it.')); ?>
        </div>
        <?php } ?>

        <?php /* Show the error message only when there is one. */ if ($formError !== '') { ?>
        <div class="alert alert-danger" role="alert">
            <i class="fas fa-exclamation-circle me-2" aria-hidden="true"></i>
            <?php echo g2ml_sanitiseOutput($formError); ?>
        </div>
        <?php } ?>

        <div class="alert alert-danger border-danger" role="alert">
            <h5 class="alert-heading">
                <i class="fas fa-exclamation-triangle me-2" aria-hidden="true"></i>
                Warning: Destructive Action
            </h5>
            <p class="mb-1">This action will:</p>
            <ul class="mb-0">
                <li><strong>Invalidate ALL user passwords</strong> — every user will be forced to reset</li>
                <li><strong>Terminate ALL active sessions</strong> — every user will be logged out immediately</li>
                <li><?php /* Keys are paused, not deleted (#344). */ echo g2ml_sanitiseOutput(g2ml_words('breach.warning_keys_paused', 'Pause ALL API keys: each person\'s keys stop working at once, and work again after that person sets a new password. No key is deleted or changed.')); ?></li>
                <li><?php /* Links that need no sign-in stop working (#351). */ echo g2ml_sanitiseOutput(g2ml_words('breach.warning_org_links', 'Cancel ALL e-mailed organisation-choice links: those for accounts not yet erased are sent again; for erased accounts they cannot be, so the details are removed when the waiting time ends.')); ?></li>
                <li><strong>Send mass notification emails</strong> — every active user receives a reset link</li>
                <li>Optionally <strong>rotate the ENCRYPTION_SALT</strong> — requires manual auth_creds.php update</li>
            </ul>
        </div>

        <div class="row">
            <div class="col-lg-8">
                <div class="card shadow-sm">
                    <div class="card-header bg-danger text-white">
                        <h2 class="h5 mb-0">
                            <i class="fas fa-shield-alt me-2" aria-hidden="true"></i>
                            Trigger Breach Response
                        </h2>
                    </div>
                    <div class="card-body">
                        <form method="POST" action="" id="breach-response-form">
                            <?php if (function_exists('g2ml_csrfField')) { echo g2ml_csrfField('breach_response_form'); } ?>
                            <input type="hidden" name="form_type" value="breach_response">
                            <?php /* Disables every field and the button where nothing may run (D-075). */ ?>
                            <fieldset<?php echo $breachDisabledAttribute; ?>>

                            <!-- Reason -->
                            <div class="mb-3">
                                <label for="breach_reason" class="form-label">
                                    <strong>Reason for Breach Response</strong> <span class="text-danger">*</span>
                                </label>
                                <textarea
                                    class="form-control"
                                    id="breach_reason"
                                    name="breach_reason"
                                    rows="3"
                                    required
                                    maxlength="500"
                                    placeholder="e.g., Suspected unauthorised access to user database..."
                                ><?php echo g2ml_sanitiseOutput($keptBreachReason); // Put back after a refusal (D-094). ?></textarea>
                                <div class="form-text">
                                    This reason will be included in the notification email sent to all users.
                                </div>
                            </div>

                            <!-- SALT Rotation -->
                            <div class="mb-3">
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" id="rotate_salt" name="rotate_salt">
                                    <label class="form-check-label" for="rotate_salt">
                                        Rotate ENCRYPTION_SALT (re-encrypt all sensitive settings)
                                    </label>
                                </div>
                            </div>

                            <div class="mb-3" id="new-salt-group" style="display:none;">
                                <label for="new_salt" class="form-label">
                                    New ENCRYPTION_SALT <small class="text-body-secondary"><?php /* Seen before the run (#344). */ echo g2ml_sanitiseOutput(g2ml_words('breach.salt_label_hint', '(copy it and keep it safe before you run)')); ?></small>
                                </label>
                                <input
                                    type="text"
                                    class="form-control font-monospace"
                                    id="new_salt"
                                    name="new_salt"
                                    maxlength="64"
                                    pattern="[0-9a-fA-F]{64}"
                                    value="<?php /* The offered salt. */ echo g2ml_sanitiseOutput($formSuggestedSalt); ?>"
                                    autocomplete="off"
                                    aria-describedby="new-salt-help"
                                >
                                <div class="form-text" id="new-salt-help">
                                    <?php /* What to do with the value, also if the page never finishes. */ echo g2ml_sanitiseOutput(g2ml_words('breach.salt_help', 'Exactly 64 hexadecimal characters. Copy this value before you run. It is changed last; afterwards you must put it in auth_creds.php. If the result page never appears, look in breach_response.log: if it says salt_rotated, use the value you copied. If it does not, but sensitive settings can no longer be read, try the copied value.')); ?>
                                </div>
                            </div>

                            <hr>

                            <!-- Confirmation -->
                            <div class="mb-4">
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" id="confirm_breach" name="confirm_breach" required>
                                    <label class="form-check-label text-danger fw-bold" for="confirm_breach">
                                        I understand this will invalidate ALL user passwords, terminate ALL sessions,
                                        and send mass notification emails. This action cannot be undone.
                                    </label>
                                </div>
                            </div>

                            <button type="submit" class="btn btn-danger btn-lg" id="submit-btn" disabled>
                                <i class="fas fa-shield-alt me-2" aria-hidden="true"></i>
                                Execute Breach Response
                            </button>
                            </fieldset>
                        </form>
                    </div>
                </div>
            </div>
        </div>

        <script>
        // Toggle SALT input visibility
        document.getElementById('rotate_salt').addEventListener('change', function() {
            if (this.checked)
            {
                document.getElementById('new-salt-group').style.display = 'block';
            }
            else
            {
                document.getElementById('new-salt-group').style.display = 'none';
            }
        });
        // Enable submit only when confirmation is checked
        document.getElementById('confirm_breach').addEventListener('change', function() {
            document.getElementById('submit-btn').disabled = !this.checked;
        });
        </script>
        <?php } ?>
    </div>
</section>
