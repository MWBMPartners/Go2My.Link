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
 * Integration tests: accepting the Terms and the age box at sign-up (#355)
 * ============================================================================
 * Uses helpers from the earlier test files (unfinished controls, captcha and
 * visitor limits), which the runner has already loaded by name order.
 */

require_once dirname(__DIR__, 2) . '/web/_functions/auth.php'; // The code under test.
require_once dirname(__DIR__, 2) . '/web/_functions/data_rights.php'; // Export and erasure.

test('sign-up terms (#355): no account without both confirmations, and both are recorded', function () use ($db): void // The server rule.
{
    $email = 'terms' . bin2hex(random_bytes(6)) . '@terms355.test'; // A new address.
    $count = 'SELECT COUNT(*) FROM `tblUsers` WHERE `email` = ?'; // Accounts for it.

    try
    {
        foreach (array(array(false, false), array(true, false), array(false, true)) as $ticks) // Every incomplete case.
        {
            $result = registerUser($email, 'Right-Password-355!', 'Terms', 'Tester', $ticks[0], $ticks[1]); // Try it.
            assert_same(false, $result['success']); // Refused.
        }

        assert_same(false, registerUser($email, 'Right-Password-355!', 'Terms', 'Tester')['success']); // Leaving them out refuses too.
        assert_same(0, g2mlCaptchaTest_count($db, $count, $email)); // Nothing made.

        $result = registerUser($email, 'Right-Password-355!', 'Terms', 'Tester', true, true); // Both given.
        assert_same(true, $result['success']); // Made.
        $row = g2mlUnfinishedTest_row($db, 'SELECT `termsAcceptedAt`, `termsVersion` FROM `tblUsers` WHERE `email` = ?', array($email)); // What was saved.
        assert_true($row['termsAcceptedAt'] !== null); // A time.
        assert_same(g2ml_currentTermsVersion(), $row['termsVersion']); // The current version.

        $uid = (int) $result['userUID']; // The account.
        $export = g2ml_requestDataExport($uid); // Ask for a copy.
        assert_true($export['success'], 'The export failed'); // It was made.
        $saved = $db->query('SELECT `exportFilePath` FROM `tblDataDeletionRequests` WHERE `userUID` = ' . $uid)->fetch_row(); // Where it is.
        $data  = json_decode((string) file_get_contents((string) $saved[0]), true); // Read the copy.
        unlink((string) $saved[0]); // Remove the file.
        assert_contains($row['termsAcceptedAt'], json_encode($data)); // The time is in it.
        assert_contains('"termsVersion":"' . $row['termsVersion'] . '"', json_encode($data)); // So is the version.
    }
    finally
    {
        $db->query("DELETE FROM `tblDataDeletionRequests` WHERE `userUID` IN (SELECT `userUID` FROM `tblUsers` WHERE `email` LIKE '%@terms355.test')"); // Requests.
        $db->query("DELETE FROM `tblUsers` WHERE `email` LIKE '%@terms355.test'"); // Accounts.
    }
});

test('sign-up terms (#355): the page refuses unticked boxes and keeps what was typed', function () use ($db): void // The form.
{
    g2mlCaptchaTest_forgetAttempts($db); // Start with no counted attempts.
    $email  = 'page' . bin2hex(random_bytes(6)) . '@terms355.test'; // A new address.
    $fields = array('first_name' => 'Typed', 'last_name' => 'Person', 'email' => $email, 'password' => 'Right-Password-355!', 'confirm_password' => 'Right-Password-355!'); // No boxes.

    try
    {
        $page = g2mlUnfinishedTest_submit('main', '/index.php?route=register', 'register-form', $fields + array('accept_terms' => '1')); // Age left out.
        assert_same(0, g2mlCaptchaTest_count($db, 'SELECT COUNT(*) FROM `tblUsers` WHERE `email` = ?', $email)); // No account.
        assert_contains('id="reg-confirm-age-error"', $page['body']); // The message is tied to the box.
        assert_contains('aria-describedby="reg-confirm-age-error"', $page['body']); // And announced with it.
        assert_true(!str_contains($page['body'], 'id="reg-accept-terms-error"')); // The ticked box has none.
        assert_contains('name="accept_terms" required checked', $page['body']); // The tick is kept.
        assert_true(!str_contains($page['body'], 'name="confirm_age" required checked')); // Nothing is ticked for them.
        assert_contains('value="Typed"', $page['body']); // The name is kept.
        assert_contains('value="' . $email . '"', $page['body']); // So is the address.
    }
    finally
    {
        $db->query("DELETE FROM `tblUsers` WHERE `email` LIKE '%@terms355.test'"); // Clean up.
    }
});

test('sign-up terms (#355): erasure empties the record, and migration 056 can run twice', function () use ($db): void // The rest.
{
    $email = 'erase' . bin2hex(random_bytes(6)) . '@terms355.test'; // A new address.
    $uid   = (int) registerUser($email, 'Right-Password-355!', 'Erase', 'Tester', true, true)['userUID']; // A new account.

    try
    {
        g2ml_anonymiseUserData($uid); // Erase it.
        $row = g2mlUnfinishedTest_row($db, 'SELECT `termsAcceptedAt`, `termsVersion` FROM `tblUsers` WHERE `userUID` = ?', array((string) $uid)); // After.
        assert_same(null, $row['termsAcceptedAt']); // Emptied.
        assert_same(null, $row['termsVersion']); // Emptied.
    }
    finally
    {
        $db->query('DELETE FROM `tblUsers` WHERE `userUID` = ' . $uid); // Clean up.
    }

    $shape = function () use ($db): string // The table's definition.
    {
        return preg_replace('/ AUTO_INCREMENT=\d+/', '', $db->query('SHOW CREATE TABLE `tblUsers`')->fetch_row()[1]); // Without the counter.
    };
    $before = $shape(); // From the schema file.
    $sql    = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_sql/migrations/056_terms_acceptance.sql'); // The migration.
    $db->query('ALTER TABLE `tblUsers` DROP COLUMN `termsVersion`, DROP COLUMN `termsAcceptedAt`'); // As an older database.
    assert_same(false, g2ml_termsColumnsExist($db)); // Seen as missing.

    preg_match_all('~^(CREATE PROCEDURE .*?^END)//~ms', $sql, $procedures); // The two procedure bodies.
    assert_same(2, count($procedures[1])); // Both found.

    foreach (array(1, 2) as $run) // Twice.
    {
        foreach ($procedures[1] as $create) // Each column.
        {
            preg_match('~CREATE PROCEDURE `([A-Za-z0-9_]+)`~', $create, $name); // Its name.
            assert_true($db->query($create) !== false, 'create ' . $run); // Defined.
            assert_true($db->query('CALL `' . $name[1] . '`()') !== false, 'call ' . $run); // Run.
            assert_true($db->query('DROP PROCEDURE `' . $name[1] . '`') !== false, 'drop ' . $run); // Removed.
        }
    }

    assert_same($before, $shape()); // Same shape as a new install.
});
