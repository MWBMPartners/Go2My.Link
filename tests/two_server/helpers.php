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
 * 🧪 Two-server tests — shared helpers (L6, #383)
 * ============================================================================
 *
 * Loaded by tests/run_two_server.php before the tests. Everything here is for
 * tests that use TWO database servers at once: an OLD one (with a self-signed
 * certificate, a clock zone of +05:00, users with and without write rights)
 * and a NEW one (the new site's server). All names, passwords and rows are
 * invented. Helper names start g2ml_ts_ so they cannot clash with others.
 *
 * The state every test file shares is in the global $g2mlTs.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383 (L6)
 * ============================================================================
 */

declare(strict_types=1);

// Tell the install code to load only its functions, not to run the installer.
if (!defined('G2ML_MOVE_FUNCTIONS_ONLY'))
{
    define('G2ML_MOVE_FUNCTIONS_ONLY', true);
}

require_once dirname(__DIR__, 2) . '/web/_functions/setup/old_source.php';
require_once dirname(__DIR__, 2) . '/web/_functions/setup/old_source_fit.php';
require_once dirname(__DIR__, 2) . '/web/_functions/setup/old_source_copy.php';
require_once dirname(__DIR__, 2) . '/web/_sql/move_old_data.php';
require_once dirname(__DIR__, 2) . '/web/_functions/setup/install_steps.php';
require_once dirname(__DIR__) . '/install_support.php';

// Make a unique suffix and set up the shared record of everything the tests create.
$g2mlTsSuffix = bin2hex(random_bytes(5));
$g2mlTs       = [
    'suffix'       => $g2mlTsSuffix,
    'sqlDir'       => dirname(__DIR__, 2) . '/web/_sql',
    'fixtureNew'   => dirname(__DIR__) . '/fixtures/legacy_mwlink_2026_12_08_shape.sql',
    'fixtureOld'   => dirname(__DIR__) . '/fixtures/legacy_mwlink_fixture.sql',
    'caFile'       => (string) getenv('G2ML_TS_CA_FILE'),
    'roots'        => [],
    'oldDb'        => 'g2ml_ts_old_' . $g2mlTsSuffix,
    'roUser'       => 'g2ml_ts_ro',
    'roPassword'   => 'Invented-Read-Only-Pass-1',
    'rwUser'       => 'g2ml_ts_rw',
    'rwPassword'   => 'Invented-Writer-Pass-2/x',
    'databases'    => ['old' => [], 'new' => [], 'plain' => []],
    'users'        => [],
    'plainUsers'   => [],
    'newUsers'     => [],
    'files'        => [],
    'admin'        => [
        'username'  => 'Salem874',
        'email'     => 'owner@example.test',
        'password'  => 'Move-Test-Password-1!',
        'firstName' => 'Move',
        'lastName'  => 'Test',
    ],
    'connections'  => [],
    'warnings'     => [],
    'captured'     => '',
    'lastDriverText' => '',
    'startedAt'    => time(),
];

/**
 * The details of one of the servers, from the environment.
 *
 * @param  string $which  'old', 'new' or 'plain'.
 * @return array{host: string, port: int, password: string}|null
 */
function g2ml_ts_server(string $which): ?array
{
    $prefix = 'G2ML_TS_' . strtoupper($which) . '_';
    $host   = getenv($prefix . 'HOST');

    // Report no server when no host is configured.
    if ($host === false || $host === '')
    {
        return null;
    }

    // Read the port, defaulting to the usual database port.
    $port = getenv($prefix . 'PORT');

    // Use the usual port when none is set.
    if ($port === false || $port === '')
    {
        $port = '3306';
    }

    // Read the root password, which may be empty.
    $password = getenv($prefix . 'ROOT_PASS');

    // An unset password means an empty one.
    if ($password === false)
    {
        $password = '';
    }

    return ['host' => $host, 'port' => (int) $port, 'password' => $password];
}

/**
 * A connection as root to one of the servers (no database selected), kept for
 * later. The old server's root has a password; the new server's has none. This
 * is the TEST's own connection, never the library's.
 *
 * @param  string $which  'old', 'new' or 'plain'.
 * @return mysqli|null    Null when the server is not given or not reachable.
 */
function g2ml_ts_root(string $which): ?mysqli
{
    global $g2mlTs;

    // Reuse the root connection when one is already open.
    if (isset($g2mlTs['roots'][$which]) && $g2mlTs['roots'][$which] instanceof mysqli)
    {
        return $g2mlTs['roots'][$which];
    }

    // Look up the settings for this server.
    $server = g2ml_ts_server($which);

    // Report no connection when this server is not configured.
    if ($server === null)
    {
        return null;
    }

    // The servers may still be settling when the first test starts.
    $connection = null;
    $tries      = 0;

    // Try up to ten times, one second apart, until the connection works.
    while ($connection === null && $tries < 10)
    {
        $tries      = $tries + 1;
        $connection = g2ml_test_connect(false, $server['host'], $server['port'], '', 'root', $server['password']);

        // Wait a second before the next try.
        if ($connection === null)
        {
            sleep(1);
        }
    }

    // Give up with null when no connection could be made.
    if ($connection === null)
    {
        return null;
    }

    // Use the same character set, loose SQL mode and UTC time zone on every connection.
    mysqli_set_charset($connection, 'utf8mb4');
    mysqli_query($connection, "SET SESSION sql_mode = ''");
    mysqli_query($connection, "SET SESSION time_zone = '+00:00'");

    // Remember the connection so later calls reuse it.
    $g2mlTs['roots'][$which] = $connection;

    return $connection;
}

/**
 * Run a statement on a connection, stopping loudly when it fails.
 *
 * @param  mysqli $connection
 * @param  string $sql
 * @return void
 */
function g2ml_ts_exec(mysqli $connection, string $sql): void
{
    $result = mysqli_query($connection, $sql);

    // Stop with the database's message when the query failed.
    if ($result === false)
    {
        throw new RuntimeException('Query failed: ' . mysqli_error($connection) . ' — SQL: ' . substr($sql, 0, 300));
    }

    // Free the result of a statement that returns rows.
    if ($result instanceof mysqli_result)
    {
        mysqli_free_result($result);
    }
}

/**
 * Read rows on a connection.
 *
 * @param  mysqli $connection
 * @param  string $sql
 * @return array<int, array<string, mixed>>
 */
function g2ml_ts_rows(mysqli $connection, string $sql): array
{
    $result = mysqli_query($connection, $sql);

    // Stop with the database's message when the query returned no result.
    if (!($result instanceof mysqli_result))
    {
        throw new RuntimeException('Query failed: ' . mysqli_error($connection) . ' — SQL: ' . substr($sql, 0, 300));
    }

    // Collect every row of the result.
    $rows = [];

    // Read rows one at a time until there are none left.
    while (true)
    {
        $row = mysqli_fetch_assoc($result);

        // Stop when there is no further row.
        if (!is_array($row))
        {
            break;
        }

        // Keep the row.
        $rows[] = $row;
    }

    // Release the result.
    mysqli_free_result($result);

    return $rows;
}

/**
 * The first value of the first row, as text (null when there is none).
 *
 * @param  mysqli $connection
 * @param  string $sql
 * @return string|null
 */
function g2ml_ts_value(mysqli $connection, string $sql): ?string
{
    $rows = g2ml_ts_rows($connection, $sql);

    // Report null when the query returned no rows.
    if (count($rows) === 0)
    {
        return null;
    }

    // Take the first value of the first row.
    $first = reset($rows[0]);

    // Report null when that value is null.
    if ($first === null)
    {
        return null;
    }

    return (string) $first;
}

/**
 * Whether the server behind a connection is MariaDB.
 *
 * @param  mysqli $connection
 * @return bool
 */
function g2ml_ts_is_mariadb(mysqli $connection): bool
{
    return str_contains(mysqli_get_server_info($connection), 'MariaDB');
}

/**
 * Make a database on a server and remember it, to drop it when the run ends.
 *
 * @param  string $which  'old', 'new' or 'plain'.
 * @param  string $name
 * @param  string $collation
 * @return void
 */
function g2ml_ts_create_database(string $which, string $name, string $collation = 'utf8mb4_unicode_ci'): void
{
    global $g2mlTs;

    // Get the root connection for the chosen server.
    $root = g2ml_ts_root($which);

    // Stop when that server is not configured.
    if ($root === null)
    {
        throw new RuntimeException('No ' . $which . ' server');
    }

    // Create the database and note it for the clean-up at the end.
    g2ml_ts_exec($root, 'CREATE DATABASE `' . $name . '` DEFAULT CHARACTER SET utf8mb4 COLLATE ' . $collation);
    $g2mlTs['databases'][$which][] = $name;
}

/**
 * Run a whole SQL file (the invented fixture) into a database, as root.
 *
 * @param  string $which  'old', 'new' or 'plain'.
 * @param  string $name   The database (it must exist).
 * @param  string $path
 * @return void
 */
function g2ml_ts_load_fixture(string $which, string $name, string $path): void
{
    $server = g2ml_ts_server($which);

    // Stop when that server is not configured.
    if ($server === null)
    {
        throw new RuntimeException('No ' . $which . ' server');
    }

    // Open a root connection straight into the new database.
    $loader = g2ml_test_connect(false, $server['host'], $server['port'], $name, 'root', $server['password']);

    // Stop when the connection could not be opened.
    if ($loader === null)
    {
        throw new RuntimeException('Could not open a connection to load the fixture');
    }

    // Use the full Unicode character set.
    mysqli_set_charset($loader, 'utf8mb4');

    // The fixture's dates are written without a zone. Loading them on UTC means
    // the same text is the same moment on every server, whatever zone the
    // server itself is set to (the old test server runs on +05:00 on purpose).
    mysqli_query($loader, "SET SESSION time_zone = '+00:00'");
    $sql = (string) file_get_contents($path);

    // Stop when the fixture file is empty or missing.
    if ($sql === '')
    {
        throw new RuntimeException('The fixture is empty or missing: ' . $path);
    }

    // Run the whole fixture as one batch of statements.
    if (!mysqli_multi_query($loader, $sql))
    {
        throw new RuntimeException('The fixture did not load: ' . mysqli_error($loader));
    }

    // Step through each statement's result so the batch runs to the end.
    do
    {
        $result = mysqli_store_result($loader);

        // Free any rows a statement returned.
        if ($result instanceof mysqli_result)
        {
            mysqli_free_result($result);
        }
    }
    while (mysqli_more_results($loader) && mysqli_next_result($loader));

    // Report any error that stopped the batch part way.
    if (mysqli_error($loader) !== '')
    {
        throw new RuntimeException('The fixture stopped: ' . mysqli_error($loader));
    }

    // Close the loader connection.
    mysqli_close($loader);
}

/**
 * Make a new site database on the NEW server, filled by the installer's own
 * functions (schema, procedures, seeds, first administrator) exactly as the web
 * installer does, and give back a connection with it selected.
 *
 * @param  string $name
 * @return mysqli
 */
function g2ml_ts_new_site(string $name): mysqli
{
    global $g2mlTs;

    // Create the new site's database.
    g2ml_ts_create_database('new', $name);

    // Open a root connection to the new database.
    $server     = g2ml_ts_server('new');
    $connection = g2ml_test_connect(false, (string) $server['host'], (int) $server['port'], $name, 'root', (string) $server['password']);

    // Stop when the connection could not be opened.
    if ($connection === null)
    {
        throw new RuntimeException('Could not open the new site database');
    }

    // Use the full Unicode character set.
    mysqli_set_charset($connection, 'utf8mb4');

    // Run the installer's import and look at the last step it reported.
    $import = g2ml_test_import($connection, $g2mlTs['sqlDir']);
    $last   = $import['log'][count($import['log']) - 1];

    if ($import['ok'] !== true)
    {
        if (isset($last['error'])) // The last step gave an error message.
        {
            $lastError = (string) $last['error']; // Keep it for the failure message.
        }
        else // No error message was given.
        {
            $lastError = ''; // An empty message.
        }

        // Stop with the file and message of the step that failed.
        throw new RuntimeException('The installer import failed at ' . $last['file'] . ': ' . $lastError);
    }

    // Create the first administrator the way the installer does.
    $admin = g2ml_installCreateAdmin($connection, $g2mlTs['admin']);

    // Stop when the administrator could not be created.
    if ($admin['ok'] !== true)
    {
        throw new RuntimeException('The first administrator could not be made: ' . $admin['error']);
    }

    // Remember the connection so it is closed at the end.
    $g2mlTs['connections'][] = $connection;

    return $connection;
}

/**
 * The library's settings for the old server, with changes.
 *
 * @param  array<string, mixed> $changes
 * @return array<string, mixed>
 */
function g2ml_ts_settings(array $changes = []): array
{
    global $g2mlTs;

    // Start from the old server's settings.
    $server   = g2ml_ts_server('old');
    $settings = [
        'host'            => (string) $server['host'],
        'port'            => (int) $server['port'],
        'database'        => $g2mlTs['oldDb'],
        'user'            => $g2mlTs['roUser'],
        'encryption'      => G2ML_OLD_SOURCE_ENCRYPTION_VERIFY,
        'private_network' => true,
        'ca_file'         => $g2mlTs['caFile'],
    ];

    // Apply the changes the caller asked for.
    foreach ($changes as $key => $value)
    {
        $settings[$key] = $value;
    }

    return $settings;
}

/**
 * A fresh file path for the library's "tries in a day" counter, so one test's
 * tries never use up another's. The file is removed when the run ends.
 *
 * @return string
 */
function g2ml_ts_daily_file(): string
{
    global $g2mlTs;

    // Pick a unique file name in the temporary folder.
    $path = sys_get_temp_dir() . '/g2ml_ts_daily_' . bin2hex(random_bytes(5)) . '.txt';

    // Remember the file so it is deleted at the end.
    $g2mlTs['files'][] = $path;

    return $path;
}

/**
 * Open the old server through the library, with the real name look-up, a new
 * session bag and a new daily file.
 *
 * @param  array<string, mixed>      $settings
 * @param  string                    $password
 * @param  array<string, mixed>|null $session   Filled in; pass one to keep it.
 * @return array<string, mixed>
 */
function g2ml_ts_open(array $settings, string $password, ?array &$session = null): array
{
    if ($session === null)
    {
        $session = [];
    }

    // A failed encrypted connection makes PHP itself print a warning ("Peer
    // certificate ... did not match", "SSL operation failed"). The library
    // answers with its own plain sentence, so the warning is only kept here.
    return g2ml_ts_capture(function () use ($settings, $password, &$session): array
    {
        return g2ml_oldSourceOpen($settings, $password, $session, g2ml_ts_daily_file());
    });
}

/**
 * Run some work while recording every PHP warning that reaches this point and
 * capturing everything PHP prints, for g2ml_ts_leaked_warnings(). The handler
 * sits UNDER any handler the work sets for itself, so it only sees a warning
 * the work did not catch. It returns false so PHP also prints the warning into
 * the captured output.
 *
 * @param  callable $work
 * @return mixed    What $work returns.
 */
function g2ml_ts_capture(callable $work): mixed
{
    global $g2mlTs;

    // Clear what earlier runs recorded and show every error.
    $g2mlTs['warnings']       = [];
    $g2mlTs['lastDriverText'] = '';
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
    set_error_handler(function (int $number, string $text): bool
    {
        global $g2mlTs;

        // Record each warning and the latest driver text.
        $g2mlTs['warnings'][]     = $text;
        $g2mlTs['lastDriverText'] = $text;

        // Return false so PHP also prints the warning, into the captured output.
        return false;
    }, E_WARNING | E_USER_WARNING);

    // Capture everything PHP prints from here on.
    ob_start();

    // Run the work and hand back its result.
    try
    {
        return $work();
    }
    finally
    {
        $g2mlTs['captured'] = (string) ob_get_clean();
        restore_error_handler();
    }
}

/**
 * Driver warnings that were NOT caught by the library during the last open
 * (empty when the library caught them all and PHP printed nothing).
 *
 * @return array<int, string>
 */
function g2ml_ts_leaked_warnings(): array
{
    global $g2mlTs;

    // Collect a note for each problem found.
    $found = [];

    // Note every warning that escaped the library.
    foreach ($g2mlTs['warnings'] as $text)
    {
        $found[] = 'warning got past the library: ' . substr((string) $text, 0, 60);
    }

    // Look for driver messages in the captured output.
    foreach (['Peer certificate', 'SSL operation failed', 'Warning:', 'real_connect', 'subjectAltName'] as $needle)
    {
        if (str_contains((string) $g2mlTs['captured'], $needle))
        {
            $found[] = 'printed: ' . $needle;
        }
    }

    return $found;
}

/**
 * Read a query through the guarded, read-only doorway of the library.
 *
 * @param  mysqli            $link
 * @param  string            $sql
 * @param  array<int, mixed> $values
 * @return array<string, mixed>
 */
function g2ml_ts_guarded(mysqli $link, string $sql, array $values = []): array
{
    $answer = g2ml_oldSourceReadOnly($link, function (mysqli $inner) use ($sql, $values): array
    {
        return g2ml_oldSourceQuery($inner, $sql, $values);
    });

    // Report a failed answer when no read-only transaction could be used.
    if (!is_array($answer))
    {
        return ['ok' => false, 'rows' => [], 'number' => 0, 'code' => 'no_transaction', 'message' => ''];
    }

    return $answer;
}

/**
 * How many connections the server has accepted since it started (its own count).
 *
 * @param  mysqli $root
 * @return string
 */
function g2ml_ts_connections(mysqli $root): string
{
    $rows = g2ml_ts_rows($root, "SHOW GLOBAL STATUS LIKE 'Connections'");

    return (string) $rows[0]['Value'];
}

/**
 * A fingerprint of everything one table holds, read the same way on any server
 * (in UTC, ordered by every column), for the named columns.
 *
 * @param  mysqli             $connection
 * @param  string             $database
 * @param  string             $table
 * @param  array<int, string> $columns
 * @return string  "rows:md5".
 */
function g2ml_ts_snapshot(mysqli $connection, string $database, string $table, array $columns): string
{
    $quoted  = [];
    $numbers = [];

    // Quote each column name and note which are numbers.
    foreach ($columns as $index => $column)
    {
        $quoted[]  = '`' . $column . '`';
        $numbers[] = (string) ($index + 1);
    }

    // Read times in UTC.
    mysqli_query($connection, "SET SESSION time_zone = '+00:00'");

    // Read the rows in a fixed order.
    $rows = g2ml_ts_rows($connection, 'SELECT ' . implode(', ', $quoted) . ' FROM `' . $database . '`.`' . $table . '` ORDER BY ' . implode(', ', $numbers));

    return count($rows) . ':' . md5(json_encode($rows, JSON_THROW_ON_ERROR));
}

/**
 * The tables of the copy whose contents differ from the old tables, for every
 * allow-listed column. Old and copy are on different servers.
 *
 * @param  mysqli                $oldRoot
 * @param  string                $oldDb
 * @param  mysqli                $newRoot
 * @param  string                $tempDb
 * @param  array<string, mixed>  $allow
 * @return array<string, array{0: string, 1: string}>  Empty when equal.
 */
function g2ml_ts_copy_differences(mysqli $oldRoot, string $oldDb, mysqli $newRoot, string $tempDb, array $allow): array
{
    $differences = [];

    // Compare each allowed table in the old and the copied database.
    foreach ($allow as $table => $columns)
    {
        $names = [];

        // Collect the names of the compared columns.
        foreach ($columns as $column)
        {
            $names[] = (string) $column['column'];
        }

        // Take a snapshot of the table from each database.
        $old  = g2ml_ts_snapshot($oldRoot, $oldDb, (string) $table, $names);
        $copy = g2ml_ts_snapshot($newRoot, $tempDb, (string) $table, $names);

        // Record the table when the two snapshots differ.
        if ($old !== $copy)
        {
            $differences[(string) $table] = [$old, $copy];
        }
    }

    return $differences;
}

/**
 * Add invented history rows to the old table.
 *
 * @param  mysqli $oldRoot
 * @param  string $database
 * @param  int    $from
 * @param  int    $to
 * @return void
 */
function g2ml_ts_add_history(mysqli $oldRoot, string $database, int $from, int $to): void
{
    $values = [];

    // Build one invented history row for each number in the range.
    for ($number = $from; $number <= $to; $number = $number + 1)
    {
        $values[] = "($number, 'redirect', 'OK', 'fixture-key-9999', 'fx-tool', '2023-06-01 00:00:00', 'Invented text for row $number with caf\u{e9} and emoji \u{1F600}')";
    }

    // Insert all the invented rows in one statement.
    g2ml_ts_exec($oldRoot, 'INSERT INTO `' . $database . '`.`tblActivityLog` (`logUID`, `logAction`, `logStatus`, `custAPIKey`, `toolID`, `activityStart`, `logReqData`) VALUES ' . implode(', ', $values));
}

/**
 * Take away everything the run made, on every server.
 *
 * @return void
 */
function g2ml_ts_clean_up(): void
{
    global $g2mlTs;

    // Visit every server that has test databases.
    foreach ($g2mlTs['databases'] as $which => $names)
    {
        $root = g2ml_ts_root((string) $which);

        // Skip a server that is not configured.
        if ($root === null)
        {
            continue;
        }

        // Drop each test database.
        foreach ($names as $name)
        {
            mysqli_query($root, 'DROP DATABASE IF EXISTS `' . $name . '`');
        }
    }

    // Get the old server's root connection.
    $oldRoot = g2ml_ts_root('old');

    // Drop its test users when it is configured.
    if ($oldRoot !== null)
    {
        foreach ($g2mlTs['users'] as $user)
        {
            mysqli_query($oldRoot, "DROP USER IF EXISTS '" . $user . "'@'%'");
        }
    }

    // Get the new server's root connection.
    $newRoot = g2ml_ts_root('new');

    // Drop its test users when it is configured.
    if ($newRoot !== null)
    {
        foreach ($g2mlTs['newUsers'] as $user)
        {
            mysqli_query($newRoot, "DROP USER IF EXISTS '" . $user . "'@'%'");
        }
    }

    // Get the plain server's root connection.
    $plainRoot = g2ml_ts_root('plain');

    // Drop its test users when it is configured.
    if ($plainRoot !== null)
    {
        foreach ($g2mlTs['plainUsers'] as $user)
        {
            mysqli_query($plainRoot, "DROP USER IF EXISTS '" . $user . "'@'%'");
        }
    }

    // Delete the temporary files.
    foreach ($g2mlTs['files'] as $path)
    {
        if (is_file($path))
        {
            unlink($path);
        }
    }
}

// Run the clean-up when the script ends.
register_shutdown_function('g2ml_ts_clean_up');
