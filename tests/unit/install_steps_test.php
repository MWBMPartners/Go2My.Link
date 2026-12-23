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
 * Unit tests — what a first installation checks and writes (#383 W7b)
 * ============================================================================
 *
 * The parts of web/_functions/setup/install_steps.php that need no database:
 * the user's rights read from SHOW GRANTS, the server version, the
 * credentials file (written, and changed without losing its keys or the lines
 * added by hand, #324), the first administrator's details, the requirements
 * list (#381) and the retired install/ folder.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383 (W7b)
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

require_once dirname(__DIR__, 2) . '/web/_functions/setup/install_screens.php'; // The code under test.

/**
 * Invented database details.
 *
 * @return array<string, mixed>
 */
function g2ml_ist_creds(): array // The details.
{
    return array('host' => 'db.example', 'user' => "o'brien", 'password' => 'p\\a\'ss $x', 'name' => 'site_db', 'port' => 3307); // With awkward characters.
}

/**
 * The constants a credentials file defines, read in a clean PHP process.
 *
 * @param  string $text The file's text.
 * @return array<string, mixed>
 */
function g2ml_ist_load(string $text): array // Loads a file's text.
{
    $file = sys_get_temp_dir() . '/g2ml_ist_' . bin2hex(random_bytes(6)) . '.php'; // A scratch file.
    file_put_contents($file, $text); // Written.
    $code   = 'require ' . var_export($file, true) . '; echo json_encode(get_defined_constants(true)["user"]);'; // What the child runs.
    $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1'); // Run it.
    unlink($file); // Removed.
    $found = json_decode($output, true); // Its constants.
    assert_true(is_array($found), 'The file did not load: ' . $output); // It must have loaded.

    return $found; // Returned.
}

test('install: every needed right is read from SHOW GRANTS, for this database only (#383)', function (): void // The rights check.
{
    $all = g2ml_installNeededRights(); // The full list.

    assert_same(array(), g2ml_installMissingRights(array('GRANT ALL PRIVILEGES ON *.* TO `u`@`%`'), 'site_db')); // Everything, everywhere.
    assert_same(array(), g2ml_installMissingRights(array('GRANT USAGE ON *.* TO `u`@`%`', 'GRANT ALL PRIVILEGES ON `site\_db`.* TO `u`@`%`'), 'site_db')); // Everything on this database.
    assert_same(array(), g2ml_installMissingRights(array('GRANT ALL PRIVILEGES ON `site%`.* TO `u`@`%`'), 'site_db')); // A wildcard name.
    assert_same($all, g2ml_installMissingRights(array('GRANT ALL PRIVILEGES ON `site\_db`.* TO `u`@`%`'), 'siteXdb'), 'An escaped underscore is not a wildcard'); // An escaped character.
    assert_same($all, g2ml_installMissingRights(array('GRANT ALL PRIVILEGES ON `other`.* TO `u`@`%`'), 'site_db')); // Another database.
    assert_same($all, g2ml_installMissingRights(array('GRANT ALL PRIVILEGES ON `site_db`.`tblUsers` TO `u`@`%`'), 'site_db'), 'A single table is not the database'); // One table only.
    assert_same($all, g2ml_installMissingRights(array(), 'site_db'), 'Nothing read means nothing granted'); // Nothing read.

    $split = array('GRANT SELECT, INSERT, UPDATE, DELETE ON *.* TO `u`@`%`', 'GRANT CREATE, ALTER, DROP, INDEX, REFERENCES, CREATE VIEW ON `site_db`.* TO `u`@`%`'); // Rights in two parts.
    assert_same(array('CREATE ROUTINE', 'ALTER ROUTINE', 'EXECUTE'), g2ml_installMissingRights($split, 'site_db')); // Three are missing.
});

test('install: MariaDB 10.4 or MySQL 8.0 and newer are accepted, anything else is not (#383)', function (): void // The version check.
{
    foreach (array('11.4.13-MariaDB', '10.4.0-MariaDB-log', '8.0.36', '8.4.3', '9.1.0') as $version) // New enough.
    {
        assert_true(g2ml_installVersionOk($version), $version); // Accepted.
    }

    foreach (array('10.3.39-MariaDB', '5.7.44-log', '', 'unknown') as $version) // Too old or unknown.
    {
        assert_false(g2ml_installVersionOk($version), $version); // Refused.
    }
});

test('install: a new credentials file holds exactly what was typed, and two keys (#383)', function (): void // A new file.
{
    $found = g2ml_ist_load(g2ml_installCredsRender(g2ml_ist_creds(), str_repeat('a', 64), str_repeat('b', 64), 1)); // Written and loaded.

    assert_same("o'brien", $found['DB_USER']); // Quote kept.
    assert_same('p\\a\'ss $x', $found['DB_PASS']); // Backslash and dollar kept.
    assert_same(3307, $found['DB_PORT']); // A number.
    assert_same(str_repeat('a', 64), $found['ENCRYPTION_SALT']); // First key.
    assert_same(str_repeat('b', 64), $found['ENCRYPTION_KEY_SECONDARY']); // Second key.
});

test('install: changing the details keeps both keys and every line added by hand (#324)', function (): void // A changed file.
{
    $old  = g2ml_installCredsRender(array('host' => 'old.example', 'user' => 'old', 'password' => 'old-pass', 'name' => 'old_db', 'port' => 3306), str_repeat('k', 64), str_repeat('m', 64), 1); // The old one.
    $old .= "\n// define('DB_NAME', 'commented_out');\ndefine('TRUSTED_PROXIES', '10.0.0.0/8');\n";

    $changed = g2ml_installCredsUpdate($old, g2ml_ist_creds(), str_repeat('n', 64), str_repeat('o', 64)); // Changed.
    assert_true($changed['ok']); // Worked.

    $found = g2ml_ist_load($changed['text']); // Loaded.
    assert_same('site_db', $found['DB_NAME']); // New name.
    assert_same('db.example', $found['DB_HOST']); // New server.
    assert_same('p\\a\'ss $x', $found['DB_PASS']); // New password.
    assert_same(3307, $found['DB_PORT']); // New port.
    assert_same(str_repeat('k', 64), $found['ENCRYPTION_SALT'], 'The old key is kept'); // Same first key.
    assert_same(str_repeat('m', 64), $found['ENCRYPTION_KEY_SECONDARY']); // Same second key.
    assert_same('10.0.0.0/8', $found['TRUSTED_PROXIES']); // The hand-added line.
    assert_contains("// define('DB_NAME', 'commented_out');", $changed['text']);
});

test('install: placeholder and missing keys are filled in; a file the wizard cannot read safely is refused (#324)', function (): void // Other files.
{
    $example = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_auth_keys/auth_creds.example.php'); // The template.
    $changed = g2ml_installCredsUpdate($example, g2ml_ist_creds(), str_repeat('n', 64), str_repeat('o', 64)); // Filled in.
    assert_true($changed['ok']); // Worked.
    $found = g2ml_ist_load($changed['text']); // Loaded.
    assert_same(str_repeat('n', 64), $found['ENCRYPTION_SALT']); // The placeholder was replaced.
    assert_same('site_db', $found['DB_NAME']); // The new name.

    $short = g2ml_installCredsUpdate("<?php\ndefine('DB_HOST', 'x');\n", g2ml_ist_creds(), str_repeat('n', 64), str_repeat('o', 64)); // A file with one line.
    assert_true($short['ok']); // Worked.
    assert_same(str_repeat('o', 64), g2ml_ist_load($short['text'])['ENCRYPTION_KEY_SECONDARY']); // Keys were added.

    assert_false(g2ml_installCredsUpdate("<?php\ndefine('DB_HOST', getenv('H'));\n", g2ml_ist_creds(), 'n', 'o')['ok'], 'Worked out by code'); // Computed value.
    assert_false(g2ml_installCredsUpdate("<?php\ndefine('DB_HOST', 'x');\n?>\n", g2ml_ist_creds(), 'n', 'o')['ok'], 'Nothing can be added after ?>'); // Closed file.
});

test('install: the first administrator needs a user name, a real address and a long password typed twice (#383)', function (): void // The account details.
{
    $good = array('username' => 'Salem874', 'email' => 'owner@example.test', 'password' => 'Long-Enough-Password-1', 'confirm' => 'Long-Enough-Password-1', 'firstName' => '', 'lastName' => ''); // A good set.

    assert_same(array(), g2ml_installAdminProblems($good)); // No complaints.

    foreach (array('username' => 'a b', 'email' => 'nobody', 'password' => 'short', 'confirm' => 'different-password') as $field => $value) // One bad value at a time.
    {
        $bad         = $good; // Start good.
        $bad[$field] = $value; // Spoil one.
        assert_true(count(g2ml_installAdminProblems($bad)) > 0, $field); // Complained about.
    }
});

test('install: the requirements list checks the extensions the code needs (#381, #324)', function (): void // The server check.
{
    $checks = g2ml_installRequirements(dirname(__DIR__, 2) . '/web'); // This machine.
    $labels = implode("\n", array_column($checks, 'label')); // The names shown.

    foreach (array('"mysqli"', '"openssl"', '"mbstring"', '"dom"', '"json"', '"zlib"', 'Argon2id', 'curl', 'web/_sql') as $needed) // Each needed one.
    {
        assert_contains($needed, $labels); // Listed.
    }

    assert_false(g2ml_installRequirementsMet(array(g2ml_installCheck('x', false)))); // A required failure.
    assert_true(g2ml_installRequirementsMet(array(g2ml_installCheck('x', false, false))), 'Advice never stops the installation'); // An advisory one.
});

test('install: the text rule is corrected with one fixed statement, never built from a name (#196)', function (): void // The text rule.
{
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/setup/install_steps.php'); // The source.

    assert_contains("\$db->query('ALTER DATABASE CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');", $source); // The one statement.
});

test('install: the old install/ folder is gone, and the upload removes a server copy of it (#324)', function (): void // The old installer.
{
    $root = dirname(__DIR__, 2); // The repository.

    assert_false(file_exists($root . '/web/Go2My.Link/public_html/install'), 'install/ is back'); // Folder gone.

    $script = (string) file_get_contents($root . '/scripts/sftp-deploy.sh'); // The upload script.
    assert_false(str_contains($script, "public_html/install"), 'The upload still leaves install/ alone'); // No exclusion.
    assert_false(str_contains($script, "--exclude '^install/'"), 'The upload still leaves install/ alone'); // No exclusion by pattern.
});

test('install: the plan engine is called with its phase named, and never with its test-only options (#383)', function (): void // The engine call.
{
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/setup/install_screens.php'); // The source.

    assert_contains("'phase'                => 'install'", $source); // Phase named.
    assert_false(str_contains($source, "'manifest'             =>")); // No manifest given.
    assert_false(str_contains($source, "'sqlRoot'")); // No SQL folder given.
});

test('install: the recovery screen never advises deleting the credentials file, which holds the keys (#383)', function (): void // The advice.
{
    require_once dirname(__DIR__) . '/setup_wizard_harness.php'; // Runs the page.

    if (!g2ml_swh_available()) // Cannot run it here.
    {
        echo "SKIPPED (recovery advice): shell_exec is switched off here\n"; // Said.
        return; // Skipped.
    }

    $copy = g2ml_swh_make('live'); // A live copy.
    file_put_contents($copy['auth'] . '/auth_creds.php', "<?php\n// No details.\n"); // A file that cannot be used.
    $page = g2ml_swh_request($copy); // The screen.
    g2ml_swh_remove($copy['base']); // Removed.

    assert_contains('name="action" value="recovery_use"', $page['body']); // The recovery screen.
    assert_false(str_contains($page['body'], 'delete that file'), 'Advises deleting the keys'); // Never.
    assert_contains('Never delete it', $page['body']); // Said plainly.
    assert_contains('keep a copy', $page['body']); // And what to do first.

    $guide = (string) file_get_contents(dirname(__DIR__, 2) . '/docs/INSTALL.md'); // The install guide.
    assert_false(str_contains($guide, 'Correct or delete it'), 'The guide advises deleting the keys'); // Never.
});

test('install: a tested PHP version is not labelled like a warning (#383)', function (): void // The version line.
{
    if (g2ml_phpSupportStatus(PHP_VERSION_ID, PHP_EXTRA_VERSION) !== 'supported') // A version still to be tested.
    {
        return; // Its warning is right.
    }

    foreach (g2ml_installRequirements(dirname(__DIR__, 2) . '/web') as $check) // Each line.
    {
        if (str_contains($check['label'], 'has been tested on')) // The version line.
        {
            assert_true($check['ok'], 'Shown as "Note:"'); // Shown as "OK:".
        }
    }
});
