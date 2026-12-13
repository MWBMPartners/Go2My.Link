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
 * Test helper — fill an empty database without going through the setup wizard
 * ============================================================================
 *
 * For tests that need a built site to work on. These three functions are the
 * retired web installer's own import, kept here unchanged apart from their
 * names (#383, W7b). Because they read SQL in a different, much simpler way
 * than the wizard's runner, sql_runner_test.php also uses them as a second
 * opinion on what the files should produce. Nothing under web/ uses them.
 * The wizard itself is tested in setup_wizard_install_test.php.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383 (W7b)
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

/**
 * Split a SQL script into individual statements, honouring DELIMITER changes
 * (used by stored-procedure files) and skipping full-line comments.
 */
function g2ml_test_splitSql(string $sql): array // Splits SQL text into statements.
{
    $lines      = preg_split("/\r\n|\n|\r/", $sql); // One line per entry.
    $delimiter  = ';'; // What ends a statement.
    $buffer     = ''; // The statement so far.
    $statements = []; // The finished ones.

    foreach ($lines as $line) // Each line.
    {
        $trimmed = trim($line); // Without its spacing.

        if ($trimmed === '') // A blank line.
        {
            continue; // Skipped.
        }

        // Skip full-line comments (-- ... or # ...).
        if (strpos($trimmed, '--') === 0 || strpos($trimmed, '#') === 0) // A comment line.
        {
            continue; // Skipped.
        }

        // Handle a DELIMITER directive (client-side only; not sent to MySQL).
        if (preg_match('/^DELIMITER\s+(\S+)\s*$/i', $trimmed, $matches) === 1) // A change of delimiter.
        {
            $delimiter = $matches[1]; // The new one.
            continue; // Not a statement itself.
        }

        $buffer .= $line . "\n"; // Added to the statement.

        $delimiterLength = strlen($delimiter); // Its length.

        if (substr(rtrim($trimmed), -$delimiterLength) === $delimiter) // The statement ends here.
        {
            $statement = rtrim($buffer); // Without trailing space.
            $statement = substr($statement, 0, strlen($statement) - $delimiterLength); // Without the delimiter.
            $statement = trim($statement); // Tidied.

            if ($statement !== '') // Something is left.
            {
                $statements[] = $statement; // Kept.
            }

            $buffer = ''; // Start the next.
        }
    }

    if (trim($buffer) !== '') // Text after the last delimiter.
    {
        $statements[] = trim($buffer); // Kept too.
    }

    return $statements; // All statements.
}

/**
 * Execute every statement in a SQL file against the connected database.
 * Skips CREATE DATABASE / USE statements (we connect directly to the target).
 *
 * @return array{ok: bool, count: int, error?: string, statement?: string}
 */
function g2ml_test_runSqlFile(mysqli $db, string $path): array // Runs one file.
{
    $sql = file_get_contents($path); // Its text.

    if ($sql === false) // Unreadable.
    {
        return ['ok' => false, 'count' => 0, 'error' => 'Unable to read file.']; // Said.
    }

    $statements = g2ml_test_splitSql($sql); // Its statements.
    $executed   = 0; // How many ran.

    foreach ($statements as $statement) // Each one.
    {
        if (preg_match('/^(CREATE\s+DATABASE|USE)\b/i', $statement) === 1) // The test chooses the database.
        {
            continue; // Skipped.
        }

        if ($db->query($statement) === false) // It failed.
        {
            return [ // Report it.
                'ok'        => false, // Not finished.
                'count'     => $executed, // How far it got.
                'error'     => $db->error, // Why.
                'statement' => substr($statement, 0, 200), // Which statement.
            ];
        }

        $executed = $executed + 1; // One more.
    }

    return ['ok' => true, 'count' => $executed]; // All ran.
}

/**
 * Import every .sql file in web/_sql/schema, then procedures, then seeds, each
 * folder in file name order. New numbered files are picked up with no change
 * here. Migrations are not run: a new database gets the same result from the
 * schema and seed files. Stops at the first file that fails.
 *
 * @return array{ok: bool, log: array<int, array<string, mixed>>}
 */
function g2ml_test_import(mysqli $db, string $sqlDir): array // Imports a new database.
{
    $importLog = []; // What happened, file by file.

    $groups = [ // The folders, in order.
        'Schema'             => $sqlDir . DIRECTORY_SEPARATOR . 'schema', // Tables first.
        'Stored procedures'  => $sqlDir . DIRECTORY_SEPARATOR . 'procedures', // Then procedures.
        'Seed data'          => $sqlDir . DIRECTORY_SEPARATOR . 'seeds', // Then data.
    ];

    foreach ($groups as $groupLabel => $dir) // Each folder.
    {
        $files = glob($dir . DIRECTORY_SEPARATOR . '*.sql'); // Its files.

        // A folder that is missing or empty means part of the code was not
        // uploaded. Carrying on would report success for a database with
        // pieces missing.
        if ($files === false || count($files) === 0) // None found.
        {
            $importLog[] = [ // Recorded.
                'group'     => $groupLabel, // Which folder.
                'file'      => basename($dir) . '/*.sql', // Which files.
                'ok'        => false, // Failed.
                'count'     => 0, // Nothing ran.
                'error'     => 'No SQL files were found in this folder. Upload web/_sql in full.', // Why.
                'statement' => '', // No statement.
            ];

            return ['ok' => false, 'log' => $importLog]; // Stop.
        }

        sort($files); // In name order.

        foreach ($files as $file) // Each file.
        {
            $result = g2ml_test_runSqlFile($db, $file); // Run it.
            $entry  = [ // Its record.
                'group' => $groupLabel, // Folder.
                'file'  => basename($file), // File.
                'ok'    => $result['ok'], // Result.
                'count' => $result['count'], // Count.
            ];

            if (!$result['ok']) // It failed.
            {
                $entry['error']     = 'Unknown error'; // Until known.
                $entry['statement'] = ''; // Until known.

                if (isset($result['error'])) // The server said why.
                {
                    $entry['error'] = $result['error']; // Kept.
                }

                if (isset($result['statement'])) // Which statement.
                {
                    $entry['statement'] = $result['statement']; // Kept.
                }
                $importLog[]        = $entry; // Recorded.

                return ['ok' => false, 'log' => $importLog]; // Stop.
            }

            $importLog[] = $entry; // Recorded.
        }
    }

    return ['ok' => true, 'log' => $importLog]; // Everything ran.
}
