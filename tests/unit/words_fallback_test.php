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
 * 🧪 Unit tests — g2ml_words() never shows a person a key name
 * ============================================================================
 *
 * g2ml_words() (web/_functions/security.php) must show the English written in
 * the code when there is no translation: the row is missing, or the database
 * cannot be read. Each case runs the REAL translation functions in a separate
 * PHP process, because __() cannot be loaded into the shared test process.
 *
 * Helper names start g2ml_words_test_.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * ============================================================================
 */

declare(strict_types=1); // Exact types only.

/**
 * Run a script in its own PHP process and give back what it printed.
 *
 * @param  string $setup  PHP that provides the database side, before i18n.php is loaded.
 * @return string         What the script printed (the server's log goes elsewhere).
 */
function g2ml_words_test_run(string $setup): string
{
    $functions = dirname(__DIR__, 2) . '/web/_functions/'; // Where the code is.
    $script    = '<?php' . "\n" . 'ini_set("error_log", "/dev/null");' . "\n" . $setup . "\n"
        . 'require ' . var_export($functions . 'security.php', true) . ';' . "\n"
        . 'require ' . var_export($functions . 'i18n.php', true) . ';' . "\n"
        . 'echo g2ml_words("words_test.greeting", "Hello {name}", array("name" => "Sam"));' . "\n"; // The call under test.
    $file = tempnam(sys_get_temp_dir(), 'g2mlwords'); // A scratch file.
    file_put_contents($file, $script); // Written.
    $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file)); // Run.
    unlink($file); // Tidied away.

    return $output; // What was printed.
}

test('g2ml_words: a missing translation shows the built-in English, not the key name', function (): void
{
    // The database answers, but holds no row for this key.
    assert_same('Hello Sam', g2ml_words_test_run('function dbSelect($s, $t = "", $p = array()) { return array(); }'));
});

test('g2ml_words: with the database down it shows the built-in English, not the key name', function (): void
{
    $functions = dirname(__DIR__, 2) . '/web/_functions/'; // Where the code is.

    // The real database functions, pointed at a port nothing listens on.
    $setup = 'define("DB_HOST", "127.0.0.1"); define("DB_PORT", 1); define("DB_USER", "nobody"); define("DB_PASS", ""); define("DB_NAME", "none");' . "\n"
        . 'require ' . var_export($functions . 'db_connect.php', true) . ';' . "\n"
        . 'require ' . var_export($functions . 'db_query.php', true) . ';';

    // The connection fails, so the built-in English is what is left.
    assert_same('Hello Sam', g2ml_words_test_run($setup));
});

test('g2ml_words: a translation that exists is still the one shown', function (): void
{
    // The database holds a row for this key.
    $setup = 'function dbSelect($s, $t = "", $p = array()) { return array(array("translationKey" => "words_test.greeting", "translationValue" => "Hi {name}")); }';
    // The row's words are used, with the name filled in.
    assert_same('Hi Sam', g2ml_words_test_run($setup));
});
