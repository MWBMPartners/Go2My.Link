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
 * 🧪 Integration tests — a test copy's own settings leave live alone (#158)
 * ============================================================================
 *
 * Each case runs a small PHP program in a separate process, because which copy
 * is running is fixed once per process. The program uses the real settings.php
 * against the test database.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

if (!isset($db) || !($db instanceof mysqli)) // No database to test against.
{
    return; // Skip the file.
}

require_once __DIR__ . '/settings_scope_dedupe_test.php'; // Defines the DB_ constants.

/**
 * Run PHP code as one copy of the site and return what it prints as JSON.
 */
function g2mlTcv_run(string $channel, string $body): array
{
    $functions = dirname(__DIR__, 2) . '/web/_functions/'; // The real code.
    $script    = '<?php' . "\n"; // The program text.

    foreach (['DB_HOST', 'DB_PORT', 'DB_USER', 'DB_PASS', 'DB_NAME', 'DB_CHARSET'] as $name) // Same database.
    {
        $script .= 'define(' . var_export($name, true) . ', ' . var_export(constant($name), true) . ');' . "\n"; // One constant.
    }

    $script .= 'define("G2ML_COPY_CHANNEL", ' . var_export($channel, true) . ');' . "\n"; // Which copy.
    $script .= 'define("G2ML_DEBUG", true);' . "\n"; // Records every query.
    $script .= 'define("ENCRYPTION_SALT", str_repeat("ab", 32));' . "\n"; // A throwaway key.

    foreach (['db_connect.php', 'db_query.php', 'security.php', 'settings.php', 'breach_response.php'] as $file)
    {
        $script .= 'require_once ' . var_export($functions . $file, true) . ';' . "\n"; // Load each file.
    }

    $script .= '$out = [];' . "\n" . $body . "\n" . 'echo "\nRESULT:" . json_encode($out);' . "\n"; // Run the body, then print the result.

    $path = (string) tempnam(sys_get_temp_dir(), 'g2mltcv'); // A throwaway file.
    file_put_contents($path, $script); // Save the program.
    $lines = []; // Its output.
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($path) . ' 2>/dev/null', $lines, $exit); // Run it.
    unlink($path); // Remove it.

    $last = (string) end($lines); // The result line.

    if ($exit !== 0 || !str_starts_with($last, 'RESULT:'))
    {
        throw new G2mlAssertionError('Child process failed: ' . implode("\n", $lines)); // Show what went wrong.
    }

    return (array) json_decode(substr($last, 7), true); // The decoded result.
}

/**
 * Every row of tblSettings, to prove nothing changed.
 */
function g2mlTcv_settingsRows(mysqli $db): array
{
    return $db->query('SELECT * FROM `tblSettings` ORDER BY `settingUID`')->fetch_all(MYSQLI_ASSOC); // All rows, in order.
}

/**
 * Add the test settings afresh, with no test copy values.
 */
function g2mlTcv_prepare(mysqli $db): void
{
    g2mlTcv_clean($db); // Start empty.
    $db->query("INSERT INTO `tblSettings` (`settingID`, `settingScope`, `settingValue`, `isSensitive`) VALUES "
        . "('g2ml.test.tcv.name', 'System', 'live', 0), ('g2ml.test.tcv.secret', 'System', '', 1), "
        . "('security.g2ml_test_tcv', 'System', 'live', 0)"); // One plain, one secret and one shared setting.
}

/**
 * Remove everything these tests add.
 */
function g2mlTcv_clean(mysqli $db): void
{
    $db->query("DELETE FROM `tblSettings` WHERE `settingID` LIKE '%g2ml%test%tcv%'"); // The settings.
    $db->query('DELETE FROM `tblTestCopyValues`'); // The copy values.
}

test('#158: a test copy saves a site-wide setting for itself only', function () use ($db): void
{
    g2mlTcv_prepare($db); // Fresh settings.

    try
    {
        $before = g2mlTcv_settingsRows($db); // Live before.
        $out    = g2mlTcv_run('alpha', 'loadSettingsCache();
            $out["saved"]   = setSetting("g2ml.test.tcv.name", "alpha value");
            $out["new"]     = setSetting("g2ml.test.tcv.new", "only alpha");
            $out["secret"]  = setSetting("g2ml.test.tcv.secret", "x");
            $out["marked"]  = setSetting("g2ml.test.tcv.other", "x", "System", null, true);
            $out["rotate"]  = g2ml_rotateEncryptionSalt(str_repeat("cd", 32))["success"];
            $out["now"]     = getSetting("g2ml.test.tcv.name");
            $GLOBALS["_g2ml_settings_cache"] = []; loadSettingsCache();
            $out["reload"]  = getSetting("g2ml.test.tcv.name");
            $out["added"]   = getSetting("g2ml.test.tcv.new");
            $out["broken"]  = g2ml_testCopyValuesUnreadable();');

        assert_same(['saved' => true, 'new' => true, 'secret' => false, 'marked' => false, 'rotate' => false,
            'now' => 'alpha value', 'reload' => 'alpha value', 'added' => 'only alpha', 'broken' => false], $out); // Saved for alpha; secrets and key change refused.
        assert_same($before, g2mlTcv_settingsRows($db), 'tblSettings changed'); // Live untouched.

        $read = 'loadSettingsCache(); $out["name"] = getSetting("g2ml.test.tcv.name"); $out["new"] = getSetting("g2ml.test.tcv.new");'; // Read both settings.
        assert_same(['name' => 'live', 'new' => null], g2mlTcv_run('beta', $read), 'beta sees alpha\'s value'); // Another test copy sees live.

        $live = g2mlTcv_run('live', $read . ' $out["queried"] = str_contains(json_encode($GLOBALS["_g2ml_query_log"]), "tblTestCopyValues");
            $out["write"] = g2ml_testCopyWrite("setting", "System|x", ["settingValue" => "1"]);
            $out["remove"] = g2ml_testCopyRemove("setting", "System|x"); $out["reset"] = g2ml_testCopyReset();
            $out["broken"] = g2ml_testCopyValuesUnreadable();
            $out["queriedAfter"] = str_contains(json_encode($GLOBALS["_g2ml_query_log"]), "tblTestCopyValues");');
        assert_same(['name' => 'live', 'new' => null, 'queried' => false, 'write' => false, 'remove' => false,
            'reset' => false, 'broken' => false, 'queriedAfter' => false], $live); // Live neither queries nor changes the table.
    }
    finally
    {
        g2mlTcv_clean($db); // Tidy up.
    }
});

test('#158: unchanged settings follow live, saving the live value forgets the copy\'s own, and reset spares other copies', function () use ($db): void
{
    g2mlTcv_prepare($db); // Fresh settings.

    try
    {
        g2mlTcv_run('beta', '$out["ok"] = setSetting("g2ml.test.tcv.name", "beta value");'); // Beta has its own.
        g2mlTcv_run('alpha', '$out["ok"] = setSetting("g2ml.test.tcv.name", "alpha value");'); // So has alpha.

        $out = g2mlTcv_run('alpha', '$out["same"] = setSetting("g2ml.test.tcv.name", "live");'); // Alpha saves the live value.
        assert_true($out['same']); // Accepted.
        assert_same(0, (int) $db->query("SELECT COUNT(*) FROM `tblTestCopyValues` WHERE `copyName` = 'alpha'")->fetch_row()[0]); // Alpha now keeps nothing.

        $db->query("UPDATE `tblSettings` SET `settingValue` = 'live again' WHERE `settingID` = 'g2ml.test.tcv.name'"); // Live changes.
        $out = g2mlTcv_run('alpha', 'loadSettingsCache(); $out["name"] = getSetting("g2ml.test.tcv.name");'); // Alpha reads it.
        assert_same('live again', $out['name']); // It followed live.

        g2mlTcv_run('alpha', '$out["ok"] = setSetting("g2ml.test.tcv.name", "alpha value");'); // Alpha differs again.
        $out = g2mlTcv_run('alpha', '$out["ok"] = g2ml_testCopyReset();'); // Reset alpha.
        assert_true($out['ok']); // Accepted.
        $left = $db->query('SELECT `copyName`, `rowKey` FROM `tblTestCopyValues`')->fetch_all(MYSQLI_ASSOC); // What is left.
        assert_same([['copyName' => 'beta', 'rowKey' => 'System|g2ml.test.tcv.name']], $left); // Only beta.
    }
    finally
    {
        g2mlTcv_clean($db); // Tidy up.
    }
});

test('#158: a test copy cannot save shared settings; organisation and personal ones are shared data', function () use ($db): void
{
    g2mlTcv_prepare($db); // Fresh settings.

    try
    {
        $db->query("INSERT INTO `tblTestCopyValues` (`copyName`, `dataKind`, `rowKey`, `changedColumns`) VALUES "
            . "('alpha', 'setting', 'System|security.g2ml_test_tcv', '{\"settingValue\":\"planted\"}'), "
            . "('alpha', 'setting', 'System|g2ml.test.tcv.secret', '{\"settingValue\":\"planted\"}')");
        $before = g2mlTcv_settingsRows($db); // Live before.

        // Run code as a test copy named alpha, with settings the copy tried to override, and try to save to shared settings.
        $out = g2mlTcv_run('alpha', 'loadSettingsCache();
            $out["shared"] = getSetting("security.g2ml_test_tcv"); $out["secret"] = getSetting("g2ml.test.tcv.secret");
            foreach (["security.g2ml_test_tcv", "cron.g2ml_test_tcv", "retention.g2ml_test_tcv", "gdpr.g2ml_test_tcv",
                "auth.g2ml_test_tcv", "org.g2ml_test_tcv", "captcha.g2ml_test_tcv_secret"] as $id)
            {
                $out["system"][] = setSetting($id, "changed"); $out["default"][] = setSetting($id, "changed", "Default");
            }
            $out["after"] = getSetting("security.g2ml_test_tcv");');

        $refused = array_fill(0, 7, false); // Every one refused.
        assert_same(['shared' => 'live', 'secret' => '', 'system' => $refused, 'default' => $refused, 'after' => 'live'], $out); // Planted values ignored.
        assert_same($before, g2mlTcv_settingsRows($db), 'tblSettings changed'); // Live untouched.

        $out = g2mlTcv_run('alpha', '$out["b"] = setSetting("g2ml.test.tcv.org", "org", "Organisation", "tcvorg");
            $out["c"] = setSetting("g2ml.test.tcv.user", "user", "User", "42");');
        assert_same(['b' => true, 'c' => true], $out); // Accepted.
        $count = $db->query("SELECT COUNT(*) FROM `tblSettings` WHERE `settingValue` IN ('org', 'user') "
            . "AND `settingID` LIKE '%g2ml%test%tcv%'")->fetch_row()[0];
        assert_same(2, (int) $count); // Both reached tblSettings.
        assert_same(2, (int) $db->query('SELECT COUNT(*) FROM `tblTestCopyValues`')->fetch_row()[0]); // Only the planted rows remain.
    }
    finally
    {
        g2mlTcv_clean($db); // Tidy up.
    }
});

test('#158: an unmarked copy reads live values and saves no site-wide setting, whatever the address says', function () use ($db): void
{
    g2mlTcv_prepare($db); // Fresh settings.

    try
    {
        g2mlTcv_run('alpha', '$out["ok"] = setSetting("g2ml.test.tcv.name", "alpha value");'); // Alpha has its own value.
        $before = g2mlTcv_settingsRows($db); // Live before.

        // Run as a copy that is not marked as a test copy, though its address says alpha, and try every kind of save.
        $out = g2mlTcv_run('unknown', 'define("G2ML_ENVIRONMENT", "alpha"); $_SERVER["HTTP_HOST"] = "alpha.go2my.link";
            loadSettingsCache(); $out["name"] = getSetting("g2ml.test.tcv.name");
            $out["plain"] = setSetting("g2ml.test.tcv.name", "no"); $out["shared"] = setSetting("security.g2ml_test_tcv", "no");
            $out["rotate"] = g2ml_rotateEncryptionSalt(str_repeat("cd", 32))["success"];
            $out["write"] = g2ml_testCopyWrite("setting", "System|x", ["settingValue" => "1"]);
            $out["queried"] = str_contains(json_encode($GLOBALS["_g2ml_query_log"]), "tblTestCopyValues");');

        assert_same(['name' => 'live', 'plain' => false, 'shared' => false, 'rotate' => false, 'write' => false,
            'queried' => false], $out); // Live values only; nothing saved.
        assert_same($before, g2mlTcv_settingsRows($db), 'tblSettings changed'); // Live untouched.
    }
    finally
    {
        g2mlTcv_clean($db); // Tidy up.
    }
});

test('#158 D-071: with the table gone, live reads the same, a test copy shows live values and saves nothing', function () use ($db): void
{
    g2mlTcv_prepare($db); // Fresh settings.
    $migration = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_sql/migrations/053_test_copy_values.sql'); // The migration.
    $create    = substr($migration, (int) strpos($migration, 'CREATE TABLE IF NOT EXISTS')); // Its statement.
    $all       = 'loadSettingsCache(); $out["all"] = $GLOBALS["_g2ml_settings_cache"];'; // Dump every setting read.

    try
    {
        g2mlTcv_run('alpha', '$out["ok"] = setSetting("g2ml.test.tcv.name", "alpha value");'); // A value that will be lost.
        $with   = g2mlTcv_run('live', $all); // Live, with the table.
        $db->query('DROP TABLE `tblTestCopyValues`'); // Remove the table.
        $before = g2mlTcv_settingsRows($db); // Live rows before.

        assert_same($with, g2mlTcv_run('live', $all), 'live reads differently without the table'); // Live is the same.

        // Run as alpha with the table missing and try every kind of save and removal.
        $out = g2mlTcv_run('alpha', 'loadSettingsCache(); $out["name"] = getSetting("g2ml.test.tcv.name");
            $out["broken"] = g2ml_testCopyValuesUnreadable();
            $out["set"] = setSetting("g2ml.test.tcv.name", "no"); $out["same"] = setSetting("g2ml.test.tcv.name", "live");
            $out["write"] = g2ml_testCopyWrite("setting", "System|x", ["settingValue" => "1"]);
            $out["remove"] = g2ml_testCopyRemove("setting", "System|x"); $out["reset"] = g2ml_testCopyReset();');

        assert_same(['name' => 'live', 'broken' => true, 'set' => false, 'same' => false, 'write' => false,
            'remove' => false, 'reset' => false], $out); // Live values, banner flag, every save refused.
        assert_same($before, g2mlTcv_settingsRows($db), 'tblSettings changed'); // Live untouched.
    }
    finally
    {
        // Put the table back, running the migration's statement twice to show that is safe.
        $db->query($create); // Create it.
        $db->query($create); // Again: harmless.
        g2mlTcv_clean($db); // Tidy up.
    }
});
