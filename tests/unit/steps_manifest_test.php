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
 * Unit tests — the list of database steps, web/_sql/steps.json (piece W2 of the
 * install and upgrade plan, #383)
 * ============================================================================
 *
 * No database is needed. Four groups:
 *
 *   1. COMPLETENESS AND ORDER. Every .sql file in schema/, procedures/, seeds/,
 *      migrations/ and web/_sql itself is listed exactly once, no entry names a
 *      missing file, migrations_undo is never listed, every field is present
 *      with an allowed value, the list is in its fixed order, every "after"
 *      is respected in every mode, and the data move's order is the one
 *      web/_sql/move_old_data.php uses.
 *   2. THE STATIC SAFETY SCAN against the real files: for every step, the
 *      changing or dangerous statements found are exactly the ones its entry
 *      allows (by name, so new kinds from W1's scan must be added by name),
 *      sharedSafe files hold none, rerunnable files hold nothing that fails on
 *      a second run and explain every change, and "existingData" is true.
 *   3. FACTS FROM docs/DEPLOYMENT.md pinned, so a later edit cannot quietly
 *      reverse them (009, 010, 019 not rerunnable; 052 an action; 018 part 2
 *      never readable as SQL; 103, 107 and 117 replace wording; and so on).
 *   4. The loader and the scanner on small invented inputs, including lists
 *      and files that are wrong on purpose.
 *   5. Probes (the read-only "has it run?" checks), "touches", which steps may
 *      apply themselves, and the second run of migration 044 after the code.
 *      Pinned facts carry their reasons, and each pin is flipped in a copy of
 *      the list held in memory to prove that some check catches it.
 *
 * What these tests cannot show: that running the steps gives the same database
 * as a fresh install. That needs a real database (piece W10).
 *
 * Helper names start g2mlStepsTest_ so they cannot clash.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383 (W2)
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/web/_functions/setup/steps_manifest.php';

if (!defined('G2ML_MOVE_FUNCTIONS_ONLY')) // Load the move program's functions without running it.
{
    define('G2ML_MOVE_FUNCTIONS_ONLY', true);
}

require_once dirname(__DIR__, 2) . '/web/_sql/move_old_data.php';

/**
 * The real list, decoded. Fails the test when it cannot be read or checked.
 *
 * @return array<string, mixed>
 */
function g2mlStepsTest_manifest(): array
{
    $load = g2ml_stepsLoad(); // The real list.
    assert_same(array(), $load['errors'], 'The list of database steps must load with no problems.');
    assert_true($load['ok']);

    return $load['manifest'];
}

/**
 * The real list's entries, keyed by file.
 *
 * @return array<string, array<string, mixed>>
 */
function g2mlStepsTest_byFile(): array
{
    $byFile = array(); // File => entry.

    foreach (g2mlStepsTest_manifest()['steps'] as $entry) // Each entry.
    {
        $byFile[$entry['file']] = $entry;
    }

    return $byFile;
}

/**
 * Write SQL to a throwaway file and scan it.
 *
 * @param  string $sql The SQL text.
 * @return array<string, mixed>
 */
function g2mlStepsTest_scanText(string $sql): array
{
    $path = tempnam(sys_get_temp_dir(), 'g2ml_steps_'); // A new empty file.
    assert_true($path !== false, 'A temporary file could not be made.');
    file_put_contents((string) $path, $sql); // The text.
    $scan = g2ml_stepsScanFile((string) $path); // Read it.
    unlink((string) $path); // Tidy up.

    return $scan;
}

/**
 * Make a throwaway SQL folder with the given relative files and a list, and
 * return the folder. The caller removes it with g2mlStepsTest_removeTree().
 *
 * @param  array<int, string> $files Relative names, for example "seeds/001_a.sql".
 * @return string
 */
function g2mlStepsTest_tree(array $files): string
{
    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'g2ml_steps_' . bin2hex(random_bytes(6)); // A new folder name.
    mkdir($root, 0700); // Only for this user.

    foreach (array('schema', 'procedures', 'seeds', 'migrations', 'migrations_undo') as $folder) // The usual folders.
    {
        mkdir($root . DIRECTORY_SEPARATOR . $folder, 0700);
    }

    foreach ($files as $file) // Each file.
    {
        file_put_contents($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $file), "SELECT 1;\n");
    }

    return $root;
}

/**
 * Remove a folder made by g2mlStepsTest_tree().
 *
 * @param  string $root The folder.
 * @return void
 */
function g2mlStepsTest_removeTree(string $root): void
{
    $walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST); // Files before folders.

    foreach ($walk as $item) // Each file or folder.
    {
        if ($item->isDir())
        {
            rmdir($item->getPathname());
        }
        else
        {
            unlink($item->getPathname());
        }
    }

    rmdir($root); // The folder itself.
}

/**
 * A complete, valid entry for an invented list; fields may be overridden.
 *
 * @param  string               $file     The relative file.
 * @param  string               $kind     Its kind.
 * @param  array<string, mixed> $override Fields to change.
 * @return array<string, mixed>
 */
function g2mlStepsTest_entry(string $file, string $kind, array $override = array()): array
{
    $when = 'both'; // Seeds and procedures.

    if ($kind === 'schema') // Schema files are for a new database.
    {
        $when = 'fresh';
    }

    if ($kind === 'migration') // Migrations are for an existing one.
    {
        $when = 'upgrade';
    }

    // Build the entry with a safe default for every field.
    $entry = array(
        'file'                    => $file,
        'kind'                    => $kind,
        'when'                    => $when,
        'rerunnable'              => true,
        'rerunnableBecause'       => '',
        'sharedSafe'              => false,
        'automaticallyApplicable' => false,
        'phase'                   => 'any',
        'rerunAfterCode'          => false,
        'needsMaintenance'        => false,
        'existingData'            => 'untouched',
        'allows'                  => array(),
        'allowsBecause'           => '',
        'probe'                   => null,
        'probeBecause'            => 'Invented for a test.',
        'touches'                 => array(),
        'after'                   => array(),
        'note'                    => 'Invented for a test.',
    );

    foreach ($override as $key => $value) // The changes asked for.
    {
        $entry[$key] = $value;
    }

    return $entry;
}

// ============================================================================
// 1. COMPLETENESS AND ORDER
// ============================================================================

test('steps manifest: the real list loads and passes every check', function ()
{
    $manifest = g2mlStepsTest_manifest(); // Fails inside on any problem.
    assert_true(count($manifest['steps']) > 100, 'The list should hold every step, well over a hundred.');
});

test('steps manifest: every SQL file in a step folder is listed exactly once, and nothing else', function ()
{
    $listed = array(); // File => how many times.

    foreach (g2mlStepsTest_manifest()['steps'] as $entry) // Each entry.
    {
        if (!isset($listed[$entry['file']]))
        {
            $listed[$entry['file']] = 0;
        }

        // Count one more listing of this file.
        $listed[$entry['file']] = $listed[$entry['file']] + 1;
    }

    // Found independently of the library, with a recursive walk.
    $root  = dirname(__DIR__, 2) . '/web/_sql';
    $found = array();
    $walk  = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

    foreach ($walk as $file) // Every file under web/_sql.
    {
        if (!$file->isFile() || strtolower($file->getExtension()) !== 'sql')
        {
            continue;
        }

        $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root) + 1)); // Relative name.

        if (strpos($relative, 'migrations_undo/') === 0) // Undo files are never steps.
        {
            continue;
        }

        // Remember the file.
        $found[] = $relative;
    }

    // Sort both lists so they can be compared.
    sort($found);
    $names = array_keys($listed);
    sort($names);

    // The files listed must be exactly the SQL files on disk, undo files excepted.
    assert_same($found, $names, 'The listed files must be exactly the SQL files on disk (undo files left out).');

    foreach ($listed as $file => $count) // Each listed once.
    {
        assert_same(1, $count, $file . ' must be listed exactly once.');
    }
});

// Test: steps manifest: no undo file is ever a step
test('steps manifest: no undo file is ever a step', function ()
{
    foreach (g2mlStepsTest_manifest()['steps'] as $entry)
    {
        assert_false(strpos($entry['file'], 'migrations_undo') !== false, $entry['file'] . ' is an undo file and must not be listed.');
    }
});

test('steps manifest: the data move runs in the same order as move_old_data.php', function ()
{
    $expected = array_merge(array('dry_run.sql'), g2ml_move_files(), array('verify_old_data_move.sql')); // The program's own order.
    $answer   = g2ml_stepsForMode(g2mlStepsTest_manifest(), 'data-move'); // The list's order.
    $actual   = array();

    // Collect the file names in the order the list gives.
    foreach ($answer['steps'] as $step)
    {
        $actual[] = $step['file'];
    }

    // The list's order must match the program's own order.
    assert_same($expected, $actual);
});

// Test: steps manifest: each mode keeps its kinds in order and respects every "after"
test('steps manifest: each mode keeps its kinds in order and respects every "after"', function ()
{
    $manifest = g2mlStepsTest_manifest();
    $expected = array(
        'fresh'     => array('schema', 'procedure', 'seed'),
        'upgrade'   => array('migration', 'procedure', 'seed'),
        'test-copy' => array('migration', 'procedure', 'seed'),
        'data-move' => array('data-move'),
    );

    foreach ($expected as $mode => $kinds) // Each mode.
    {
        $answer = g2ml_stepsForMode($manifest, $mode);
        assert_true($answer['ok'], $mode);
        assert_true(count($answer['steps']) > 0, $mode . ' should have steps.');
        $lastRank  = -1;
        $positions = array();

        foreach ($answer['steps'] as $index => $step) // Kinds never go backwards.
        {
            $rank = array_search($step['kind'], $kinds, true);
            assert_true($rank !== false, $mode . ' must not hold a ' . $step['kind'] . ' step (' . $step['file'] . ').');

            if ($step['run'] === 1) // A second run sits between the procedures and the seeds on purpose (tested below).
            {
                assert_true($rank >= $lastRank, $mode . ': ' . $step['file'] . ' is out of kind order.');
                $lastRank = (int) $rank;
            }

            if (!isset($positions[$step['file']])) // The first run; a second run comes later on purpose.
            {
                $positions[$step['file']] = $index;
            }

            if ($step['run'] === 1) // The first run has the plain identity.
            {
                assert_same(g2ml_stepsStepID($step['kind'], $step['file']), $step['stepID']);
            }
            else // The second run has its own.
            {
                assert_same(g2ml_stepsSecondRunStepID($step['kind'], $step['file']), $step['stepID']);
            }

            // The step's file must exist on disk.
            assert_true(is_file($step['path']), $step['path'] . ' must exist.');
        }

        foreach ($answer['steps'] as $index => $step) // Every "after" that is in the mode comes first.
        {
            foreach ($step['after'] as $before)
            {
                if (isset($positions[$before]))
                {
                    assert_true($positions[$before] < $index, $mode . ': ' . $before . ' must run before ' . $step['file'] . '.');
                }
            }
        }
    }
});

// Test: steps manifest: a test copy gets only sharedSafe steps, and never an action or the data move
test('steps manifest: a test copy gets only sharedSafe steps, and never an action or the data move', function ()
{
    $manifest = g2mlStepsTest_manifest();
    $testCopy = g2ml_stepsForMode($manifest, 'test-copy');
    $upgrade  = g2ml_stepsForMode($manifest, 'upgrade');
    $shared   = 0;

    // In test-copy mode every step must leave existing data alone, be safe on a shared database and be neither an action, a data move, a procedure nor a schema file.
    foreach ($testCopy['steps'] as $step)
    {
        assert_true($step['sharedSafe'], $step['file'] . ' is not sharedSafe.');
        assert_same('untouched', $step['existingData'], $step['file']);
        assert_false(in_array($step['kind'], array('action', 'data-move', 'procedure', 'schema'), true), $step['file']);
    }

    foreach ($upgrade['steps'] as $step) // The test-copy list is exactly the shared-safe part of the upgrade list.
    {
        if ($step['sharedSafe'] === true)
        {
            $shared = $shared + 1;
        }
    }

    // The number of safe steps counted from the upgrade list must equal the number in the test-copy list.
    assert_same($shared, count($testCopy['steps']));
});

// Test: steps manifest: an action is in no mode
test('steps manifest: an action is in no mode', function ()
{
    $manifest = g2mlStepsTest_manifest();

    // No mode may ever contain an action step.
    foreach (g2ml_stepsModes() as $mode)
    {
        foreach (g2ml_stepsForMode($manifest, $mode)['steps'] as $step)
        {
            assert_false($step['kind'] === 'action', $step['file'] . ' is an action and must never be in a mode (' . $mode . ').');
        }
    }
});

// Test: steps manifest: every step identity is unique and has the ledger's shape
test('steps manifest: every step identity is unique and has the ledger\'s shape', function ()
{
    $seen = array();

    // Every step must have a unique identity of the shape the ledger expects.
    foreach (g2mlStepsTest_manifest()['steps'] as $entry)
    {
        $stepID = g2ml_stepsStepID($entry['kind'], $entry['file']);
        assert_true(preg_match('/^(schema|procedure|seed|migration|data-move|action):[A-Za-z0-9_]+$/', $stepID) === 1, $stepID);
        assert_false(isset($seen[$stepID]), $stepID . ' is used twice.');
        $seen[$stepID] = true;
    }

    // Check the identity of two sample steps by hand.
    assert_same('seed:003_default_settings', g2ml_stepsStepID('seed', 'seeds/003_default_settings.sql'));
    assert_same('data-move:dry_run', g2ml_stepsStepID('data-move', 'dry_run.sql'));
});

// ============================================================================
// 2. THE STATIC SAFETY SCAN ON THE REAL FILES
// ============================================================================

// Test: steps manifest: every file holds exactly the changing or dangerous statements its entry allows
test('steps manifest: every file holds exactly the changing or dangerous statements its entry allows', function ()
{
    $root     = g2ml_stepsSqlRoot();
    $problems = array();

    foreach (g2mlStepsTest_manifest()['steps'] as $entry) // Each step.
    {
        $scan = g2ml_stepsScanFile($root . '/' . $entry['file']);

        // Collect every complaint the scanner has about each step's entry.
        foreach (g2ml_stepsCheckEntryAgainstScan($entry, $scan) as $sentence)
        {
            $problems[] = $sentence;
        }
    }

    // There must be no complaints.
    assert_same(array(), $problems);
});

// Test: steps manifest: a sharedSafe file has no UPDATE, DELETE, REPLACE or value-changing ON DUPLICATE KEY UPDATE
test('steps manifest: a sharedSafe file has no UPDATE, DELETE, REPLACE or value-changing ON DUPLICATE KEY UPDATE', function ()
{
    $root = g2ml_stepsSqlRoot();

    // Look at the steps marked as safe on a shared database, skipping the others.
    foreach (g2mlStepsTest_manifest()['steps'] as $entry)
    {
        if ($entry['sharedSafe'] !== true)
        {
            continue;
        }

        // Read what the file's SQL does.
        $scan = g2ml_stepsScanFile($root . '/' . $entry['file']);

        // A safe step may not update, delete, replace, truncate or drop anything.
        foreach (array('update', 'update_without_where', 'delete', 'delete_without_where', 'replace', 'on_duplicate_update', 'truncate', 'drop_table') as $category)
        {
            assert_false(isset($scan['categories'][$category]), $entry['file'] . ' is sharedSafe but has ' . $category . '.');
        }

        // Nothing in it may be one of the blocking kinds.
        assert_same(array(), g2ml_stepsBlockingCategories($scan), $entry['file']);
    }
});

// Test: steps manifest: a rerunnable file never has a statement that fails on a second run
test('steps manifest: a rerunnable file never has a statement that fails on a second run', function ()
{
    $root = g2ml_stepsSqlRoot();

    // Look at the steps marked as rerunnable, skipping the others.
    foreach (g2mlStepsTest_manifest()['steps'] as $entry)
    {
        if ($entry['rerunnable'] !== true)
        {
            continue;
        }

        // Read what the file's SQL does.
        $scan = g2ml_stepsScanFile($root . '/' . $entry['file']);

        // A rerunnable file may hold no statement that fails on a second run.
        foreach (array_keys(g2ml_stepsNonRepeatableCategories()) as $category)
        {
            assert_false(isset($scan['categories'][$category]), $entry['file'] . ' is rerunnable but has ' . $category . '.');
        }
    }
});

// ============================================================================
// 3. FACTS FROM docs/DEPLOYMENT.md, PINNED
// ============================================================================

// Test: steps manifest: 009, 010 and 019 are not safe to run twice
test('steps manifest: 009, 010 and 019 are not safe to run twice', function ()
{
    $byFile = g2mlStepsTest_byFile();

    // These three migrations must not be rerunnable, must be upgrade only and must not be shared-safe.
    foreach (array('migrations/009_cuercode_qr_integration.sql', 'migrations/010_org_invite_pending_key.sql', 'migrations/019_settings_scope_dedupe.sql') as $file)
    {
        assert_false($byFile[$file]['rerunnable'], $file);
        assert_same('upgrade', $byFile[$file]['when'], $file);
        assert_false($byFile[$file]['sharedSafe'], $file);
    }
});

// Test: steps manifest: 052 is an action, never run automatically (D-064)
test('steps manifest: 052 is an action, never run automatically (D-064)', function ()
{
    $entry = g2mlStepsTest_byFile()['migrations/052_retention_on_at_launch.sql'];
    assert_same('action', $entry['kind']);
    assert_false($entry['rerunnable']);
    assert_false($entry['sharedSafe']);
});

// Test: steps manifest: 000 to 008 and the two checks are the data move, never sharedSafe
test('steps manifest: 000 to 008 and the two checks are the data move, never sharedSafe', function ()
{
    $byFile = g2mlStepsTest_byFile();
    $move   = array_merge(array('dry_run.sql', 'verify_old_data_move.sql'), g2ml_move_files());

    // Each data-move file must be a data move and must not be safe on a shared database.
    foreach ($move as $file)
    {
        assert_same('data-move', $byFile[$file]['kind'], $file);
        assert_false($byFile[$file]['sharedSafe'], $file);
    }

    foreach ($byFile as $file => $entry) // Nothing else is the data move.
    {
        if ($entry['kind'] === 'data-move')
        {
            assert_true(in_array($file, $move, true), $file);
        }
    }
});

// Test: steps manifest: 018 part 2 can never be run, because the reader finds only part 1
test('steps manifest: 018 part 2 can never be run, because the reader finds only part 1', function ()
{
    $read = g2ml_sqlReadFile(g2ml_stepsSqlRoot() . '/migrations/018_deprecate_org_domains.sql');
    assert_true($read['ok']);
    $kinds = array();

    // Read the migration and work out the kind of each statement.
    foreach ($read['statements'] as $sql)
    {
        $kinds[] = g2ml_sqlStatementKind($sql);
    }

    // Only the USE and the single ALTER TABLE may be readable as SQL, and that ALTER TABLE must be the table COMMENT change (the word COMMENT outside any quoted text).
    assert_same(array('USE', 'ALTER TABLE'), $kinds, 'Only USE and the one ALTER TABLE of part 1 may be readable as SQL.');
    assert_true(strpos(g2ml_sqlMaskLiterals($read['statements'][1]), 'COMMENT') !== false);
});

// Test: steps manifest: 103, 107, 117 and 004 replace existing wording and are not rerunnable
test('steps manifest: 103, 107, 117 and 004 replace existing wording and are not rerunnable', function ()
{
    $byFile = g2mlStepsTest_byFile();

    // Each of these seed files replaces wording that is already there, so it must not be rerunnable, must allow the update on duplicate key and must run after the code.
    foreach (array('seeds/103_masked_log_address_words.sql', 'seeds/107_security_record_words.sql', 'seeds/117_policy_storage_words.sql', 'seeds/004_linkspage_templates.sql') as $file)
    {
        assert_false($byFile[$file]['rerunnable'], $file);
        assert_same('changes', $byFile[$file]['existingData'], $file);
        assert_true(in_array('on_duplicate_update', $byFile[$file]['allows'], true), $file);
        assert_same('after-code', $byFile[$file]['phase'], $file);
    }
});

// Test: steps manifest: 003 would reset setting values and is only for a new database
test('steps manifest: 003 would reset setting values and is only for a new database', function ()
{
    $entry = g2mlStepsTest_byFile()['seeds/003_default_settings.sql'];
    $scan  = g2ml_stepsScanFile(g2ml_stepsSqlRoot() . '/seeds/003_default_settings.sql');
    assert_true(in_array('settingvalue', $scan['duplicateUpdateColumns'], true));
    assert_same('fresh', $entry['when']);
    assert_false($entry['rerunnable']);
});

// Test: steps manifest: 056 runs before the code, and the procedures after 044 and 046
test('steps manifest: 056 runs before the code, and the procedures after 044 and 046', function ()
{
    $byFile = g2mlStepsTest_byFile();
    assert_same('before-code', $byFile['migrations/056_terms_acceptance.sql']['phase']);
    assert_true(in_array('migrations/044_shared_g2my_codes.sql', $byFile['procedures/sp_lookupShortURL.sql']['after'], true));
    assert_true(in_array('migrations/046_staff_link_switch.sql', $byFile['procedures/sp_lookupShortURL.sql']['after'], true));
    assert_true(in_array('migrations/020_pricing_engine.sql', $byFile['migrations/021_linkspage_feature_registry.sql']['after'], true));
});

// Test: steps manifest: a fresh install runs no migration and an upgrade runs no schema file
test('steps manifest: a fresh install runs no migration and an upgrade runs no schema file', function ()
{
    $manifest = g2mlStepsTest_manifest();

    // A fresh install must hold no migration.
    foreach (g2ml_stepsForMode($manifest, 'fresh')['steps'] as $step)
    {
        assert_false(strpos($step['file'], 'migrations/') === 0, $step['file']);
    }

    // An upgrade must hold no schema file.
    foreach (g2ml_stepsForMode($manifest, 'upgrade')['steps'] as $step)
    {
        assert_false(strpos($step['file'], 'schema/') === 0, $step['file']);
    }
});

// ============================================================================
// 4. THE LOADER AND THE SCANNER ON INVENTED INPUTS
// ============================================================================

// Test: steps scan: INSERT IGNORE and a self-assigning ON DUPLICATE KEY UPDATE change nothing
test('steps scan: INSERT IGNORE and a self-assigning ON DUPLICATE KEY UPDATE change nothing', function ()
{
    $scan = g2mlStepsTest_scanText("INSERT IGNORE INTO `t` (`a`) VALUES ('x');\nINSERT INTO `t` (`a`, `b`) VALUES (1, 2) ON DUPLICATE KEY UPDATE `b` = `t`.`b`;\n");
    assert_true($scan['ok']);
    assert_same(array(), g2ml_stepsFoundChangeCategories($scan));
    assert_same('untouched', g2ml_stepsExistingDataFromScan($scan));
});

// Test: steps scan: ON DUPLICATE KEY UPDATE that sets a value is found, with its column
test('steps scan: ON DUPLICATE KEY UPDATE that sets a value is found, with its column', function ()
{
    $scan = g2mlStepsTest_scanText("INSERT INTO `tblSettings` (`settingID`, `settingDescription`) VALUES ('a', 'b, c = d') ON DUPLICATE KEY UPDATE `settingDescription` = VALUES(`settingDescription`), `x` = `x`;\n");
    assert_same(array('on_duplicate_update'), g2ml_stepsFoundChangeCategories($scan));
    assert_same(array('settingdescription'), $scan['duplicateUpdateColumns']);
    assert_same('changes', g2ml_stepsExistingDataFromScan($scan));
});

// Test: steps scan: UPDATE, DELETE and a plain INSERT are found; words in strings and comments are not
test('steps scan: UPDATE, DELETE and a plain INSERT are found; words in strings and comments are not', function ()
{
    $scan = g2mlStepsTest_scanText("-- DELETE FROM t;\nINSERT INTO `t` (`a`) VALUES ('UPDATE t SET a = 1');\nUPDATE `t` SET `a` = 1 WHERE `b` = 2;\nDELETE FROM `t` WHERE `a` = 3;\n");
    assert_same(array('delete', 'update'), g2ml_stepsFoundChangeCategories($scan));
    assert_true(isset($scan['categories']['insert_plain']));
    assert_same('removes', g2ml_stepsExistingDataFromScan($scan));
});

// Test: steps scan: unguarded CREATE TABLE and ALTER TABLE ADD are found as not repeatable
test('steps scan: unguarded CREATE TABLE and ALTER TABLE ADD are found as not repeatable', function ()
{
    $scan = g2mlStepsTest_scanText("CREATE TABLE `t` (`a` INT);\nCREATE TABLE IF NOT EXISTS `u` (`a` INT);\nALTER TABLE `t` ADD COLUMN `b` VARCHAR(10) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL;\n");
    assert_same(1, $scan['categories']['create_table_unguarded']);
    assert_same(1, $scan['categories']['add_unguarded']);
    assert_false(isset($scan['categories']['alter_change']), 'A collation inside a new column is part of the ADD, not a change.');
});

// Test: steps scan: ALTER TABLE DROP of a column removes data; of an index only removes the index
test('steps scan: ALTER TABLE DROP of a column removes data; of an index only removes the index', function ()
{
    $column = g2mlStepsTest_scanText("ALTER TABLE `t` DROP COLUMN `a`;\n");
    $index  = g2mlStepsTest_scanText("ALTER TABLE `t` DROP INDEX `i`;\n");
    assert_true(isset($column['categories']['alter_drop_column']));
    assert_same('removes', g2ml_stepsExistingDataFromScan($column));
    assert_true(isset($index['categories']['alter_drop_other']));
    assert_same('untouched', g2ml_stepsExistingDataFromScan($index));
});

// Test: steps scan: a guarded helper procedure that adds a column and drops itself changes nothing
test('steps scan: a guarded helper procedure that adds a column and drops itself changes nothing', function ()
{
    $sql = "DELIMITER //\nDROP PROCEDURE IF EXISTS `sp_helper`//\nCREATE PROCEDURE `sp_helper`()\nBEGIN\n    DECLARE v INT DEFAULT 0;\n    SELECT COUNT(*) INTO v FROM information_schema.COLUMNS WHERE TABLE_NAME = 't';\n    IF v = 0 THEN\n        ALTER TABLE `t` ADD COLUMN `c` INT DEFAULT NULL;\n    END IF;\nEND//\nDELIMITER ;\nCALL `sp_helper`();\nDROP PROCEDURE IF EXISTS `sp_helper`;\n";
    $scan = g2mlStepsTest_scanText($sql);
    assert_same(array('sp_helper'), $scan['routines']['helpers']);
    assert_same(array(), $scan['routines']['created']);
    assert_same(array(), g2ml_stepsBlockingCategories($scan));
    assert_false(isset($scan['categories']['add_unguarded']));
});

// Test: steps scan: an UPDATE inside a helper procedure body is still found
test('steps scan: an UPDATE inside a helper procedure body is still found', function ()
{
    $sql = "DELIMITER //\nCREATE PROCEDURE `sp_helper`()\nBEGIN\n    UPDATE `t` SET `a` = 1 WHERE `b` = 2;\nEND//\nDELIMITER ;\nCALL `sp_helper`();\nDROP PROCEDURE `sp_helper`;\n";
    $scan = g2mlStepsTest_scanText($sql);
    assert_true(in_array('update', g2ml_stepsFoundChangeCategories($scan), true));
});

// Test: steps scan: a procedure left in place is a replacement, or unguarded without a DROP first
test('steps scan: a procedure left in place is a replacement, or unguarded without a DROP first', function ()
{
    $replaced = g2mlStepsTest_scanText("DELIMITER //\nDROP PROCEDURE IF EXISTS `sp_kept`//\nCREATE PROCEDURE `sp_kept`()\nBEGIN\n    SELECT 1;\nEND//\nDELIMITER ;\n");
    $bare     = g2mlStepsTest_scanText("DELIMITER //\nCREATE PROCEDURE `sp_kept`()\nBEGIN\n    SELECT 1;\nEND//\nDELIMITER ;\n");
    $foreign  = g2mlStepsTest_scanText("DROP PROCEDURE IF EXISTS `sp_somebody_elses`;\n");
    assert_same(1, $replaced['categories']['replace_routine']);
    assert_same(array('sp_kept'), $replaced['routines']['created']);
    assert_same(1, $bare['categories']['create_routine_unguarded']);
    assert_same(1, $foreign['categories']['drop_routine']);
});

// Test: steps scan: a statement written in quotes for PREPARE is read too
test('steps scan: a statement written in quotes for PREPARE is read too', function ()
{
    $scan = g2mlStepsTest_scanText("SET @s = IF(1 = 1, 'DELETE FROM `t` WHERE `a` = ''x''', 'DO 0');\nPREPARE st FROM @s;\nEXECUTE st;\nDEALLOCATE PREPARE st;\n");
    assert_true(in_array('dynamic_sql', g2ml_stepsFoundChangeCategories($scan), true));
    assert_true(in_array('delete', g2ml_stepsFoundChangeCategories($scan), true));
});

// Test: steps scan: an unknown statement is reported, not ignored
test('steps scan: an unknown statement is reported, not ignored', function ()
{
    $scan = g2mlStepsTest_scanText("LOCK TABLES `t` WRITE;\n");
    assert_true(in_array('unknown_statement', g2ml_stepsFoundChangeCategories($scan), true));
});

// Test: steps scan: an unreadable file is reported
test('steps scan: an unreadable file is reported', function ()
{
    $scan = g2mlStepsTest_scanText("SELECT 'never closed;\n");
    assert_false($scan['ok']);
    assert_true($scan['error'] !== '');
    assert_false(g2ml_stepsScanFile('/no/such/file.sql')['ok']);
});

// Test: steps check: a kind from W1 that this file does not know must still be allowed by name
test('steps check: a kind from W1 that this file does not know must still be allowed by name', function ()
{
    $scan  = array('ok' => true, 'error' => '', 'categories' => array('brand_new_kind' => 1), 'scanKinds' => array('brand_new_kind' => 'Something new.'), 'duplicateUpdateColumns' => array(), 'routines' => array('created' => array(), 'helpers' => array(), 'dropped' => array()));
    $entry = g2mlStepsTest_entry('seeds/001_a.sql', 'seed');
    $none  = g2ml_stepsCheckEntryAgainstScan($entry, $scan);
    assert_true(count($none) > 0, 'An unlisted new kind must fail.');
    assert_contains('brand_new_kind', implode(' ', $none));
    assert_contains('Something new.', implode(' ', $none));

    // Allow the new kind and give it a reason, and the entry must then pass.
    $entry['allows']            = array('brand_new_kind');
    $entry['allowsBecause']     = 'brand_new_kind: invented.';
    $entry['rerunnableBecause'] = 'Invented.';
    assert_same(array(), g2ml_stepsCheckEntryAgainstScan($entry, $scan));
});

// Test: steps check: W1's drop of a helper procedure does not block sharedSafe, but a drop of a kept one does
test('steps check: W1\'s drop of a helper procedure does not block sharedSafe, but a drop of a kept one does', function ()
{
    $helper = array('ok' => true, 'error' => '', 'categories' => array('drop_procedure' => 2), 'scanKinds' => array('drop_procedure' => 'Drops a procedure.'), 'duplicateUpdateColumns' => array(), 'routines' => array('created' => array(), 'helpers' => array('sp_h'), 'dropped' => array()));
    $kept   = $helper;
    $kept['routines']['created'] = array('sp_kept');

    // Dropping a procedure that is only a helper must pass, but dropping one that is kept must fail.
    $entry = g2mlStepsTest_entry('migrations/011_a.sql', 'migration', array('sharedSafe' => true, 'allows' => array('drop_procedure'), 'allowsBecause' => 'drop_procedure: its own helper.'));
    assert_same(array(), g2ml_stepsCheckEntryAgainstScan($entry, $helper));
    assert_true(count(g2ml_stepsCheckEntryAgainstScan($entry, $kept)) > 0);
});

// Test: steps check: wrong claims are caught
test('steps check: wrong claims are caught', function ()
{
    $scan = g2mlStepsTest_scanText("UPDATE `t` SET `a` = 1 WHERE `b` = 2;\nALTER TABLE `t` ADD COLUMN `c` INT;\n");

    // sharedSafe with an UPDATE, rerunnable with an unguarded ADD, no reason, wrong existingData, table t not in "touches".
    $entry  = g2mlStepsTest_entry('migrations/011_a.sql', 'migration', array('sharedSafe' => true, 'allows' => array('update'), 'allowsBecause' => 'update: x.'));
    $joined = implode(' | ', g2ml_stepsCheckEntryAgainstScan($entry, $scan));
    assert_contains('sharedSafe', $joined);
    assert_contains('add_unguarded', $joined);
    assert_contains('rerunnableBecause', $joined);
    assert_contains('existingData', $joined);
    assert_contains('writes to t, which its entry does not list in "touches"', $joined);

    // A stale allowance.
    $entry  = g2mlStepsTest_entry('migrations/011_a.sql', 'migration', array('rerunnable' => false, 'existingData' => 'changes', 'allows' => array('update', 'delete'), 'allowsBecause' => 'x.', 'touches' => array('t')));
    assert_contains('take it out', implode(' | ', g2ml_stepsCheckEntryAgainstScan($entry, $scan)));

    // Consistent ("touches" may spell the name with other capitals).
    $entry = g2mlStepsTest_entry('migrations/011_a.sql', 'migration', array('rerunnable' => false, 'existingData' => 'changes', 'allows' => array('update'), 'allowsBecause' => 'update: x.', 'touches' => array('T')));
    assert_same(array(), g2ml_stepsCheckEntryAgainstScan($entry, $scan));
});

// Test: steps probes: the "constraint" check names a table and a rule, and nothing else (#447)
test('steps probes: the "constraint" check names a table and a rule, and nothing else', function ()
{
    $sound = array(array('check' => 'constraint', 'table' => 'tblShortURLs', 'name' => 'CK_url_erased_empty')); // As migration 064 uses it.

    assert_same(array(), g2ml_stepsProbeProblems($sound, 'x')); // No complaint.
    assert_contains('has no "name"', implode(' ', g2ml_stepsProbeProblems(array(array('check' => 'constraint', 'table' => 'tblA')), 'x'))); // The rule must be named.
    assert_contains('has no "table"', implode(' ', g2ml_stepsProbeProblems(array(array('check' => 'constraint', 'name' => 'CK_a')), 'x'))); // And its table.
    assert_contains('unknown field "column"', implode(' ', g2ml_stepsProbeProblems(array(array('check' => 'constraint', 'table' => 'tblA', 'name' => 'CK_a', 'column' => 'b')), 'x'))); // No other field.
    assert_true(count(g2ml_stepsProbeProblems(array(array('check' => 'constraint', 'table' => 'tblA', 'name' => "CK'; DROP")), 'x')) > 0, 'a name of another shape was let through'); // Plain names only.
});

// Test: steps validate: an invented sound list passes, and the modes order it
test('steps validate: an invented sound list passes, and the modes order it', function ()
{
    $files = array('schema/010_a.sql', 'procedures/sp_a.sql', 'seeds/001_a.sql', 'seeds/002_b.sql', 'migrations/011_a.sql', 'migrations/052_x.sql', 'migrations/000_move.sql', 'dry_run.sql', 'migrations_undo/011_a.sql');
    $root  = g2mlStepsTest_tree($files);

    // Build an invented list of steps and the files they stand for.
    $manifest = array('manifestVersion' => 1, 'steps' => array(
        g2mlStepsTest_entry('schema/010_a.sql', 'schema', array('sharedSafe' => true)),
        g2mlStepsTest_entry('procedures/sp_a.sql', 'procedure', array('after' => array('migrations/011_a.sql'))),
        g2mlStepsTest_entry('seeds/001_a.sql', 'seed', array('sharedSafe' => true)),
        g2mlStepsTest_entry('seeds/002_b.sql', 'seed', array('when' => 'fresh')),
        g2mlStepsTest_entry('migrations/011_a.sql', 'migration', array('sharedSafe' => true)),
        g2mlStepsTest_entry('migrations/052_x.sql', 'action'),
        g2mlStepsTest_entry('dry_run.sql', 'data-move'),
        g2mlStepsTest_entry('migrations/000_move.sql', 'data-move', array('after' => array('dry_run.sql'))),
    ));

    // The invented list must pass every check.
    assert_same(array(), g2ml_stepsValidate($manifest, $root));

    // Collect the file names each mode gives.
    $fresh = array();
    $up    = array();
    $test  = array();

    // Collect the fresh install's files.
    foreach (g2ml_stepsForMode($manifest, 'fresh', $root)['steps'] as $step)
    {
        $fresh[] = $step['file'];
    }

    // Collect the upgrade's files.
    foreach (g2ml_stepsForMode($manifest, 'upgrade', $root)['steps'] as $step)
    {
        $up[] = $step['file'];
    }

    // Collect the test copy's files.
    foreach (g2ml_stepsForMode($manifest, 'test-copy', $root)['steps'] as $step)
    {
        $test[] = $step['file'];
    }

    // Each mode must give exactly the expected files, and an unknown mode must be refused.
    assert_same(array('schema/010_a.sql', 'procedures/sp_a.sql', 'seeds/001_a.sql', 'seeds/002_b.sql'), $fresh);
    assert_same(array('migrations/011_a.sql', 'procedures/sp_a.sql', 'seeds/001_a.sql'), $up);
    assert_same(array('migrations/011_a.sql', 'seeds/001_a.sql'), $test);
    assert_false(g2ml_stepsForMode($manifest, 'sideways', $root)['ok']);

    // Remove the invented files.
    g2mlStepsTest_removeTree($root);
});

// Test: steps validate: missing, repeated, absent and misplaced files are caught
test('steps validate: missing, repeated, absent and misplaced files are caught', function ()
{
    $root = g2mlStepsTest_tree(array('seeds/001_a.sql', 'seeds/002_b.sql', 'migrations/011_a.sql'));
    $good = g2mlStepsTest_entry('seeds/001_a.sql', 'seed');

    // seeds/002_b.sql and migrations/011_a.sql not listed; 001 listed twice; a file that does not exist.
    $manifest = array('manifestVersion' => 1, 'steps' => array($good, $good, g2mlStepsTest_entry('seeds/009_gone.sql', 'seed')));
    $joined   = implode(' | ', g2ml_stepsValidate($manifest, $root));
    assert_contains('seeds/002_b.sql is not in the list', $joined);
    assert_contains('migrations/011_a.sql is not in the list', $joined);
    assert_contains('more than once', $joined);
    assert_contains('does not exist', $joined);

    // Wrong order within a group, and a migration placed before a seed.
    $manifest = array('manifestVersion' => 1, 'steps' => array(
        g2mlStepsTest_entry('migrations/011_a.sql', 'migration'),
        g2mlStepsTest_entry('seeds/002_b.sql', 'seed'),
        g2mlStepsTest_entry('seeds/001_a.sql', 'seed'),
    ));
    $joined = implode(' | ', g2ml_stepsValidate($manifest, $root));
    assert_contains('wrong group', $joined);
    assert_contains('out of file-name order', $joined);

    // An "after" that would run later in a mode.
    $manifest = array('manifestVersion' => 1, 'steps' => array(
        g2mlStepsTest_entry('seeds/001_a.sql', 'seed', array('after' => array('seeds/002_b.sql'))),
        g2mlStepsTest_entry('seeds/002_b.sql', 'seed'),
        g2mlStepsTest_entry('migrations/011_a.sql', 'migration'),
    ));
    assert_contains('which it needs first', implode(' | ', g2ml_stepsValidate($manifest, $root)));

    // Remove the invented files.
    g2mlStepsTest_removeTree($root);
});

// Test: steps validate: bad field values are caught
test('steps validate: bad field values are caught', function ()
{
    $root  = g2mlStepsTest_tree(array('procedures/sp_a.sql', 'migrations/011_a.sql', 'schema/010_a.sql'));
    $cases = array(
        array(g2mlStepsTest_entry('procedures/sp_a.sql', 'procedure', array('sharedSafe' => true)), 'cannot be sharedSafe'),
        array(g2mlStepsTest_entry('procedures/sp_a.sql', 'seed'), 'kind its folder cannot hold'),
        array(g2mlStepsTest_entry('procedures/sp_a.sql', 'procedure', array('allows' => array('update'))), 'allowsBecause'),
        array(g2mlStepsTest_entry('procedures/sp_a.sql', 'procedure', array('allowsBecause' => 'x')), 'allows nothing'),
        array(g2mlStepsTest_entry('procedures/sp_a.sql', 'procedure', array('rerunnable' => false, 'rerunnableBecause' => 'x')), 'marked not rerunnable'),
        array(g2mlStepsTest_entry('procedures/sp_a.sql', 'procedure', array('phase' => 'later')), 'phase'),
        array(g2mlStepsTest_entry('procedures/sp_a.sql', 'procedure', array('note' => ' ')), 'note'),
        array(g2mlStepsTest_entry('procedures/sp_a.sql', 'procedure', array('existingData' => 'changes', 'sharedSafe' => false, 'kind' => 'procedure', 'when' => 'sometimes')), '"when"'),
        array(g2mlStepsTest_entry('migrations/011_a.sql', 'migration', array('when' => 'both')), 'only for an existing database'),
        array(g2mlStepsTest_entry('schema/010_a.sql', 'schema', array('when' => 'upgrade')), 'only for a new database'),
    );

    foreach ($cases as $case) // Each broken entry on its own, beside sound entries for the other files.
    {
        $steps = array();

        // Build the list of three sound entries, swapping in the broken one for its own file.
        foreach (array('schema/010_a.sql' => 'schema', 'procedures/sp_a.sql' => 'procedure', 'migrations/011_a.sql' => 'migration') as $file => $kind)
        {
            if ($case[0]['file'] === $file)
            {
                $steps[] = $case[0];
            }
            else
            {
                $steps[] = g2mlStepsTest_entry($file, $kind);
            }
        }

        // Check the list, and the complaint must be the one expected for this broken entry.
        $joined = implode(' | ', g2ml_stepsValidate(array('manifestVersion' => 1, 'steps' => $steps), $root));
        assert_contains($case[1], $joined);
    }

    // An entry that lacks a field and has an extra one must be reported for both, and a list with no version number must be reported too.
    $missing = g2mlStepsTest_entry('procedures/sp_a.sql', 'procedure');
    unset($missing['phase']);
    $missing['extra'] = 1;
    $joined = implode(' | ', g2ml_stepsValidate(array('manifestVersion' => 1, 'steps' => array($missing)), $root));
    assert_contains('has no "phase"', $joined);
    assert_contains('unknown field "extra"', $joined);
    assert_contains('manifestVersion', implode(' | ', g2ml_stepsValidate(array('steps' => array()), $root)));

    // Remove the invented files.
    g2mlStepsTest_removeTree($root);
});

// Test: steps load: a missing or broken list file gives a plain sentence, never an exception
test('steps load: a missing or broken list file gives a plain sentence, never an exception', function ()
{
    $missing = g2ml_stepsLoad('/no/such/steps.json');
    assert_false($missing['ok']);
    assert_contains('could not be read', $missing['errors'][0]);

    // A file that is not valid JSON must be reported as such.
    $path = tempnam(sys_get_temp_dir(), 'g2ml_steps_');
    file_put_contents((string) $path, '{not json');
    $broken = g2ml_stepsLoad((string) $path);
    unlink((string) $path);
    assert_false($broken['ok']);
    assert_contains('not valid JSON', $broken['errors'][0]);
});

// ============================================================================
// 5. PROBES, TOUCHES, AUTOMATIC STEPS AND THE SECOND RUN OF 044 (review of W2)
// ============================================================================

/**
 * The facts pinned in the list, each with the reason it must not change. Each
 * item: file, field, the value it must have, and the reason. The field
 * 'afterHas' means "this file is in the entry's after list".
 *
 * @return array<int, array{0: string, 1: string, 2: mixed, 3: string}>
 */
function g2mlStepsTest_pins(): array
{
    return array(
        array('migrations/013_short_domain_verification.sql', 'rerunnable', false, '013 must never be rerunnable: a second run would mark active short domains that are pending or failed as verified, without the DNS proof.'),
        array('migrations/016_linkspage_custom_html.sql', 'rerunnable', false, '016 must never be rerunnable: a second run would switch custom HTML back on for the premium and enterprise plans after somebody switched it off.'),
        array('migrations/049_statistics_window_plan_rows.sql', 'sharedSafe', false, '049 must never be sharedSafe: the live site reads plan rows at once, so a test copy adding them would change what live customers get.'),
        array('migrations/049_statistics_window_plan_rows.sql', 'automaticallyApplicable', false, '049 must never apply itself: its plan rows change what live customers get as soon as they exist.'),
        array('seeds/098_old_record_periods.sql', 'sharedSafe', false, '098 must never be sharedSafe: its settings start deletions on the shared live database that cannot be undone.'),
        array('seeds/098_old_record_periods.sql', 'automaticallyApplicable', false, '098 must never apply itself: its settings start deletions that cannot be undone.'),
        array('seeds/099_contact_messages.sql', 'sharedSafe', false, '099 must never be sharedSafe: its setting starts the deletion of contact messages on the shared live database.'),
        array('seeds/099_contact_messages.sql', 'automaticallyApplicable', false, '099 must never apply itself: its setting starts the deletion of contact messages.'),
        array('seeds/104_checking_page_countdown.sql', 'phase', 'after-code', '104 must run after the code: its countdown words describe the Stop button the new code adds (D-074).'),
        array('migrations/044_shared_g2my_codes.sql', 'phase', 'before-code', '044 must first run before the code: the new code writes tblShortURLs.sharedShortCode, so the column must be there first.'),
        array('migrations/044_shared_g2my_codes.sql', 'rerunAfterCode', true, '044 must run again after the code and the procedures: a link the old code made in between answers "not found" on g2my.link until it does (DEPLOYMENT.md).'),
        array('migrations/044_shared_g2my_codes.sql', 'needsMaintenance', true, '044 needs link-making paused from its first run until the new code is in place, for the same reason.'),
        array('migrations/052_retention_on_at_launch.sql', 'kind', 'action', '052 is a launch action (D-064): a person starts it, never the wizard.'),
        array('migrations/001_migrate_organisations.sql', 'afterHas', 'migrations/013_short_domain_verification.sql', 'Data move 001 writes tblOrgShortDomains.verificationStatus, which migration 013 adds.'),
        array('migrations/004_migrate_shorturls.sql', 'afterHas', 'migrations/044_shared_g2my_codes.sql', 'Data move 004 fills tblShortURLs.sharedShortCode, which migration 044 adds.'),
        array('migrations/004_migrate_shorturls.sql', 'afterHas', 'migrations/013_short_domain_verification.sql', 'Data move 004 reads tblOrgShortDomains.verificationStatus, which migration 013 adds.'),
        array('migrations/004_migrate_shorturls.sql', 'afterHas', 'migrations/009_cuercode_qr_integration.sql', 'Data move 004 writes tblShortURLs.createdVia, which migration 009 adds.'),
        array('migrations/006_migrate_settings.sql', 'afterHas', 'migrations/019_settings_scope_dedupe.sql', 'Data move 006 matches settings on tblSettings.settingScopeRefKey, which migration 019 adds.'),
    );
}

/**
 * The pinned facts that do not hold in a list, as their reasons. Also checks
 * that 044 is the only step that runs again or needs a pause, so a new one
 * is a decision somebody makes on purpose.
 *
 * @param  array<string, mixed> $manifest A decoded list.
 * @return array<int, string>
 */
function g2mlStepsTest_pinProblems(array $manifest): array
{
    $byFile   = array(); // File => entry.
    $problems = array(); // Reasons broken.

    // Index the entries by file name.
    foreach ($manifest['steps'] as $entry)
    {
        $byFile[$entry['file']] = $entry;
    }

    foreach (g2mlStepsTest_pins() as $pin)
    {
        if (!isset($byFile[$pin[0]])) // The file has gone from the list.
        {
            $problems[] = $pin[0] . ' is missing. ' . $pin[3];
            continue;
        }

        if ($pin[1] === 'afterHas') // A file that must come first.
        {
            if (!in_array($pin[2], $byFile[$pin[0]]['after'], true))
            {
                $problems[] = $pin[3];
            }

            // Move on to the next pin.
            continue;
        }

        if ($byFile[$pin[0]][$pin[1]] !== $pin[2]) // The value has changed.
        {
            $problems[] = $pin[3];
        }
    }

    foreach ($byFile as $file => $entry) // Only 044 runs again or needs a pause.
    {
        if ($file !== 'migrations/044_shared_g2my_codes.sql' && ($entry['rerunAfterCode'] === true || $entry['needsMaintenance'] === true))
        {
            $problems[] = $file . ' is marked to run again after the code or to need a pause; only 044 is, and a new one needs a reason pinned here.';
        }
    }

    return $problems;
}

/**
 * Every problem the checks find in a list: the validator, the scan comparison
 * for the entries named, and the pinned facts.
 *
 * @param  array<string, mixed> $manifest A decoded list.
 * @param  array<int, string>   $files    The files whose entries to compare with their scan.
 * @return array<int, string>
 */
function g2mlStepsTest_allProblems(array $manifest, array $files): array
{
    $problems = g2ml_stepsValidate($manifest, g2ml_stepsSqlRoot()); // The validator.

    foreach ($manifest['steps'] as $entry) // The scan, for the entries named.
    {
        if (in_array($entry['file'], $files, true))
        {
            foreach (g2ml_stepsCheckEntryAgainstScan($entry, g2ml_stepsScanFile(g2ml_stepsSqlRoot() . '/' . $entry['file'])) as $sentence)
            {
                $problems[] = $sentence;
            }
        }
    }

    foreach (g2mlStepsTest_pinProblems($manifest) as $sentence) // The pins.
    {
        $problems[] = $sentence;
    }

    return $problems;
}

/**
 * Check the pins for some files only, so each group has a test of its own.
 *
 * @param  array<int, string> $files The files.
 * @return void
 */
function g2mlStepsTest_assertPins(array $files): void
{
    $byFile = g2mlStepsTest_byFile();

    // Look at each pinned fact for the files asked about.
    foreach (g2mlStepsTest_pins() as $pin)
    {
        if (!in_array($pin[0], $files, true))
        {
            continue;
        }

        // The pinned file must be in the list.
        assert_true(isset($byFile[$pin[0]]), $pin[0] . ' is missing. ' . $pin[3]);

        // Either the pinned file must come after the named file, or the pinned field must hold the pinned value.
        if ($pin[1] === 'afterHas')
        {
            assert_true(in_array($pin[2], $byFile[$pin[0]]['after'], true), $pin[3]);
        }
        else
        {
            assert_same($pin[2], $byFile[$pin[0]][$pin[1]], $pin[3]);
        }
    }
}

// Test: steps pins: 013 and 016 are never rerunnable
test('steps pins: 013 and 016 are never rerunnable', function ()
{
    g2mlStepsTest_assertPins(array('migrations/013_short_domain_verification.sql', 'migrations/016_linkspage_custom_html.sql'));
});

// Test: steps pins: 049, 098 and 099 are never sharedSafe and never apply themselves
test('steps pins: 049, 098 and 099 are never sharedSafe and never apply themselves', function ()
{
    g2mlStepsTest_assertPins(array('migrations/049_statistics_window_plan_rows.sql', 'seeds/098_old_record_periods.sql', 'seeds/099_contact_messages.sql'));
});

// Test: steps pins: 104 runs after the code, 044 first before it, then again after it with link-making paused
test('steps pins: 104 runs after the code, 044 first before it, then again after it with link-making paused', function ()
{
    g2mlStepsTest_assertPins(array('seeds/104_checking_page_countdown.sql', 'migrations/044_shared_g2my_codes.sql'));
});

// Test: steps pins: the data move comes after the migrations whose columns it uses
test('steps pins: the data move comes after the migrations whose columns it uses', function ()
{
    g2mlStepsTest_assertPins(array('migrations/001_migrate_organisations.sql', 'migrations/004_migrate_shorturls.sql', 'migrations/006_migrate_settings.sql'));
});

// Test: steps pins: every pinned fact holds, and only 044 runs again or needs a pause
test('steps pins: every pinned fact holds, and only 044 runs again or needs a pause', function ()
{
    assert_same(array(), g2mlStepsTest_pinProblems(g2mlStepsTest_manifest()));
});

// Test: steps mutation: flipping any pinned fact in a copy of the list is caught
test('steps mutation: flipping any pinned fact in a copy of the list is caught', function ()
{
    $real = g2mlStepsTest_manifest();

    foreach (g2mlStepsTest_pins() as $pin) // Each pin, broken on its own.
    {
        $copy = $real; // Arrays are copied by value: the real list is untouched.

        // Break each pin in turn on a copy of the list.
        foreach ($copy['steps'] as $index => $entry)
        {
            if ($entry['file'] !== $pin[0])
            {
                continue;
            }

            if ($pin[1] === 'afterHas') // Take the needed file out of "after".
            {
                $copy['steps'][$index]['after'] = array_values(array_diff($entry['after'], array($pin[2])));
            }
            elseif (is_bool($pin[2])) // Flip true and false.
            {
                $copy['steps'][$index][$pin[1]] = !$pin[2];
            }
            elseif ($pin[1] === 'kind') // Turn the action into a migration.
            {
                $copy['steps'][$index]['kind'] = 'migration';
            }
            else // Move the phase to "any".
            {
                $copy['steps'][$index][$pin[1]] = 'any';
            }
        }

        // Breaking the pin must be noticed.
        assert_true(count(g2mlStepsTest_allProblems($copy, array($pin[0]))) > 0, 'Breaking this pin went unnoticed: ' . $pin[3]);
    }
});

// Test: steps mutation: dropping a needed probe, a table from "touches", or claiming a step applies itself is caught
test('steps mutation: dropping a needed probe, a table from "touches", or claiming a step applies itself is caught', function ()
{
    $real = g2mlStepsTest_manifest();
    $cases = array(
        array('migrations/009_cuercode_qr_integration.sql', 'probe', null),
        array('seeds/103_masked_log_address_words.sql', 'probe', null),
        array('migrations/019_settings_scope_dedupe.sql', 'probe', null),
        array('migrations/044_shared_g2my_codes.sql', 'touches', array()),
        array('migrations/047_deletion_org_choice.sql', 'touches', array('tblDataDeletionRequests')),
        array('seeds/102_timed_jobs_problem_notice.sql', 'automaticallyApplicable', true),
        array('migrations/043_form_attempts.sql', 'sharedSafe', false),
        array('migrations/009_cuercode_qr_integration.sql', 'sharedSafe', true),
    );

    // Change one field of one entry in a copy of the list for each case.
    foreach ($cases as $case)
    {
        $copy = $real;

        // Make the change on the matching entry.
        foreach ($copy['steps'] as $index => $entry)
        {
            if ($entry['file'] === $case[0])
            {
                $copy['steps'][$index][$case[1]] = $case[2];
            }
        }

        if ($case[0] === 'migrations/043_form_attempts.sql') // Not sharedSafe is allowed on its own, so make it apply itself as well.
        {
            foreach ($copy['steps'] as $index => $entry)
            {
                if ($entry['file'] === $case[0])
                {
                    $copy['steps'][$index]['automaticallyApplicable'] = true;
                }
            }
        }

        // The change must be noticed.
        assert_true(count(g2mlStepsTest_allProblems($copy, array($case[0]))) > 0, $case[0] . ': changing "' . $case[1] . '" went unnoticed.');
    }
});

// Test: steps probes: every step that is not safe to repeat, or that changes or removes existing data, has a probe
test('steps probes: every step that is not safe to repeat, or that changes or removes existing data, has a probe', function ()
{
    foreach (g2mlStepsTest_manifest()['steps'] as $entry)
    {
        if ($entry['rerunnable'] === false || $entry['existingData'] !== 'untouched')
        {
            assert_true($entry['probe'] !== null, $entry['file'] . ' is not safe to repeat or changes existing data, so the wizard must be able to tell whether it has run.');
        }

        // A step that has no probe must say why.
        if ($entry['probe'] === null)
        {
            assert_true(trim($entry['probeBecause']) !== '', $entry['file'] . ' has no probe and must say why.');
        }
    }
});

// Test: steps probes: every name and value a probe looks for is written in its own file
test('steps probes: every name and value a probe looks for is written in its own file', function ()
{
    $root = g2ml_stepsSqlRoot();

    // Look at each step that has a probe.
    foreach (g2mlStepsTest_manifest()['steps'] as $entry)
    {
        if ($entry['probe'] === null)
        {
            continue;
        }

        $text = (string) file_get_contents($root . '/' . $entry['file']); // The file as written.

        foreach ($entry['probe'] as $check)
        {
            foreach (array('table', 'column', 'index', 'name') as $field) // Names: anywhere, any capitals.
            {
                if (isset($check[$field]))
                {
                    assert_true(stripos($text, $check[$field]) !== false, $entry['file'] . ': the probe names ' . $check[$field] . ', which the file never mentions.');
                }
            }

            foreach (array('key', 'locale') as $field) // Keys: as quoted text.
            {
                if (isset($check[$field]))
                {
                    assert_true(strpos($text, "'" . $check[$field] . "'") !== false, $entry['file'] . ': the probe looks for ' . $check[$field] . ', which the file never writes.');
                }
            }

            if ($check['check'] === 'rowValue' || $check['check'] === 'noRow') // Each column named, each text value written.
            {
                foreach ($check['where'] as $column => $value)
                {
                    assert_true(stripos($text, (string) $column) !== false, $entry['file'] . ': the probe names the column ' . $column . ', which the file never mentions.');

                    // Each column and each text value the probe names must be written in the file.
                    if (is_string($value))
                    {
                        assert_true(strpos($text, "'" . str_replace("'", "''", $value) . "'") !== false, $entry['file'] . ': the probe looks for a value the file never writes: ' . substr($value, 0, 60));
                    }
                }
            }
        }
    }
});

// Test: steps probes: every table in "touches" is written in its own file
test('steps probes: every table in "touches" is written in its own file', function ()
{
    $root = g2ml_stepsSqlRoot();

    // Read each file as written.
    foreach (g2mlStepsTest_manifest()['steps'] as $entry)
    {
        $text = (string) file_get_contents($root . '/' . $entry['file']);

        // Each table listed must be written in the file.
        foreach ($entry['touches'] as $table)
        {
            assert_true(stripos($text, $table) !== false, $entry['file'] . ' lists ' . $table . ' in "touches" but never mentions it.');
        }
    }
});

// Test: steps validate: a probe may use only the fixed read-only checks, with plain names
test('steps validate: a probe may use only the fixed read-only checks, with plain names', function ()
{
    $good = array(
        array('check' => 'table', 'table' => 'tblA'),
        array('check' => 'column', 'table' => 'tblA', 'column' => 'colB'),
        array('check' => 'index', 'table' => 'tblA', 'index' => 'UQ_a_b'),
        array('check' => 'procedure', 'name' => 'sp_lookupShortURL'),
        array('check' => 'setting', 'key' => 'auth.test_signin.alpha'),
        array('check' => 'wording', 'locale' => 'en-GB', 'key' => 'errorpage.500_title'),
        array('check' => 'rowValue', 'table' => 'tblOrganisations', 'where' => array('orgHandle' => '[default]', 'orgFallbackURL' => null, 'sortOrder' => 2)),
        array('check' => 'indexColumn', 'table' => 'tblSettings', 'index' => 'UQ_setting_scope', 'column' => 'settingScopeRefKey'),
        array('check' => 'noRow', 'table' => 'tblOrgShortDomains', 'where' => array('isActive' => 1, 'verificationStatus' => 'pending')),
    );
    assert_same(array(), g2ml_stepsProbeProblems($good, 'X'));
    assert_same(array(), g2ml_stepsProbeProblems(null, 'X'));

    // Probes that are wrong in the ways listed must each be reported with the expected words.
    $bad = array(
        array('SELECT 1 FROM tblA', 'list of one or more checks'),
        array(array(), 'list of one or more checks'),
        array(array(array('check' => 'sql', 'sql' => 'SELECT 1')), 'not one of the allowed checks'),
        array(array(array('check' => 'table', 'table' => 'tblA', 'sql' => 'SELECT 1')), 'unknown field "sql"'),
        array(array(array('check' => 'column', 'table' => 'tblA')), 'has no "column"'),
        array(array(array('check' => 'table', 'table' => 'tblA`; DROP TABLE `tblB')), 'not a plain name'),
        array(array(array('check' => 'table', 'table' => str_repeat('a', 65))), 'not a plain name'),
        array(array(array('check' => 'table', 'table' => 1)), 'not a plain name'),
        array(array(array('check' => 'setting', 'key' => "a' OR '1")), 'not a plain key'),
        array(array(array('check' => 'wording', 'locale' => 'EN_gb', 'key' => 'a.b')), 'language code'),
        array(array(array('check' => 'rowValue', 'table' => 'tblA', 'where' => array('x'))), 'one to four columns'),
        array(array(array('check' => 'rowValue', 'table' => 'tblA', 'where' => array())), 'one to four columns'),
        array(array(array('check' => 'rowValue', 'table' => 'tblA', 'where' => array('a' => 1, 'b' => 2, 'c' => 3, 'd' => 4, 'e' => 5))), 'one to four columns'),
        array(array(array('check' => 'rowValue', 'table' => 'tblA', 'where' => array('a' => array('b')))), 'not text, a whole number or null'),
        array(array(array('check' => 'rowValue', 'table' => 'tblA', 'where' => array('a' => 1.5))), 'not text, a whole number or null'),
        array(array(array('check' => 'rowValue', 'table' => 'tblA', 'where' => array('a' => str_repeat('x', 10001)))), 'longer than 10000'),
        array(array(array('check' => 'rowValue', 'table' => 'tblA', 'where' => array('a b' => 1))), 'not a plain name'),
        array(array(array('check' => 'indexColumn', 'table' => 'tblA', 'index' => 'UQ_a')), 'has no "column"'),
        array(array(array('check' => 'indexColumn', 'table' => 'tblA', 'column' => 'c')), 'has no "index"'),
        array(array(array('check' => 'indexColumn', 'index' => 'UQ_a', 'column' => 'c')), 'has no "table"'),
        array(array(array('check' => 'indexColumn', 'table' => 'tblA', 'index' => 'UQ_a', 'column' => 'c`; DROP TABLE `x')), 'not a plain name'),
        array(array(array('check' => 'indexColumn', 'table' => 'tblA', 'index' => 'UQ a', 'column' => 'c')), 'not a plain name'),
        array(array(array('check' => 'indexColumn', 'table' => 'tblA', 'index' => 'UQ_a', 'column' => 'c', 'sql' => 'SELECT 1')), 'unknown field "sql"'),
        array(array(array('check' => 'noRow', 'table' => 'tblA', 'where' => array())), 'one to four columns'),
        array(array(array('check' => 'noRow', 'table' => 'tblA', 'where' => array('a' => 1.5))), 'not text, a whole number or null'),
        array(array(array('check' => 'noRow', 'table' => 'tblA')), 'has no "where"'),
    );

    // Each wrong probe must be reported with the words expected for it.
    foreach ($bad as $case)
    {
        assert_contains($case[1], implode(' | ', g2ml_stepsProbeProblems($case[0], 'X')));
    }
});


// Test: steps probes: migration 019 is applied only when the settings key covers the new column
test('steps probes: migration 019 is applied only when the settings key covers the new column', function ()
{
    $entry = g2mlStepsTest_byFile()['migrations/019_settings_scope_dedupe.sql'];
    $found = false;

    foreach ($entry['probe'] as $check)
    {
        // The key keeps its name before and after the file, so a plain index check proves nothing.
        assert_false($check['check'] === 'index' && $check['index'] === 'UQ_setting_scope', 'a plain index check on UQ_setting_scope is true before the step ran');

        // Look for a check that reads the inside of the key rather than only its name.
        if ($check['check'] === 'indexColumn' && $check['table'] === 'tblSettings' && $check['index'] === 'UQ_setting_scope' && $check['column'] === 'settingScopeRefKey')
        {
            $found = true;
        }
    }

    // The probe must look inside the key for the scope column.
    assert_true($found, 'the probe must look inside the key for settingScopeRefKey');
});

test('steps probes: migration 010 is applied only when the invitation key covers the new column (found by W10)', function ()
{
    $entry = g2mlStepsTest_byFile()['migrations/010_org_invite_pending_key.sql'];
    $found = false; // Whether the check looks inside the key.

    foreach ($entry['probe'] as $check) // Each check.
    {
        // The key keeps its name before and after the file, so a plain index check finds the OLD key on an older database.
        assert_false($check['check'] === 'index' && $check['index'] === 'UQ_org_email_pending', 'a plain index check on UQ_org_email_pending is true before the step ran');

        // Look for a check that reads the inside of the key rather than only its name.
        if ($check['check'] === 'indexColumn' && $check['table'] === 'tblOrgInvitations' && $check['index'] === 'UQ_org_email_pending' && $check['column'] === 'pendingKey')
        {
            $found = true;
        }
    }

    // The probe must look inside the key for the pending column.
    assert_true($found, 'the probe must look inside the key for pendingKey');
});

// Test: steps probes: seed 010 has no check, so an older database always gets every word it added later (found by W10)
test('steps probes: seed 010 has no check, so an older database always gets every word it added later (found by W10)', function ()
{
    $entry = g2mlStepsTest_byFile()['seeds/010_phase6_translations.sql'];

    // This seed has no probe and says why; it must be safe to run again and must never change a word already there.
    assert_same(null, $entry['probe'], 'words were added to this file in place, so no single word proves the rest are there');
    assert_true($entry['rerunnable'], 'running it again must be safe');
    assert_same('untouched', $entry['existingData'], 'it must never change a word that is there');
    assert_contains('W10', $entry['probeBecause']);
});

// Test: steps probes: seed 095 has no check, so an older database always gets the words added to it later (W10 review)
test('steps probes: seed 095 has no check, so an older database always gets the words added to it later (W10 review)', function ()
{
    $entry = g2mlStepsTest_byFile()['seeds/095_breach_key_pause_translations.sql'];

    // This seed also has no probe and says why; it must be safe to run again and must never change a word already there.
    assert_same(null, $entry['probe'], 'words were added to this file in place, so the first word proves nothing about the later ones');
    assert_true($entry['rerunnable'], 'running it again must be safe');
    assert_same('untouched', $entry['existingData'], 'it must never change a word that is there');
    assert_contains('W10', $entry['probeBecause']);
});

test('steps probes: seed 092 counts as run only when a word from its in-place change (#253) is there too (W10 review)', function ()
{
    $entry = g2mlStepsTest_byFile()['seeds/092_timed_jobs_screen.sql'];
    $keys  = array(); // The wording keys its check looks for.

    foreach ($entry['probe'] as $check) // Each check.
    {
        if ($check['check'] === 'wording')
        {
            $keys[] = $check['key'];
        }
    }

    // It changes existing words, so it must keep a check; the check must include one of the words #253 added.
    assert_true(in_array('timed_jobs.confirm_retention_on_check', $keys, true), 'the check must look for a word added by #253, not only the first version\'s words');
    assert_true(in_array('timed_jobs.webcron_step6', $keys, true), 'the first version\'s word is still checked');
});

// Test: steps probes: the question for an indexColumn check is read-only, uses plain names, and refuses anything else
test('steps probes: the question for an indexColumn check is read-only, uses plain names, and refuses anything else', function ()
{
    $query = g2ml_stepsIndexColumnQuery(array('check' => 'indexColumn', 'table' => 'tblSettings', 'index' => 'UQ_setting_scope', 'column' => 'settingScopeRefKey'));
    assert_same('sss', $query['types']);
    assert_same(array('tblSettings', 'UQ_setting_scope', 'settingScopeRefKey'), $query['values']);
    assert_contains('`COLUMN_NAME` = ?', $query['sql']);
    assert_contains('`INDEX_NAME` = ?', $query['sql']);
    assert_same(3, substr_count($query['sql'], '?'));
    assert_same(0, preg_match('/\b(INSERT|UPDATE|DELETE|DROP|ALTER)\b/i', $query['sql']));

    // A request with a missing, oddly spelled or wrong-typed name must give no query at all.
    assert_same(null, g2ml_stepsIndexColumnQuery(array('table' => 'tblSettings', 'index' => 'UQ')));
    assert_same(null, g2ml_stepsIndexColumnQuery(array('table' => 'tbl Settings', 'index' => 'UQ', 'column' => 'c')));
    assert_same(null, g2ml_stepsIndexColumnQuery(array('table' => 'tblSettings', 'index' => 'UQ', 'column' => 'c`')));
    assert_same(null, g2ml_stepsIndexColumnQuery(array('table' => 'tblSettings', 'index' => 5, 'column' => 'c')));
});

// Test: steps probes: migration 013 cannot look finished when its last statement has not run
test('steps probes: migration 013 cannot look finished when its last statement has not run', function ()
{
    $entry = g2mlStepsTest_byFile()['migrations/013_short_domain_verification.sql'];
    $seen  = array();

    // Collect the status each check for an active short domain looks for.
    foreach ($entry['probe'] as $check)
    {
        if ($check['check'] === 'noRow' && $check['table'] === 'tblOrgShortDomains')
        {
            assert_same(1, $check['where']['isActive']);
            $seen[] = $check['where']['verificationStatus'];
        }
    }

    // The checks must cover exactly the failed and pending statuses, and the step must not be rerunnable.
    sort($seen);
    assert_same(array('failed', 'pending'), $seen, 'a probe for "no active domain is pending or failed"');
    assert_false($entry['rerunnable'], 'Run again later, the same UPDATE would verify domains with no DNS proof');
    assert_contains('ledger', $entry['probeBecause']);
});

// Test: steps order: a file named in "after" means its first run, and no mode's order loops
test('steps order: a file named in "after" means its first run, and no mode\'s order loops', function ()
{
    $manifest = g2mlStepsTest_manifest();

    // In every mode, no file's "after" list may loop back on itself.
    foreach (g2ml_stepsModes() as $mode)
    {
        $answer = g2ml_stepsForMode($manifest, $mode);
        assert_same('', g2ml_stepsAfterCycle($answer['steps']), 'the mode ' . $mode . ' has a circle in its "after" lists');
    }

    // 044 runs twice in the upgrade mode: the second run comes after the first run and the procedures that need it.
    $steps  = g2ml_stepsForMode($manifest, 'upgrade')['steps'];
    $first  = -1;
    $second = -1;

    // Find where the first and second run of file 044 sit in the upgrade list.
    foreach ($steps as $index => $step)
    {
        if ($step['file'] === 'migrations/044_shared_g2my_codes.sql')
        {
            if ($step['run'] === 1)
            {
                $first = $index;
            }
            else
            {
                $second = $index;
                assert_true(in_array('migrations/044_shared_g2my_codes.sql', $step['after'], true), 'the second run comes after the first');

                // Each file the second run names must come earlier in the list.
                foreach ($step['after'] as $before)
                {
                    foreach ($steps as $position => $other)
                    {
                        if ($other['file'] === $before && $other['run'] === 1)
                        {
                            assert_true($position < $index, 'the second run of 044 lists ' . $before . ', which must come earlier');
                        }
                    }
                }
            }
        }
    }

    // Both runs must be in the list, the first before the second.
    assert_true($first >= 0 && $second > $first, 'both runs of 044 are in the upgrade list, the first before the second');

    // No other step may name the second run: an "after" list holds file names, and a second run's identity is not one.
    foreach ($manifest['steps'] as $entry)
    {
        foreach ($entry['after'] as $before)
        {
            assert_false(str_contains($before, ':again-after-code'), $entry['file'] . ' names a second run');
        }
    }

    // Check that a list naming the second run's step by its own name is rejected.
    $withSecondRunName = $manifest;
    $withSecondRunName['steps'][0]['after'] = array('migration:044_shared_g2my_codes:again-after-code');
    assert_contains('not in the list', implode(' | ', g2ml_stepsValidate($withSecondRunName, g2ml_stepsSqlRoot())));
});

// Test: steps order: a circle in the "after" lists is found, and a second run is not a circle
test('steps order: a circle in the "after" lists is found, and a second run is not a circle', function ()
{
    $make = function (string $id, string $file, array $after): array
    {
        return array('stepID' => $id, 'file' => $file, 'after' => $after);
    };

    // Build three files that each wait for another, round in a circle, and the loop must be found.
    $loop = array(
        $make('a', 'a.sql', array('c.sql')),
        $make('b', 'b.sql', array('a.sql')),
        $make('c', 'c.sql', array('b.sql')),
    );
    assert_contains('->', g2ml_stepsAfterCycle($loop));

    // A file that waits for itself must be found too.
    $self = array($make('a', 'a.sql', array('a.sql')));
    assert_contains('a -> a', g2ml_stepsAfterCycle($self));

    // A second run that comes after its own first run and a procedure that came after that first run: no circle.
    $fine = array(
        $make('m', 'm.sql', array()),
        $make('p', 'p.sql', array('m.sql')),
        $make('m:again-after-code', 'm.sql', array('m.sql', 'p.sql')),
    );
    assert_same('', g2ml_stepsAfterCycle($fine));
    assert_same('', g2ml_stepsAfterCycle(array()));
});

// Test: steps validate: probes are required where a step cannot simply run again, and "touches" must be plain names
test('steps validate: probes are required where a step cannot simply run again, and "touches" must be plain names', function ()
{
    $root  = g2mlStepsTest_tree(array('migrations/011_a.sql'));
    $cases = array(
        array(array('rerunnable' => false), 'must have a probe'),
        array(array('existingData' => 'changes'), 'must have a probe'),
        array(array('existingData' => 'removes'), 'must have a probe'),
        array(array('probeBecause' => ' '), 'must say why in "probeBecause"'),
        array(array('probe' => 'SELECT 1'), 'list of one or more checks'),
        array(array('touches' => array('tbl A')), 'not a plain table name'),
        array(array('touches' => array('tblA', 'TBLA')), 'twice in "touches"'),
        array(array('touches' => 'tblA'), 'list for "touches"'),
    );

    // Check each entry on its own, beside a sound list.
    foreach ($cases as $case)
    {
        $entry  = g2mlStepsTest_entry('migrations/011_a.sql', 'migration', $case[0]);
        $joined = implode(' | ', g2ml_stepsValidate(array('manifestVersion' => 1, 'steps' => array($entry)), $root));
        assert_contains($case[1], $joined);
    }

    // With a probe, a step that changes data and cannot run again is fine.
    $entry = g2mlStepsTest_entry('migrations/011_a.sql', 'migration', array('rerunnable' => false, 'existingData' => 'changes', 'probe' => array(array('check' => 'column', 'table' => 'tblA', 'column' => 'b')), 'probeBecause' => ''));
    assert_same(array(), g2ml_stepsValidate(array('manifestVersion' => 1, 'steps' => array($entry)), $root));

    // Remove the invented files.
    g2mlStepsTest_removeTree($root);
});

// Test: steps validate: a step may apply itself only when it only adds, is an upgrade step, and needs no pause or second run
test('steps validate: a step may apply itself only when it only adds, is an upgrade step, and needs no pause or second run', function ()
{
    $root = g2mlStepsTest_tree(array('migrations/011_a.sql', 'seeds/001_a.sql', 'schema/010_a.sql'));
    $base = array('automaticallyApplicable' => true, 'sharedSafe' => true);
    $cases = array(
        array('migrations/011_a.sql', 'migration', array('sharedSafe' => false), 'when it is sharedSafe'),
        array('seeds/001_a.sql', 'seed', array('when' => 'fresh'), 'used on an existing database'),
        array('schema/010_a.sql', 'schema', array(), 'used on an existing database'),
        array('migrations/011_a.sql', 'migration', array('needsMaintenance' => true), 'cannot be automaticallyApplicable'),
        array('migrations/011_a.sql', 'migration', array('rerunAfterCode' => true), 'cannot be automaticallyApplicable'),
        array('migrations/011_a.sql', 'migration', array('automaticallyApplicable' => 'yes'), 'true or false for "automaticallyApplicable"'),
    );

    // Build a sound list for each case, with the one entry changed.
    foreach ($cases as $case)
    {
        $steps = array(
            g2mlStepsTest_entry('schema/010_a.sql', 'schema'),
            g2mlStepsTest_entry('seeds/001_a.sql', 'seed'),
            g2mlStepsTest_entry('migrations/011_a.sql', 'migration'),
        );

        // Replace the entry named by the case.
        foreach ($steps as $index => $entry)
        {
            if ($entry['file'] === $case[0])
            {
                $steps[$index] = g2mlStepsTest_entry($case[0], $case[1], array_merge($base, $case[2]));
            }
        }

        // The complaint must be the one expected for the case.
        assert_contains($case[3], implode(' | ', g2ml_stepsValidate(array('manifestVersion' => 1, 'steps' => $steps), $root)));
    }

    // Remove the invented files.
    g2mlStepsTest_removeTree($root);
});

// Test: steps check: a step that applies itself may write only to new tables it creates and to new wording
test('steps check: a step that applies itself may write only to new tables it creates and to new wording', function ()
{
    $entry = g2mlStepsTest_entry('seeds/001_a.sql', 'seed', array('automaticallyApplicable' => true, 'sharedSafe' => true, 'touches' => array('tblSettings', 'tblTranslations', 'tblNew')));

    // Writing to an existing table other than the wording table must be refused.
    $settings = g2mlStepsTest_scanText("INSERT IGNORE INTO `tblSettings` (`settingID`) VALUES ('a.b');\n");
    assert_contains('writes to tblSettings, an existing table other than the wording table', implode(' | ', g2ml_stepsCheckEntryAgainstScan($entry, $settings)));

    // Writing to the wording table must be allowed.
    $words = g2mlStepsTest_scanText("INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`) VALUES ('en-GB', 'a.b');\n");
    assert_same(array(), g2ml_stepsCheckEntryAgainstScan($entry, $words));

    // Writing to a table the file creates itself must be allowed.
    $own = g2mlStepsTest_scanText("CREATE TABLE IF NOT EXISTS `tblNew` (`a` INT);\nINSERT IGNORE INTO `tblNew` (`a`) VALUES (1);\n");
    assert_same(array(), g2ml_stepsCheckEntryAgainstScan($entry, $own));
});

// Test: steps check: every step that applies itself in the real list writes only new wording or its own new tables
test('steps check: every step that applies itself in the real list writes only new wording or its own new tables', function ()
{
    $count = 0;

    // Look at the steps that apply themselves.
    foreach (g2mlStepsTest_manifest()['steps'] as $entry)
    {
        if ($entry['automaticallyApplicable'] !== true)
        {
            continue;
        }

        // Count the step, and it must be safe on a shared database, leave existing data alone and write only to new wording or its own new tables.
        $count = $count + 1;
        assert_true($entry['sharedSafe'], $entry['file']);
        assert_same('untouched', $entry['existingData'], $entry['file']);
        assert_same(array(), g2ml_stepsCheckEntryAgainstScan($entry, g2ml_stepsScanFile(g2ml_stepsSqlRoot() . '/' . $entry['file'])), $entry['file']);
    }

    // Some steps must apply themselves.
    assert_true($count > 0, 'Some wording seeds should be able to apply themselves.');
});

// Test: steps scan: the tables a file writes to are found, and the tables it only reads are not
test('steps scan: the tables a file writes to are found, and the tables it only reads are not', function ()
{
    $sql = "CREATE TABLE IF NOT EXISTS `db`.`tblNew` (`a` INT);\n"
        . "CREATE TEMPORARY TABLE `tmpWork` (`a` INT);\n"
        . "CREATE OR REPLACE VIEW `vwA` AS SELECT 1;\n"
        . "INSERT IGNORE INTO tblA (a) SELECT b FROM tblReadOnly;\n"
        . "UPDATE `tblB` b JOIN `tblC` c ON c.x = b.x SET b.y = 1 WHERE b.z IN (SELECT z FROM tblSub);\n"
        . "DELETE s FROM `tblD` s JOIN (SELECT `a` FROM `tblInner`) d ON d.a = s.a WHERE s.a = 1;\n"
        . "ALTER TABLE tblE ADD COLUMN f INT;\n"
        . "SET @s = 'TRUNCATE TABLE `tblF`';\n"
        . "REPLACE INTO tblG VALUES (1);\n"
        . "DROP TABLE IF EXISTS tblH, tblI;\n"
        . "RENAME TABLE tblJ TO tblK;\n"
        . "CREATE INDEX idx_a ON tblL (a);\n"
        . "-- UPDATE tblComment SET a = 1;\n"
        . "INSERT INTO tblM (a) VALUES ('UPDATE tblString SET a = 1');\n"
        . "DELIMITER //\nCREATE PROCEDURE `sp_p`()\nBEGIN\n    IF 1 THEN\n        UPDATE tblN SET a = 1;\n    END IF;\nEND//\nDELIMITER ;\n";
    $scan = g2mlStepsTest_scanText($sql);
    assert_true($scan['ok']);

    // Sort the changed tables, ignoring capitals, so they can be compared.
    $changed = $scan['tablesChanged'];
    sort($changed, SORT_STRING | SORT_FLAG_CASE);

    // A joined table in an UPDATE is counted too: the scan cannot always tell
    // which side is changed, and a backup that is too big loses nothing.
    assert_same(array('tblA', 'tblB', 'tblC', 'tblD', 'tblE', 'tblF', 'tblG', 'tblH', 'tblI', 'tblJ', 'tblK', 'tblL', 'tblM', 'tblN', 'tblNew'), $changed);
    assert_same(array('tblNew'), $scan['tablesCreated']);
});

// Test: steps modes: an upgrade runs 044 a second time, after the code and the procedures, as its own step
test('steps modes: an upgrade runs 044 a second time, after the code and the procedures, as its own step', function ()
{
    $manifest = g2mlStepsTest_manifest();
    $steps    = g2ml_stepsForMode($manifest, 'upgrade')['steps'];
    $first    = -1;
    $second   = -1;
    $lastProc = -1;
    $firstSeed = -1;

    // Find where the first and second run of file 044, the last procedure and the first seed sit.
    foreach ($steps as $index => $step)
    {
        if ($step['file'] === 'migrations/044_shared_g2my_codes.sql' && $step['run'] === 1)
        {
            $first = $index;
            assert_same('before-code', $step['phase']);
        }

        // The second run must be file 044 again, after the code, listed after 044 and both procedures.
        if ($step['run'] === 2)
        {
            assert_same('migrations/044_shared_g2my_codes.sql', $step['file'], 'Only 044 runs a second time.');
            $second = $index;
            assert_same('after-code', $step['phase']);
            assert_same('migration:044_shared_g2my_codes:again-after-code', $step['stepID']);
            assert_true(in_array('migrations/044_shared_g2my_codes.sql', $step['after'], true));
            assert_true(in_array('procedures/sp_lookupShortURL.sql', $step['after'], true));
            assert_true(in_array('procedures/sp_generateShortCode.sql', $step['after'], true));
        }

        // Remember the last procedure.
        if ($step['kind'] === 'procedure')
        {
            $lastProc = $index;
        }

        // Remember the first seed.
        if ($step['kind'] === 'seed' && $firstSeed === -1)
        {
            $firstSeed = $index;
        }
    }

    // The second run must come after the procedures and before the seeds.
    assert_true($first >= 0 && $second > $first, '044 must be in the upgrade list twice.');
    assert_true($second > $lastProc, 'The second run comes after the procedures are re-imported.');
    assert_true($second < $firstSeed, 'The second run comes before the seeds.');

    foreach (array('fresh', 'test-copy', 'data-move') as $mode) // No second run anywhere else (044 is not sharedSafe).
    {
        foreach (g2ml_stepsForMode($manifest, $mode)['steps'] as $step)
        {
            assert_same(1, $step['run'], $mode . ': ' . $step['file']);
        }
    }
});

// Test: steps modes: a second run needs a rerunnable migration, and a shared-safe one also runs again on a test copy
test('steps modes: a second run needs a rerunnable migration, and a shared-safe one also runs again on a test copy', function ()
{
    $root = g2mlStepsTest_tree(array('procedures/sp_a.sql', 'migrations/011_a.sql', 'seeds/001_a.sql'));

    // A migration that is not rerunnable, and a seed, must be refused as a second run.
    $bad = g2mlStepsTest_entry('migrations/011_a.sql', 'migration', array('rerunAfterCode' => true, 'rerunnable' => false, 'probe' => array(array('check' => 'table', 'table' => 'tblA'))));
    assert_contains('must be a migration marked rerunnable', implode(' | ', g2ml_stepsValidateEntry($bad, 'X')));
    $seed = g2mlStepsTest_entry('seeds/001_a.sql', 'seed', array('rerunAfterCode' => true));
    assert_contains('must be a migration marked rerunnable', implode(' | ', g2ml_stepsValidateEntry($seed, 'X')));

    // A list with a rerunnable migration as a second run must pass.
    $manifest = array('manifestVersion' => 1, 'steps' => array(
        g2mlStepsTest_entry('procedures/sp_a.sql', 'procedure', array('after' => array('migrations/011_a.sql'))),
        g2mlStepsTest_entry('seeds/001_a.sql', 'seed', array('sharedSafe' => true)),
        g2mlStepsTest_entry('migrations/011_a.sql', 'migration', array('rerunAfterCode' => true, 'sharedSafe' => true)),
    ));
    assert_same(array(), g2ml_stepsValidate($manifest, $root));

    // Collect the order of the upgrade steps.
    $order = array();

    // Collect each step's file and run number.
    foreach (g2ml_stepsForMode($manifest, 'upgrade', $root)['steps'] as $step)
    {
        $order[] = $step['file'] . '#' . $step['run'];
    }

    // The second run of the migration must come after the procedure.
    assert_same(array('migrations/011_a.sql#1', 'procedures/sp_a.sql#1', 'migrations/011_a.sql#2', 'seeds/001_a.sql#1'), $order);

    // Collect the order of the test copy steps.
    $order = array();

    // Collect each step's file and run number.
    foreach (g2ml_stepsForMode($manifest, 'test-copy', $root)['steps'] as $step)
    {
        $order[] = $step['file'] . '#' . $step['run'];
    }

    // On a test copy the migration still runs twice, but the procedure does not run.
    assert_same(array('migrations/011_a.sql#1', 'migrations/011_a.sql#2', 'seeds/001_a.sql#1'), $order);

    // Remove the invented files.
    g2mlStepsTest_removeTree($root);
});

// Test: steps manifest: the ledger files of W3 are listed, and their notes say the engine makes the tables first
test('steps manifest: the ledger files of W3 are listed, and their notes say the engine makes the tables first', function ()
{
    $byFile = g2mlStepsTest_byFile();

    // Check each ledger file.
    foreach (array('schema/060_upgrade_ledger.sql', 'migrations/060_upgrade_ledger.sql') as $file)
    {
        assert_true(isset($byFile[$file]), $file . ' must be listed.');
        assert_true($byFile[$file]['rerunnable'], $file);
        assert_same('untouched', $byFile[$file]['existingData'], $file);
        assert_contains('creates both tables itself', $byFile[$file]['note'], $file);
        assert_same(array('tblUpgradeLedger', 'tblUpgradeRuns'), $byFile[$file]['touches'], $file);
    }

    // The undo file must not be listed as a step.
    assert_false(isset($byFile['migrations_undo/060_upgrade_ledger.sql']), 'The undo file is not a step.');
});

test('steps probes (#402): a columnLength check is read-only, plain and bounded', function ()
{
    // A sound check passes.
    assert_same(array(), g2ml_stepsProbeProblems(array(array('check' => 'columnLength', 'table' => 'tblActivityLog', 'column' => 'shortCode', 'length' => 255)), 'X'));

    // Unsound ones are refused.
    $bad = array(
        array(array('check' => 'columnLength', 'table' => 'tblA', 'column' => 'c')),
        array(array('check' => 'columnLength', 'table' => 'tblA', 'column' => 'c', 'length' => 0)),
        array(array('check' => 'columnLength', 'table' => 'tblA', 'column' => 'c', 'length' => 65536)),
        array(array('check' => 'columnLength', 'table' => 'tblA', 'column' => 'c', 'length' => '255')),
        array(array('check' => 'columnLength', 'table' => 'tblA', 'column' => 'c`; DROP TABLE `x', 'length' => 5)),
    );

    // Each one has a problem.
    foreach ($bad as $case)
    {
        assert_true(count(g2ml_stepsProbeProblems($case, 'X')) > 0, json_encode($case));
    }

    // The query is fixed text with the values bound.
    $query = g2ml_stepsColumnLengthQuery(array('table' => 'tblActivityLog', 'column' => 'shortCode', 'length' => 255));
    assert_same('ssi', $query['types']);
    assert_same(array('tblActivityLog', 'shortCode', 255), $query['values']);
    assert_contains('`CHARACTER_MAXIMUM_LENGTH` >= ?', $query['sql']);
    assert_same(null, g2ml_stepsColumnLengthQuery(array('table' => 'tblA', 'column' => 'c', 'length' => 0)));

    // Migration 061 is applied only when both history columns are wide enough.
    $entry = g2mlStepsTest_byFile()['migrations/061_activity_log_old_lengths.sql'];
    assert_same(2, count($entry['probe']));
});
