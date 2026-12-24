<?php
/**
 * Copyright (c) 2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * ============================================================================
 * 🚨 Setup wizard — restore a global administrator (#456, D-172)
 * ============================================================================
 *
 * For an administrator who has lost their password, or for everybody after
 * the breach response cancelled every password. The person has already typed a
 * one-time code from a file on the server (setup/index.php). Here they choose a
 * global administrator account and either have a password reset link e-mailed
 * to it, or, when e-mail is not working, read the link on this screen.
 *
 * Nothing about the account changes except the reset link's stored fingerprint:
 * the old password keeps working until a new one is set. Every restore is
 * written to the activity log BEFORE the link exists, so no link can be made
 * that nobody can see afterwards.
 *
 * The link is printed only in the answer to the request that made it. It is
 * never kept in the session or written to a log. Test copies are refused: they
 * share the live database (D-029).
 *
 * The site's own database, settings, log and e-mail files are loaded only when
 * one of these screens is needed, because the rest of the wizard must work
 * while the database is broken.
 *
 * Dependencies: wizard_access.php; setup/index.php's g2ml_setupE() and
 * g2ml_setupForm().
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @since      #456
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
$g2mlGuardScriptPath = ''; // Not reported: nothing to compare.
if (isset($_SERVER['SCRIPT_FILENAME'])) // The web server told us which script is running.
{
    $g2mlGuardScriptPath = (string) $_SERVER['SCRIPT_FILENAME']; // Use the reported path.
}
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__)) // Asked for directly.
{
    header('Location: https://go2my.link'); // Send them to the site.
    exit; // Run nothing here.
}
unset($g2mlGuardScriptPath); // Keep the global scope clean.

/**
 * PURE. Whether a wizard session of this kind may restore an administrator:
 * each of them was opened with a code from the server, never with a password.
 *
 * @param  string $mode  The session's mode.
 * @return bool
 */
function g2ml_restoreAllowedMode(string $mode): bool
{
    return in_array($mode, ['restore', 'recovery', 'unlocked'], true); // Code-opened sessions only.
}

/**
 * PURE. An e-mail address with most of it hidden, enough for the owner to
 * recognise it: "b***@e***.com".
 *
 * @param  string $address
 * @return string
 */
function g2ml_restoreMaskEmail(string $address): string
{
    $at = strrpos($address, '@'); // Where the domain starts.

    if ($at === false || $at === 0 || $at === strlen($address) - 1) // Not an address.
    {
        return '***'; // Show nothing of it.
    }

    $local  = substr($address, 0, $at);       // Before the @.
    $domain = substr($address, $at + 1);      // After it.
    $dot    = strrpos($domain, '.');          // The last part, such as ".com".
    $ending = '';                             // None yet.

    if ($dot !== false) // There is one.
    {
        $ending = substr($domain, $dot); // Kept.
    }

    return mb_substr($local, 0, 1) . '***@' . mb_substr($domain, 0, 1) . '***' . $ending; // First letters only.
}

/**
 * Load the parts of the site these screens use.
 *
 * @return void
 */
function g2ml_restoreLoadSite(): void
{
    $functions = dirname(__DIR__); // web/_functions.

    foreach (['security', 'db_connect', 'db_query', 'settings', 'main_site_url', 'dnt', 'activity_logger', 'email', 'admin_account_events'] as $name) // Each file needed.
    {
        require_once $functions . DIRECTORY_SEPARATOR . $name . '.php'; // Loaded once.
    }

    if (g2ml_settingsLoaded() === false) // Not read yet in this request.
    {
        loadSettingsCache(); // As page start-up does.
    }
}

/**
 * The accounts that may be restored: a global administrator NOW, switched on,
 * not suspended and not erased.
 *
 * @param  int $userUID  Only this account, or 0 for all of them.
 * @return array<int, array{userUID: int|string, username: string, email: string}>|null  Null when it cannot be read.
 */
function g2ml_restoreAccounts(int $userUID = 0): ?array
{
    $sql = 'SELECT `u`.`userUID`, `u`.`username`, `u`.`email` FROM `tblUsers` AS `u` WHERE ' . g2ml_effectiveRoleSQL('u') . " = 'GlobalAdmin' " // The role in effect (#382).
        . 'AND `u`.`isActive` = 1 AND `u`.`isSuspended` = 0 AND NOT ' . g2ml_wizardErasedSQL('u'); // Usable accounts only.
    $types  = '';  // No values yet.
    $values = [];  // None.

    if ($userUID > 0) // One account.
    {
        $sql   .= ' AND `u`.`userUID` = ?'; // By number.
        $types  = 'i';                      // A number.
        $values = [$userUID];               // The account.
    }

    try // A broken database must not break the wizard.
    {
        $rows = dbSelect($sql . ' ORDER BY `u`.`userUID` LIMIT 50', $types, $values); // Fifty at most.
    }
    catch (\Throwable $problem) // Anything at all.
    {
        return null; // Not known.
    }

    if (!is_array($rows)) // Could not be read.
    {
        return null; // Not known.
    }

    return $rows; // The accounts.
}

/**
 * Make a reset link for one global administrator and send or show it.
 *
 * The order matters: check the account again, write the record (and stop if it
 * cannot be written), save the link's fingerprint, then hand the link over.
 *
 * @param  array<string, mixed> $context  The wizard's facts ('copyRoot', 'db', 'testCopy', 'now').
 * @param  int                  $userUID  The account chosen.
 * @param  string               $method   'email' or 'screen'.
 * @return array{status: int, error: string, notice: string, link: string, tell: array{username: string, outcome: string}|null}
 *         'tell' is for g2ml_restoreTellAfterPage(), once the page is printed.
 */
function g2ml_restoreRun(array $context, int $userUID, string $method): array
{
    $answer = ['status' => 200, 'error' => '', 'notice' => '', 'link' => '', 'tell' => null]; // Nothing yet.

    if ($context['testCopy'] === true || !($context['db'] instanceof mysqli)) // A test copy, or no database.
    {
        $answer['status'] = 403; // Refused.
        $answer['error']  = g2ml_wizardText('setup.restore_not_here', 'An administrator cannot be restored from this copy of the site.'); // Said.
        return $answer;
    }

    g2ml_restoreLoadSite(); // The database, log and e-mail code.

    $found = null; // The account, once checked.

    if ($userUID > 0) // A number was sent.
    {
        $found = g2ml_restoreAccounts($userUID); // Checked again now, never trusting the form.
    }

    if (!is_array($found) || count($found) !== 1) // Not one that may be restored.
    {
        $answer['status'] = 403; // Refused.
        $answer['error']  = g2ml_wizardText('setup.restore_refused', 'That account cannot be restored. Only a global administrator whose account is switched on and not suspended can be. Nothing was done.'); // Said.
        return $answer;
    }

    $account = $found[0]; // It.

    // The record first. Without it there is no link.
    $recorded = logActivity('admin_restore', 'started', 200, [
        'userUID' => $userUID,                  // The account being restored.
        'logData' => ['method' => $method],     // E-mailed or shown on screen.
    ]);

    if ($recorded !== true) // It could not be written.
    {
        $answer['status'] = 503; // Not available.
        $answer['error']  = g2ml_wizardText('setup.restore_not_recorded', 'The restore could not be written to the activity log, so no link was made. The server\'s error log may say why.'); // Said.
        return $answer;
    }

    $token  = G2ML_SERVER_RESET_PREFIX . g2ml_generateToken(32); // The secret part of the link.
    $expiry = date('Y-m-d H:i:s', $context['now'] + (int) getSetting('auth.password_reset_expiry', 3600)); // How long it works (UTC).
    $saved  = dbUpdate('UPDATE `tblUsers` SET `passwordResetToken` = ?, `passwordResetExpiry` = ? WHERE `userUID` = ? AND `isActive` = 1 AND `isSuspended` = 0', 'ssi', [g2ml_resetTokenFingerprint($token), $expiry, $userUID]); // Only its fingerprint is kept, marked as made here.

    if ($saved !== 1) // Not saved.
    {
        $answer['status'] = 503; // Not available.
        $answer['error']  = g2ml_wizardText('setup.restore_not_saved', 'The link could not be saved, so it would not work. Nothing else was changed. Please try again.'); // Said.
        return $answer;
    }

    $link = g2ml_accountLinkBaseURL(g2ml_copyChannel($context['copyRoot'])) . '/reset-password?token=' . $token; // The ordinary reset page.

    $outcome = 'shown'; // What became of the link.

    if ($method === 'screen') // E-mail is not working.
    {
        $answer['link'] = $link; // Printed in this answer only.
    }
    else // Send it to the account.
    {
        $first = dbSelectOne('SELECT `firstName` FROM `tblUsers` WHERE `userUID` = ?', 'i', [$userUID]); // For the greeting.
        $name  = ''; // Unknown.

        if (is_array($first)) // Read.
        {
            $name = (string) $first['firstName']; // Their first name.
        }

        $sent = g2ml_sendEmail((string) $account['email'], 'Reset Your Password — ' . getSetting('site.name', 'Go2My.Link'), 'password_reset', ['firstName' => $name, 'resetURL' => $link]); // The ordinary message.

        if ($sent === true) // Accepted by the mail system (which does not prove it arrives).
        {
            $outcome = 'emailed'; // Handed over.
            $answer['notice'] = g2ml_wizardText('setup.restore_sent', 'The reset link has been handed to the server\'s mail system. If it does not arrive, choose the account again and show the link here instead.'); // Said.
        }
        else
        {
            $outcome = 'failed'; // It did not go.

            // Nobody has this link, so it must not hold "Forgot password" back.
            dbUpdate('UPDATE `tblUsers` SET `passwordResetToken` = NULL, `passwordResetExpiry` = NULL WHERE `userUID` = ? AND `passwordResetToken` = ?', 'is', [$userUID, g2ml_resetTokenFingerprint($token)]);

            $answer['status'] = 503; // Not available.
            $answer['error']  = g2ml_wizardText('setup.restore_send_failed', 'The e-mail could not be sent. Choose the account again and use "Email is not working: show the link here".'); // Said.
        }
    }

    $answer['tell'] = ['username' => (string) $account['username'], 'outcome' => $outcome]; // Told after the page.

    return $answer; // Done.
}

/**
 * Finish sending the page, then tell the administrators. The page may hold the
 * only copy of the link, so it must not wait for a mail system that is slow or
 * broken. Where this server cannot finish an answer early, the output is only
 * flushed, and the time limit on the notices (admin_account_events.php) bounds
 * any wait.
 *
 * @param  array{username: string, outcome: string} $tell  From g2ml_restoreRun().
 * @return void
 */
function g2ml_restoreTellAfterPage(array $tell): void
{
    session_write_close(); // The next click need not wait.
    ignore_user_abort(true); // Send them even if the person leaves.

    // The two functions that send the answer now (PHP-FPM and LiteSpeed).
    if (function_exists('fastcgi_finish_request'))
    {
        fastcgi_finish_request(); // Sent.
    }
    elseif (function_exists('litespeed_finish_request'))
    {
        litespeed_finish_request(); // Sent.
    }
    else // Neither: push out what there is.
    {
        while (ob_get_level() > 0 && @ob_end_flush()) // Each buffer.
        {
            continue; // Until none is left.
        }

        flush(); // To the web server.
    }

    g2ml_restoreTell($tell['username'], $tell['outcome']); // Now the notices.
}

/**
 * E-mail every global administrator that a reset link was asked for. The
 * message never carries the link, and says only what really happened: nothing
 * about the account has changed until the link is used.
 *
 * @param  string $username  The account chosen.
 * @param  string $outcome   'shown', 'emailed' or 'failed'.
 * @return void
 */
function g2ml_restoreTell(string $username, string $outcome): void
{
    switch ($outcome) // What became of the link.
    {
        case 'emailed': // Accepted by the mail system.
            $how = g2ml_wizardText('setup.restore_mail_emailed', 'The link was handed to the server\'s mail system, for that account\'s address.'); // Said.
            break;
        case 'shown': // On screen.
            $how = g2ml_wizardText('setup.restore_mail_shown', 'The link was shown on screen to the person using the setup wizard.'); // Said plainly.
            break;
        default: // It could not be sent.
            $how = g2ml_wizardText('setup.restore_mail_failed', 'The link could not be e-mailed, so nobody has it.'); // Said.
            break;
    }

    g2ml_sendAdminNotices(
        g2ml_globalAdminAddresses(), // Every usable global administrator, the account included.
        'Go2My.Link: a reset link was asked for a global administrator', // The subject.
        g2ml_wizardText('setup.restore_mail_heading', 'A reset link was asked for a global administrator account'), // The heading.
        [
            g2ml_wizardText('setup.restore_mail_who', 'Somebody who typed a code from a file on the server used the setup wizard and asked for a password reset link for the account {name}. The password changes only if the link is used.', ['name' => $username]), // What happened.
            $how, // How.
            g2ml_wizardText('setup.restore_mail_worry', 'If you did not expect this, somebody else may be able to read the server\'s files. Change the server\'s passwords and check the account at once.'), // What to do.
        ]
    );
}

/**
 * The restore form, with the result of the last press above it.
 *
 * @param  array<string, mixed>                                                      $context  The wizard's facts.
 * @param  array{status: int, error: string, notice: string, link: string}|null $result   From g2ml_restoreRun().
 * @param  bool                                                                      $closed   The site is closed for maintenance.
 * @param  bool                                                                      $alone    This is all the session may do, so say when there is nothing to show.
 * @return string  Escaped HTML.
 */
function g2ml_restoreBody(array $context, ?array $result, bool $closed, bool $alone): string
{
    if ($context['testCopy'] === true || !($context['db'] instanceof mysqli)) // Not offered.
    {
        return ''; // Nothing.
    }

    g2ml_restoreLoadSite(); // The database, log and e-mail code.

    $accounts = g2ml_restoreAccounts(); // Who may be restored.

    if (($accounts === null || count($accounts) === 0) && $alone === false) // Nothing to offer beside the other screens.
    {
        return ''; // Nothing.
    }

    $html = '<h2>' . g2ml_setupE(g2ml_wizardText('setup.restore_title', 'Restore an administrator')) . '</h2>'; // The heading.

    if ($result !== null && $result['notice'] !== '') // Something worked.
    {
        $html .= '<div class="notice" role="status"><p>' . g2ml_setupE($result['notice']) . '</p></div>'; // Said.
    }

    if ($result !== null && $result['link'] !== '') // The link to show, this once.
    {
        $html .= '<div class="notice" role="status"><p>' . g2ml_setupE(g2ml_wizardText('setup.restore_link', 'Open this link to set a new password. It is shown only now, so use it before leaving this page. Anybody who has it can take over the account.')) . '</p>' // What it is.
            . '<p><a href="' . g2ml_setupE($result['link']) . '" rel="noreferrer">' . g2ml_setupE($result['link']) . '</a></p></div>'; // The link.
    }

    if ($closed === true) // The reset form answers "closed" meanwhile.
    {
        $html .= '<p>' . g2ml_setupE(g2ml_wizardText('setup.restore_closed', 'The site is closed for maintenance, so the link will not work until the site is open. You can open it with the button above.')) . '</p>'; // Said.
    }

    if ($accounts === null) // Could not be read.
    {
        return $html . '<div class="problem"><p>' . g2ml_setupE(g2ml_wizardText('setup.restore_unreadable', 'The accounts could not be read, so nothing can be restored just now.')) . '</p></div>'; // Said.
    }

    if (count($accounts) === 0) // Nobody to restore.
    {
        return $html . '<p>' . g2ml_setupE(g2ml_wizardText('setup.restore_none', 'No global administrator account can be restored: each one is switched off, suspended or erased, or there is none.')) . '</p>'; // Said.
    }

    $choices = ''; // One button to choose each account.

    foreach ($accounts as $account) // Each one.
    {
        $choices .= '<label><input type="radio" name="account" value="' . (string) (int) $account['userUID'] . '" required="required"> ' // Its number.
            . g2ml_setupE((string) $account['username'] . ' (' . g2ml_restoreMaskEmail((string) $account['email']) . ')') . '</label>'; // Name and partly hidden address.
    }

    $html .= '<p>' . g2ml_setupE(g2ml_wizardText('setup.restore_intro', 'Choose the global administrator account to restore. Its password stays as it is until a new one is set with the link. Every restore is recorded, and the other global administrators are told.')) . '</p>'; // What this does.

    // Two buttons on one form, so this is not built with g2ml_setupForm().
    $html .= '<form method="post" action="">' // Posted to this page only.
        . '<input type="hidden" name="_csrf" value="' . g2ml_setupE(g2ml_wizardCsrfToken()) . '">' // The CSRF code.
        . '<fieldset><legend>' . g2ml_setupE(g2ml_wizardText('setup.restore_which', 'Account')) . '</legend>' . $choices . '</fieldset>' // The choice.
        . '<button type="submit" name="action" value="restore_email">' . g2ml_setupE(g2ml_wizardText('setup.restore_email', 'Email the reset link')) . '</button> ' // The usual way.
        . '<button type="submit" name="action" value="restore_show" class="secondary">' . g2ml_setupE(g2ml_wizardText('setup.restore_show', 'Email is not working: show the link here')) . '</button>' // When e-mail is broken.
        . '</form>'; // End of form.

    return $html; // The block.
}
