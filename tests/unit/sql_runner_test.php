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
 * Unit tests — the SQL statement reader, the plain error sentences and the
 * safety scan (piece W1 of the install and upgrade plan, #383)
 * ============================================================================
 *
 * No database is needed. Three groups:
 *
 *   1. Awkward inputs for the reader: quotes with escapes and doubled quotes,
 *      the three comment kinds, executable comments, DELIMITER, semicolons in
 *      strings and procedure bodies, empty statements, a missing final
 *      semicolon, Windows line endings and a byte-order mark.
 *   2. EVERY .sql file under web/_sql (schema, procedures, seeds, migrations,
 *      migrations_undo) is read and checked: it gives at least one statement,
 *      no statement begins with a stray comment piece, reading is repeatable,
 *      and the statements put back together hold the same words as the file
 *      once comments are taken out (compared by a second, independent
 *      comment-stripper written with a regular expression).
 *   3. The plain error sentences, the statement kinds and the safety scan.
 *
 * The runner itself (it needs a database) is tested in
 * tests/integration/sql_runner_test.php.
 *
 * All values are invented. Helper names start g2mlSqlTest_ so they cannot clash.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383 (W1)
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/web/_functions/setup/sql_runner.php';

/**
 * Read text and return the statement texts, failing the test on a problem.
 *
 * @param  string $text
 * @return array<int, string>
 */
function g2mlSqlTest_read(string $text): array
{
    return g2ml_sqlReadStatements($text);
}

/**
 * Every .sql file under web/_sql, sorted, as absolute paths.
 *
 * @return array<int, string>
 */
function g2mlSqlTest_allFiles(): array
{
    $root  = dirname(__DIR__, 2) . '/web/_sql';
    $found = array();
    $walk  = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

    // Look at every file found under the folder.
    foreach ($walk as $file)
    {
        if ($file->isFile() && strtolower($file->getExtension()) === 'sql')
        {
            $found[] = $file->getPathname();
        }
    }

    // Sort the list so the order is the same on every machine.
    sort($found);

    return $found;
}

/**
 * A second, independent reduction of SQL text to "the words that count": quoted
 * text is kept as it is, ordinary comments and DELIMITER lines are removed, and
 * all white space is dropped. Written as one regular expression on purpose so
 * it shares no code with the reader.
 *
 * @param  string $text
 * @return string
 */
function g2mlSqlTest_reduce(string $text): string
{
    if (strncmp($text, "\xEF\xBB\xBF", 3) === 0)
    {
        $text = substr($text, 3);
    }

    // Treat every kind of line ending as a plain new line.
    $text = str_replace(array("\r\n", "\r"), "\n", $text);

    $pattern = '~'
        . "('(?:[^'\\\\]|\\\\.|'')*')"            // 1: single-quoted text
        . '|("(?:[^"\\\\]|\\\\.|"")*")'           // 2: double-quoted text
        . '|(`(?:[^`]|``)*`)'                     // 3: backtick name
        . '|(/\*[!+].*?\*/)'                      // 4: executable comment or hint (kept)
        . '|(/\*.*?\*/)'                          // 5: ordinary block comment (dropped)
        . '|(--(?=[ \t\n]|$)[^\n]*)'              // 6: "-- " comment (dropped)
        . '|(\#[^\n]*)'                           // 7: "#" comment (dropped)
        . '|(^[ \t]*DELIMITER[ \t]+[^\n]*)'       // 8: DELIMITER line (dropped)
        . '~msiA';

    // The cleaned text so far, its length and where the scan has reached.
    $out    = '';
    $length = strlen($text);
    $offset = 0;

    // Walk through the text, piece by piece.
    while ($offset < $length)
    {
        if (preg_match($pattern, $text, $m, 0, $offset) === 1)
        {
            $kept = '';

            // Keep a quoted piece, a backtick name or an executable comment, and drop the rest.
            if (isset($m[1]) && $m[1] !== '')
            {
                $kept = $m[1];
            }
            elseif (isset($m[2]) && $m[2] !== '')
            {
                $kept = $m[2];
            }
            elseif (isset($m[3]) && $m[3] !== '')
            {
                $kept = $m[3];
            }
            elseif (isset($m[4]) && $m[4] !== '')
            {
                $kept = $m[4];
            }

            // Add what was kept, and move on past the piece that matched.
            $out    = $out . $kept;
            $offset = $offset + strlen($m[0]);
            continue;
        }

        // Text that matches none of the patterns is copied as it is.
        $out    = $out . $text[$offset];
        $offset = $offset + 1;
    }

    // Remove all white space, so only the words that count are left.
    $reduced = preg_replace('/\s+/', '', $out);

    // If the clean-up failed, give back the text before it.
    if ($reduced === null)
    {
        return $out;
    }

    return $reduced;
}

// ============================================================================
// 1. Awkward inputs
// ============================================================================

// Two plain statements are read as two.
test('sql reader: two plain statements', function ()
{
    assert_same(array('SELECT 1', 'SELECT 2'), g2mlSqlTest_read("SELECT 1;\nSELECT 2;\n"));
});

// A missing final semicolon still gives the last statement, marked as not ended.
test('sql reader: a missing final semicolon still gives the last statement', function ()
{
    $parsed = g2ml_sqlParse("SELECT 1;\nSELECT 2");
    assert_same(2, count($parsed['statements']));
    assert_same('SELECT 2', $parsed['statements'][1]['sql']);
    assert_same(false, $parsed['statements'][1]['terminated']);
    assert_same(true, $parsed['statements'][0]['terminated']);
});

// Empty statements and blank text give nothing.
test('sql reader: empty statements and blank text give nothing', function ()
{
    assert_same(array(), g2mlSqlTest_read(''));
    assert_same(array(), g2mlSqlTest_read("  \n\t \n"));
    assert_same(array(), g2mlSqlTest_read(";;\n ; ;"));
    assert_same(array('SELECT 1'), g2mlSqlTest_read(";; SELECT 1 ;;"));
});

// A semicolon inside a quoted string does not end the statement.
test('sql reader: a semicolon inside a string does not end the statement', function ()
{
    $list = g2mlSqlTest_read("INSERT INTO `t` (`a`) VALUES ('one; two'), (\"three;four\");\nSELECT 1;");
    assert_same(2, count($list));
    assert_same("INSERT INTO `t` (`a`) VALUES ('one; two'), (\"three;four\")", $list[0]);
});

// A backslash escape and a doubled quote stay inside the string.
test('sql reader: a backslash escape and a doubled quote stay inside the string', function ()
{
    $list = g2mlSqlTest_read("SELECT 'it\\'s; here', 'say ''hi''; now', \"a\\\"b;c\", \"d\"\"e;f\";\nSELECT 2;");
    assert_same(2, count($list));
    assert_same("SELECT 'it\\'s; here', 'say ''hi''; now', \"a\\\"b;c\", \"d\"\"e;f\"", $list[0]);
});

// A backtick name may hold a semicolon and a doubled backtick.
test('sql reader: a backtick name may hold a semicolon and a doubled backtick', function ()
{
    $list = g2mlSqlTest_read("SELECT 1 AS `a;b`, 2 AS `c``;d`;\nSELECT 3;");
    assert_same(2, count($list));
    assert_same("SELECT 1 AS `a;b`, 2 AS `c``;d`", $list[0]);
});

// A backslash does not escape anything inside backticks.
test('sql reader: a backslash does not escape inside backticks', function ()
{
    $list = g2mlSqlTest_read("SELECT 1 AS `a\\`;\nSELECT 2;");
    assert_same(array("SELECT 1 AS `a\\`", 'SELECT 2'), $list);
});

// Comment signs inside strings are text, not comments.
test('sql reader: comment markers inside strings are text, not comments', function ()
{
    $list = g2mlSqlTest_read("INSERT INTO `t` VALUES ('# not a comment', '-- not either', '/* nor this */');\nSELECT 1;");
    assert_same(2, count($list));
    assert_same("INSERT INTO `t` VALUES ('# not a comment', '-- not either', '/* nor this */')", $list[0]);
});

// A line inside a string that begins with a hash or dashes is kept.
test('sql reader: a string line that begins with a hash (the old splitter fault) is kept', function ()
{
    $sql  = "INSERT INTO `t` (`a`) VALUES ('first line\n# second line starts with a hash\n-- and a dash line\nlast');\nSELECT 1;";
    $list = g2mlSqlTest_read($sql);
    assert_same(2, count($list));
    assert_contains("# second line starts with a hash", $list[0]);
    assert_contains("-- and a dash line", $list[0]);
});

// Comments before a statement are dropped, and ones inside it are kept.
test('sql reader: comments before a statement are dropped and never start one; comments inside are kept', function ()
{
    $sql  = "-- header\n# another\n/* block\n   comment; with semicolon */\nSELECT 1; -- trailing\n/* between */ SELECT /* inside */ 2; # end\n";
    $list = g2mlSqlTest_read($sql);
    assert_same(2, count($list));
    assert_same('SELECT 1', $list[0]);
    assert_same('SELECT /* inside */ 2', $list[1]);
});

// A comment between two words is kept where it was.
test('sql reader: a comment between two words is kept where it was', function ()
{
    assert_same(array('SELECT/**/1'), g2mlSqlTest_read("SELECT/**/1;"));
});

// A line comment inside a statement is kept and its semicolon does not end the statement.
test('sql reader: a line comment inside a statement is kept and its semicolon does not end the statement', function ()
{
    $list = g2mlSqlTest_read("SELECT 1 -- note; here\n, 2;\nSELECT 3;");
    assert_same(2, count($list));
    assert_same("SELECT 1 -- note; here\n, 2", $list[0]);
});

// Two dashes with no space after them are not a comment.
test('sql reader: two dashes with no space after are not a comment', function ()
{
    $list = g2mlSqlTest_read("SELECT 5--3;\nSELECT 1;");
    assert_same(array('SELECT 5--3', 'SELECT 1'), $list);
});

// Two dashes at the very end of the text are a comment.
test('sql reader: two dashes at the very end of the text are a comment', function ()
{
    assert_same(array('SELECT 1'), g2mlSqlTest_read("SELECT 1; --"));
});

// Executable comments and hints are kept as statements.
test('sql reader: executable comments and hints are kept as statements', function ()
{
    $list = g2mlSqlTest_read("/*!40101 SET NAMES utf8mb4 */;\nSELECT /*+ NO_RANGE_OPTIMIZATION(t) */ 1;\n/*!50003 CREATE PROCEDURE `p`() SELECT 1; */;");
    assert_same(3, count($list));
    assert_same('/*!40101 SET NAMES utf8mb4 */', $list[0]);
    assert_same('SELECT /*+ NO_RANGE_OPTIMIZATION(t) */ 1', $list[1]);
    assert_same('/*!50003 CREATE PROCEDURE `p`() SELECT 1; */', $list[2]);
});

// DELIMITER changes the end marker and is never returned as a statement.
test('sql reader: DELIMITER changes the end marker and is never returned', function ()
{
    $sql = "DROP PROCEDURE IF EXISTS `p`;\nDELIMITER //\nCREATE PROCEDURE `p`()\nBEGIN\n  SELECT 1;\n  SELECT ';' AS `x`;\nEND //\nDELIMITER ;\nSELECT 2;\n";
    $list = g2mlSqlTest_read($sql);
    assert_same(3, count($list));
    assert_same('DROP PROCEDURE IF EXISTS `p`', $list[0]);
    assert_same("CREATE PROCEDURE `p`()\nBEGIN\n  SELECT 1;\n  SELECT ';' AS `x`;\nEND", $list[1]);
    assert_same('SELECT 2', $list[2]);
});

// DELIMITER is read in any letter case, with $$ and with a tab.
test('sql reader: DELIMITER is read in any letter case, with $$ and with a tab', function ()
{
    $list = g2mlSqlTest_read("delimiter \$\$\nCREATE PROCEDURE `q`() BEGIN SELECT 1; END\$\$\nDelimiter\t;\nSELECT 2;");
    assert_same(array('CREATE PROCEDURE `q`() BEGIN SELECT 1; END', 'SELECT 2'), $list);
});

// Comment lines inside a procedure are kept, and a semicolon in them does not matter.
test('sql reader: comment lines in a procedure body are kept as the client sends them, a semicolon in them does not matter', function ()
{
    $sql  = "DELIMITER //\nCREATE PROCEDURE `r`()\nBEGIN\n  -- a note; with semicolon\n  SELECT 1; # another; note\n  /* block; note */\n  SELECT 2;\nEND //\nDELIMITER ;\n";
    $list = g2mlSqlTest_read($sql);
    assert_same(1, count($list));
    assert_contains('-- a note; with semicolon', $list[0]);
    assert_contains('SELECT 1;', $list[0]);
    assert_contains('SELECT 2;', $list[0]);
});

// The word delimiter inside a statement is not a DELIMITER line.
test('sql reader: the word delimiter inside a statement is not a DELIMITER line', function ()
{
    $list = g2mlSqlTest_read("SELECT\ndelimiter_x FROM `t`;\nSELECT 'DELIMITER //';\nSELECT 2;");
    assert_same(3, count($list));
});

// Windows and old Mac line endings read the same as Unix ones.
test('sql reader: Windows and old Mac line endings read the same as Unix ones', function ()
{
    $unix = g2mlSqlTest_read("SELECT 1,\n 2;\nSELECT 'a\nb';");
    $win  = g2mlSqlTest_read("SELECT 1,\r\n 2;\r\nSELECT 'a\r\nb';");
    $mac  = g2mlSqlTest_read("SELECT 1,\r 2;\rSELECT 'a\rb';");
    assert_same($unix, $win);
    assert_same($unix, $mac);
    assert_false(str_contains($win[0], "\r"));
});

// A byte-order mark at the start of the text is dropped.
test('sql reader: a byte-order mark at the start is dropped', function ()
{
    $list = g2mlSqlTest_read("\xEF\xBB\xBFSELECT 1;\n");
    assert_same(array('SELECT 1'), $list);
    $list = g2mlSqlTest_read("\xEF\xBB\xBF-- c\nSELECT 2;");
    assert_same(array('SELECT 2'), $list);
});

// Text outside the quotes can hold characters from other languages.
test('sql reader: text outside the quotes can hold multi-byte characters', function ()
{
    $list = g2mlSqlTest_read("INSERT INTO `t` VALUES ('café; naïve 日本語'); -- é\nSELECT 'ü';");
    assert_same(2, count($list));
    assert_same("INSERT INTO `t` VALUES ('café; naïve 日本語')", $list[0]);
});

// Line numbers count from 1 and point at the start of each statement.
test('sql reader: line numbers count from 1 and point at the statement start', function ()
{
    $parsed = g2ml_sqlParse("-- one\n\nSELECT 1;\n\n/* x\ny */\nSELECT 2;");
    assert_same(3, $parsed['statements'][0]['line']);
    assert_same(7, $parsed['statements'][1]['line']);
});

// An unclosed quote or comment is reported and never handed on as SQL.
test('sql reader: an unclosed quote or comment is reported, never run as SQL by the helpers', function ()
{
    $parsed = g2ml_sqlParse("SELECT 1;\nSELECT 'oops;\nSELECT 3;");
    assert_true($parsed['problem'] !== '');
    assert_contains('line 2', $parsed['problem']);
    assert_throws(function ()
    {
        g2ml_sqlReadStatements("SELECT 'oops;");
    }, InvalidArgumentException::class);

    // An unclosed comment is reported too, and only the statements before it are kept.
    $parsed = g2ml_sqlParse("SELECT 1; /* never ends\nSELECT 2;");
    assert_true($parsed['problem'] !== '');
    assert_same(1, count($parsed['statements']));

    // The helper that returns statements must throw when the text is unclosed.
    assert_throws(function ()
    {
        g2ml_sqlReadStatements("SELECT 1 /* open");
    }, InvalidArgumentException::class);
});

// A clean text has an empty problem.
test('sql reader: a clean text has an empty problem', function ()
{
    $parsed = g2ml_sqlParse("SELECT 1;\n");
    assert_same('', $parsed['problem']);
});

// A delimiter set for one block does not carry on after DELIMITER ; resets it.
test('sql reader: a delimiter set for one block does not leak past DELIMITER ;', function ()
{
    $list = g2mlSqlTest_read("DELIMITER //\nSELECT 1; SELECT 2 //\nDELIMITER ;\nSELECT 3; SELECT 4;");
    assert_same(array('SELECT 1; SELECT 2', 'SELECT 3', 'SELECT 4'), $list);
});

// Reading a file that is not there says so and returns nothing.
test('sql reader: reading a file that is not there says so and returns nothing', function ()
{
    $answer = g2ml_sqlReadFile(sys_get_temp_dir() . '/g2ml_no_such_file_' . bin2hex(random_bytes(4)) . '.sql');
    assert_same(false, $answer['ok']);
    assert_same(array(), $answer['statements']);
    assert_true($answer['error'] !== '');
});

// A file is read in the same way as its text.
test('sql reader: a file is read the same as its text', function ()
{
    $path = tempnam(sys_get_temp_dir(), 'g2mlsql');
    file_put_contents($path, "SELECT 1;\nSELECT 2;\n");
    $answer = g2ml_sqlReadFile($path);
    unlink($path);
    assert_same(true, $answer['ok']);
    assert_same(array('SELECT 1', 'SELECT 2'), $answer['statements']);
});

// ============================================================================
// 2. Every .sql file under web/_sql
// ============================================================================

// Check there are SQL files in every folder of the SQL folder.
test('sql reader: there are SQL files to check in every folder of web/_sql', function ()
{
    $files   = g2mlSqlTest_allFiles();
    $folders = array();

    // Note the folder name of each file.
    foreach ($files as $file)
    {
        $folders[basename(dirname($file))] = true;
    }

    // Every expected folder must hold at least one file.
    foreach (array('schema', 'procedures', 'seeds', 'migrations', 'migrations_undo') as $folder)
    {
        assert_true(isset($folders[$folder]), 'No .sql files found in ' . $folder);
    }
});

// Check every SQL file in the project reads cleanly into at least one statement.
test('sql reader: every repository .sql file reads cleanly into at least one statement', function ()
{
    foreach (g2mlSqlTest_allFiles() as $file)
    {
        $parsed = g2ml_sqlParse((string) file_get_contents($file));
        $name   = substr($file, strlen(dirname(__DIR__, 2)) + 1);
        assert_same('', $parsed['problem'], $name . ': ' . $parsed['problem']);
        assert_true(count($parsed['statements']) > 0, $name . ' gave no statements');
    }
});

// Check no statement starts with a comment fragment or a DELIMITER word.
test('sql reader: no statement in any repository .sql file starts with a comment fragment or a DELIMITER word', function ()
{
    foreach (g2mlSqlTest_allFiles() as $file)
    {
        $parsed = g2ml_sqlParse((string) file_get_contents($file));
        $name   = substr($file, strlen(dirname(__DIR__, 2)) + 1);

        // Look at each statement of the file.
        foreach ($parsed['statements'] as $number => $statement)
        {
            $sql = $statement['sql'];
            assert_true($sql !== '', $name . ' statement ' . $number . ' is empty');
            assert_false(strncmp($sql, '--', 2) === 0, $name . ' statement ' . $number . ' starts with --');
            assert_false(strncmp($sql, '#', 1) === 0, $name . ' statement ' . $number . ' starts with #');
            assert_false(preg_match('~^/\*(?![!+])~', $sql) === 1, $name . ' statement ' . $number . ' starts with a block comment');
            assert_false(preg_match('/^DELIMITER\b/i', $sql) === 1, $name . ' statement ' . $number . ' starts with DELIMITER');
            assert_true($statement['terminated'], $name . ' statement ' . $number . ' has no closing delimiter');
        }
    }
});

// Check reading a file twice, or with Windows line endings or a byte-order mark, gives the same statements.
test('sql reader: reading a repository .sql file twice, and with Windows line endings, gives the same statements', function ()
{
    foreach (g2mlSqlTest_allFiles() as $file)
    {
        $text   = (string) file_get_contents($file);
        $name   = substr($file, strlen(dirname(__DIR__, 2)) + 1);
        $first  = g2ml_sqlParse($text);
        $second = g2ml_sqlParse($text);
        $win    = g2ml_sqlParse(str_replace("\n", "\r\n", $text));
        $bom    = g2ml_sqlParse("\xEF\xBB\xBF" . $text);

        // All four readings must give the same statements.
        assert_same($first, $second, $name . ' reads differently the second time');
        assert_same($first['statements'], $win['statements'], $name . ' reads differently with Windows line endings');
        assert_same($first['statements'], $bom['statements'], $name . ' reads differently with a byte-order mark');
    }
});

// Check the statements of each file, put back together, hold the same words as the file.
test('sql reader: the statements of every repository .sql file, put back together, hold the same words as the file', function ()
{
    foreach (g2mlSqlTest_allFiles() as $file)
    {
        $text    = (string) file_get_contents($file);
        $name    = substr($file, strlen(dirname(__DIR__, 2)) + 1);
        $parsed  = g2ml_sqlParse($text);
        $joined  = '';

        // Join the statements back together with their end markers.
        foreach ($parsed['statements'] as $statement)
        {
            $joined = $joined . $statement['sql'] . $statement['delimiter'] . "\n";
        }

        // Reduce the file and the joined statements to just their words.
        $expected = g2mlSqlTest_reduce($text);
        $actual   = g2mlSqlTest_reduce($joined);

        // Empty statements (";;") are the one thing the reader drops on purpose.
        // The independent reduction keeps their extra marks, so they are taken
        // out of both sides before comparing.
        $expected = str_replace(';;', ';', $expected);
        $actual   = str_replace(';;', ';', $actual);

        // If the words differ, find where they first differ.
        if ($expected !== $actual)
        {
            $at = 0;
            $max = min(strlen($expected), strlen($actual));

            // Walk along both texts until the first difference.
            while ($at < $max && $expected[$at] === $actual[$at])
            {
                $at = $at + 1;
            }

            // Fail with a short piece of both texts around the first difference.
            assert_true(false, $name . ' differs near: file "' . substr($expected, max(0, $at - 30), 70) . '" statements "' . substr($actual, max(0, $at - 30), 70) . '"');
        }
    }
});

// Check every statement can be read again on its own and stay one statement.
test('sql reader: every statement of every repository .sql file survives a second reading on its own', function ()
{
    foreach (g2mlSqlTest_allFiles() as $file)
    {
        $parsed = g2ml_sqlParse((string) file_get_contents($file));
        $name   = substr($file, strlen(dirname(__DIR__, 2)) + 1);

        foreach ($parsed['statements'] as $number => $statement)
        {
            // Read alone, with a delimiter the text cannot hold, the statement is still one statement.
            $alone = g2ml_sqlParse("DELIMITER \$\$\n" . $statement['sql'] . "\n\$\$\n");

            // A statement that holds the test's own end marker cannot be tried this way.
            if (str_contains($statement['sql'], '$$'))
            {
                continue;
            }

            // The statement must read again with no problem, as one statement, and unchanged.
            assert_same('', $alone['problem'], $name . ' statement ' . $number . ' re-read: ' . $alone['problem']);
            assert_same(1, count($alone['statements']), $name . ' statement ' . $number . ' re-reads as ' . count($alone['statements']) . ' statements');
            assert_same($statement['sql'], $alone['statements'][0]['sql'], $name . ' statement ' . $number . ' changed when re-read');
        }
    }
});

// Check each stored procedure file gives one DROP and one CREATE PROCEDURE.
test('sql reader: the stored procedure files give one DROP and one CREATE PROCEDURE each', function ()
{
    foreach (glob(dirname(__DIR__, 2) . '/web/_sql/procedures/*.sql') as $file)
    {
        $list    = g2ml_sqlReadFile($file);
        $creates = 0;

        // Count the CREATE PROCEDURE statements in the file.
        foreach ($list['statements'] as $sql)
        {
            if (g2ml_sqlStatementKind($sql) === 'CREATE PROCEDURE')
            {
                $creates = $creates + 1;
                assert_true(substr_count($sql, ';') > 0, basename($file) . ': the procedure body lost its inner semicolons');
                assert_true(preg_match('/\bEND\s*$/i', $sql) === 1, basename($file) . ': the procedure does not end with END');
            }
        }

        // There must be exactly one procedure to create in each file.
        assert_same(1, $creates, basename($file) . ' should create exactly one procedure');
    }
});

// ============================================================================
// 3. Statement kinds, error sentences, safety scan
// ============================================================================

// Check the statement kind comes from the first words and never from a value.
test('sql runner: the statement kind is read from the first words and never holds a value', function ()
{
    assert_same('CREATE TABLE', g2ml_sqlStatementKind("CREATE TABLE IF NOT EXISTS `t` (`a` INT)"));
    assert_same('CREATE PROCEDURE', g2ml_sqlStatementKind("CREATE DEFINER=`root`@`localhost` PROCEDURE `p`() SELECT 1"));
    assert_same('CREATE PROCEDURE', g2ml_sqlStatementKind("CREATE PROCEDURE `p`() SELECT 1"));
    assert_same('CREATE UNIQUE INDEX', g2ml_sqlStatementKind("CREATE UNIQUE INDEX `i` ON `t` (`a`)"));
    assert_same('DROP PROCEDURE', g2ml_sqlStatementKind("DROP PROCEDURE IF EXISTS `p`"));
    assert_same('INSERT', g2ml_sqlStatementKind("insert into `t` values ('secret')"));
    assert_same('ALTER TABLE', g2ml_sqlStatementKind("ALTER TABLE `t` ADD COLUMN `c` INT"));
    assert_same('USE', g2ml_sqlStatementKind("USE `db`"));
    assert_same('CREATE DATABASE', g2ml_sqlStatementKind("CREATE DATABASE IF NOT EXISTS `db`"));
    assert_same('SET', g2ml_sqlStatementKind("/*!40101 */ SET NAMES utf8mb4"));
    assert_same('', g2ml_sqlStatementKind(''));
});

// Check the plain error sentences hold no database text and no value.
test('sql runner: plain error sentences hold no database text and no value', function ()
{
    foreach (array(1050, 1060, 1061, 1062, 1064, 1146, 1054, 1091, 1044, 1045, 1205, 1213, 1451, 2006, 3819, 4025, 0, 9999) as $number)
    {
        $sentence = g2ml_sqlPlainError($number);
        assert_true($sentence !== '');
        assert_false(str_contains($sentence, "'"), 'error ' . $number . ' sentence has a quote');
        assert_false(str_contains($sentence, 'Duplicate entry'));
    }

    // An unknown error number must still name the number.
    assert_contains('9999', g2ml_sqlPlainError(9999));
});

// Check each kind of dangerous statement is found by the safety scan.
test('sql safety scan: each dangerous kind is found', function ()
{
    $cases = array(
        array('DROP DATABASE `x`', 'drop_database'),
        array('drop schema if exists `x`', 'drop_database'),
        array('DROP TABLE IF EXISTS `t`', 'drop_table'),
        array('DROP TEMPORARY TABLE `t`', 'drop_table'),
        array('TRUNCATE TABLE `t`', 'truncate'),
        array('TRUNCATE `t`', 'truncate'),
        array('DELETE FROM `t`', 'delete_without_where'),
        array('delete low_priority from `t`', 'delete_without_where'),
        array('DELETE a FROM `a` JOIN `b` ON a.id = b.id', 'delete_without_where'),
        array("UPDATE `t` SET `a` = 1", 'update_without_where'),
        array("UPDATE IGNORE `t` SET `a` = 1", 'update_without_where'),
        array("GRANT ALL ON *.* TO 'u'@'h'", 'grant'),
        array("SELECT LOAD_FILE('/etc/passwd')", 'file_access'),
        array("LOAD DATA INFILE '/tmp/x' INTO TABLE `t`", 'load_data'),
        array("LOAD DATA LOCAL INFILE '/tmp/x' INTO TABLE `t`", 'load_data'),
        array("SELECT * FROM `t` INTO OUTFILE '/tmp/x'", 'select_into_outfile'),
        array("SELECT 1 INTO DUMPFILE '/tmp/x'", 'select_into_outfile'),
    );

    // Each statement must be flagged with its own kind.
    foreach ($cases as $case)
    {
        $found = g2ml_sqlSafetyScan(array($case[0]));
        $kinds = array_column($found, 'kind');
        assert_true(in_array($case[1], $kinds, true), $case[0] . ' should be flagged ' . $case[1] . ', got ' . implode(',', $kinds));
    }
});

// Check ordinary statements are not flagged.
test('sql safety scan: ordinary statements are not flagged', function ()
{
    $statements = array(
        'CREATE TABLE IF NOT EXISTS `t` (`a` INT, `b` INT NOT NULL DEFAULT 0, `u` TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, FOREIGN KEY (`a`) REFERENCES `o` (`a`) ON DELETE CASCADE ON UPDATE CASCADE)',
        "INSERT INTO `t` (`a`) VALUES (1) ON DUPLICATE KEY UPDATE `a` = 2",
        "INSERT INTO `t` (`a`) SELECT `a` FROM `o`",
        'DELETE FROM `t` WHERE `a` = 1',
        "UPDATE `t` SET `a` = 1 WHERE `b` = 2",
        'SELECT * FROM `t` WHERE `a` = 1 FOR UPDATE',
        "INSERT INTO `t` (`a`) VALUES ('DROP TABLE x; DELETE FROM y; GRANT ALL')",
        "SELECT 'TRUNCATE x', `LOAD_FILE`",
        'ALTER TABLE `t` ADD COLUMN `c` INT',
        "/* DROP TABLE x */ SELECT 1",
        "SELECT 1 -- DELETE FROM `t`",
        'CREATE INDEX `i` ON `t` (`a`)',
    );

    // None of the ordinary statements may be flagged.
    assert_same(array(), g2ml_sqlSafetyScan($statements));
});

// Check the scan looks inside a routine body, piece by piece.
test('sql safety scan: a routine body is looked inside, piece by piece', function ()
{
    $bad = "CREATE PROCEDURE `p`() BEGIN SELECT 1; DELETE FROM `t`; END";
    $ok  = "CREATE PROCEDURE `p`() BEGIN SELECT 1; DELETE FROM `t` WHERE `a` = 1; UPDATE `t` SET `a` = 2 WHERE `b` = 3; INSERT INTO `t` VALUES (1) ON DUPLICATE KEY UPDATE `a` = 1; END";

    // Only the delete without a condition may be found.
    $kinds = array_column(g2ml_sqlSafetyScan(array($bad)), 'kind');
    assert_same(array('delete_without_where'), $kinds);
    assert_same(array(), g2ml_sqlSafetyScan(array($ok)));
});

// Check a DROP inside a routine body, as the undo files have, is found.
test('sql safety scan: a DROP inside a routine body (as the undo files do) is found', function ()
{
    $body  = "CREATE PROCEDURE `p`() BEGIN IF 1 = 1 THEN SELECT 1; ELSE DROP TABLE `t`; END IF; END";
    $kinds = array_column(g2ml_sqlSafetyScan(array($body)), 'kind');
    assert_same(array('drop_table'), $kinds);
});

// Check a finding gives the position and a sentence with no statement text.
test('sql safety scan: a finding carries the position and a sentence with no statement text', function ()
{
    $found = g2ml_sqlSafetyScan(array('SELECT 1', "TRUNCATE TABLE `secret_table_name`"));
    assert_same(1, count($found));
    assert_same(1, $found[0]['index']);
    assert_same('truncate', $found[0]['kind']);
    assert_false(str_contains($found[0]['message'], 'secret_table_name'));
});

// Check the scan reads executable comments as real SQL.
test('sql safety scan: it reads executable comments as real SQL', function ()
{
    $found = g2ml_sqlSafetyScan(array('/*!50000 DROP TABLE `t` */'));
    assert_same(array('drop_table'), array_column($found, 'kind'));
});

test('sql safety scan: reports how many repository files hold dangerous statements, as a baseline that must be read', function ()
{
    // This does not fail the build: migrations legitimately alter and drop
    // things. It proves the scan runs over every real file without error and
    // that the migration undo files are the ones that drop tables.
    $dropsInUndo = 0;
    $dropsInSeeds = 0;

    // Look at every SQL file in the project.
    foreach (g2mlSqlTest_allFiles() as $file)
    {
        $list = g2ml_sqlReadFile($file);
        $kinds = array_column(g2ml_sqlSafetyScan($list['statements']), 'kind');

        // Count the undo files that drop tables, which they are meant to do.
        if (str_contains($file, '/migrations_undo/') && (in_array('drop_table', $kinds, true) || in_array('drop_database', $kinds, true)))
        {
            $dropsInUndo = $dropsInUndo + 1;
        }

        // Count the seed files that drop or empty tables, which they must never do.
        if (str_contains($file, '/seeds/') && (in_array('drop_table', $kinds, true) || in_array('drop_database', $kinds, true) || in_array('truncate', $kinds, true)))
        {
            $dropsInSeeds = $dropsInSeeds + 1;
        }
    }

    // No seed file may drop or empty a table, and the undo files must be seen to drop some.
    assert_same(0, $dropsInSeeds, 'A seed file drops or empties a table');
    assert_true($dropsInUndo > 0, 'The undo files drop helper tables and tables the migrations made; the scan should see that');
});

// ============================================================================
// 4. Round two: MariaDB comments, speed, safe points, session replay, refusal
// ============================================================================

// Check a MariaDB executable comment is kept as a statement and read inside by the kind finder.
test('sql reader: a statement that is wholly a MariaDB executable comment is kept, and read inside by the kind finder', function ()
{
    $list = g2mlSqlTest_read("/*M!100100 SET @x = 1 */;\n/*!40000 USE `x` */;\nSELECT 1;");
    assert_same(3, count($list));
    assert_same('/*M!100100 SET @x = 1 */', $list[0]);
    assert_same('SET', g2ml_sqlStatementKind($list[0]));
    assert_same('USE', g2ml_sqlStatementKind($list[1]));
    assert_same('CREATE DATABASE', g2ml_sqlStatementKind('/*!40100 CREATE DATABASE `y` */'));
    assert_same('USE `x`', g2ml_sqlUnwrapExecutableComment('/*!40000 USE `x` */'));
    assert_same('SELECT 1', g2ml_sqlUnwrapExecutableComment('SELECT 1'));
});

// Check a semicolon inside a MariaDB executable comment does not split it.
test('sql reader: a semicolon inside a MariaDB executable comment does not split it', function ()
{
    $list = g2mlSqlTest_read("/*M!100100 CREATE PROCEDURE `p`() BEGIN SELECT 1; END */;\nSELECT 2;");
    assert_same(2, count($list));
});

// Check a 5 MB statement is read and scanned in under 5 seconds.
test('sql reader: a 5 MB statement is read, and scanned, in under 5 seconds', function ()
{
    $row = "(1,'some text; with -- stuff # here',NULL,1234.5),\n";
    $sql = 'INSERT INTO `t` VALUES ' . str_repeat($row, (int) (5000000 / strlen($row))) . "(0,'x',NULL,0);\nSELECT 1;";

    // Time the reading and the safety scan.
    $started = microtime(true);
    $parsed  = g2ml_sqlParse($sql);
    $scan    = g2ml_sqlSafetyScan(array($parsed['statements'][0]['sql']));
    $seconds = microtime(true) - $started;

    // The big text must give two statements, no problem and no finding, in time.
    assert_same(2, count($parsed['statements']));
    assert_same('', $parsed['problem']);
    assert_same(array(), $scan);
    assert_true($seconds < 5.0, 'Took ' . round($seconds, 2) . ' seconds');
});

// Check a plain schema and seed list holds no state and every position is a safe place to stop.
test('sql classify: a plain schema and seed list is stateless and every position is safe', function ()
{
    $list = array(
        "SET NAMES utf8mb4",
        "SET SESSION sql_mode = 'STRICT_ALL_TABLES'",
        "SET FOREIGN_KEY_CHECKS = 0",
        'CREATE TABLE IF NOT EXISTS `t` (`a` INT)',
        'ALTER TABLE `t` ADD COLUMN `b` INT',
        "INSERT INTO `t` (`a`) VALUES (1)",
        "UPDATE `t` SET `a` = 2 WHERE `a` = 1",
        'DELETE FROM `t` WHERE `a` = 2',
        'DROP INDEX `i` ON `t`',
        'SELECT 1',
    );
    $answer = g2ml_sqlClassify($list);
    assert_same(false, $answer['stateful'], $answer['reason']);
    assert_same(array_fill(0, 11, true), g2ml_sqlSafePoints($list));
});

// Check every kind of state makes the whole list stateful, with a plain reason.
test('sql classify: each kind of state makes the whole list stateful, with a plain reason', function ()
{
    $cases = array(
        'START TRANSACTION',
        'BEGIN',
        'COMMIT',
        'ROLLBACK',
        'SAVEPOINT `a`',
        "XA START 'x'",
        'SET autocommit = 0',
        'SET autocommit = 1',
        'SET SESSION autocommit = 0',
        "SET @g2ml_x = 5",
        'SELECT @g2ml_x',
        'SELECT 1 INTO @g2ml_x',
        "PREPARE s FROM 'SELECT 1'",
        'EXECUTE s',
        'DEALLOCATE PREPARE s',
        "EXECUTE IMMEDIATE 'SELECT 1'",
        'LOCK TABLES `t` WRITE',
        'UNLOCK TABLES',
        'FLUSH TABLES',
        "SELECT GET_LOCK('a', 1)",
        "SELECT RELEASE_LOCK('a')",
        'DO SLEEP(1)',
        'SELECT SLEEP(1)',
        'CREATE TEMPORARY TABLE `t` (`a` INT)',
        'CREATE OR REPLACE TEMPORARY TABLE `t` (`a` INT)',
        'DROP TEMPORARY TABLE `t`',
        'SET GLOBAL max_connections = 10',
        'SET PERSIST max_connections = 10',
        'SET @@GLOBAL.max_connections = 10',
        "SET sql_mode = CONCAT(@@sql_mode, ',x')",
        "SET sql_mode = (SELECT 'x')",
        "SET sql_mode = ''; ",
        'SET autocommit = 1, sql_mode = 1',
        "SET transaction_isolation = 'READ-COMMITTED'",
        'SET PASSWORD = \'x\'',
        'CALL `p`()',
        'DO 1',
        'WITH `c` AS (SELECT 1) SELECT * FROM `c`',
        'ANALYZE TABLE `t`',
        '',
        "CREATE PROCEDURE `p`() BEGIN SET @x = 1; END",
    );

    foreach ($cases as $sql)
    {
        // "SET sql_mode = ''; " reads as a plain setting once the reader has trimmed it; the others must be stateful.
        if ($sql === "SET sql_mode = ''; ")
        {
            continue;
        }

        // Put each statement between two plain ones, and check the list is stateful at its position.
        $answer = g2ml_sqlClassify(array('CREATE TABLE `t` (`a` INT)', $sql, 'INSERT INTO `t` VALUES (1)'));
        assert_same(true, $answer['stateful'], '"' . $sql . '" should make a list stateful');
        assert_same(1, $answer['index']);
        assert_true($answer['reason'] !== '');
        assert_false(str_contains($answer['reason'], 'g2ml_x'), 'The reason repeated a name');
    }
});

// Check quoted user variables and connection-scoped functions make a list stateful, but account names do not.
test('sql classify: quoted user variables and connection-scoped functions make a list stateful, account names do not', function ()
{
    $stateful = array(
        'SELECT @`k`',
        "SELECT @'k'",
        'SELECT @"k"',
        'SET @`k` = 1',
        "SET @'k' = 1",
        'UPDATE `t` SET `a` = @`k` WHERE `b` = 1',
        "SELECT 1 INTO @'k'",
        'SELECT LAST_INSERT_ID()',
        'INSERT INTO `t` VALUES (LAST_INSERT_ID() )',
        'SELECT ROW_COUNT()',
        'SELECT FOUND_ROWS()',
        'SELECT LASTVAL(`s`)',
        'SELECT PREVIOUS VALUE FOR `s`',
        'SELECT `LAST_INSERT_ID`()',
    );

    // Each of these must make the list stateful at the second statement.
    foreach ($stateful as $sql)
    {
        $answer = g2ml_sqlClassify(array('CREATE TABLE `t` (`a` INT)', $sql));
        assert_same(true, $answer['stateful'], '"' . $sql . '" should make a list stateful');
        assert_same(1, $answer['index'], $sql);
    }

    // An account name (a quoted name, then @, then a quoted host) is not a user variable.
    $stateless = array(
        "CREATE DEFINER=`a`@`b` VIEW `v` AS SELECT 1",
        "CREATE DEFINER='u'@'h' VIEW `v` AS SELECT 1",
        'CREATE DEFINER="u"@"h" VIEW `v` AS SELECT 1',
        "CREATE DEFINER = `a` @ `b` VIEW `v` AS SELECT 1",
        "CREATE DEFINER=root@localhost VIEW `v` AS SELECT 1",
        "SELECT 'a@b.com'",
        'SELECT `last_insert_id_col` FROM `t`',
    );

    // Account names must not make a list stateful.
    foreach ($stateless as $sql)
    {
        $answer = g2ml_sqlClassify(array($sql));
        assert_same(false, $answer['stateful'], '"' . $sql . '" should not make a list stateful: ' . $answer['reason']);
    }
});

// Check lock and sleep functions written in backticks are caught.
test('sql classify: lock and sleep functions written in backticks are caught', function ()
{
    foreach (array("SELECT `GET_LOCK`('a', 1)", "SELECT `get_lock`('a', 1)", "DO `RELEASE_LOCK`('a')", 'DO `SLEEP`(1)', 'SELECT `RELEASE_ALL_LOCKS`()', "SELECT `IS_FREE_LOCK`('a')") as $sql)
    {
        assert_same(true, g2ml_sqlClassify(array($sql))['stateful'], $sql);
    }
});

// Check an executable comment that another server would read differently is stateful.
test('sql classify: an executable comment a different server would read another way is stateful', function ()
{
    foreach (array('/*!99999 SELECT */ CALL `p`()', '/*!99999 SELECT */ HANDLER `t` OPEN', '/*M! SELECT */ CALL `p`()', '/*M!100000 SELECT */ HANDLER `t` OPEN', '/*!99999 SELECT */ DO GET_LOCK(1)') as $sql)
    {
        $answer = g2ml_sqlClassify(array($sql));
        assert_same(true, $answer['stateful'], $sql);
    }

    // A statement that is wholly an executable comment (a mysqldump line) stays as before.
    assert_same(false, g2ml_sqlClassify(array('/*!40101 SET NAMES utf8mb4 */'))['stateful']);
    assert_same(false, g2ml_sqlClassify(array('/*!40000 ALTER TABLE `t` DISABLE KEYS */'))['stateful']);
    // The kind with and without executable comments.
    assert_same('SELECT', g2ml_sqlStatementKind('/*!99999 SELECT */ CALL `p`()'));
    assert_same('CALL', g2ml_sqlStatementKind('/*!99999 SELECT */ CALL `p`()', false));
});

// Check USE is stateful only when the runner will run it, and a failed pattern means stateful.
test('sql classify: USE is stateful only when the runner will run it, and a failed pattern means stateful', function ()
{
    assert_same(false, g2ml_sqlClassify(array('USE `x`'))['stateful']);
    assert_same(false, g2ml_sqlClassify(array('USE `x`'), true)['stateful']);
    assert_same(true, g2ml_sqlClassify(array('USE `x`'), false)['stateful']);
    assert_same(true, g2ml_sqlSafePoints(array('SELECT 1', 'USE `x`', 'SELECT 2'), false)[1] === false);
    assert_same(true, g2ml_sqlSafePoints(array('SELECT 1', 'USE `x`', 'SELECT 2'))[1]);

    // Remember the engine's own limits, to put them back afterwards.
    $oldLimit = ini_get('pcre.backtrack_limit');
    $oldJit   = ini_get('pcre.jit');

    // Always put the limits back, even if a check fails.
    try
    {
        ini_set('pcre.jit', '0');

        // Small limits: some stop the kind finder first, some the pattern checks, some none. A statement that holds a real lock call must be stateful at every one.
        foreach (range(1, 12) as $limit)
        {
            ini_set('pcre.backtrack_limit', (string) $limit);
            $answer    = g2ml_sqlClassify(array('SELECT ' . str_repeat('`a`, ', 800) . 'GET_LOCK(1, 1) FROM `t`'));
            assert_same(true, $answer['stateful'], 'limit ' . $limit . ': when the pattern engine gives up the statement must count as stateful');
        }
    }
    finally
    {
        ini_set('pcre.backtrack_limit', (string) $oldLimit);
        ini_set('pcre.jit', (string) $oldJit);
    }

    // Which sentence is given depends on where the engine gave up, so only "stateful" is checked (above).
});

// Check the library's header says what the sorting cannot see.
test('sql classify: the header says what the sorting cannot see', function ()
{
    $library = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/setup/sql_runner.php');

    // The header must name the two things the sorting cannot see.
    assert_contains('CANNOT see inside a stored function', $library);
    assert_contains('on EVERY connection it opens', $library);
});

test('sql classify: re-scanning every repository .sql file keeps the class the files had before the new patterns', function ()
{
    // The files that are stateless today. A new pattern must not turn a real schema, procedure or seed file stateful by accident.
    $stateless = 0;

    // Count the files that hold no state today.
    foreach (g2mlSqlTest_allFiles() as $file)
    {
        $read = g2ml_sqlReadFile($file);

        // Count the file when nothing in it holds state.
        if (g2ml_sqlClassify($read['statements'])['stateful'] === false)
        {
            $stateless = $stateless + 1;
        }
    }

    assert_same(150, $stateless); // Seed 147 (#467). Seed 146 (#466). Seed 145 (#441). Schema 067 and migration 067 (#440). Seeds 132 (#379), 134 (#356, #373), 135 (#351), 136 (#341), 137 (#321), 138 (#315) and 139 (#369) added; schema 064 and seed 140 (#447); seed 141 (#456); seed 142 (#457); seed 143 (D-174); seed 144 (#438).
});

// Check autocommit off, then commit, then more statements, is stateful and never cut.
test('sql classify: autocommit off then commit then more statements is stateful and never cut', function ()
{
    $list = array('CREATE TABLE `t` (`a` INT)', 'SET autocommit = 0', 'INSERT INTO `t` VALUES (1)', 'COMMIT', 'INSERT INTO `t` VALUES (2)');
    $safe = g2ml_sqlSafePoints($list);
    assert_same(array(0 => true, 1 => false, 2 => false, 3 => false, 4 => false, 5 => true), $safe);
});

// Check an XA file, a SET built with EXECUTE, and a file with variables are all stateful.
test('sql classify: an XA file, a file that builds a SET with EXECUTE, and a file with @variables are stateful', function ()
{
    assert_true(g2ml_sqlClassify(array("XA START 'a'", 'INSERT INTO `t` VALUES (1)', "XA END 'a'", "XA PREPARE 'a'", "XA COMMIT 'a'"))['stateful']);

    // The shape of the 00x_migrate_* files: a SET built as text and run.
    $built = array("SET @g2ml_opt = 'SET SESSION optimizer_switch=\"subquery_cache=off\"'", 'PREPARE `s` FROM @g2ml_opt', 'EXECUTE `s`', 'DEALLOCATE PREPARE `s`', 'INSERT INTO `t` VALUES (1)');
    assert_true(g2ml_sqlClassify($built)['stateful']);
    assert_same(array(0 => true, 1 => false, 2 => false, 3 => false, 4 => false, 5 => true), g2ml_sqlSafePoints($built));

    // A file with a variable set and then read is stateful too.
    assert_true(g2ml_sqlClassify(array('SET @a = 1', 'SELECT @a'))['stateful']);
});

// Check a SET is plain only with an allowed session variable and a fixed value.
test('sql classify: a SET is plain only with an allowed session variable and a fixed value', function ()
{
    foreach (array(
        'SET NAMES utf8mb4',
        "SET NAMES 'utf8mb4' COLLATE 'utf8mb4_unicode_ci'",
        'SET CHARACTER SET utf8mb4',
        "SET sql_mode = ''",
        "SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_DATE'",
        "SET @@session.time_zone = '+00:00'",
        "SET time_zone = '+00:00'",
        'SET FOREIGN_KEY_CHECKS = 0',
        'SET unique_checks = OFF',
        'SET sql_notes = 0, sql_safe_updates = 1',
        'SET group_concat_max_len = 1000000',
        "/*!40101 SET sql_mode = 'NO_AUTO_VALUE_ON_ZERO' */",
        "SET SESSION optimizer_switch = 'subquery_cache=off'",
    ) as $sql)
    {
        assert_true(g2ml_sqlPlainSessionSet($sql), $sql . ' should be plain');
    }

    // These statements must not count as plain.
    foreach (array(
        'SET autocommit = 0',
        "SET GLOBAL sql_mode = ''",
        "SET PERSIST sql_mode = ''",
        "SET sql_mode = CONCAT('a', 'b')",
        "SET sql_mode = (SELECT 'a')",
        "SET sql_mode = @x",
        'SET @x = 1',
        "SET SESSION not_an_allowed_name = 1",
        'SET transaction_isolation = 1',
        "SET sql_mode = '', autocommit = 0",
        "SET NAMES utf8mb4; DROP TABLE `t`",
        "SET sql_mode = 'a' 'b'",
        'SELECT 1',
    ) as $sql)
    {
        assert_false(g2ml_sqlPlainSessionSet($sql), $sql . ' must not be plain');
    }
});

// Check every repository file has a safe start and end, and the migration files are stateful.
test('sql classify: every repository .sql file has a safe start and end, and the migration files are stateful', function ()
{
    $sawUnsafe = false;

    // Look at the safe points of every file.
    foreach (g2mlSqlTest_allFiles() as $file)
    {
        $read = g2ml_sqlReadFile($file);
        $safe = g2ml_sqlSafePoints($read['statements']);
        $last = count($read['statements']);
        assert_same(true, $safe[0]);
        assert_same(true, $safe[$last]);

        // Note whether any position in the file is unsafe.
        if (in_array(false, $safe, true))
        {
            $sawUnsafe = true;
        }
    }

    // At least one repository file must be stateful.
    assert_true($sawUnsafe, 'No repository file is stateful, which is not credible: migrations 001 to 008 use transactions and variables');
});

// Check only plain constant session settings are replayed, in order, and only those before the position.
test('sql session replay: only plain constant session settings come back, in order, and only those before the position', function ()
{
    $list = array(
        "SET SESSION sql_mode = ''",
        'SET NAMES utf8mb4',
        "SET time_zone = '+00:00'",
        "SET @@session.foreign_key_checks = 0",
        "SET @user_var = 5",
        "SET GLOBAL max_connections = 10",
        "/*!40101 SET sql_mode = 'STRICT_ALL_TABLES' */",
        'SELECT 1',
        "SET sql_mode = ''",
        "SET sql_mode = CONCAT(@@sql_mode, ',x')",
        'SET autocommit = 0',
        "SET SESSION sql_mode = (SELECT 'x')",
    );

    assert_same(array(0, 1, 2, 3, 6), g2ml_sqlSessionReplay($list, 8));
    assert_same(array(0, 1), g2ml_sqlSessionReplay($list, 2));
    assert_same(array(), g2ml_sqlSessionReplay($list, 0));
    // A SET with a function call, a variable or autocommit is never replayed.
    assert_same(array(0, 1, 2, 3, 6, 8), g2ml_sqlSessionReplay($list, 99));
});

// Check carrying on after a failure is refused unless the content is marked seeds-only.
test('sql runner: carrying on after a failure is refused unless the content is marked seeds-only', function ()
{
    $connection = mysqli_init();

    // Asking to carry on without saying the content is seeds-only must throw.
    assert_throws(function () use ($connection)
    {
        g2ml_sqlRunStatements($connection, array('DO 1'), 0, array('stopOnError' => false));
    }, InvalidArgumentException::class);

    // Saying the content is not seeds-only must throw too.
    assert_throws(function () use ($connection)
    {
        g2ml_sqlRunStatements($connection, array('DO 1'), 0, array('stopOnError' => false, 'seedsOnly' => false));
    }, InvalidArgumentException::class);
});

// Check a connection lost mid-statement says the statement may already have run.
test('sql runner: a connection lost mid-statement says the statement may already have run', function ()
{
    foreach (array(2006, 2013) as $number)
    {
        $sentence = g2ml_sqlPlainError($number);
        assert_contains('may already have run', $sentence);
        assert_contains('twice', $sentence);
    }

    // A different error must not say that.
    assert_false(str_contains(g2ml_sqlPlainError(2003), 'may already have run'));
});

// Check a WHERE only inside brackets does not count.
test('sql safety scan: a WHERE only inside brackets does not count', function ()
{
    $statements = array(
        'UPDATE `t` SET `a` = (SELECT `b` FROM `u` WHERE `u`.`id` = 1)',
        'DELETE FROM `t` ORDER BY (SELECT `x` FROM `u` WHERE `y` = 1) LIMIT 5',
        'DELETE FROM `t` WHERE `a` IN (SELECT `a` FROM `u`)',
        'UPDATE `t` SET `a` = 1 WHERE (`b` = 2)',
    );
    $found = g2ml_sqlSafetyScan($statements);
    assert_same(array(array(0, 'update_without_where'), array(1, 'delete_without_where')), array_map(function ($f)
    {
        return array($f['index'], $f['kind']);
    }, $found));
});

// Check the safety scan copes with no space after a backticked name.
test('sql safety scan: no space after a backticked name', function ()
{
    $kinds = array_column(g2ml_sqlSafetyScan(array('UPDATE`t`SET`a`=1')), 'kind');
    assert_same(array('update_without_where'), $kinds);
    $kinds = array_column(g2ml_sqlSafetyScan(array('DELETE`t`FROM`t`')), 'kind');
    assert_same(array('delete_without_where'), $kinds);
    assert_same(array(), g2ml_sqlSafetyScan(array('UPDATE`t`SET`a`=1 WHERE`b`=2', 'DELETE FROM`t`WHERE`b`=2')));
});

// Check DROP TABLES and the newer kinds are each found in their own words.
test('sql safety scan: DROP TABLES, and the new kinds, each in its own words', function ()
{
    $cases = array(
        array('DROP TABLES `a`, `b`', 'drop_table'),
        array('ALTER TABLE `t` DROP COLUMN `c`', 'alter_drop'),
        array('ALTER TABLE `t` DROP `c`', 'alter_drop'),
        array('ALTER TABLE `t` DROP INDEX `i`', 'alter_drop'),
        array('ALTER TABLE `t` DROP KEY `i`', 'alter_drop'),
        array('ALTER TABLE `t` DROP FOREIGN KEY `f`', 'alter_drop'),
        array('ALTER TABLE `t` DROP PRIMARY KEY', 'alter_drop'),
        array('ALTER TABLE `t` ADD COLUMN `d` INT, DROP COLUMN `c`', 'alter_drop'),
        array('DROP INDEX `i` ON `t`', 'alter_drop'),
        array("REVOKE ALL ON *.* FROM 'u'@'h'", 'revoke'),
        array("CREATE USER 'u'@'h' IDENTIFIED BY 'x'", 'create_user'),
        array("DROP USER 'u'@'h'", 'drop_user'),
        array("ALTER USER 'u'@'h' IDENTIFIED BY 'x'", 'alter_user'),
        array("SET PASSWORD FOR 'u'@'h' = 'x'", 'set_password'),
        array('DROP VIEW IF EXISTS `v`', 'drop_view'),
        array('RENAME TABLE `a` TO `b`', 'rename_table'),
        array('ALTER TABLE `a` RENAME TO `b`', 'rename_table'),
        array('ALTER TABLE `a` RENAME AS `b`', 'rename_table'),
        array('REPLACE INTO `t` (`a`) VALUES (1)', 'replace'),
        array('REPLACE `t` (`a`) VALUES (1)', 'replace'),
        array('DROP PROCEDURE IF EXISTS `p`', 'drop_procedure'),
        array('DROP FUNCTION `f`', 'drop_function'),
        array('DROP TRIGGER `g`', 'drop_trigger'),
        array('DROP EVENT `e`', 'drop_event'),
        array("PREPARE s FROM 'SELECT 1'", 'dynamic_sql'),
        array("PREPARE `s` FROM @q", 'dynamic_sql'),
        array("EXECUTE IMMEDIATE 'SELECT 1'", 'dynamic_sql'),
    );

    // Each statement must be flagged with its own kind.
    foreach ($cases as $case)
    {
        $kinds = array_column(g2ml_sqlSafetyScan(array($case[0])), 'kind');
        assert_true(in_array($case[1], $kinds, true), $case[0] . ' should be flagged ' . $case[1] . ', got ' . implode(',', $kinds));
    }
});

// Check harmless statements that look a little like the new kinds are not flagged.
test('sql safety scan: harmless statements that look a little like the new kinds are not flagged', function ()
{
    $statements = array(
        'ALTER TABLE `t` ADD COLUMN `c` INT',
        'ALTER TABLE `t` ALTER COLUMN `c` DROP DEFAULT',
        'ALTER TABLE `t` ADD INDEX `i` (`a`)',
        'SELECT TRUNCATE(1.5, 0)',
        "SELECT REPLACE(`a`, 'x', 'y') FROM `t`",
        "UPDATE `t` SET `a` = REPLACE(`a`, 'x', 'y') WHERE `b` = 1",
        "INSERT INTO `t` (`a`) VALUES ('PREPARE s FROM x')",
        'EXECUTE s',
        'DEALLOCATE PREPARE s',
        'CREATE TRIGGER `g` BEFORE UPDATE ON `t` FOR EACH ROW SET NEW.`a` = 1',
        'CREATE TRIGGER `g` AFTER DELETE ON `t` FOR EACH ROW INSERT INTO `log` SELECT 1 FROM `t`',
        'SELECT 1 FROM `t` WHERE `a` = 5--3',
    );

    // None of these harmless statements may be flagged.
    assert_same(array(), g2ml_sqlSafetyScan($statements));
});

test('sql safety scan: two dashes with no space after are not a comment, in the scan as in the reader', function ()
{
    // The old scan took "--" as a comment to the end of the line and lost the WHERE.
    assert_same(array(), g2ml_sqlSafetyScan(array("UPDATE `t` SET `a` = 5--3\n WHERE `b` = 1")));

    // A real comment hides a WHERE that is only in the comment.
    $kinds = array_column(g2ml_sqlSafetyScan(array("DELETE FROM `t` -- WHERE `a` = 1")), 'kind');
    assert_same(array('delete_without_where'), $kinds);
});

// Check MariaDB executable comments are read inside.
test('sql safety scan: MariaDB executable comments are read inside', function ()
{
    $kinds = array_column(g2ml_sqlSafetyScan(array('/*M!100100 DROP TABLE `t` */')), 'kind');
    assert_same(array('drop_table'), $kinds);
    $kinds = array_column(g2ml_sqlSafetyScan(array('/*!50000 TRUNCATE `t` */')), 'kind');
    assert_same(array('truncate'), $kinds);
});

// Check a routine body is searched everywhere, not only after certain words.
test('sql safety scan: a routine body is searched everywhere, not only after BEGIN, THEN, ELSE, DO or LOOP', function ()
{
    $bodies = array(
        array('CREATE PROCEDURE `p`() DROP TABLE `t`', 'drop_table'),
        array('CREATE PROCEDURE `p`() TRUNCATE TABLE `t`', 'truncate'),
        array('CREATE PROCEDURE `p`() BEGIN NOT ATOMIC DROP TABLE `t`; END', 'drop_table'),
        array('CREATE PROCEDURE `p`() BEGIN REPEAT TRUNCATE `t`; UNTIL 1 END REPEAT; END', 'truncate'),
        array('CREATE PROCEDURE `p`() BEGIN DECLARE EXIT HANDLER FOR SQLEXCEPTION DROP TABLE `t`; SELECT 1; END', 'drop_table'),
        array('CREATE PROCEDURE `p`() BEGIN DECLARE CONTINUE HANDLER FOR 1062 DELETE FROM `t`; SELECT 1; END', 'delete_without_where'),
        array('CREATE PROCEDURE `p`() BEGIN WHILE 1 DO REPLACE INTO `t` VALUES (1); END WHILE; END', 'replace'),
        array("CREATE PROCEDURE `p`() BEGIN SET @q = 'x'; PREPARE s FROM @q; END", 'dynamic_sql'),
        array('CREATE PROCEDURE `p`() BEGIN ALTER TABLE `t` DROP COLUMN `c`; END', 'alter_drop'),
        array('CREATE DEFINER=`root`@`localhost` PROCEDURE `p`() BEGIN CASE WHEN 1 THEN GRANT ALL ON *.* TO `u`; END CASE; END', 'grant'),
        array('CREATE FUNCTION `f`() RETURNS INT BEGIN DROP TABLE `t`; RETURN 1; END', 'drop_table'),
        array('CREATE TRIGGER `g` BEFORE INSERT ON `t` FOR EACH ROW BEGIN DELETE FROM `u`; END', 'delete_without_where'),
        array('CREATE EVENT `e` ON SCHEDULE EVERY 1 DAY DO TRUNCATE TABLE `t`', 'truncate'),
        array('/*!50003 CREATE PROCEDURE `p`() BEGIN DROP TABLE `t`; END */', 'drop_table'),
    );

    // Each routine body must be flagged with its own kind.
    foreach ($bodies as $case)
    {
        $kinds = array_column(g2ml_sqlSafetyScan(array($case[0])), 'kind');
        assert_true(in_array($case[1], $kinds, true), $case[0] . ' should be flagged ' . $case[1] . ', got ' . implode(',', $kinds));
    }
});

// Check a routine body with only safe statements is not flagged, and a kind is reported once per statement.
test('sql safety scan: a routine body with only safe statements is not flagged, and a kind is reported once per statement', function ()
{
    $safe = 'CREATE PROCEDURE `p`() BEGIN DECLARE v INT DEFAULT 0; SELECT TRUNCATE(1.5, 0); UPDATE `t` SET `a` = 1 WHERE `b` = 2; INSERT INTO `t` VALUES (1) ON DUPLICATE KEY UPDATE `a` = 2; END';
    assert_same(array(), g2ml_sqlSafetyScan(array($safe)));

    // Two drops of the same kind in one statement are reported once.
    $twice = 'CREATE PROCEDURE `p`() BEGIN DROP TABLE `a`; DROP TABLE `b`; END';
    assert_same(1, count(g2ml_sqlSafetyScan(array($twice))));
});

// Check the list of kinds is the one the manifest builder is told about.
test('sql safety scan: the list of kinds is the one the manifest builder is told about', function ()
{
    $expected = array(
        'drop_database', 'drop_table', 'truncate', 'grant', 'revoke', 'create_user', 'drop_user', 'alter_user', 'rename_user', 'set_password',
        'create_role', 'drop_role', 'set_default_role', 'install_plugin', 'set_global', 'create_server', 'drop_view', 'drop_sequence', 'drop_tablespace',
        'rename_table', 'replace', 'drop_procedure', 'drop_function', 'drop_trigger', 'drop_event', 'dynamic_sql', 'load_data',
        'delete_without_where', 'update_without_where', 'file_access', 'select_into_outfile', 'alter_drop', 'alter_engine', 'truncate_partition', 'discard_tablespace', 'scan_failed',
    );
    assert_same($expected, g2ml_sqlScanKinds());
    assert_same(count($expected), count(array_unique($expected)));
});


// ============================================================================
// 5. Round three: the scan additions
// ============================================================================

/**
 * The kinds a list of statements gets, as a list of names.
 *
 * @param  array<int, string> $list
 * @return array<int, string>
 */
function g2mlSqlTest_kinds(array $list): array
{
    return array_column(g2ml_sqlSafetyScan($list), 'kind');
}

// Check each of the added kinds is found.
test('sql safety scan: the added kinds are each found', function ()
{
    $cases = array(
        array('ALTER TABLE `t` ENGINE = InnoDB', 'alter_engine'),
        array('ALTER TABLE `t` ENGINE=MyISAM, ADD COLUMN `c` INT', 'alter_engine'),
        array('ALTER TABLE `t` TRUNCATE PARTITION `p1`', 'truncate_partition'),
        array('ALTER TABLE `t` TRUNCATE PARTITION ALL', 'truncate_partition'),
        array('ALTER TABLE `t` DISCARD TABLESPACE', 'discard_tablespace'),
        array('ALTER TABLE `t` DISCARD PARTITION `p1` TABLESPACE', 'discard_tablespace'),
        array('ALTER TABLE `t` DROP PARTITION `p1`', 'alter_drop'),
        array('ALTER TABLE `a` RENAME `b`', 'rename_table'),
        array('ALTER TABLE `a` RENAME TO `b`', 'rename_table'),
        array('ALTER TABLE `a` RENAME AS `b`', 'rename_table'),
        array('ALTER TABLE `a` ADD COLUMN `x` INT, RENAME TO `b`', 'rename_table'),
        array('CREATE OR REPLACE TABLE `t` (`a` INT)', 'drop_table'),
        array('RENAME USER `a`@`h` TO `b`@`h`', 'rename_user'),
        array('CREATE ROLE `r`', 'create_role'),
        array('CREATE OR REPLACE ROLE `r`', 'create_role'),
        array('DROP ROLE `r`', 'drop_role'),
        array("SET DEFAULT ROLE `r` TO `u`@`h`", 'set_default_role'),
        array("INSTALL PLUGIN `p` SONAME 'x.so'", 'install_plugin'),
        array("INSTALL COMPONENT 'file://x'", 'install_plugin'),
        array("UNINSTALL PLUGIN `p`", 'install_plugin'),
        array("SET GLOBAL max_connections = 10", 'set_global'),
        array("SET PERSIST max_connections = 10", 'set_global'),
        array("SET @@GLOBAL.max_connections = 10", 'set_global'),
        array("SELECT @@global.max_connections", 'set_global'),
        array("CREATE SERVER `s` FOREIGN DATA WRAPPER mysql OPTIONS (HOST 'x')", 'create_server'),
        array('DROP SERVER `s`', 'create_server'),
        array('DROP SEQUENCE `q`', 'drop_sequence'),
        array('DROP TABLESPACE `ts`', 'drop_tablespace'),
        array('DROP UNDO TABLESPACE `ts`', 'drop_tablespace'),
    );

    // Each statement must be flagged with its own kind.
    foreach ($cases as $case)
    {
        $kinds = g2mlSqlTest_kinds(array($case[0]));
        assert_true(in_array($case[1], $kinds, true), $case[0] . ' should be flagged ' . $case[1] . ', got ' . implode(',', $kinds));
    }
});

// Check ALTER EVENT and the body of a split mysqldump-style CREATE are scanned.
test('sql safety scan: ALTER EVENT and the body of a mysqldump-style split CREATE are scanned', function ()
{
    assert_true(in_array('drop_table', g2mlSqlTest_kinds(array('ALTER EVENT `e` DO DROP TABLE `t`')), true));
    assert_true(in_array('truncate', g2mlSqlTest_kinds(array('ALTER EVENT `e` ON SCHEDULE EVERY 1 DAY DO TRUNCATE TABLE `t`')), true));

    // The split CREATE PROCEDURE is read as one, and its DROP is found.
    $dump = 'CREATE /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 PROCEDURE `p`() BEGIN DROP TABLE `t`; END */';
    assert_true(in_array('drop_table', g2mlSqlTest_kinds(array($dump)), true));
    assert_same('CREATE PROCEDURE', g2ml_sqlStatementKind($dump));

    // The split CREATE TRIGGER is read as one, and its DELETE without a condition is found.
    $trigger = 'CREATE /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `g` BEFORE INSERT ON `t` FOR EACH ROW BEGIN DELETE FROM `u`; END */';
    assert_true(in_array('delete_without_where', g2mlSqlTest_kinds(array($trigger)), true));
});

// Check the kind finder reads executable comments as SQL.
test('sql safety scan: the kind finder reads executable comments as SQL', function ()
{
    assert_same('CREATE PROCEDURE', g2ml_sqlStatementKind('/*!50003 CREATE*/ /*!50020 DEFINER=`a`@`b`*/ /*!50003 PROCEDURE `p`() SELECT 1 */'));
    assert_same('USE', g2ml_sqlStatementKind('/*M!100100 USE `x` */'));
    assert_same('SET', g2ml_sqlStatementKind("/*!40101 SET NAMES utf8mb4 */"));
    assert_same('INSERT', g2ml_sqlStatementKind("/* a note */ INSERT INTO `t` VALUES (1)"));
});

test('sql safety scan: a version-gated comment is read both with and without its content', function ()
{
    // With the comment's content the WHERE is there; a server that does not run it has none.
    assert_true(in_array('delete_without_where', g2mlSqlTest_kinds(array('DELETE FROM `t` /*!50000 WHERE `a` = 1 */')), true));
    assert_true(in_array('delete_without_where', g2mlSqlTest_kinds(array('DELETE FROM `t` /*M!100100 WHERE `a` = 1 */')), true));
    assert_true(in_array('update_without_where', g2mlSqlTest_kinds(array('UPDATE `t` SET `a` = 1 /*!50000 WHERE `b` = 1 */')), true));

    // A DROP that only exists inside the comment is found from the "with content" reading.
    assert_true(in_array('drop_table', g2mlSqlTest_kinds(array('/*!50000 DROP TABLE `t` */')), true));

    // A real WHERE outside the comment is a WHERE in both readings.
    assert_same(array(), g2mlSqlTest_kinds(array('DELETE FROM `t` WHERE `a` = 1 /*!50000 AND `b` = 2 */')));
});

// Check WITH, SET STATEMENT, ANALYZE and EXPLAIN ANALYZE in front of a statement are looked past.
test('sql safety scan: WITH, SET STATEMENT, ANALYZE and EXPLAIN ANALYZE in front of a statement are looked past', function ()
{
    $bad = array(
        'WITH `c` AS (SELECT 1) DELETE FROM `t`',
        'WITH RECURSIVE `c` AS (SELECT 1 UNION SELECT 2), `d` AS (SELECT 3) DELETE FROM `t`',
        'WITH `c` AS (SELECT 1) UPDATE `t` SET `a` = 1',
        'SET STATEMENT max_statement_time = 1 FOR DELETE FROM `t`',
        'SET STATEMENT max_statement_time = 1 FOR UPDATE `t` SET `a` = 1',
        'ANALYZE DELETE FROM `t`',
        'EXPLAIN ANALYZE UPDATE `t` SET `a` = 1',
        'ANALYZE FORMAT=JSON DELETE FROM `t`',
        'SET STATEMENT max_statement_time = 1 FOR DROP TABLE `t`',
    );

    // Each of these must give at least one finding.
    foreach ($bad as $sql)
    {
        assert_true(count(g2ml_sqlSafetyScan(array($sql))) > 0, $sql . ' should be flagged');
    }

    // These have a condition or do not run the statement, so they are fine.
    $fine = array(
        'WITH `c` AS (SELECT 1) DELETE FROM `t` WHERE `a` IN (SELECT `a` FROM `c`)',
        'SET STATEMENT max_statement_time = 1 FOR DELETE FROM `t` WHERE `a` = 1',
        'ANALYZE TABLE `t`',
        'WITH `c` AS (SELECT 1) SELECT * FROM `c`',
        'EXPLAIN DELETE FROM `t`',
    );

    // EXPLAIN without ANALYZE does not run the statement; it is not looked past.
    foreach ($fine as $sql)
    {
        assert_same(array(), g2ml_sqlSafetyScan(array($sql)), $sql . ' should not be flagged');
    }
});

// Check a DROP IF EXISTS of something the same list creates is not flagged, but other drops are.
test('sql safety scan: a DROP IF EXISTS of something the same list creates is not flagged, other drops are', function ()
{
    $list = array(
        'DROP PROCEDURE IF EXISTS `p`',
        "CREATE PROCEDURE `p`() BEGIN SELECT 1; END",
        'DROP FUNCTION IF EXISTS `f`',
        'CREATE DEFINER=`root`@`localhost` FUNCTION `f`() RETURNS INT RETURN 1',
        'DROP TRIGGER IF EXISTS `g`',
        'CREATE TRIGGER `g` BEFORE INSERT ON `t` FOR EACH ROW SET NEW.`a` = 1',
        'DROP EVENT IF EXISTS `e`',
        'CREATE EVENT `e` ON SCHEDULE EVERY 1 DAY DO SELECT 1',
        'DROP TEMPORARY TABLE IF EXISTS `tmp`',
        'CREATE TEMPORARY TABLE `tmp` (`a` INT)',
        'DROP PROCEDURE IF EXISTS `db`.`q`',
        'CREATE PROCEDURE `db`.`q`() SELECT 1',
    );

    // The list that creates what it drops must have no findings.
    assert_same(array(), g2ml_sqlSafetyScan($list));

    // Not created in the list, or no IF EXISTS: still reported.
    assert_same(array('drop_procedure'), g2mlSqlTest_kinds(array('DROP PROCEDURE IF EXISTS `other`', 'CREATE PROCEDURE `p`() SELECT 1')));
    assert_same(array('drop_procedure'), g2mlSqlTest_kinds(array('DROP PROCEDURE `p`', 'CREATE PROCEDURE `p`() SELECT 1')));
    assert_same(array('drop_table'), g2mlSqlTest_kinds(array('DROP TEMPORARY TABLE IF EXISTS `x`', 'CREATE TEMPORARY TABLE `tmp` (`a` INT)')));
    assert_same(array('drop_function'), g2mlSqlTest_kinds(array('DROP FUNCTION IF EXISTS `p`', 'CREATE PROCEDURE `p`() SELECT 1')));
});

// Check a 1 MB ALTER TABLE is scanned quickly and correctly.
test('sql safety scan: a 1 MB ALTER TABLE is scanned quickly and correctly, with no scan_failed', function ()
{
    $clauses = str_repeat(' ADD COLUMN `column_with_a_long_name` INT NULL DEFAULT NULL,', 20000);
    $drop    = 'ALTER TABLE `t`' . $clauses . ' DROP COLUMN `x`';
    $rename  = 'ALTER TABLE `t`' . $clauses . ' RENAME TO `u`';
    $engine  = 'ALTER TABLE `t`' . $clauses . ' ADD COLUMN `y` INT, ENGINE = InnoDB';
    $plain   = 'ALTER TABLE `t`' . $clauses . ' ADD COLUMN `y` INT';
    assert_true(strlen($drop) > 1000000);

    // Time the four scans.
    $started = microtime(true);
    $kinds   = array(g2mlSqlTest_kinds(array($drop)), g2mlSqlTest_kinds(array($rename)), g2mlSqlTest_kinds(array($engine)), g2mlSqlTest_kinds(array($plain)));
    $seconds = microtime(true) - $started;

    // Each long statement must give its own kind, and the plain one none, in time.
    assert_same(array('alter_drop'), $kinds[0]);
    assert_same(array('rename_table'), $kinds[1]);
    assert_same(array('alter_engine'), $kinds[2]);
    assert_same(array(), $kinds[3]);
    assert_true($seconds < 5.0, 'Took ' . round($seconds, 2) . ' seconds');
});

// Check that when the pattern engine gives up, the statement is reported as failed, never as clean.
test('sql safety scan: when the pattern engine gives up, the statement is reported as scan_failed, never as clean', function ()
{
    $oldLimit = ini_get('pcre.backtrack_limit');
    $oldJit   = ini_get('pcre.jit');

    // Always put the engine's limits back afterwards.
    try
    {
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1');
        $kinds = g2mlSqlTest_kinds(array('ALTER TABLE `t` ' . str_repeat('ADD COLUMN `c` INT, ', 500) . 'DROP COLUMN `x`'));
    }
    finally
    {
        ini_set('pcre.backtrack_limit', (string) $oldLimit);
        ini_set('pcre.jit', (string) $oldJit);
    }

    // The result must say the scan failed.
    assert_true(in_array('scan_failed', $kinds, true), 'Got: ' . implode(',', $kinds));
});

// Check per-kind counts over the repository files, with no failed scan and nothing in the seeds that drops or empties.
test('sql safety scan: per-kind counts over the repository files, and no scan_failed, no kind in the seeds that drops or empties', function ()
{
    $perKind = array();

    // Scan every SQL file of the project.
    foreach (g2mlSqlTest_allFiles() as $file)
    {
        $read     = g2ml_sqlReadFile($file);
        $folder   = basename(dirname($file));
        $findings = g2ml_sqlSafetyScan($read['statements']);

        // Look at each finding of the file.
        foreach ($findings as $finding)
        {
            assert_true($finding['kind'] !== 'scan_failed', basename($file) . ' statement ' . $finding['index'] . ' could not be scanned');

            // Seed files must not hold any statement that drops or empties.
            if ($folder === 'seeds')
            {
                assert_false(in_array($finding['kind'], array('drop_database', 'drop_table', 'truncate', 'drop_procedure', 'drop_function', 'drop_trigger', 'drop_event', 'drop_view', 'alter_drop', 'rename_table', 'grant', 'revoke', 'set_global'), true), basename($file) . ' reports ' . $finding['kind']);
            }

            // Remember which files reported each kind.
            $perKind[$finding['kind']][$folder . '/' . basename($file)] = true;
        }
    }

    // Nothing in the repository's own files creates a user, a role, a plugin or a server.
    foreach (array('create_user', 'drop_user', 'alter_user', 'rename_user', 'set_password', 'create_role', 'drop_role', 'set_default_role', 'install_plugin', 'set_global', 'create_server', 'grant', 'revoke', 'file_access', 'load_data', 'select_into_outfile', 'drop_database') as $never)
    {
        $neverFiles = array(); // No file names unless some file reported this kind.
        if (isset($perKind[$never])) // A file did report this kind.
        {
            $neverFiles = $perKind[$never]; // Use its file names in the failure message.
        }
        assert_false(isset($perKind[$never]), 'A repository file reports ' . $never . ': ' . implode(', ', array_keys($neverFiles)));
    }
});
