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
 * 🚨 Go2My.Link — Telling people about administrator accounts (#456, D-172)
 * ============================================================================
 *
 * Shared by the emergency ways back in: the setup wizard's "restore a global
 * administrator", the staff page that gives an organisation a new
 * administrator, and the warnings on the dashboard's home page.
 *
 *   - g2ml_globalAdminAddresses()  who is told
 *   - g2ml_sendAdminNotices()      one e-mail each
 *   - g2ml_sendAdminNoticesAfterAnswer()  the same, kept until the page has gone
 *   - g2ml_sendPendingAdminNotices()      ... and sent by the front controller
 *   - g2ml_recentAdminRestores()   what the dashboard shows for 30 days
 *   - g2ml_usableGlobalAdminCount() how many could sign in today
 *
 * E-mail may be the very thing that is broken, so a message that cannot be
 * sent never stops the work. The dashboard notice is the second way people
 * hear of it.
 *
 * Dependencies: db_query.php, effective_role.php; email.php for sending.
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

require_once __DIR__ . DIRECTORY_SEPARATOR . 'effective_role.php'; // The role in effect now (#382).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php';  // The server log, addresses masked.

/**
 * How a password reset link made by the setup wizard begins. The stored
 * fingerprint covers the whole link, so an ordinary link cannot be turned into
 * one of these by adding the word.
 */
const G2ML_SERVER_RESET_PREFIX = 'server-';

/** After this many seconds of sending notices, no further one is started. */
const G2ML_ADMIN_NOTICE_SECONDS = 5;

/**
 * What is stored for a password reset link: its SHA-256 fingerprint, never the
 * link. A link the setup wizard made is stored with the same word in front, so
 * that "Forgot password" can tell it apart and leave it alone (#456).
 *
 * @param  string $token  The secret part of the link.
 * @return string
 */
function g2ml_resetTokenFingerprint(string $token): string
{
    $fingerprint = hash('sha256', $token); // The fingerprint.

    if (str_starts_with($token, G2ML_SERVER_RESET_PREFIX)) // Made by the setup wizard.
    {
        return G2ML_SERVER_RESET_PREFIX . $fingerprint; // Marked.
    }

    return $fingerprint; // An ordinary link.
}

/** How long the dashboard keeps showing that an administrator was restored, in days. */
const G2ML_ADMIN_RESTORE_NOTICE_DAYS = 30;

/**
 * The e-mail addresses of every global administrator who is switched on and
 * not suspended.
 *
 * @return array<int, string>  Empty when there are none or they cannot be read.
 */
function g2ml_globalAdminAddresses(): array
{
    $rows = dbSelect('SELECT `u`.`email` FROM `tblUsers` AS `u` WHERE ' . g2ml_effectiveRoleSQL('u') . " = 'GlobalAdmin' AND `u`.`isActive` = 1 AND `u`.`isSuspended` = 0 AND `u`.`passwordHash` <> '' ORDER BY `u`.`userUID` LIMIT 20", '', []); // Twenty at most.
    $addresses = []; // None yet.

    if (!is_array($rows)) // Could not be read.
    {
        return $addresses; // Nobody.
    }

    foreach ($rows as $row) // Each administrator.
    {
        $addresses[] = (string) $row['email']; // Their address.
    }

    return $addresses; // All of them.
}

/**
 * Send the same short message to several people, one e-mail each, so no
 * address is shown to the others. A message that cannot be sent is counted,
 * never thrown. Once the time allowed has passed, no further message is
 * started, and the rest are counted as not sent: a mail system that hangs must
 * not keep somebody waiting for each person in turn.
 *
 * @param  array<int, string> $addresses  Who to tell.
 * @param  string             $subject    The subject line.
 * @param  string             $heading    The heading inside the message.
 * @param  array<int, string> $lines      The sentences, in order.
 * @param  int                $seconds    The time allowed.
 * @return array{sent: int, failed: int}
 */
function g2ml_sendAdminNotices(array $addresses, string $subject, string $heading, array $lines, int $seconds = G2ML_ADMIN_NOTICE_SECONDS): array
{
    $count = ['sent' => 0, 'failed' => 0]; // Nothing yet.

    $stopAt = microtime(true) + $seconds; // When to stop starting new ones.

    foreach (array_unique($addresses) as $address) // Each person once.
    {
        if (microtime(true) >= $stopAt) // Out of time.
        {
            g2ml_serverLog('[Go2My.Link] ERROR: an administrator notice was not sent, because sending the earlier ones took too long.'); // Written down.
            $count['failed'] = $count['failed'] + 1; // Counted as not sent.
            continue; // The rest are counted the same way.
        }

        $worked = false; // Until it goes.

        try // A mail fault never stops the work.
        {
            $worked = g2ml_sendEmail($address, $subject, 'admin_account_event', ['mailHeading' => $heading, 'mailLines' => $lines]); // Sent.
        }
        catch (\Throwable $problem) // Anything at all.
        {
            g2ml_serverLog('[Go2My.Link] ERROR: an administrator notice could not be sent: ' . $problem->getMessage()); // Written down.
        }

        if ($worked) // Accepted by the mail system.
        {
            $count['sent'] = $count['sent'] + 1; // One more.
        }
        else
        {
            $count['failed'] = $count['failed'] + 1; // One more.
        }
    }

    return $count; // What happened.
}

/**
 * Keep a message to be sent once the page has gone. The dashboard's front
 * controller calls g2ml_sendPendingAdminNotices() as its last step.
 *
 * Not register_shutdown_function(): by the time such a function runs, the
 * database connection has been closed (closeDB() was registered first), and
 * the mail code, which reads and records, then fails for every message.
 *
 * @param  array{addresses: array<int, string>, subject: string, heading: string, lines: array<int, string>} $message
 * @return void
 */
function g2ml_sendAdminNoticesAfterAnswer(array $message): void
{
    $GLOBALS['_g2ml_after_answer'] = $message; // Sent by the front controller.
}

/**
 * Send the message kept by g2ml_sendAdminNoticesAfterAnswer(), if any, after
 * pushing the answer out, so a slow mail system never keeps the page waiting.
 * Where the server cannot finish an answer early, the output is only flushed,
 * and the time limit on the notices bounds any wait.
 *
 * @return void
 */
function g2ml_sendPendingAdminNotices(): void
{
    if (!isset($GLOBALS['_g2ml_after_answer'])) // Nothing waiting.
    {
        return;
    }

    $message = $GLOBALS['_g2ml_after_answer']; // Taken once.
    unset($GLOBALS['_g2ml_after_answer']);
    ignore_user_abort(true); // Send them even if the person leaves.

    if (session_status() === PHP_SESSION_ACTIVE) // The next click need not wait.
    {
        session_write_close();
    }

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

    g2ml_sendAdminNotices($message['addresses'], $message['subject'], $message['heading'], $message['lines']); // Now.
}

/**
 * The administrator accounts restored through the setup wizard lately, newest
 * first.
 *
 * @return array<int, array{createdAt: string, username: string}>|null  Null when it cannot be read.
 */
function g2ml_recentAdminRestores(): ?array
{
    $rows = dbSelect(
        // The account may have been erased since, so its name is optional.
        'SELECT `l`.`createdAt`, `u`.`username` FROM `tblActivityLog` AS `l` LEFT JOIN `tblUsers` AS `u` ON `u`.`userUID` = `l`.`userUID` '
        . "WHERE `l`.`logAction` = 'admin_restore' AND `l`.`createdAt` >= DATE_SUB(NOW(), INTERVAL ? DAY) ORDER BY `l`.`createdAt` DESC LIMIT 10", // Found through the action's index.
        'i',
        [G2ML_ADMIN_RESTORE_NOTICE_DAYS]
    );

    if (!is_array($rows)) // Could not be read.
    {
        return null; // Not known.
    }

    $restores = []; // None yet.

    foreach ($rows as $row) // Each record.
    {
        $restores[] = ['createdAt' => (string) $row['createdAt'], 'username' => (string) $row['username']]; // When and which.
    }

    return $restores; // The list.
}

/**
 * How many global administrators could really sign in today: switched on, not
 * suspended, not erased, e-mail confirmed and no forced password change.
 *
 * @return int|null  Null when it cannot be read.
 */
function g2ml_usableGlobalAdminCount(): ?int
{
    $row = dbSelectOne(
        'SELECT COUNT(*) AS `total` FROM `tblUsers` AS `u` WHERE ' . g2ml_effectiveRoleSQL('u') . " = 'GlobalAdmin' " // Global administrators now...
        . "AND `u`.`isActive` = 1 AND `u`.`isSuspended` = 0 AND `u`.`passwordHash` <> '' AND `u`.`emailVerified` = 1 AND `u`.`forcePasswordReset` = 0", // ...who can sign in.
        '',
        []
    );

    if (!is_array($row)) // Could not be read.
    {
        return null; // Not known.
    }

    return (int) $row['total']; // The number.
}
