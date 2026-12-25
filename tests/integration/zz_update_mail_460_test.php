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
 * 🧪 Database test — the e-mail after an install really is sent (#460)
 * ============================================================================
 *
 * The Updates screen e-mails the global administrators after the page has gone.
 * It used to do that in a shutdown function, which runs after the database
 * connection is closed, so no address could be read and nothing was sent. This
 * runs one such request in its own process and looks for the message.
 *
 * Every value is invented.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #460
 * ============================================================================
 */

declare(strict_types=1); // Exact types only.

// $db comes from tests/run_integration.php.
if (!isset($db) || !($db instanceof mysqli)) // No database.
{
    return; // Nothing to run.
}

test('#460: the e-mail about an install reaches the global administrators after the page', function () use ($db): void
{
    $work    = sys_get_temp_dir() . '/g2ml_460_' . bin2hex(random_bytes(6)); // A throwaway copy folder.
    $capture = $work . '/mail.txt'; // Where the stand-in mail program writes.
    $address = 'ga460-' . bin2hex(random_bytes(4)) . '@ga460.test'; // Invented.
    mkdir($work . '/_logs', 0700, true); // The report writes its log line here.

    $others = []; // Administrators other tests left, suspended for the time: only twenty are e-mailed.

    foreach ($db->query("SELECT `userUID` FROM `tblUsers` WHERE `role` = 'GlobalAdmin' AND `isSuspended` = 0")->fetch_all(MYSQLI_ASSOC) as $row) // Each.
    {
        $others[] = (int) $row['userUID']; // Remembered.
        $db->query('UPDATE `tblUsers` SET `isSuspended` = 1 WHERE `userUID` = ' . (int) $row['userUID']); // Set aside.
    }

    $db->query("INSERT INTO `tblUsers` (`orgHandle`, `username`, `email`, `passwordHash`, `role`, `isActive`, `isSuspended`, `emailVerified`) VALUES ('[default]', 'ga460', '" . $address . "', 'x', 'GlobalAdmin', 1, 0, 1)"); // One global administrator.
    $userUID = (int) $db->insert_id; // Theirs.

    try // Always tidy up.
    {
        $command = escapeshellarg(PHP_BINARY) . ' -d ' . escapeshellarg('sendmail_path=/bin/cat >> ' . $capture) . ' ' . escapeshellarg(dirname(__DIR__) . '/fixtures/update_mail_worker.php') . ' ' . escapeshellarg($work) . ' 2>&1'; // One request.
        $output  = (string) shell_exec($command); // Run it.
        $sent    = ''; // Nothing yet.

        if (is_file($capture)) // Something was handed to the mail program.
        {
            $sent = (string) file_get_contents($capture); // Read it.
        }

        assert_contains($address, $sent, 'no e-mail was sent; the request printed: ' . $output); // Told.
    }
    finally // Always.
    {
        $db->query('DELETE FROM `tblUsers` WHERE `userUID` = ' . $userUID); // The invented account.
        shell_exec('rm -rf ' . escapeshellarg($work)); // The folder.

        foreach ($others as $other) // Each set aside.
        {
            $db->query('UPDATE `tblUsers` SET `isSuspended` = 0 WHERE `userUID` = ' . $other); // Put back.
        }
    }
});

test('#460: the dashboard sends that e-mail as its last step, after the page has been printed', function (): void
{
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/web/Go2My.Link/_admin/public_html/index.php'); // The front controller.
    $footer = strpos($source, "    echo \$pageHtml;\n    require_once G2ML_INCLUDES . DIRECTORY_SEPARATOR . 'footer.php';"); // Where the page ends.
    $send   = strpos($source, 'g2ml_sendPendingUpdateNotices();'); // The send.

    assert_true($footer !== false && $send !== false && $send > $footer, 'the send must come after the footer'); // In that order.
});
