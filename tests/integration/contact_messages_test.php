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
 * Integration tests — saved contact-form messages (#352, D-067, D-073)
 * ============================================================================
 *
 * The real contact page is posted to through the test web server, with a
 * stand-in mail system and with the table taken away; then the staff page's
 * changes, the clean-up, account export, account erasure and migration 055 are
 * run against the real database.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #352
 * ============================================================================
 */

// Types are checked strictly.
declare(strict_types=1); // Types are checked strictly.

// Without the database there is nothing to test.
if (!isset($db) || !($db instanceof mysqli)) // No database.
{
    return; // Nothing to register.
}

/**
 * The saved rows whose address ends @contact352.test, oldest first.
 *
 * @return array<int, array<string, mixed>>
 */
function g2mlContactTest_rows(mysqli $db): array // Declare the reader.
{
    // Every column.
    $result = $db->query("SELECT * FROM `tblContactMessages` WHERE `senderEmail` LIKE '%@contact352.test' ORDER BY `messageUID`");

    return $result->fetch_all(MYSQLI_ASSOC); // All of them.
}

/**
 * Remove every row these tests make.
 */
function g2mlContactTest_tidy(mysqli $db): void // Declare the clean-up.
{
    // The messages.
    $db->query("DELETE FROM `tblContactMessages` WHERE `senderEmail` LIKE '%@contact352.test'");
    // Attempt records, so the form limit never gets in the way.
    $db->query('DELETE FROM `tblFormAttempts`');
}

test('contact messages (#352): the form saves first, then e-mails, and tells the visitor what happened', function () use ($db): void // The first test.
{
    // The test web server and the database it uses.
    $site = g2mlDebugTest_site(); // The test web server.
    $host = getenv('G2ML_TEST_DB_HOST'); // The database host.

    if ($host === false || $host === '') // None set.
    {
        $host = '127.0.0.1'; // The usual address.
    }

    // A stand-in mail system: it refuses when the file exists, and notes how
    // many messages were already saved when it was called.
    $failFile = dirname($site['web']) . '/contact_mail_down'; // Its presence makes mail fail.
    $seenFile = dirname($site['web']) . '/contact_mail_seen'; // Holds the saved count seen.
    $stub = "\$GLOBALS['g2ml_email_send_override'] = function (string \$to, string \$subject, string \$body, string \$headers): bool {\n" // PHP added to the test site's settings file.
        . "    \$row = dbSelectOne(\"SELECT COUNT(*) AS `n` FROM `tblContactMessages` WHERE `senderEmail` LIKE '%@contact352.test'\");\n"
        . "    if (is_array(\$row)) { file_put_contents(" . var_export($seenFile, true) . ", (string) \$row['n']); }\n"
        . "    return !is_file(" . var_export($failFile, true) . ");\n"
        . "};\n";

    // One visitor's message.
    $send = function (string $who): string // Post the form as one visitor.
    {
        $response = g2mlCaptchaTest_submit('/index.php?route=contact', '/index.php?route=contact', [ // The real contact page.
            'contact_name'    => 'Ann <b>Sender</b>', // Markup is stripped on the way in.
            'contact_email'   => $who . '@contact352.test', // A marked address.
            'contact_subject' => 'A question', // A subject.
            'contact_message' => "First line\nSecond line", // Two lines.
        ]);

        return html_entity_decode($response['body'], ENT_QUOTES | ENT_HTML5, 'UTF-8'); // As read.
    };

    $renamed = false; // Whether the table has been taken away.

    try
    {
        g2mlDebugTest_credentials($site['web'], $host, $stub); // Install the stand-in.
        g2mlContactTest_tidy($db); // Start clean.

        // Saved and sent.
        $body = $send('both'); // Post it.
        assert_contains('Your message has been sent.', $body); // The usual words.
        assert_same('1', (string) file_get_contents($seenFile), 'Saved before the e-mail went'); // The mail system found one row.
        $rows = g2mlContactTest_rows($db); // What was saved.
        assert_same(1, count($rows)); // Exactly one.
        assert_same(['Ann Sender', 'both@contact352.test', 'A question', "First line\r\nSecond line", 'sent', 'test'], [ // The values expected.
            $rows[0]['senderName'], $rows[0]['senderEmail'], $rows[0]['subject'], // The values saved.
            str_replace(["\r\n", "\n"], "\r\n", $rows[0]['messageText']), $rows[0]['emailStatus'], $rows[0]['sourceCopy'], // Line endings made alike.
        ]);
        assert_same(['messageUID', 'senderName', 'senderEmail', 'subject', 'messageText', 'emailStatus', 'sourceCopy', 'receivedAt', 'handledAt', 'handledByUserUID'], array_keys($rows[0]), 'Nothing else is stored'); // The columns are exactly these.

        // Saved, e-mail refused.
        touch($failFile); // Mail now fails.
        $body = $send('unsent'); // Post it.
        assert_contains('We have saved your message, but we could not email it to our team.', $body); // Says what happened.
        assert_false(str_contains($body, 'id="contact-form"'), 'No form to send it twice'); // The form is gone.
        assert_same('failed', g2mlContactTest_rows($db)[1]['emailStatus']); // Recorded as failed.

        // Not saved, sent.
        unlink($failFile); // Mail works again.
        $db->query('RENAME TABLE `tblContactMessages` TO `tblContactMessages_g2ml352`'); // Take the table away.
        $renamed = true; // Remember to restore it.
        $body = $send('unsaved'); // Post it.
        assert_contains('Your message has been sent to our team by email. We could not also save a copy', $body); // Says it was not saved.

        // Neither.
        touch($failFile); // Mail fails too.
        $body = $send('neither'); // Post it.
        assert_contains('We could not send your message.', $body); // Says it was not sent.
        assert_contains('id="contact-form"', $body, 'Their words are still there');
    }
    finally
    {
        if ($renamed) // It was taken away.
        {
            $db->query('RENAME TABLE `tblContactMessages_g2ml352` TO `tblContactMessages`'); // Put it back.
        }

        foreach ([$failFile, $seenFile] as $file) // Both marker files.
        {
            if (is_file($file)) // It exists.
            {
                unlink($file); // Tidy.
            }
        }

        g2mlContactTest_tidy($db); // Remove rows.
        g2mlDebugTest_credentials($site['web'], $host); // The stand-in is removed.
    }
});

test('contact messages (#352): list, handled once, delete, and the clean-up by age', function () use ($db): void // The second test.
{
    require_once dirname(__DIR__, 2) . '/web/_functions/contact_messages.php'; // The code under test.

    $saved = getSetting('retention.enforcement_enabled', null); // Put back later.

    try
    {
        g2mlContactTest_tidy($db); // Start clean.
        $first  = g2ml_contactMessageSave('One', 'one@contact352.test', '', 'Hello', true); // A live message.
        $second = g2ml_contactMessageSave("Bad \xff byte", 'two@contact352.test', 'S', 'Text', false); // A test-site one with a bad byte.
        assert_true(is_int($first) && is_int($second), 'Both saved'); // Numbers came back.
        assert_same('pending', g2ml_contactMessageGet($first)['emailStatus']); // No e-mail result yet.
        assert_true(g2ml_contactMessageCount() >= 2); // Counted.
        assert_true(count(g2ml_contactMessageList(1)) >= 2); // Listed.

        // Handled once.
        assert_same(true, g2ml_contactMessageApply($first, 'handled', 1)['success']); // First time works.
        assert_same('no_change', g2ml_contactMessageApply($first, 'handled', 1)['errorCode']); // Second does nothing.
        assert_true(g2ml_contactMessageGet($first)['handledAt'] !== null); // Dated.
        assert_same('invalid', g2ml_contactMessageApply($first, 'other', 1)['errorCode']); // Unknown changes are refused.

        // Either side of 12 months.
        $db->query("UPDATE `tblContactMessages` SET `receivedAt` = DATE_SUB(NOW(), INTERVAL 12 MONTH) - INTERVAL 1 DAY WHERE `messageUID` = " . (int) $first); // Just older than 12 months.
        $db->query("UPDATE `tblContactMessages` SET `receivedAt` = DATE_SUB(NOW(), INTERVAL 12 MONTH) + INTERVAL 1 DAY WHERE `messageUID` = " . (int) $second); // Just younger.

        setSetting('retention.enforcement_enabled', false, 'System'); // Clean-up off.
        g2ml_cronRunRetentionJob(30, 500, false); // Run it.
        assert_same(2, count(g2mlContactTest_rows($db)), 'Switched off: nothing goes'); // Both stay.

        assert_same(['skipped' => 'disabled'], g2ml_retentionPurgeContactMessages(0, 500, microtime(true) + 30)); // A period of 0.
        assert_same(2, count(g2mlContactTest_rows($db)), '0 means never'); // Both stay.

        setSetting('retention.enforcement_enabled', true, 'System'); // Clean-up on.
        $report = g2ml_cronRunRetentionJob(30, 500, false); // Run it.
        assert_false(isset($report['failed'])); // No failure.
        assert_same([(string) $second], array_map('strval', array_column(g2mlContactTest_rows($db), 'messageUID'))); // Only the younger one is left.

        // Delete.
        assert_same(true, g2ml_contactMessageApply($second, 'delete', 1)['success']); // Staff delete it.
        assert_same('no_change', g2ml_contactMessageApply($second, 'delete', 1)['errorCode']); // Nothing left to delete.
        assert_same(null, g2ml_contactMessageGet($second)); // Gone.
    }
    finally
    {
        setSetting('retention.enforcement_enabled', $saved, 'System'); // Put the switch back.
        g2mlContactTest_tidy($db); // Remove rows.
        $db->query("DELETE FROM `tblActivityLog` WHERE `logAction` IN ('contact_message_handled', 'contact_message_deleted')"); // Remove the records made.
    }
});

test('contact messages (#352): export and erasure take only the exact confirmed address', function () use ($db): void // The third test.
{
    require_once dirname(__DIR__, 2) . '/web/_functions/data_rights.php'; // The code under test.

    // The account's address, a look-alike the database calls equal, and another.
    $mine  = 'jose@contact352.test'; // The account's address.
    $other = "jos\u{00e9}@contact352.test"; // With an accented letter.
    $made  = []; // Accounts made here.

    try
    {
        foreach ([[1, true], [0, false]] as [$verified, $takes]) // Confirmed, then unconfirmed.
        {
            g2mlContactTest_tidy($db); // Start clean.
            $db->query("INSERT INTO `tblUsers` (`orgHandle`, `username`, `email`, `passwordHash`, `firstName`, `lastName`, `isActive`, `emailVerified`, `termsAcceptedAt`) VALUES ('[default]', 'contact352u" . $verified . "', '" . $mine . "', 'x', 'Jose', 'Tester', 1, " . $verified . ", NOW())"); // The account.
            $userUID = (int) $db->insert_id; // Its number.
            $made[]  = $userUID; // Remember it.

            g2ml_contactMessageSave('Mine', 'JOSE@contact352.test', 's', 'my words', true); // Theirs, in capitals.
            g2ml_contactMessageSave('Other', $other, 's', 'their words', true); // Somebody else's.
            g2ml_contactMessageSave('Third', 'xjose@contact352.test', 's', 'third words', true); // A longer address.

            $export = g2ml_requestDataExport($userUID); // Make the export.
            assert_same(true, $export['success']); // It worked.
            $row  = $db->query('SELECT `exportFilePath` FROM `tblDataDeletionRequests` WHERE `requestUID` = ' . (int) $export['requestUID'])->fetch_assoc(); // Where the file is.
            $data = json_decode((string) file_get_contents($row['exportFilePath']), true); // Read it.
            unlink($row['exportFilePath']); // Remove the file.
            $texts = array_column($data['data']['contact_messages'], 'messageText'); // The messages in it.

            if ($takes) // Confirmed address.
            {
                assert_same(['my words'], $texts); // Only theirs.
            }
            else
            {
                assert_same([], $texts, 'An unconfirmed address proves nothing'); // Unconfirmed.
            }

            assert_same(true, g2ml_anonymiseUserData($userUID)); // Erase the account.
            $left = array_column(g2mlContactTest_rows($db), 'messageText'); // What is left.

            if ($takes) // Confirmed address.
            {
                assert_same(['their words', 'third words'], $left); // Only theirs went.
            }
            else
            {
                assert_same(['my words', 'their words', 'third words'], $left); // Nothing went.
            }

            // Free the address for the next turn.
            $db->query("UPDATE `tblUsers` SET `email` = CONCAT('done', `userUID`, '@example.test') WHERE `userUID` = " . $userUID);
        }
    }
    finally
    {
        g2mlContactTest_tidy($db); // Remove rows.

        foreach ($made as $userUID) // Each account made.
        {
            $db->query('DELETE FROM `tblDataDeletionRequests` WHERE `userUID` = ' . $userUID); // Its requests.
            $db->query('DELETE FROM `tblUsers` WHERE `userUID` = ' . $userUID); // The account.
        }
    }
});

test('contact messages (#352): a form that is too long is refused and keeps what was typed', function () use ($db): void // Limits on the real page.
{
    $site = g2mlDebugTest_site(); // The test web server.
    $host = getenv('G2ML_TEST_DB_HOST'); // The database host.

    if ($host === false || $host === '') // None set.
    {
        $host = '127.0.0.1'; // The usual address.
    }

    try
    {
        g2mlDebugTest_credentials($site['web'], $host); // The usual settings.
        g2mlContactTest_tidy($db); // Start clean.

        $name     = str_repeat('n', 201); // One too many.
        $subject  = str_repeat('s', 201); // One too many.
        $message  = str_repeat('m', 10001); // One too many.
        $response = g2mlCaptchaTest_submit('/index.php?route=contact', '/index.php?route=contact', [ // The real contact page.
            'contact_name'    => $name, // Long.
            'contact_email'   => 'long@contact352.test', // Fine.
            'contact_subject' => $subject, // Long.
            'contact_message' => $message, // Long.
        ]);
        $body = html_entity_decode($response['body'], ENT_QUOTES | ENT_HTML5, 'UTF-8'); // As read.

        assert_contains('Please shorten your name. It can be up to 200 characters.', $body); // Says what.
        assert_contains('Please shorten the subject. It can be up to 200 characters.', $body); // Says what.
        assert_contains('Please shorten your message. It can be up to 10,000 characters.', $body); // Says what.

        foreach ([$name, $subject, $message, 'long@contact352.test'] as $typed) // Everything typed.
        {
            assert_contains($typed, $body); // Still in the form.
        }

        foreach (['200', '254', '10000'] as $limit) // The browser's limits.
        {
            assert_contains('maxlength="' . $limit . '"', $body); // On the form.
        }

        assert_same(0, count(g2mlContactTest_rows($db)), 'Nothing is saved'); // Refused.
    }
    finally
    {
        g2mlContactTest_tidy($db); // Remove rows.
    }
});

test('contact messages (#352): export and erasure carry on without the table, and stop on any other fault', function () use ($db): void // Database faults.
{
    require_once dirname(__DIR__, 2) . '/web/_functions/data_rights.php'; // The code under test.

    $userUID = 0; // The account made here.
    $renamed = false; // Whether the table is away.
    $column  = false; // Whether the column is renamed.

    try
    {
        $db->query("INSERT INTO `tblUsers` (`orgHandle`, `username`, `email`, `passwordHash`, `firstName`, `lastName`, `isActive`, `emailVerified`, `termsAcceptedAt`) VALUES ('[default]', 'contact352f', 'fault@contact352.test', 'x', 'Fay', 'Tester', 1, 1, NOW())"); // A confirmed account.
        $userUID = (int) $db->insert_id; // Its number.

        // A different fault: a column the queries need is gone (error 1054).
        $db->query('ALTER TABLE `tblContactMessages` RENAME COLUMN `senderEmail` TO `senderEmail352`'); // Break it.
        $column = true; // Remember.
        assert_same(false, g2ml_requestDataExport($userUID)['success']); // The export fails.
        assert_same(false, g2ml_anonymiseUserData($userUID)); // The erasure fails.
        $row = $db->query('SELECT `email` FROM `tblUsers` WHERE `userUID` = ' . $userUID)->fetch_assoc(); // The account.
        assert_same('fault@contact352.test', $row['email'], 'Nothing was erased'); // Rolled back.
        $db->query('ALTER TABLE `tblContactMessages` RENAME COLUMN `senderEmail352` TO `senderEmail`'); // Mend it.
        $column = false; // Mended.

        // No table at all (error 1146).
        $db->query('RENAME TABLE `tblContactMessages` TO `tblContactMessages_g2ml352`'); // Take it away.
        $renamed = true; // Remember.
        $export = g2ml_requestDataExport($userUID); // Make the export.
        assert_same(true, $export['success']); // It works.
        $row  = $db->query('SELECT `exportFilePath` FROM `tblDataDeletionRequests` WHERE `requestUID` = ' . (int) $export['requestUID'])->fetch_assoc(); // Where the file is.
        $data = json_decode((string) file_get_contents($row['exportFilePath']), true); // Read it.
        assert_same([], $data['data']['contact_messages']); // No messages.
        assert_same(true, g2ml_anonymiseUserData($userUID)); // The erasure works.
        $row = $db->query('SELECT `email` FROM `tblUsers` WHERE `userUID` = ' . $userUID)->fetch_assoc(); // The account.
        assert_true($row['email'] !== 'fault@contact352.test', 'The account is erased'); // Changed.
    }
    finally
    {
        if ($column) // Still broken.
        {
            $db->query('ALTER TABLE `tblContactMessages` RENAME COLUMN `senderEmail352` TO `senderEmail`'); // Mend it.
        }

        if ($renamed) // Still away.
        {
            $db->query('RENAME TABLE `tblContactMessages_g2ml352` TO `tblContactMessages`'); // Put it back.
        }

        if ($userUID > 0) // It was made.
        {
            $db->query('DELETE FROM `tblDataDeletionRequests` WHERE `userUID` = ' . $userUID); // Its requests.
            $db->query('DELETE FROM `tblUsers` WHERE `userUID` = ' . $userUID); // The account.
        }
    }
});

test('contact messages (#352): migration 055 makes the same table and can run twice', function () use ($db): void // The fourth test.
{
    $migration = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_sql/migrations/055_contact_messages.sql'); // The migration file.
    $start     = (int) strpos($migration, 'CREATE TABLE IF NOT EXISTS `'); // Where the statement starts.
    $create    = rtrim(trim(substr($migration, $start)), ';'); // Without its semicolon.
    $shape     = function () use ($db): string // Reads a table's definition.
    {
        return $db->query('SHOW CREATE TABLE `tblContactMessages`')->fetch_row()[1]; // As the server has it.
    };
    $before = $shape(); // From the schema file.

    $db->query('RENAME TABLE `tblContactMessages` TO `tblContactMessages_g2ml352`'); // Set the schema's table aside.

    try
    {
        assert_true($db->query($create) !== false, 'First run'); // Creates it.
        assert_true($db->query($create) !== false, 'Second run'); // Does nothing, without error.
        assert_same(preg_replace('/ AUTO_INCREMENT=\d+/', '', $before), $shape()); // Same shape.
    }
    finally
    {
        $db->query('DROP TABLE IF EXISTS `tblContactMessages`'); // Remove the copy.
        $db->query('RENAME TABLE `tblContactMessages_g2ml352` TO `tblContactMessages`'); // Put the original back.
    }
});
