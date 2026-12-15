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
 * Unit tests — the upgrade ledger and run lock, the parts with no database
 * (piece W3, #383; web/_functions/setup/ledger.php)
 * ============================================================================
 *
 * Checks the file checksum, the step name, the cleaning of the one sentence the
 * ledger may store, the decision table that says what to do about a step, and
 * that the three SQL files (schema 060, migration 060, undo 060) exist, agree
 * and follow the house rules. The database side is
 * tests/integration/ledger_test.php.
 *
 * Helper names start g2ml_w3u_ so they cannot clash with other test files.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383 (W3)
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/web/_functions/setup/ledger.php';

/**
 * The text of a file under web/_sql.
 *
 * @param  string $relative The path under web/_sql.
 * @return string
 */
function g2ml_w3u_read(string $relative): string
{
    return (string) file_get_contents(dirname(__DIR__, 2) . '/web/_sql/' . $relative);
}

// The checksum of a file is the same whatever line endings it uses and whether or not it starts with a byte-order mark.
test('ledger (W3): the checksum ignores line endings and a byte-order mark', function (): void
{
    $unix = g2ml_ledgerChecksumText("SELECT 1;\nSELECT 2;\n");

    // The checksum is 64 characters long, and unchanged by Windows or old Mac line endings or a byte-order mark, but changed by different text.
    assert_same(64, strlen($unix));
    assert_same($unix, g2ml_ledgerChecksumText("SELECT 1;\r\nSELECT 2;\r\n"));
    assert_same($unix, g2ml_ledgerChecksumText("SELECT 1;\rSELECT 2;\r"));
    assert_same($unix, g2ml_ledgerChecksumText("\xEF\xBB\xBFSELECT 1;\nSELECT 2;\n"));
    assert_not_same($unix, g2ml_ledgerChecksumText("SELECT 1;\nSELECT 3;\n"));
    assert_same(hash('sha256', "a\nb"), g2ml_ledgerChecksumText("a\r\nb"));
});

// The checksum of a file is the checksum of its text; a missing file and a folder give an empty string.
test('ledger (W3): the checksum of a file, and of a missing file', function (): void
{
    $path = dirname(__DIR__, 2) . '/web/_sql/schema/060_upgrade_ledger.sql';

    // Compare the file checksum with the text checksum, then try a missing file and a folder.
    assert_same(g2ml_ledgerChecksumText((string) file_get_contents($path)), g2ml_ledgerChecksumFile($path));
    assert_same('', g2ml_ledgerChecksumFile($path . '.missing'));
    assert_same('', g2ml_ledgerChecksumFile(dirname($path)));
});

// A step name is the kind, a colon and the file name without its folder or ending.
test('ledger (W3): step names', function (): void
{
    assert_same('migration:060_upgrade_ledger', g2ml_ledgerStepID('migration', '060_upgrade_ledger.sql'));
    assert_same('migration:060_upgrade_ledger', g2ml_ledgerStepID('migration', 'web/_sql/migrations/060_upgrade_ledger.SQL'));
    assert_same('seed:018_x', g2ml_ledgerStepID('seed', 'C:\\folder\\018_x.sql'));
    assert_same('schema:noextension', g2ml_ledgerStepID('schema', 'noextension'));
});

// Quoted values, quoted names and network addresses in an error message are replaced by markers.
test('ledger (W3): the sentence is cleaned before it is stored', function (): void
{
    assert_same("Duplicate entry '[removed]' for key '[removed]'", g2ml_ledgerCleanMessage("Duplicate entry 'jo@example.com' for key 'UQ_email'"));
    assert_same('Cannot reach [address] now', g2ml_ledgerCleanMessage('Cannot reach 192.168.10.4 now'));
    assert_same('A "[removed]" and `[removed]`', g2ml_ledgerCleanMessage('A "secret" and `tblUsers`'));
    assert_same('one line two', g2ml_ledgerCleanMessage("one line\n\ttwo"));
    assert_same(500, strlen(g2ml_ledgerCleanMessage(str_repeat('x', 900))));
    assert_same('', g2ml_ledgerCleanMessage("   \n  "));
});

test('ledger (W3): e-mail and IPv6 addresses are masked, and text after an unmatched quote is cut', function (): void
{
    assert_same('Mail to [email] failed', g2ml_ledgerCleanMessage('Mail to jo.smith+x@example.co.uk failed'));
    assert_same('Cannot reach [address] now', g2ml_ledgerCleanMessage('Cannot reach 2001:db8::1 now'));
    assert_same('Cannot reach [address] now', g2ml_ledgerCleanMessage('Cannot reach ::1 now'));
    assert_same('Cannot reach [address] now', g2ml_ledgerCleanMessage('Cannot reach fe80::1ff:fe23:4567:890a now'));
    assert_same('Cannot reach [address] now', g2ml_ledgerCleanMessage('Cannot reach ::ffff:10.0.0.1 now'));
    assert_same('Cannot reach [address] now', g2ml_ledgerCleanMessage('Cannot reach 2001:0db8:85a3:0000:0000:8a2e:0370:7334 now'));
    assert_same('Duplicate entry [removed]', g2ml_ledgerCleanMessage("Duplicate entry 'abc-secret"));
    assert_same("Duplicate [removed]", g2ml_ledgerCleanMessage('Duplicate "abc-secret and more'));
    assert_same("Value '[removed]' then [removed]", g2ml_ledgerCleanMessage("Value 'one' then 'two"));
    assert_same('Name [removed]', g2ml_ledgerCleanMessage('Name `broken'));
    assert_false(str_contains(g2ml_ledgerCleanMessage("Duplicate entry 'jo@example.com"), 'jo@'));
    // Plain sentences with no quote or address are left alone.
    assert_same('Step 3 of 5 finished at 10 seconds', g2ml_ledgerCleanMessage('Step 3 of 5 finished at 10 seconds'));
});

// The ledger library must say it needs its own autocommit connection, and each write function must have a guard.
test('ledger (W3): the file header says the ledger needs its own autocommit connection, and the write functions have a guard', function (): void
{
    $library = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/setup/ledger.php');

    // The file header must say so in words.
    assert_contains('OWN connection', $library);
    assert_contains('autocommit', $library);

    // Each write function must call the transaction guard within its first 2,500 characters.
    foreach (array('g2ml_ledgerRecordStart', 'g2ml_ledgerRecordProgress', 'g2ml_ledgerRecordFinish', 'g2ml_ledgerRecordMarked', 'g2ml_ledgerMarkInterrupted', 'g2ml_runLockAcquire', 'g2ml_runLockRenew', 'g2ml_runLockRelease') as $function)
    {
        $start = strpos($library, 'function ' . $function . '(');
        assert_true($start !== false, $function);
        $body = substr($library, (int) $start, 2500);
        assert_contains('g2ml_ledgerGuard($db)', $body, $function . ' must start with the transaction guard');
    }
});

// The comments about the account number must match what the code does.
test('ledger (W3): the account-number comments agree with what the code does', function (): void
{
    $schema = g2ml_w3u_read('schema/060_upgrade_ledger.sql');
    $mig    = g2ml_w3u_read('migrations/060_upgrade_ledger.sql');

    // Neither SQL file may claim the number is cleared when an account is erased, and each states that it is kept twice.
    foreach (array($schema, $mig) as $text)
    {
        assert_false(str_contains($text, 'after that account is erased'), 'nothing clears these columns');
        assert_same(2, substr_count($text, 'The account number is kept'));
    }

    // The privacy inventory must list both ledger tables.
    $inventory = (string) file_get_contents(dirname(__DIR__, 2) . '/docs/privacy/data-inventory.md');
    assert_contains('`tblUpgradeLedger`', $inventory);
    assert_contains('`tblUpgradeRuns`', $inventory);
});

// The decision table says what to do with a step, given its saved row, its file checksum and whether it can run again.
test('ledger (W3): the decision table', function (): void
{
    $sum  = str_repeat('a', 64);
    $diff = str_repeat('b', 64);

    // A step with no saved row is new.
    assert_same('new', g2ml_ledgerClassify(null, $sum, false));

    // A step that is finished in any of four ways counts as applied, or as changed or offered again when its file changed.
    foreach (array('done', 'baseline', 'adopted', 'skipped') as $status)
    {
        $row = array('stepStatus' => $status, 'fileChecksum' => $sum);
        assert_same('applied', g2ml_ledgerClassify($row, $sum, false), $status);
        assert_same('changed', g2ml_ledgerClassify($row, $diff, false), $status . ' changed, a migration');
        assert_same('offer-again', g2ml_ledgerClassify($row, $diff, true), $status . ' changed, re-runnable');
    }

    // Nothing to compare: never reported as changed.
    assert_same('applied', g2ml_ledgerClassify(array('stepStatus' => 'baseline', 'fileChecksum' => ''), $diff, false));
    assert_same('applied', g2ml_ledgerClassify(array('stepStatus' => 'done', 'fileChecksum' => $sum), '', false));

    // A step that has started, been interrupted or failed gives its own answer.
    assert_same('in-progress', g2ml_ledgerClassify(array('stepStatus' => 'started', 'fileChecksum' => $sum), $diff, false));
    assert_same('interrupted', g2ml_ledgerClassify(array('stepStatus' => 'interrupted', 'fileChecksum' => $sum), $sum, true));
    assert_same('failed', g2ml_ledgerClassify(array('stepStatus' => 'failed', 'fileChecksum' => $sum), $sum, false));
});

// The lists of statuses, kinds and ways hold the expected values.
test('ledger (W3): the lists of statuses, kinds and ways', function (): void
{
    assert_same(array('started', 'done', 'failed', 'interrupted', 'baseline', 'adopted', 'skipped'), g2ml_ledgerStatuses());
    assert_true(in_array('data-move', g2ml_ledgerKinds(), true));
    assert_true(in_array('command_line', g2ml_ledgerVias(), true));
    assert_same(600, G2ML_LEDGER_STALE_SECONDS);
});

// The schema, the migration and the undo for step 060 must exist and agree.
test('ledger (W3): schema 060, migration 060 and undo 060 exist and agree', function (): void
{
    $schema = g2ml_w3u_read('schema/060_upgrade_ledger.sql');
    $mig    = g2ml_w3u_read('migrations/060_upgrade_ledger.sql');
    $undo   = g2ml_w3u_read('migrations_undo/060_upgrade_ledger.sql');

    // The two CREATE TABLE blocks are written the same in the schema and the migration.
    foreach (array('tblUpgradeLedger', 'tblUpgradeRuns') as $table)
    {
        assert_same(1, preg_match('/CREATE TABLE IF NOT EXISTS `' . $table . '` \(.*?COMMENT=\'[^\']*\';/s', $schema, $inSchema), $table . ' in the schema');
        assert_same(1, preg_match('/CREATE TABLE IF NOT EXISTS `' . $table . '` \(.*?COMMENT=\'[^\']*\';/s', $mig, $inMigration), $table . ' in the migration');
        assert_same($inSchema[0], $inMigration[0], $table);
        assert_contains('ENGINE=InnoDB', $inSchema[0]);
        assert_contains('COLLATE=utf8mb4_unicode_ci', $inSchema[0]);
    }

    // Neither makes anything else, drops anything or changes a row.
    assert_same(2, preg_match_all('/^\s*CREATE\s/mi', $mig));
    assert_same(0, preg_match('/^\s*(DROP|ALTER|UPDATE|DELETE|INSERT|TRUNCATE)\b/mi', $schema . $mig));

    // The undo names only these two tables.
    assert_same(1, preg_match('/^\s*DROP TABLE `tblUpgradeLedger`;/m', $undo));
    assert_same(1, preg_match('/^\s*DROP TABLE `tblUpgradeRuns`;/m', $undo));
    assert_same(2, preg_match_all('/^\s*DROP TABLE\b/mi', $undo));
});

test('ledger (W3): the library never calls GET_LOCK and has no statement text column', function (): void
{
    $library = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/setup/ledger.php');
    $code    = (string) preg_replace('#/\*.*?\*/#s', '', $library); // Comments may explain why.
    $code    = (string) preg_replace('#^\s*//.*$#m', '', $code);

    // Outside comments, the library never asks for or releases a lock.
    assert_same(0, preg_match('/GET_LOCK|RELEASE_LOCK/i', $code));

    // The schema has no column that could hold statement text.
    $schema = g2ml_w3u_read('schema/060_upgrade_ledger.sql');
    assert_same(0, preg_match('/`(statement|statementText|sqlText|query|value|values)`/i', $schema));
});
