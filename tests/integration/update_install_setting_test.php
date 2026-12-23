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
 * Integration tests — the install button's switch is saved and read back (#384, U8)
 * ============================================================================
 *
 * Uses the REAL setSetting(), loadSettingsCache() and getSetting() against the
 * test database (nothing is faked): switching `updates.install_button` on must
 * read back as on, on the live copy and on a test copy. The fault this guards:
 * a new System row used to get the column's default type 'string', so the saved
 * `1` was read back as the text "1", which is not `true`, and the button stayed
 * off for ever.
 *
 * Each case runs in its own PHP process, as the live copy or as a test copy
 * ("alpha"), so the copy's identity is the real one. The switch's rows are put
 * back after each case.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #384
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

if (!isset($db) || !($db instanceof mysqli)) // No database to test against.
{
    return; // Skip the file.
}

/**
 * Run some PHP in a separate process as the given copy, against the same
 * database, with the real settings code loaded. The program's own text puts
 * what it found in $out; this returns it.
 *
 * @param  string $channel  'live' or 'alpha'.
 * @param  string $body     PHP that fills $out.
 * @return array
 */
function g2mlInstallSwitchTest_run(string $channel, string $body): array
{
    $web    = dirname(__DIR__, 2) . '/web/'; // The real code.
    $script = '<?php' . "\n"; // The program text.

    foreach (['DB_HOST', 'DB_PORT', 'DB_USER', 'DB_PASS', 'DB_NAME', 'DB_CHARSET'] as $name) // Same database.
    {
        $script .= 'define(' . var_export($name, true) . ', ' . var_export(constant($name), true) . ');' . "\n"; // One constant.
    }

    $script .= 'define("G2ML_COPY_CHANNEL", ' . var_export($channel, true) . ');' . "\n"; // Which copy.
    $script .= 'define("ENCRYPTION_SALT", str_repeat("ab", 32));' . "\n"; // A throwaway key.

    foreach (['_functions/db_connect.php', '_functions/db_query.php', '_functions/security.php', '_functions/settings.php',
        '_functions/update_admin.php'] as $file)
    {
        $script .= 'require_once ' . var_export($web . $file, true) . ';' . "\n"; // Load each file.
    }

    $script .= '$out = [];' . "\n" . $body . "\n" . 'echo "\nRESULT:" . json_encode($out);' . "\n"; // Run, then print.

    $path = (string) tempnam(sys_get_temp_dir(), 'g2mlinst'); // A throwaway file.
    file_put_contents($path, $script); // Save the program.
    $lines = []; // Its output.
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($path) . ' 2>&1', $lines, $exit); // Run it.
    unlink($path); // Remove it.
    $last = (string) end($lines); // The result line.

    if ($exit !== 0 || !str_starts_with($last, 'RESULT:')) // It did not finish.
    {
        throw new G2mlAssertionError('Child process failed: ' . implode("\n", $lines)); // Show what went wrong.
    }

    return (array) json_decode(substr($last, 7), true); // The decoded result.
}

/**
 * Put the switch back to its seeded state: no System row, no copy values.
 */
function g2mlInstallSwitchTest_clean(mysqli $db): void
{
    $db->query("DELETE FROM `tblSettings` WHERE `settingID` = 'updates.install_button' AND `settingScope` = 'System'"); // The saved switch.
    $db->query("DELETE FROM `tblTestCopyValues` WHERE `rowKey` LIKE '%updates.install_button'"); // A test copy's own value.
}

/**
 * The saved rows of the switch, for the parent's own checks.
 *
 * @return array<int, array<string, string>>
 */
function g2mlInstallSwitchTest_rows(mysqli $db): array
{
    $result = $db->query("SELECT `settingScope`, `settingValue`, `settingDataType` FROM `tblSettings` WHERE `settingID` = 'updates.install_button' ORDER BY `settingScope`"); // Both scopes.

    return $result->fetch_all(MYSQLI_ASSOC); // As rows.
}

test('#384 U8: the install switch is seeded off, as a boolean, and no System row exists to start with', function () use ($db): void
{
    g2mlInstallSwitchTest_clean($db); // Start from the seed.
    $rows = g2mlInstallSwitchTest_rows($db); // What there is.

    assert_same(1, count($rows), 'only the seeded Default row'); // One row.
    assert_same('Default', $rows[0]['settingScope'], 'a Default row'); // Its scope.
    assert_same('boolean', $rows[0]['settingDataType'], 'a switch'); // Its type.
    assert_same('0', $rows[0]['settingValue'], 'off'); // Off.
});

test('#384 U8: switching it on on the live copy saves a boolean row that reads back as on after the settings are loaded again, and off again', function () use ($db): void
{
    g2mlInstallSwitchTest_clean($db); // Start from the seed.

    // Switch the install setting on and off inside a child process, then read the rows back; the cleanup in finally always runs.
    try
    {
        $out = g2mlInstallSwitchTest_run('live', '
            $out["before"] = g2ml_updateAdminSettingIsOn();
            $out["saved"]  = setSetting("updates.install_button", true, "System");
            $GLOBALS["_g2ml_settings_cache"] = [];
            loadSettingsCache();
            $out["read"]   = getSetting("updates.install_button", false);
            $out["on"]     = g2ml_updateAdminSettingIsOn();
            $out["off"]    = setSetting("updates.install_button", false, "System");
            $GLOBALS["_g2ml_settings_cache"] = [];
            loadSettingsCache();
            $out["offRead"] = g2ml_updateAdminSettingIsOn();
        ');

        assert_same(false, $out['before'], 'off to begin with'); // Safe default.
        assert_same(true, $out['saved'], 'saved'); // Saved.
        assert_same(true, $out['read'], 'read back as a real true, not the text 1'); // Typed.
        assert_same(true, $out['on'], 'the screen reads it as on'); // On.
        assert_same(true, $out['off'], 'switched off again'); // Saved.
        assert_same(false, $out['offRead'], 'and reads as off'); // Off.

        $rows = g2mlInstallSwitchTest_rows($db); // What was written.
        assert_same(2, count($rows), 'Default and System'); // Two rows.
        assert_same('boolean', $rows[1]['settingDataType'], 'the System row keeps the switch type'); // The fix.
        assert_same('System', $rows[1]['settingScope'], 'the System row'); // Its scope.
    }
    finally
    {
        g2mlInstallSwitchTest_clean($db); // Put back.
    }
});

test('#384 U8: a System row saved before the fix as the text "1" (typed string) still reads as on', function () use ($db): void
{
    g2mlInstallSwitchTest_clean($db); // Start from the seed.

    try
    {
        $db->query("INSERT INTO `tblSettings` (`settingID`, `settingScope`, `settingValue`, `isSensitive`) VALUES ('updates.install_button', 'System', '1', 0)"); // The old fault: type left at 'string'.
        $rows = g2mlInstallSwitchTest_rows($db); // As written.
        assert_same('string', $rows[1]['settingDataType'], 'the old row is a string'); // The old fault.

        // Read the setting in a fresh child process, as the update screen would.
        $out = g2mlInstallSwitchTest_run('live', '
            loadSettingsCache();
            $out["read"] = getSetting("updates.install_button", false);
            $out["on"]   = g2ml_updateAdminSettingIsOn();
        ');

        assert_same('1', $out['read'], 'read as text'); // Unchanged settings code.
        assert_same(true, $out['on'], 'the screen accepts it'); // Tolerant.
    }
    finally
    {
        g2mlInstallSwitchTest_clean($db); // Put back.
    }
});

test('#384 U8: on a test copy the switch saved there reads back as on from its own value, with and without a live System row', function () use ($db): void
{
    g2mlInstallSwitchTest_clean($db); // Start from the seed.

    try
    {
        // No System row live: the copy's value is laid over the Default row and keeps its type.
        $out = g2mlInstallSwitchTest_run('alpha', '
            $out["saved"] = setSetting("updates.install_button", true, "System");
            $GLOBALS["_g2ml_settings_cache"] = [];
            $GLOBALS["_g2ml_test_copy_cache"] = [];
            loadSettingsCache();
            $out["read"] = getSetting("updates.install_button", false);
            $out["on"]   = g2ml_updateAdminSettingIsOn();
        ');

        assert_same(true, $out['saved'], 'the test copy saved its own value'); // Saved.
        assert_same(true, $out['on'], 'the test copy reads it as on'); // On.
        assert_same(1, count(g2mlInstallSwitchTest_rows($db)), 'live got no new row from a test copy'); // Live untouched.

        // A live System row (as the fix writes it), then the copy's own value over it.
        $db->query("DELETE FROM `tblTestCopyValues` WHERE `rowKey` LIKE '%updates.install_button'"); // The copy's own value goes.
        $db->query("INSERT INTO `tblSettings` (`settingID`, `settingScope`, `settingValue`, `settingDataType`, `isSensitive`) VALUES ('updates.install_button', 'System', '0', 'boolean', 0)"); // Live says off.
        $out = g2mlInstallSwitchTest_run('alpha', '
            $out["saved"] = setSetting("updates.install_button", true, "System");
            $GLOBALS["_g2ml_settings_cache"] = [];
            $GLOBALS["_g2ml_test_copy_cache"] = [];
            loadSettingsCache();
            $out["on"] = g2ml_updateAdminSettingIsOn();
        ');

        assert_same(true, $out['saved'], 'saved'); // Saved.
        assert_same(true, $out['on'], 'the copy\'s own value wins over live\'s off'); // On.
        $rows = g2mlInstallSwitchTest_rows($db); // Live's rows.
        assert_same('0', $rows[1]['settingValue'], 'live is still off'); // Untouched.
    }
    finally
    {
        g2mlInstallSwitchTest_clean($db); // Put back.
    }
});
