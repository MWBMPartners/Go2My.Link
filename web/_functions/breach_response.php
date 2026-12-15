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
 * 🚨 Go2My.Link — Breach Response Functions
 * ============================================================================
 *
 * GlobalAdmin-only functions for mass credential reset in the event of a
 * security breach. Includes password invalidation, session revocation,
 * mass notification emails, and ENCRYPTION_SALT rotation.
 *
 * Dependencies: security.php, auth.php, session.php, email.php,
 *               settings.php (getSetting/setSetting),
 *               db_query.php (dbSelect/dbUpdate), activity_logger.php
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @version    1.0.0
 * @since      Phase 7
 *
 * 📖 References:
 *     - OWASP Incident Response: https://cheatsheetseries.owasp.org/cheatsheets/Credential_Stuffing_Prevention_Cheat_Sheet.html
 *     - Password Storage: https://cheatsheetseries.owasp.org/cheatsheets/Password_Storage_Cheat_Sheet.html
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
// Compares the real resolved paths, not just the file names. Comparing names
// wrongly fired when a different file with the same name (for example the
// admin cron.php endpoint loading the shared cron.php library) was the script
// being run, which redirected before the endpoint's jobs could run (#198).
// realpath('') returns the current folder, hence the empty check.
if (isset($_SERVER['SCRIPT_FILENAME'])) // The web server told us which script is running.
{
    $g2mlGuardRawScript = $_SERVER['SCRIPT_FILENAME']; // Use the reported path.
}
else // Not reported.
{
    $g2mlGuardRawScript = ''; // Treat it as empty so the guard does nothing.
}
$g2mlGuardScriptPath = (string) $g2mlGuardRawScript; // Always a string for the path comparison below.
unset($g2mlGuardRawScript); // Keep the global scope clean.
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__))
{
    header('Location: https://go2my.link');
    exit;
}
unset($g2mlGuardScriptPath);

// The role that counts now, not just the stored one (#382)
require_once __DIR__ . DIRECTORY_SEPARATOR . 'effective_role.php';

require_once __DIR__ . DIRECTORY_SEPARATOR . 'test_copy.php'; // Tells a test copy apart (#158).
// g2ml_serverLog(): the server's log, with e-mail addresses masked (#347)
require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php';

// g2ml_orgChoiceCancelLinks(): the e-mailed organisation-choice links (#351).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'data_rights.php';

// The addresses of our own sites on the copy that is running (#294).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'main_site_url.php';

// ============================================================================
// 🚨 Execute Full Breach Response
// ============================================================================

/**
 * Execute a full breach response: invalidate passwords, revoke sessions,
 * cancel e-mailed organisation-choice links, and send mass notification emails
 * with reset links.
 *
 * This is the main orchestrator function. Only callable by GlobalAdmin, and
 * only on the live copy or in local development (D-075): elsewhere it returns
 * at once and changes, sends and writes nothing.
 *
 * @param  int         $adminUID   The GlobalAdmin's user UID triggering the response
 * @param  string      $reason     Human-readable reason for the breach response
 * @param  string|null $newSalt    New ENCRYPTION_SALT hex string (null to skip rotation)
 * @return array                   ['success' => bool, 'error' => string, 'stats' => array], and once
 *                                 the steps have run, 'failed_steps' => list of 'passwords',
 *                                 'sessions', 'org_links', 'salt', 'emails', 'emails_not_sent' or
 *                                 'cooldown' (the time of the run was not saved). Success is
 *                                 true only when that list is empty. 'wait_lifted' is true when
 *                                 cancelling passwords failed and the waiting time was removed.
 */
function g2ml_breachResponse(int $adminUID, string $reason, ?string $newSalt = null): array
{
    $stats = [
        'passwords_invalidated' => 0,
        'sessions_revoked'      => 0,
        'org_links_resend'      => 0, // Cancelled links that will be sent again.
        'org_links_lapsing'     => 0, // Cancelled links that cannot be sent again.
        'emails_sent'           => 0,
        'emails_failed'         => 0,
        'salt_rotated'          => false,
        'started_at'            => gmdate('Y-m-d H:i:s'),
        'completed_at'          => null,
    ];

    // Refused first, before any query or log (D-075): test copies share the live database.
    if (!g2ml_breachResponseAllowed())
    {
        return [ // Report the refusal.
            'success' => false, // Nothing was run.
            'error'   => g2ml_words('breach.error_not_live', 'Nothing was run. This is not the live copy of the site, so the breach response can only be looked at here. Run it from the live site. If this is the live site, its marker file web/.g2ml-channel is missing or does not say live: put the single word live in it.'), // What to do.
            'stats'   => $stats, // All zero.
        ];
    }

    // 🛡️ Validate adminUID bounds
    if ($adminUID <= 0)
    {
        return ['success' => false, 'error' => 'Invalid admin user identifier.', 'stats' => $stats];
    }

    // 🛡️ Strip control characters from reason (prevent log injection)
    $reason = preg_replace('/[\x00-\x1F\x7F]/', '', $reason);

    // Verify the caller is a GlobalAdmin
    $admin = dbSelectOne(
        // The role is the one that counts now (#382).
        'SELECT `u`.`userUID`, ' . g2ml_effectiveRoleSQL('u') . ' AS `role`, `u`.`email`, `u`.`displayName` FROM `tblUsers` AS `u` WHERE `u`.`userUID` = ? AND `u`.`isActive` = 1 LIMIT 1',
        'i',
        [$adminUID]
    );

    // Refuse when no active user was found (or the lookup failed) or the role is below GlobalAdmin, and write the refusal to the audit file.
    if ($admin === null || $admin === false || !hasMinimumRole($admin['role'], 'GlobalAdmin'))
    {
        g2ml_logBreachResponse($adminUID, 'denied', ['reason' => 'Insufficient privileges']);

        // Tell the caller why nothing was run, with all the counts still at zero.
        return [
            'success' => false,
            'error'   => 'Only GlobalAdmin users can trigger a breach response.',
            'stats'   => $stats,
        ];
    }

    // Check if breach response is enabled
    if (!(bool) getSetting('security.breach_response_enabled', true))
    {
        g2ml_logBreachResponse($adminUID, 'denied', ['reason' => 'Feature disabled']);

        // Tell the caller the feature is switched off in the system settings.
        return [
            'success' => false,
            'error'   => 'Breach response is currently disabled in system settings.',
            'stats'   => $stats,
        ];
    }

    // Check cooldown period
    $cooldown       = (int) getSetting('security.breach_response_cooldown', 3600);
    $lastBreachTime = getSetting('security.last_breach_response', '');

    // Inside the waiting time since the last run: work out how long is left and write the refusal to the audit file.
    if ($lastBreachTime !== '' && (time() - strtotime($lastBreachTime)) < $cooldown)
    {
        $remaining = $cooldown - (time() - strtotime($lastBreachTime));
        g2ml_logBreachResponse($adminUID, 'denied', ['reason' => 'Cooldown active', 'remaining_seconds' => $remaining]);

        // Tell the caller how many whole minutes to wait, rounded up.
        return [
            'success' => false,
            'error'   => 'Breach response cooldown active. Please wait ' . ceil($remaining / 60) . ' minute(s).',
            'stats'   => $stats,
        ];
    }

    // 🛡️ Set cooldown timestamp immediately to prevent TOCTOU race condition
    // False means it was not saved (#158).
    $startRecorded = setSetting('security.last_breach_response', gmdate('Y-m-d H:i:s'), 'System');

    // Prevent PHP timeout for mass operations (bounded to 1 hour max)
    set_time_limit(3600);

    // Log initiation
    g2ml_logBreachResponse($adminUID, 'initiated', [
        'reason'       => $reason,
        'rotate_salt'  => ($newSalt !== null),
    ]);

    // Write the start of the run to the activity log as well.
    logActivity('breach_response', 'initiated', 200, [
        'userUID' => $adminUID,
        'logData' => ['reason' => $reason],
    ]);

    // Every step that did not work is listed here.
    $failedSteps = [];

    // Step 1: Invalidate all passwords
    $passwordsResult = g2ml_invalidateAllPasswords();

    // False means the database refused the change.
    if ($passwordsResult === false)
    {
        // Remember the failure.
        $failedSteps[] = 'passwords';
    }
    else
    {
        // Keep the number of accounts changed.
        $stats['passwords_invalidated'] = $passwordsResult;
    }

    // Step 2: Revoke all sessions (tried even when step 1 failed)
    $sessionsResult = g2ml_revokeAllSessions();

    // False means the database refused the change.
    if ($sessionsResult === false)
    {
        // Remember the failure.
        $failedSteps[] = 'sessions';
    }
    else
    {
        // Keep the number of sessions ended.
        $stats['sessions_revoked'] = $sessionsResult;
    }

    // Cancel e-mailed organisation-choice links, which need no sign-in (#351).
    // Tried whatever happened above.
    $orgLinksResult = g2ml_orgChoiceCancelLinks();

    // False means the database refused the change.
    if ($orgLinksResult === false)
    {
        // Remember the failure.
        $failedSteps[] = 'org_links';
    }
    // Otherwise.
    else
    {
        // Keep the number that will be sent again.
        $stats['org_links_resend']  = $orgLinksResult['resend'];
        // Keep the number that cannot be.
        $stats['org_links_lapsing'] = $orgLinksResult['lapsing'];
    }

    // Step 3: Send mass reset emails. The e-mail says the password has been
    // reset, so it is not sent when that did not happen.
    if ($passwordsResult === false)
    {
        // Say that nobody was told.
        $failedSteps[] = 'emails_not_sent';
    }
    else
    {
        // Send them and count the results.
        $emailResult = g2ml_sendMassResetEmails($reason);
        $stats['emails_sent']   = $emailResult['sent'];
        $stats['emails_failed'] = $emailResult['failed'];

        // Any unsent e-mail, or a list of people that could not be read.
        if ($emailResult['failed'] > 0 || $emailResult['lookup_failed'])
        {
            // Remember the failure.
            $failedSteps[] = 'emails';
        }
    }

    // Step 4: Rotate ENCRYPTION_SALT if requested. This is the LAST step on
    // purpose (#344): sending the e-mails can take up to the time limit, and a
    // page that stopped after saving a new salt would leave the old one in
    // auth_creds.php, unable to read the settings.
    if ($newSalt !== null && $newSalt !== '')
    {
        // Start the time limit again, so the e-mails cannot use up this step's time.
        set_time_limit(3600);

        // Run the key change and keep whether it worked.
        $rotationResult = g2ml_rotateEncryptionSalt($newSalt);
        $stats['salt_rotated'] = $rotationResult['success'];

        if (!$rotationResult['success'])
        {
            // Remember the failure.
            $failedSteps[] = 'salt';

            g2ml_logBreachResponse($adminUID, 'salt_rotation_failed', $rotationResult);
        }
        else
        {
            // Written at once, so the audit file shows the change even if the page never arrives.
            g2ml_logBreachResponse($adminUID, 'salt_rotated');
        }
    }

    // Record completion
    $stats['completed_at'] = gmdate('Y-m-d H:i:s');

    // Update the breach response timestamp with final completion time
    $endRecorded = setSetting('security.last_breach_response', $stats['completed_at'], 'System');

    // A run whose time was not saved is not a success: the waiting time may not apply.
    if (!$startRecorded || !$endRecorded)
    {
        // Name the step.
        $failedSteps[] = 'cooldown';
    }

    // Whether a second run is allowed straight away.
    $waitLifted = false;

    // Passwords not cancelled means no e-mail went out, so a second run cannot
    // send anyone a duplicate (#344). Every other run keeps the waiting time.
    if ($passwordsResult === false)
    {
        // An empty time means no waiting. False means it could not be saved.
        $waitLifted = setSetting('security.last_breach_response', '', 'System');
    }

    // The words and numbers for the two logs when everything worked.
    $logAction    = 'completed';
    $logStatus    = 'completed';
    $logCode      = 200;
    $errorMessage = '';

    // Different ones when anything failed.
    if (count($failedSteps) > 0)
    {
        // The audit file's word.
        $logAction    = 'completed_with_failures';
        // The activity log's word.
        $logStatus    = 'failed';
        // A server fault.
        $logCode      = 500;
        // The short message for the caller.
        $errorMessage = g2ml_words('breach.error_steps_failed', 'The breach response did not complete: one or more steps failed.');

        // Put it in the server's error log too.
        g2ml_serverLog('[Go2My.Link] CRITICAL: breach response steps failed: ' . implode(', ', $failedSteps));
    }

    // The same details go to both logs.
    $logDetails = $stats;
    // Name the failed steps.
    $logDetails['failed_steps'] = $failedSteps;

    // Log completion
    g2ml_logBreachResponse($adminUID, $logAction, $logDetails);

    // Write the result to the activity log, with the same details as the audit file.
    logActivity('breach_response', $logStatus, $logCode, [
        'userUID' => $adminUID,
        'logData' => $logDetails,
    ]);

    // Success only when no step failed.
    return [
        'success'      => (count($failedSteps) === 0),
        'error'        => $errorMessage,
        'stats'        => $stats,
        'failed_steps' => $failedSteps,
        // True when the screen may be run again at once.
        'wait_lifted'  => $waitLifted,
    ];
}

// ============================================================================
// 🔒 Invalidate All Passwords
// ============================================================================

/**
 * Invalidate all user passwords by setting them to an invalid marker
 * and enabling the forcePasswordReset flag. The flag also pauses each
 * person's API keys until they set a new password (g2ml_apiVerifyKey() in
 * api_auth.php, #344, owner decision D-060). No key is changed here.
 *
 * The marker '[INVALIDATED]' is not a valid Argon2id/bcrypt hash, so
 * password_verify() will always return false for it.
 *
 * @return int|false  Number of users whose passwords were invalidated, or false when it failed
 */
function g2ml_invalidateAllPasswords(): int|false
{
    // Invalidate ALL users (including inactive) to prevent offline cracking
    $result = dbUpdate(
        "UPDATE tblUsers
         SET passwordHash = '[INVALIDATED]',
             forcePasswordReset = 1,
             passwordResetToken = NULL,
             passwordResetExpiry = NULL",
        '',
        []
    );

    if ($result === false)
    {
        g2ml_serverLog('[Go2My.Link] CRITICAL: g2ml_invalidateAllPasswords — UPDATE query failed.');
        // Tell the caller it failed, which is not the same as "nothing to do".
        return false;
    }

    return (int) $result;
}

// ============================================================================
// 🔓 Revoke All Sessions
// ============================================================================

/**
 * Revoke all active user sessions system-wide.
 *
 * This forces every user to re-authenticate on their next request.
 *
 * @return int|false  Number of sessions revoked, or false when it failed
 */
function g2ml_revokeAllSessions(): int|false
{
    $result = dbUpdate(
        "UPDATE tblUserSessions SET isActive = 0 WHERE isActive = 1",
        '',
        []
    );

    if ($result === false)
    {
        g2ml_serverLog('[Go2My.Link] CRITICAL: g2ml_revokeAllSessions — UPDATE query failed.');
        // Tell the caller it failed, which is not the same as "nothing to do".
        return false;
    }

    return (int) $result;
}

// ============================================================================
// 📧 Send Mass Reset Emails
// ============================================================================

/**
 * Send breach notification emails to all active users in batches.
 *
 * For each user, generates a unique password reset token and sends
 * the 'breach_notification' email template with the reset link.
 *
 * Batch size is controlled by the 'security.breach_email_batch_size' setting.
 *
 * @param  string $reason  Human-readable reason for the breach
 * @return array           ['sent' => int, 'failed' => int, 'lookup_failed' => bool]
 */
function g2ml_sendMassResetEmails(string $reason): array
{
    $batchSize = (int) getSetting('security.breach_email_batch_size', 50);
    $sent      = 0;
    $failed    = 0;
    $offset    = 0;
    // Set when the list of people cannot be read.
    $lookupFailed = false;
    $siteName  = getSetting('site.name', 'Go2My.Link');
    $resetExpiry = (int) getSetting('auth.password_reset_expiry', 3600);

    while (true)
    {
        // Fetch a batch of active users
        $users = dbSelect(
            "SELECT userUID, email, firstName, displayName
             FROM tblUsers
             WHERE isActive = 1
             ORDER BY userUID ASC
             LIMIT ? OFFSET ?",
            'ii',
            [$batchSize, $offset]
        );

        // The query failed: some or all people were not told.
        if ($users === false)
        {
            // Record it for the caller.
            $lookupFailed = true;
            // Write it to the server's error log.
            g2ml_serverLog('[Go2My.Link] CRITICAL: g2ml_sendMassResetEmails — could not read users at offset=' . $offset);
            break;
        }

        // No more users
        if (count($users) === 0)
        {
            break;
        }

        foreach ($users as $user)
        {
            // Generate a unique password reset token for this user
            $token     = g2ml_generateToken(32);
            $tokenHash = hash('sha256', $token);
            $expiry    = date('Y-m-d H:i:s', time() + $resetExpiry);

            // Store the reset token (skip email if storage fails)
            $tokenStored = dbUpdate(
                "UPDATE tblUsers SET passwordResetToken = ?, passwordResetExpiry = ? WHERE userUID = ?",
                'ssi',
                [$tokenHash, $expiry, $user['userUID']]
            );

            // When the reset token could not be saved, count this person as failed and skip their e-mail, so nobody gets a link that cannot work.
            if ($tokenStored === false)
            {
                g2ml_serverLog('[Go2My.Link] ERROR: Failed to store reset token for userUID=' . $user['userUID']);
                $failed++;
                continue;
            }

            // Build the reset URL (the live address, even if this ever ran on a test copy)
            $resetURL = g2ml_accountLinkURL('/reset-password?token=' . urlencode($token));

            // Determine the display name to greet the user with in the email
            if ($user['firstName'])
            {
                $emailFirstName = $user['firstName'];
            }
            elseif ($user['displayName'])
            {
                $emailFirstName = $user['displayName'];
            }
            else
            {
                $emailFirstName = 'User';
            }

            // Send the breach notification email
            $emailSent = g2ml_sendEmail(
                $user['email'],
                'Security Notice — Password Reset Required — ' . $siteName,
                'breach_notification',
                [
                    'firstName' => $emailFirstName,
                    'reason'    => $reason,
                    'resetURL'  => $resetURL,
                    'breachAt'  => date('j M Y, H:i T'),
                ],
                'Urgent: Your password has been reset for security reasons. Please set a new password.'
            );

            // Count this e-mail as sent or failed.
            if ($emailSent)
            {
                $sent++;
            }
            else
            {
                $failed++;
            }
        }

        // Move on to the next batch of people.
        $offset += $batchSize;

        // Log batch progress
        g2ml_serverLog('[Go2My.Link] Breach response: processed batch offset=' . $offset . ', sent=' . $sent . ', failed=' . $failed);
    }

    // The counts, and whether the list of people could be read.
    return ['sent' => $sent, 'failed' => $failed, 'lookup_failed' => $lookupFailed];
}

// ============================================================================
// 🔑 Rotate ENCRYPTION_SALT
// ============================================================================

/**
 * Rotate the encryption key by re-encrypting all sensitive settings.
 *
 * Reads all settings where isSensitive = 1, decrypts each with the current
 * ENCRYPTION_SALT, then re-encrypts with the new salt and updates the DB.
 *
 * IMPORTANT: After calling this function, the auth_creds.php file must be
 * manually updated with the new ENCRYPTION_SALT value. Until that happens,
 * the application will not be able to decrypt settings on the next request.
 *
 * @param  string $newSalt  The new 64-character hex ENCRYPTION_SALT
 * @return array            ['success' => bool, 'rotated' => int, 'failed' => int, 'error' => string]
 */
function g2ml_rotateEncryptionSalt(string $newSalt): array
{
    // Test copies share the live settings table, so changing the key there would
    // leave the live site unable to read its secrets (#158). Refuse unless this
    // copy may change live settings.
    if (!g2ml_liveSettingSavesAllowed())
    {
        return [ // Report the refusal.
            'success' => false, // Nothing was changed.
            'rotated' => 0, // No settings rewritten.
            'failed'  => 0, // None attempted.
            'error'   => 'The encryption key can only be changed on the live site.', // Written to the audit log.
        ];
    }

    // Validate the new salt format (64 hex characters = 32 bytes)
    if (!preg_match('/^[0-9a-fA-F]{64}$/', $newSalt))
    {
        return [
            'success' => false,
            'rotated' => 0,
            'failed'  => 0,
            'error'   => 'New ENCRYPTION_SALT must be exactly 64 hexadecimal characters.',
        ];
    }

    // Get the current salt
    if (!defined('ENCRYPTION_SALT'))
    {
        return [
            'success' => false,
            'rotated' => 0,
            'failed'  => 0,
            'error'   => 'Current ENCRYPTION_SALT is not defined.',
        ];
    }

    // Remember the key in use now, which is needed to read the stored values.
    $oldSalt = ENCRYPTION_SALT;

    // Fetch all sensitive settings
    $sensitiveSettings = dbSelect(
        "SELECT settingUID, settingID, settingValue
         FROM tblSettings
         WHERE isSensitive = 1 AND settingValue IS NOT NULL AND settingValue != ''",
        '',
        []
    );

    // A failed query is a failure, not "nothing to re-encrypt".
    if ($sensitiveSettings === false)
    {
        // Report it.
        return [
            'success' => false,
            'rotated' => 0,
            'failed'  => 0,
            'error'   => 'Could not read the sensitive settings.',
        ];
    }

    // Having no sensitive settings is a success: there is nothing to change.
    if (count($sensitiveSettings) === 0)
    {
        return [
            'success' => true,
            'rotated' => 0,
            'failed'  => 0,
            'error'   => '',
        ];
    }

    // Counters for settings that were re-encrypted and settings that failed.
    $rotated = 0;
    $failed  = 0;

    // 🛡️ Wrap in a database transaction to prevent partial rotation
    // (partial failure would leave some settings encrypted with old key, some with new)
    dbBeginTransaction();

    try
    {
        foreach ($sensitiveSettings as $setting)
        {
            // Decrypt with old key
            $plaintext = g2ml_decrypt($setting['settingValue'], $oldSalt);

            // When a setting cannot be decrypted, count it as failed and go on to the next one.
            if ($plaintext === false)
            {
                g2ml_serverLog('[Go2My.Link] WARNING: Could not decrypt setting "' . $setting['settingID'] . '" during salt rotation — skipping.');
                $failed++;
                continue;
            }

            // Re-encrypt with new key
            $newEncrypted = g2ml_encrypt($plaintext, $newSalt);

            // 🛡️ Clear plaintext from memory immediately after re-encryption
            $plaintext = str_repeat("\0", strlen($plaintext));
            unset($plaintext);

            // When a setting cannot be encrypted again, count it as failed and go on to the next one.
            if ($newEncrypted === false)
            {
                g2ml_serverLog('[Go2My.Link] ERROR: Could not re-encrypt setting "' . $setting['settingID'] . '" with new salt.');
                $failed++;
                continue;
            }

            // Update the database
            $updateResult = dbUpdate(
                "UPDATE tblSettings SET settingValue = ? WHERE settingUID = ?",
                'si',
                [$newEncrypted, $setting['settingUID']]
            );

            // Count whether this setting was saved with its new encryption.
            if ($updateResult !== false)
            {
                $rotated++;
            }
            else
            {
                $failed++;
            }
        }

        // Only commit if all settings were rotated successfully
        if ($failed > 0)
        {
            dbRollback();
            g2ml_serverLog('[Go2My.Link] CRITICAL: Salt rotation rolled back due to ' . $failed . ' failure(s).');
        }
        elseif (!dbCommit())
        {
            // The save was refused: undo and let the handler below report it.
            throw new \RuntimeException('Commit failed.');
        }
    }
    catch (\Throwable $e)
    {
        dbRollback();
        g2ml_serverLog('[Go2My.Link] CRITICAL: Salt rotation failed, rolled back: ' . $e->getMessage());

        // Report the failure: every setting counts as failed because the whole change was rolled back.
        return [
            'success' => false,
            'rotated' => 0,
            'failed'  => count($sensitiveSettings),
            'error'   => 'Salt rotation failed and was rolled back.',
        ];
    }

    // Choose the message for the caller: empty when everything worked, otherwise how many failed.
    if ($failed > 0)
    {
        $saltRotationError = $failed . ' setting(s) failed to re-encrypt. Changes were rolled back.';
    }
    else
    {
        $saltRotationError = '';
    }

    return [
        'success' => ($failed === 0),
        'rotated' => $rotated,
        'failed'  => $failed,
        'error'   => $saltRotationError,
    ];
}

// ============================================================================
// 📋 Breach Response Audit Log
// ============================================================================

/**
 * Log a breach response action to a dedicated audit file.
 *
 * Writes to a JSON-lines file at web/_logs/breach_response.log in addition
 * to the standard activity log. This provides a tamper-evident separate
 * audit trail for breach response actions.
 *
 * @param  int    $adminUID  The admin who triggered the action
 * @param  string $action    Action type (initiated, completed, denied, etc.)
 * @param  array  $details   Additional details to log
 * @return void
 */
function g2ml_logBreachResponse(int $adminUID, string $action, array $details = []): void
{
    // The address the web server reports for the caller, or a placeholder when it reports none.
    if (isset($_SERVER['REMOTE_ADDR'])) // The server reported an address.
    {
        $callerAddress = $_SERVER['REMOTE_ADDR']; // Use it.
    }
    else // No address reported (for example a command-line run).
    {
        $callerAddress = '0.0.0.0'; // Use the placeholder.
    }

    // One audit entry: when, who, what, from where, and the details.
    $logEntry = [
        'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
        'adminUID'  => $adminUID,
        'action'    => $action,
        'ip'        => g2ml_clientIpOrDefault($callerAddress),
        'details'   => $details,
    ];

    // Determine log directory
    if (defined('G2ML_ROOT'))
    {
        $logDir = G2ML_ROOT . DIRECTORY_SEPARATOR . '_logs';
    }
    else
    {
        $logDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . '_logs';
    }

    // Create log directory if it doesn't exist (explicit error handling for audit integrity)
    if (!is_dir($logDir) && !mkdir($logDir, 0750, true))
    {
        g2ml_serverLog('[Go2My.Link] CRITICAL: Cannot create breach response log directory: ' . $logDir);
    }

    // The audit file sits inside the log folder.
    $logFile = $logDir . DIRECTORY_SEPARATOR . 'breach_response.log';

    // Append JSON-lines format (explicit error handling for audit integrity)
    $written = file_put_contents(
        $logFile,
        json_encode($logEntry, JSON_UNESCAPED_SLASHES) . "\n",
        FILE_APPEND | LOCK_EX
    );

    // Say so in the server log when the audit line could not be written.
    if ($written === false)
    {
        g2ml_serverLog('[Go2My.Link] CRITICAL: Cannot write to breach response audit log: ' . $logFile);
    }

    // Also log to error_log for server-level visibility
    g2ml_serverLog('[Go2My.Link] BREACH RESPONSE: ' . $action . ' by adminUID=' . $adminUID . ' — ' . json_encode($details, JSON_UNESCAPED_SLASHES));
}
