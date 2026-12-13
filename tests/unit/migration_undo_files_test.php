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
 * 🧪 Unit tests — every migration has an undo file (#340)
 * ============================================================================
 *
 * Reads the two folders and the files in them. No database is needed; the undo
 * files are run for real by tests/integration/migrations_undo_test.php.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #340
 * ============================================================================
 */

// Types are checked strictly.
declare(strict_types=1);

/**
 * The names of the SQL files in one folder under web/_sql.
 *
 * @param  string $folder  The folder's name.
 * @return array<int, string>
 */
function g2ml_undoUnit_names(string $folder): array
{
    // Every SQL file in the folder.
    $paths = glob(dirname(__DIR__, 2) . '/web/_sql/' . $folder . '/*.sql');
    // Only the file names matter.
    $names = array_map('basename', $paths);
    // A steady order.
    sort($names);

    // Hand them back.
    return $names;
}

test('migrations (#340): every migration has an undo file with the same name', function (): void
{
    // Migrations with no partner in the undo folder.
    $missing = array_diff(g2ml_undoUnit_names('migrations'), g2ml_undoUnit_names('migrations_undo'));

    // Name each file, so whoever added it knows what to write.
    assert_same('', implode(', ', $missing), 'These migrations have no undo file in web/_sql/migrations_undo/: ' . implode(', ', $missing));
});

test('migrations (#340): every undo file belongs to a migration', function (): void
{
    // Undo files with no migration of the same name.
    $strays = array_diff(g2ml_undoUnit_names('migrations_undo'), g2ml_undoUnit_names('migrations'));

    // Name each one.
    assert_same('', implode(', ', $strays), 'These undo files match no migration: ' . implode(', ', $strays));
});

test('migrations (#340): every undo file warns first, names the backup and chooses no database', function (): void
{
    // There is something to check.
    assert_true(count(g2ml_undoUnit_names('migrations_undo')) > 0);

    // One file at a time.
    foreach (g2ml_undoUnit_names('migrations_undo') as $name)
    {
        // The whole file.
        $text = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_sql/migrations_undo/' . $name);
        // The header comes before the first statement.
        $header = substr($text, 0, (int) strpos($text, '@package'));
        // What is lost.
        assert_contains('WHAT CANNOT BE RESTORED', $header, $name);
        // Where the real undo is.
        assert_contains('THE REAL UNDO IS THE BACKUP', $header, $name);
        // A USE line would send the undo to a database nobody chose.
        assert_same(0, preg_match('/^\s*USE\s/mi', $text), $name . ' must not choose a database');
        // Nothing may remove a whole database or empty a table.
        assert_same(0, preg_match('/^\s*(DROP\s+(DATABASE|SCHEMA)|TRUNCATE)\b/mi', $text), $name);
    }
});

test('migrations (#340): the setup wizard, the data move and the automatic checks do not name the undo folder', function (): void
{
    // The top of the repository.
    $root = dirname(__DIR__, 2) . '/';

    // The places that pick up SQL files.
    foreach (['web/_functions/setup/install_steps.php', 'web/_functions/setup/plan_engine.php', 'web/_sql/move_old_data.php', '.github/workflows/ci.yml'] as $file)
    {
        // None of them names the folder.
        assert_false(str_contains((string) file_get_contents($root . $file), 'migrations_undo'), $file);
    }

});

test('migrations (#340): the upload script leaves the undo folder, and nothing else of _sql, behind', function (): void
{
    // The upload script.
    $script = (string) file_get_contents(dirname(__DIR__, 2) . '/scripts/sftp-deploy.sh');
    // The list of things never uploaded or removed.
    assert_same(1, preg_match('/^EXCLUDES=\(\n(.*?)^\)/ms', $script, $block), 'the EXCLUDES list was not found');
    // Its patterns, without the comment lines.
    preg_match_all("/^\s*'([^']*)'\s*$/m", $block[1], $found);
    // Whether a path, as one upload sees it, is left out.
    $excluded = function (string $path) use ($found): bool
    {
        // Any one pattern is enough.
        foreach ($found[1] as $pattern)
        {
            // The same kind of regular expression lftp uses.
            if (preg_match('#' . $pattern . '#', $path) === 1)
            {
                // Left out.
                return true;
            }
        }

        // Uploaded.
        return false;
    };

    // Seen from web/ and from web/_sql/, the folder and its files are left out.
    foreach (['_sql/migrations_undo/', '_sql/migrations_undo/045_deletion_link_choice.sql', 'migrations_undo/', 'migrations_undo/045_deletion_link_choice.sql'] as $path)
    {
        // Left out.
        assert_true($excluded($path), $path . ' would be uploaded');
    }

    // The rest of the SQL folder still goes.
    foreach (['_sql/', '_sql/migrations/045_deletion_link_choice.sql', 'migrations/045_deletion_link_choice.sql', 'schema/', 'move_old_data.php'] as $path)
    {
        // Uploaded.
        assert_false($excluded($path), $path . ' would be left behind');
    }

    // No later exception brings the folder back.
    assert_same(1, preg_match('/^INCLUDES=\(\n(.*?)^\)/ms', $script, $includes), 'the INCLUDES list was not found');
    // Named nowhere among them.
    assert_false(str_contains($includes[1], 'migrations_undo'));
});

test('migrations (#340): no undo file reports success before it has finished, and each names the database', function (): void
{
    // One file at a time.
    foreach (g2ml_undoUnit_names('migrations_undo') as $name)
    {
        // The whole file.
        $text = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_sql/migrations_undo/' . $name);
        // The result shows which database was selected.
        assert_contains('DATABASE() AS `database`', $text, $name);

        // Files that change something do it in a helper.
        if (str_contains($text, 'CREATE PROCEDURE'))
        {
            // The line set before the helper runs.
            assert_same(1, preg_match("/^SET @g2ml_undo_outcome = '([^']*)'/m", $text, $default), $name);
            // It claims nothing.
            assert_true(str_starts_with($default[1], 'NOT COMPLETED'), $name);
            // The real answer is copied over once, as the helper's last statement.
            assert_same(1, preg_match('/SET @g2ml_undo_outcome = @g2ml_undo_result;\s*END\/\//', $text), $name);
            // Nothing else sets the printed line.
            assert_same(2, substr_count($text, 'SET @g2ml_undo_outcome ='), $name);
        }
    }
});
