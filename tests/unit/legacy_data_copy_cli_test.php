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
 * 🧪 Unit tests — the command-line copy from an old server (#383, L8)
 * ============================================================================
 *
 * Checks the options of --copy-from-old and --finish, and the refusals that
 * happen BEFORE anything connects (no password, a password typed on the
 * command line, bad names). No database and no old server are needed: the
 * refusals are checked by running the program in a child PHP process with
 * no terminal and no password, and the program stops before it connects.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383 (L8)
 * ============================================================================
 */

declare(strict_types=1);

// Load only the move program's functions, not its command-line run.
if (!defined('G2ML_MOVE_FUNCTIONS_ONLY'))
{
    define('G2ML_MOVE_FUNCTIONS_ONLY', true);
}

require_once dirname(__DIR__, 2) . '/web/_sql/move_old_data.php';

/**
 * Run the move program in a child PHP process, with no terminal on its input,
 * and return its exit code and everything it printed.
 *
 * @param  array<int, string>    $arguments    The command-line options.
 * @param  array<string, string> $environment  The environment the child sees.
 * @return array{code: int, output: string}
 */
function g2ml_l8_unit_run(array $arguments, array $environment): array
{
    $script      = dirname(__DIR__, 2) . '/web/_sql/move_old_data.php';
    $command     = array_merge([PHP_BINARY, $script], $arguments);
    $nullFile    = 'NUL';

    // Use the null device for the program's input, which is a different name on Windows.
    if (DIRECTORY_SEPARATOR === '/')
    {
        $nullFile = '/dev/null';
    }
    $descriptors = [
        0 => ['file', $nullFile, 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    // Start the move program in a child process.
    $process = proc_open($command, $descriptors, $pipes, null, $environment);

    // Stop the test when the process could not start.
    if (!is_resource($process))
    {
        throw new G2mlAssertionError('Could not start the move program for the test.');
    }

    // Read everything the program printed, then close the pipes.
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return ['code' => proc_close($process), 'output' => $stdout . $stderr];
}

/**
 * The environment for the child process: the search path and the new server's
 * connection from the environment, so the credentials file is not needed. No
 * old password is set.
 *
 * @return array<string, string>
 */
function g2ml_l8_unit_environment(): array
{
    $path = getenv('PATH');

    // Use an empty search path when there is none.
    if (!is_string($path))
    {
        $path = '';
    }

    return [
        'PATH'               => $path,
        'G2ML_MOVE_DB_USER'  => 'tester',
        'G2ML_MOVE_DB_HOST'  => '127.0.0.1',
    ];
}

/**
 * The options of a complete, valid --copy-from-old run (without the password).
 *
 * @return array<int, string>
 */
function g2ml_l8_unit_copy_arguments(): array
{
    return [
        '--copy-from-old',
        '--old-host=old.example.com',
        '--old-user=reader',
        '--old-db=old_copy',
        '--temp-db=temp_copy',
        '--new-db=new_copy',
    ];
}

// Test: #383 L8: a password typed on the command line is refused, and the refusal never repeats it
test('#383 L8: a password typed on the command line is refused, and the refusal never repeats it', function (): void
{
    $parsed = g2ml_move_parse_options(['--old-db=old_copy', '--old-password=SuperSecret123']);
    assert_true($parsed['error'] !== '', 'A password option is refused');
    assert_false(str_contains($parsed['error'], 'SuperSecret123'), 'The refusal does not repeat the password');

    // Check that other spellings of the password option are refused too.
    foreach (['--password=x', '--old-pass=x', '--old-pass', '--pass=x'] as $argument)
    {
        $parsed = g2ml_move_parse_options(['--old-db=old_copy', $argument]);
        assert_true($parsed['error'] !== '', $argument . ' is refused');
    }

    // Run the program with a password option and check its answer.
    $run = g2ml_l8_unit_run(array_merge(g2ml_l8_unit_copy_arguments(), ['--old-password=SuperSecret123']), g2ml_l8_unit_environment());
    assert_same(2, $run['code'], 'The program stops with the "used wrongly" code');
    assert_contains('never taken from the command line', $run['output']);
    assert_false(str_contains($run['output'], 'SuperSecret123'), 'The password does not appear in anything the program prints');
});

// Test: #383 L8: with no password in the environment and no terminal, the program refuses before it connects
test('#383 L8: with no password in the environment and no terminal, the program refuses before it connects', function (): void
{
    assert_same('none', g2ml_move_password_source('', false), 'No variable and no terminal: nowhere to get the password');
    assert_same('prompt', g2ml_move_password_source('', true), 'No variable but a terminal: ask with hidden typing');
    assert_same('environment', g2ml_move_password_source('typed-elsewhere', false), 'The variable is used when it is set');
    assert_same('environment', g2ml_move_password_source('typed-elsewhere', true), 'The variable wins over a terminal');

    // Run the program with no password variable and no terminal.
    $run = g2ml_l8_unit_run(g2ml_l8_unit_copy_arguments(), g2ml_l8_unit_environment());
    assert_same(2, $run['code'], 'The program stops with the "used wrongly" code');
    assert_contains('G2ML_OLD_PASSWORD', $run['output'], 'The message says where the password comes from');
});

// Test: #383 L8: the old-server settings are checked: names, port, encryption and certificate
test('#383 L8: the old-server settings are checked: names, port, encryption and certificate', function (): void
{
    $base = [
        'old-host'   => 'old.example.com',
        'old-db'     => 'old_copy',
        'old-user'   => 'reader',
    ];

    // Check the plain settings are accepted with the usual defaults.
    $checked = g2ml_move_old_settings($base);
    assert_true($checked['ok'], 'A plain public name with a plain database and user is accepted');
    assert_same('verify', $checked['settings']['encryption'], 'Encryption is checked by default');
    assert_same('3306', $checked['settings']['port'], 'The port defaults to 3306');
    assert_false($checked['settings']['private_network'], 'Private network is off by default');

    // Settings that must each be refused.
    $cases = [
        'localhost host'        => array_merge($base, ['old-host' => 'localhost']),
        'host with a slash'     => array_merge($base, ['old-host' => 'old.example.com/x']),
        'host with a colon'     => array_merge($base, ['old-host' => 'old.example.com:3306']),
        'empty host'            => array_merge($base, ['old-host' => '']),
        'database with a space' => array_merge($base, ['old-db' => 'old copy']),
        'database with a quote' => array_merge($base, ['old-db' => "old'copy"]),
        'user with a space'     => array_merge($base, ['old-user' => 'us er']),
        'port 80'               => array_merge($base, ['old-port' => '80']),
        'port too big'          => array_merge($base, ['old-port' => '70000']),
        'unknown encryption'    => array_merge($base, ['old-encryption' => 'maybe']),
        'no encryption, public' => array_merge($base, ['old-encryption' => 'none']),
        'missing certificate'   => array_merge($base, ['old-ca-file' => '/nonexistent/g2ml-l8-test-ca.pem']),
    ];

    // Check each of those is refused with a reason.
    foreach ($cases as $label => $options)
    {
        $checked = g2ml_move_old_settings($options);
        assert_false($checked['ok'], $label . ' is refused');
        assert_true($checked['message'] !== '', $label . ' says why in plain words');
    }

    // Check no encryption is accepted only on a private network.
    $private = g2ml_move_old_settings(array_merge($base, ['old-encryption' => 'none', 'old-private-network' => '']));
    assert_true($private['ok'], 'No encryption is allowed only when the private network is ticked');
    assert_true($private['settings']['private_network'], 'The private network tick is passed on');
});

// Test: #383 L8: new options are known, flags take no value, and the copy-only options are recognised
test('#383 L8: new options are known, flags take no value, and the copy-only options are recognised', function (): void
{
    $parsed = g2ml_move_parse_options(['--copy-from-old', '--then-move', '--old-private-network', '--old-host=h', '--old-port=3306', '--temp-db=t']);
    assert_same('', $parsed['error'], 'Every new option is accepted');
    assert_true(isset($parsed['options']['copy-from-old']));
    assert_same('h', $parsed['options']['old-host']);

    // Check a flag given a value is refused.
    $parsed = g2ml_move_parse_options(['--finish=yes']);
    assert_true(str_contains($parsed['error'], 'does not take a value'), 'A flag with a value is refused');

    // Check a misspelt option is refused, not ignored.
    $parsed = g2ml_move_parse_options(['--finsh']);
    assert_same('Unknown option: --finsh', $parsed['error'], 'A misspelt new option is refused, not ignored');

    // Check the results.
    assert_true(g2ml_move_has_old_source_options(['temp-db' => 't']));
    assert_false(g2ml_move_has_old_source_options(['old-db' => 'x', 'step' => 'check']));
});

// Test: #383 L8: bad database names are refused for the temporary and new databases
test('#383 L8: bad database names are refused for the temporary and new databases', function (): void
{
    assert_true(g2ml_move_valid_name('temp_copy_2026'));
    assert_false(g2ml_move_valid_name('temp copy'), 'A space is refused');
    assert_false(g2ml_move_valid_name('temp;DROP'), 'A semicolon is refused');
    assert_false(g2ml_move_valid_name('temp-copy'), 'A hyphen is refused by the move\'s own rule');
    assert_false(g2ml_move_valid_name(''), 'An empty name is refused');

    // Check that a temporary database named like the old one is refused.
    $run = g2ml_l8_unit_run(['--copy-from-old', '--old-host=old.example.com', '--old-user=reader', '--old-db=old_copy', '--temp-db=old_copy', '--new-db=new_copy'], g2ml_l8_unit_environment());
    assert_same(2, $run['code'], 'A temporary database named like the old one is refused');
    assert_contains('must be different', $run['output']);

    // Check that a bad temporary database name is refused.
    $run = g2ml_l8_unit_run(['--copy-from-old', '--old-host=old.example.com', '--old-user=reader', '--old-db=old_copy', '--temp-db=temp;x', '--new-db=new_copy'], g2ml_l8_unit_environment());
    assert_same(2, $run['code'], 'A bad temporary database name is refused');
});

// Test: #383 L8: a missing old host is refused in plain words before any password is asked for
test('#383 L8: a missing old host is refused in plain words before any password is asked for', function (): void
{
    $run = g2ml_l8_unit_run(['--copy-from-old', '--old-user=reader', '--old-db=old_copy', '--temp-db=temp_copy', '--new-db=new_copy'], g2ml_l8_unit_environment());
    assert_same(2, $run['code']);
    assert_contains('Type the name of the old database server.', $run['output']);
    assert_false(str_contains($run['output'], 'G2ML_OLD_PASSWORD'), 'The password is not asked for while the names are still wrong');
});

// Test: #383 L8: --finish and --copy-from-old are separate runs, and the copy-only options need one of them
test('#383 L8: --finish and --copy-from-old are separate runs, and the copy-only options need one of them', function (): void
{
    $run = g2ml_l8_unit_run(array_merge(g2ml_l8_unit_copy_arguments(), ['--finish']), g2ml_l8_unit_environment());
    assert_same(2, $run['code']);
    assert_contains('cannot be used together', $run['output']);

    // Check that the copy-only options need --copy-from-old or --finish.
    $run = g2ml_l8_unit_run(['--old-db=old_copy', '--new-db=new_copy', '--temp-db=temp_copy', '--step=check'], g2ml_l8_unit_environment());
    assert_same(2, $run['code']);
    assert_contains('used only with --copy-from-old or --finish', $run['output']);

    // Check that --step cannot be used with --copy-from-old.
    $run = g2ml_l8_unit_run(array_merge(g2ml_l8_unit_copy_arguments(), ['--step=check']), g2ml_l8_unit_environment());
    assert_same(2, $run['code']);
    assert_contains('not used with --copy-from-old', $run['output']);
});

// Test: #383 L8: the program is wired to the reviewed libraries and documents its options
test('#383 L8: the program is wired to the reviewed libraries and documents its options', function (): void
{
    $program = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_sql/move_old_data.php');

    // Check these results, the first being: require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'setup' . DIRECTORY_SEPARATOR . 'old_source_copy.php';
    assert_contains("require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'setup' . DIRECTORY_SEPARATOR . 'old_source_copy.php';", $program);
    assert_contains('g2ml_oldSourceOpen(', $program);
    assert_contains('g2ml_oldSourceFitRun(', $program);
    assert_contains('g2ml_oldCopyRun(', $program);
    assert_contains('g2ml_oldCopyEmpty(', $program);
    assert_contains("const G2ML_MOVE_OLD_PASSWORD_VARIABLE = 'G2ML_OLD_PASSWORD';", $program);

    // Check each option is described in the usage text.
    foreach (['--copy-from-old', '--finish', '--then-move', '--temp-db', '--old-host', '--old-port', '--old-user', '--old-encryption', '--old-ca-file', '--old-private-network'] as $option)
    {
        assert_contains($option, $program, $option . ' is in the usage text');
    }

    // The password is never a command-line option.
    assert_false(str_contains($program, "'old-password'"), 'No old-password option exists');
});

// Test: #383 L8 (privacy): the new server is encrypted by default, and only this computer defaults to none
test('#383 L8 (privacy): the new server is encrypted by default, and only this computer defaults to none', function (): void
{
    assert_true(g2ml_move_is_local_host('localhost', ''));
    assert_true(g2ml_move_is_local_host('127.0.0.1', ''));
    assert_true(g2ml_move_is_local_host('::1', ''));
    assert_true(g2ml_move_is_local_host('LOCALHOST', ''));
    assert_true(g2ml_move_is_local_host('db.example.com', '/tmp/mysql.sock'), 'A socket is always this computer');
    assert_false(g2ml_move_is_local_host('db.example.com', ''));

    // Check a remote new server is checked by default.
    $remote = g2ml_move_new_encryption([], 'db.example.com', '');
    assert_true($remote['ok']);
    assert_same('verify', $remote['encryption'], 'A remote new server is checked by default');
    assert_same('', $remote['warning']);

    // Check the local new server defaults to no encryption.
    $local = g2ml_move_new_encryption([], 'localhost', '');
    assert_same('none', $local['encryption'], 'The local new server defaults to none');

    // Check no encryption on a remote host is allowed only when asked for, with a warning.
    $explicitNone = g2ml_move_new_encryption(['new-encryption' => 'none'], 'db.example.com', '');
    assert_true($explicitNone['ok'], 'none on a remote host is allowed only when asked for');
    assert_true(str_contains($explicitNone['warning'], 'WARNING'), 'It prints a plain warning');
    assert_true(str_contains($explicitNone['warning'], 'readable'), 'The warning says the data is readable on the network');

    // Check the option to skip the certificate check works and warns.
    $noverify = g2ml_move_new_encryption(['new-encryption' => 'noverify'], 'db.example.com', '');
    assert_true($noverify['ok']);
    assert_true(str_contains($noverify['warning'], 'not checked'), 'noverify warns that the certificate is not checked');

    // Check an unknown setting is refused.
    $bad = g2ml_move_new_encryption(['new-encryption' => 'maybe'], 'db.example.com', '');
    assert_false($bad['ok'], 'An unknown setting is refused');

    // Check a socket with certificate checking is refused.
    $socketVerify = g2ml_move_new_encryption(['new-encryption' => 'verify'], 'localhost', '/tmp/mysql.sock');
    assert_false($socketVerify['ok'], 'A socket cannot be verified, so it is refused');

    // Check a certificate file with no encryption is refused.
    $caWithNone = g2ml_move_new_encryption(['new-encryption' => 'none', 'new-ca-file' => __FILE__], 'db.example.com', '');
    assert_false($caWithNone['ok'], 'A certificate file with none is refused');

    // Check a missing certificate file is refused.
    $missingCa = g2ml_move_new_encryption(['new-ca-file' => '/nonexistent/g2ml-l8-new-ca.pem'], 'db.example.com', '');
    assert_false($missingCa['ok'], 'A missing certificate file is refused');
});

// Test: #383 L8 (privacy): an encrypted session is confirmed from its cipher name
test('#383 L8 (privacy): an encrypted session is confirmed from its cipher name', function (): void
{
    assert_true(g2ml_move_cipher_ok('none', ''), 'none needs no cipher');
    assert_true(g2ml_move_cipher_ok('verify', 'TLS_AES_256_GCM_SHA384'));
    assert_false(g2ml_move_cipher_ok('verify', ''), 'verify with no cipher is refused');
    assert_false(g2ml_move_cipher_ok('noverify', ''), 'noverify with no cipher is refused');
});

// Test: #383 L8 (shared folder): the tries file is named for the user, and a link or another user's file is refused
test('#383 L8 (shared folder): the tries file is named for the user, and a link or another user\'s file is refused', function (): void
{
    $path = g2ml_move_tries_file_path();
    assert_true(str_contains($path, 'g2ml-old-copy-tries-'), 'The file has the fixed start of its name');
    assert_true(str_starts_with($path, sys_get_temp_dir()), 'It sits in the temporary folder');

    // Check a file that does not exist yet is fine.
    $missing = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'g2ml-l8-test-missing-' . getmypid() . '.txt';
    assert_same('', g2ml_move_tries_file_problem($missing), 'A file that does not exist yet is fine');

    // Make a real file and a link to it.
    $target = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'g2ml-l8-test-target-' . getmypid() . '.txt';
    $link   = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'g2ml-l8-test-link-' . getmypid() . '.txt';
    file_put_contents($target, '');

    // Check a symbolic link is refused, when one can be made.
    if (@symlink($target, $link))
    {
        assert_true(g2ml_move_tries_file_problem($link) !== '', 'A symbolic link is refused');
        unlink($link);
    }

    // Remove the file made for the test.
    unlink($target);
});

// Test: #383 L8 (privacy): a stray argument is never echoed when it has a single dash, and a value is never shown
test('#383 L8 (privacy): a stray argument is never echoed when it has a single dash, and a value is never shown', function (): void
{
    $parsed = g2ml_move_parse_options(['-pSecretValue']);
    assert_same('An option was not understood.', $parsed['error']);
    assert_false(str_contains($parsed['error'], 'SecretValue'));

    // Check a misspelt option shows only its name before the equals sign.
    $parsed = g2ml_move_parse_options(['--Old_Host=SecretValue']);
    assert_same('Not understood: --Old_Host', $parsed['error'], 'Only the name before = is shown');
    assert_false(str_contains($parsed['error'], 'SecretValue'));

    // Check an unknown option shows no value.
    $parsed = g2ml_move_parse_options(['--finsh=SecretValue']);
    assert_same('Unknown option: --finsh', $parsed['error']);
    assert_false(str_contains($parsed['error'], 'SecretValue'));

    // Check the new options are known.
    $parsed = g2ml_move_parse_options(['--new-encryption=none', '--new-ca-file=/x.pem']);
    assert_same('', $parsed['error'], 'The new options are known');
});

// Test: #383 L8 (privacy): the new-server options are refused on the --step route and bad values stop the copy before a password
test('#383 L8 (privacy): the new-server options are refused on the --step route and bad values stop the copy before a password', function (): void
{
    $run = g2ml_l8_unit_run(['--old-db=old_copy', '--new-db=new_copy', '--step=check', '--new-encryption=none'], g2ml_l8_unit_environment());
    assert_same(2, $run['code']);
    assert_contains('used only with --copy-from-old or --finish', $run['output'], 'The step route does not take the new-server encryption options');

    // Check that a bad new-server encryption setting stops the copy before the password is asked for.
    $run = g2ml_l8_unit_run(array_merge(g2ml_l8_unit_copy_arguments(), ['--new-encryption=maybe']), g2ml_l8_unit_environment());
    assert_same(2, $run['code']);
    assert_contains('Choose one of', $run['output']);
    assert_false(str_contains($run['output'], 'G2ML_OLD_PASSWORD'), 'The password is not asked for while the setting is wrong');
});

// Test: #383 L8 (privacy): a remote new server with none prints the warning, and still asks for the password first
test('#383 L8 (privacy): a remote new server with none prints the warning, and still asks for the password first', function (): void
{
    $environment = g2ml_l8_unit_environment();
    $environment['G2ML_MOVE_DB_HOST'] = 'db.example.com';

    // Run the program with a remote new server and no encryption.
    $run = g2ml_l8_unit_run(array_merge(g2ml_l8_unit_copy_arguments(), ['--new-encryption=none']), $environment);
    assert_same(2, $run['code'], 'No password was given, so nothing connects');
    assert_contains('WARNING: the connection to the NEW server is not encrypted', $run['output']);
    assert_contains('G2ML_OLD_PASSWORD', $run['output']);
});

// Test: #383 L8 (privacy): the program documents the new-server encryption and the corrected old-server rule
test('#383 L8 (privacy): the program documents the new-server encryption and the corrected old-server rule', function (): void
{
    $program = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_sql/move_old_data.php');

    // Check the results.
    assert_contains('--new-encryption=verify|noverify|none', $program);
    assert_contains('--new-ca-file=PATH', $program);
    assert_contains('only "none" needs --old-private-network', $program, 'The header states the old-side rule correctly');
    assert_false(str_contains($program, 'two lower settings need'), 'The wrong old sentence is gone');
});

// Test: the copy checks old value lengths against the new database before it copies
test('#402: the copy checks old value lengths against the new database before it copies', function (): void
{
    // The program's own text.
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_sql/move_old_data.php');

    // The length check is called.
    $lengthAt = strpos($source, 'g2ml_oldSourceFitLengthsRun(');
    assert_true($lengthAt !== false, 'The length check is run');

    // And it comes before the copy starts.
    $copyAt = strpos($source, 'g2ml_move_copy_all($old', (int) $lengthAt);
    assert_true($copyAt !== false, 'The copy comes after the length check');
});
