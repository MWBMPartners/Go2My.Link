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
 * 🧪 Two-server tests — two routes, one result (L6, #383)
 * ============================================================================
 *
 * The same invented old data is moved into two brand new sites on the NEW
 * server, by the two routes the project has:
 *
 *   route A  "same server": the old tables are loaded straight onto the new
 *            server and the existing move reads them there (the command-line
 *            and phpMyAdmin route that exists today);
 *   route B  "copy": the old tables are on the OLD server, and the wizard's
 *            copier brings them into a temporary database on the new server
 *            first, then the same move runs on that copy.
 *
 * The two new sites must then hold the same rows. Every table the move writes
 * to is compared column by column. The only differences allowed are the
 * columns listed below in G2ML_TS_ALLOWED_DIFFERENCES, each with its reason.
 * It is run for both invented fixtures: the old one the move was first built
 * on (tests/fixtures/legacy_mwlink_fixture.sql) and the one shaped like the
 * 2026-12-08 export (with the one empty organisation handle it holds put
 * right first, which the check before moving demands).
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383 (L6)
 * ============================================================================
 */

declare(strict_types=1);

/**
 * The columns that may differ between the two routes, as "table.column" =>
 * the reason. Anything else that differs fails the test.
 *
 * @return array<string, string>
 */
function g2ml_ts_allowed_differences(): array
{
    return [
        'tblUsers.passwordHash' => 'a moved account gets a new random placeholder password in every run (the owner must reset it), so two runs can never match',
    ];
}

/**
 * The tables the move writes to.
 *
 * @return array<int, string>
 */
function g2ml_ts_moved_tables(): array
{
    return ['tblOrganisations', 'tblOrgShortDomains', 'tblUsers', 'tblUserAccountTypes', 'tblCategories', 'tblShortURLs', 'tblSettings', 'tblActivityLog', 'tblLegacyImportMap', 'tblLegacyImportSkipped'];
}

/**
 * A value that is a date and time put there while the test ran (the move
 * stamps the time it ran on the rows it makes) is replaced by a fixed word, so
 * that two runs a minute apart can be compared. Any other value is kept as it
 * is: a date from the old data that came across differently still shows up.
 *
 * @param  mixed $value
 * @return mixed
 */
function g2ml_ts_normalise_time(mixed $value): mixed
{
    global $g2mlTs;

    // Only text that starts like a date and time can be a stamp from the run.
    if (!is_string($value) || preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d/', $value) !== 1)
    {
        return $value;
    }

    // Read the text as a UTC time, so the check does not depend on this machine's time zone.
    $moment = strtotime(substr($value, 0, 19) . ' UTC');

    // A time within an hour of the test run is a stamp the move made, so it is replaced by a fixed word.
    if ($moment !== false && $moment >= ($g2mlTs['startedAt'] - 3600) && $moment <= (time() + 3600))
    {
        return '<time of the run>';
    }

    return $value;
}

/**
 * One checksum for every column of one table, rows taken in the order of every
 * column, so two sites can be compared column by column.
 *
 * @param  mysqli $site
 * @param  string $table
 * @return array<string, string>  column => "rows:md5".
 */
function g2ml_ts_column_sums(mysqli $site, string $table): array
{
    $names = [];

    // Collect the column names of the table, in their natural order.
    foreach (g2ml_ts_rows($site, "SELECT `COLUMN_NAME` AS `c` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = '" . $table . "' ORDER BY `ORDINAL_POSITION`") as $row)
    {
        $names[] = (string) $row['c'];
    }

    // Read dates in UTC so both sites give the same text for the same moment.
    mysqli_query($site, "SET SESSION time_zone = '+00:00'");

    // Ordered by the key columns first (the table's primary key), so the same
    // row sits at the same place in both sites.
    $keys = [];

    // Collect the primary key columns, so rows are put in a stable order.
    foreach (g2ml_ts_rows($site, "SELECT `COLUMN_NAME` AS `c` FROM `information_schema`.`KEY_COLUMN_USAGE` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = '" . $table . "' AND `CONSTRAINT_NAME` = 'PRIMARY' ORDER BY `ORDINAL_POSITION`") as $row)
    {
        $keys[] = '`' . (string) $row['c'] . '`';
    }

    // A table with no primary key is ordered by every column instead.
    if (count($keys) === 0)
    {
        foreach ($names as $name)
        {
            $keys[] = '`' . $name . '`';
        }
    }

    // Put backticks round each column name for the query.
    $quoted = [];

    // Build the quoted list of column names.
    foreach ($names as $name)
    {
        $quoted[] = '`' . $name . '`';
    }

    // Read every row, in key order, so the same row is in the same place on both sites.
    $rows = g2ml_ts_rows($site, 'SELECT ' . implode(', ', $quoted) . ' FROM `' . $table . '` ORDER BY ' . implode(', ', $keys));
    $sums = [];

    // Make one checksum for each column from the values of all its rows.
    foreach ($names as $name)
    {
        $values = [];

        // Collect this column's values from every row, with run-time stamps made comparable.
        foreach ($rows as $row)
        {
            $values[] = g2ml_ts_normalise_time($row[$name]);
        }

        // Remember the row count with the checksum of the values.
        $sums[$name] = count($rows) . ':' . md5(json_encode($values, JSON_THROW_ON_ERROR));
    }

    return $sums;
}

/**
 * Compare every moved table of two sites. Returns the "table.column" names that
 * differ.
 *
 * @param  mysqli $first
 * @param  mysqli $second
 * @return array<int, string>
 */
function g2ml_ts_site_differences(mysqli $first, mysqli $second): array
{
    $differ = [];

    // Compare each table that the move writes to.
    foreach (g2ml_ts_moved_tables() as $table)
    {
        $a = g2ml_ts_column_sums($first, $table);
        $b = g2ml_ts_column_sums($second, $table);

        // Both sites must hold the same columns before their sums are compared.
        assert_same(array_keys($a), array_keys($b), $table . ' has the same columns');

        // Note every column whose checksum differs between the two sites.
        foreach ($a as $column => $sum)
        {
            if ($b[$column] !== $sum)
            {
                $differ[] = $table . '.' . $column;
            }
        }
    }

    return $differ;
}

/**
 * Move the same fixture by both routes and give back what is needed to compare.
 *
 * @param  string $label    Short name used in database names.
 * @param  string $fixture  Path of the fixture.
 * @param  bool   $fixHandle  Put right the empty organisation handle of the 2026-12-08 shape.
 * @return array<string, mixed>
 */
function g2ml_ts_move_both_routes(string $label, string $fixture, bool $fixHandle): array
{
    global $g2mlTs;

    $suffix   = $g2mlTs['suffix'];
    $oldRoot  = g2ml_ts_root('old');
    $newRoot  = g2ml_ts_root('new');
    $routeOld = 'g2ml_ts_' . $label . 'o_' . $suffix;   // old tables on the OLD server (route B).
    $direct   = 'g2ml_ts_' . $label . 'd_' . $suffix;   // the same old tables, on the NEW server (route A).
    $temp     = 'g2ml_ts_' . $label . 't_' . $suffix;   // route B's temporary database.

    // The same old data in both places.
    g2ml_ts_create_database('old', $routeOld);
    g2ml_ts_create_database('new', $direct);
    g2ml_ts_create_database('new', $temp);
    g2ml_ts_load_fixture('old', $routeOld, $fixture);
    g2ml_ts_exec($oldRoot, 'GRANT SELECT ON `' . $routeOld . "`.* TO '" . $g2mlTs['roUser'] . "'@'%'");
    g2ml_ts_load_fixture('new', $direct, $fixture);

    // The 2026-12-08 shape needs its empty organisation handle put right first, on both copies of the old data.
    if ($fixHandle === true)
    {
        g2ml_ts_exec($oldRoot, 'UPDATE `' . $routeOld . "`.`tblCustomerOrg` SET `custOrgHandle` = 'fx-fixed-ts' WHERE `custOrgHandle` IS NULL");
        g2ml_ts_exec($newRoot, 'UPDATE `' . $direct . "`.`tblCustomerOrg` SET `custOrgHandle` = 'fx-fixed-ts' WHERE `custOrgHandle` IS NULL");
        $high = (int) g2ml_ts_value($oldRoot, 'SELECT MAX(`logUID`) FROM `' . $routeOld . '`.`tblActivityLog`');
        g2ml_ts_add_history($oldRoot, $routeOld, $high + 1, $high + 1200);
        g2ml_ts_add_history($newRoot, $direct, $high + 1, $high + 1200);
    }

    // Make the two empty new sites, one for each route.
    $siteA = g2ml_ts_new_site('g2ml_ts_' . $label . 'a_' . $suffix);
    $siteB = g2ml_ts_new_site('g2ml_ts_' . $label . 'b_' . $suffix);

    // Route A: the move reads the old tables where they are.
    $a = g2ml_ts_run_move($siteA, $direct);

    // Route B: the fit check, the copy, then the same move on the copy.
    $answer = g2ml_ts_open(g2ml_ts_settings(['database' => $routeOld]), $g2mlTs['roPassword']);

    // Open the old server with the read-only user, which is what route B does.
    if ($answer['ok'] !== true)
    {
        throw new RuntimeException('The old server could not be opened: ' . $answer['message']);
    }

    // Check the old data fits the new tables before copying it.
    $fit = g2ml_oldSourceFitRun($answer['link'], $routeOld, ['tblCustomerOrg.custNotes']);

    // Stop with a clear message if the fit check did not pass.
    if ($fit['ok'] !== true || $fit['check']['ok'] !== true)
    {
        throw new RuntimeException('The fit check did not pass: ' . $fit['message'] . ' ' . implode(' ', (array) $fit['check']['sentences']));
    }

    // Copy the old tables into a temporary database on the new server.
    $run = g2ml_oldCopyRun($answer['link'], $newRoot, $routeOld, $temp, 'g2ml_ts_' . $label . 'b_' . $suffix, $fit['check']['allow_list'], 120.0);

    // Stop with a clear message if the copy did not finish.
    if ($run['ok'] !== true || $run['done'] !== true)
    {
        throw new RuntimeException('The copy did not finish: ' . $run['message']);
    }

    // The old server is no longer needed, so close its connection.
    $answer['link']->close();

    // Run the same move again, this time on the copy.
    $b = g2ml_ts_run_move($siteB, $temp);

    return [
        'a'          => $a,
        'b'          => $b,
        'siteA'      => $siteA,
        'siteB'      => $siteB,
        'allow'      => $fit['check']['allow_list'],
        'routeOld'   => $routeOld,
        'temp'       => $temp,
        'direct'     => $direct,
    ];
}

/**
 * Check one pair of routes.
 *
 * @param  array<string, mixed> $both
 * @return void
 */
function g2ml_ts_assert_one_result(array $both): void
{
    assert_true($both['a']['move']['ok'], 'route A moved: ' . $both['a']['move']['error']);
    assert_true($both['b']['move']['ok'], 'route B moved: ' . $both['b']['move']['error']);
    assert_same(g2ml_ts_verdict($both['a']['verify']), g2ml_ts_verdict($both['b']['verify']), 'the same verification word');
    assert_true(in_array(g2ml_ts_verdict($both['b']['verify']), ['PASS', 'PASS (accepted)'], true), 'route B verifies: ' . g2ml_ts_verdict($both['b']['verify']));
    assert_same(g2ml_ts_verdict($both['a']['undecided']), g2ml_ts_verdict($both['b']['undecided']), 'the same word before decisions');
    assert_same($both['a']['move']['batches'], $both['b']['move']['batches'], 'the same number of history batches');

    // The verification's own lists are the same too.
    assert_same(
        json_encode($both['a']['verify']['resultSets']),
        json_encode($both['b']['verify']['resultSets']),
        'the verification lists are identical'
    );

    // List the columns that differ and the ones that are allowed to differ with a reason.
    $differ  = g2ml_ts_site_differences($both['siteA'], $both['siteB']);
    $allowed = array_keys(g2ml_ts_allowed_differences());
    $extra   = array_values(array_diff($differ, $allowed));

    // Show the differences in the log, then fail if any have no stated reason.
    echo 'NOTE columns that differ between the routes: ' . json_encode($differ) . PHP_EOL;
    assert_same([], $extra, 'columns that differ without a reason: ' . json_encode($extra));

    // Row counts are the same, table by table, and not trivially empty.
    foreach (g2ml_ts_moved_tables() as $table)
    {
        $countA = g2ml_ts_value($both['siteA'], 'SELECT COUNT(*) FROM `' . $table . '`');
        $countB = g2ml_ts_value($both['siteB'], 'SELECT COUNT(*) FROM `' . $table . '`');
        assert_same($countA, $countB, $table . ' row count');
    }

    // The move must have brought across a real amount of history and at least some links.
    assert_true((int) g2ml_ts_value($both['siteB'], "SELECT COUNT(*) FROM `tblActivityLog` WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') IS NOT NULL") > 1000, 'a real amount of history moved');
    assert_true((int) g2ml_ts_value($both['siteB'], 'SELECT COUNT(*) FROM `tblShortURLs`') > 1, 'links moved');
}

// Check the newer 2026-12-08 shaped data gives the same site by both routes.
test('#383 L6 two routes, one result: the 2026-12-08-shaped fixture moved from the same server and by the copy gives the same new site', function () use (&$g2mlTs): void
{
    $both = g2ml_ts_move_both_routes('ra', $g2mlTs['fixtureNew'], true);
    g2ml_ts_assert_one_result($both);
});

// Check the older fixture gives the same site by both routes too.
test('#383 L6 two routes, one result: the project\'s older fixture (10,055 history rows, DATETIME dates, another collation) moved both ways gives the same new site', function () use (&$g2mlTs): void
{
    $both = g2ml_ts_move_both_routes('rb', $g2mlTs['fixtureOld'], false);
    g2ml_ts_assert_one_result($both);
});
