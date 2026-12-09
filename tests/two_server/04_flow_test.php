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
 * 🧪 Two-server tests — the whole stage over two servers (L6, #383)
 * ============================================================================
 *
 * The old tables are on the OLD server and the new site is on the NEW server.
 * In the order the wizard will use:
 *
 *   1. open the old server through the library (read-only, encrypted, the
 *      certificate checked);
 *   2. the schema-fit check on the old server's catalogue;
 *   3. prepare an empty temporary database on the NEW server and copy into it;
 *   4. run the existing move (migrations 000-008, dry_run.sql and the
 *      verification, through the functions of web/_sql/move_old_data.php)
 *      against the temporary copy, writing into the new site's database;
 *   5. add newer history rows and change rows on the old server, "Bring newer
 *      records", copy again, run the move and the verification again;
 *   6. empty the temporary database at the end.
 *
 * Nothing is changed on the old server except by the test itself (as root,
 * to make "newer" records).
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383 (L6)
 * ============================================================================
 */

declare(strict_types=1);

/**
 * Run the whole existing move and then the verification on a new site
 * database, against a database that holds the old tables (on the same server).
 * Link and history decisions are accepted, as the owner would after reading
 * them.
 *
 * @param  mysqli $site         Connection with the new site's database selected.
 * @param  string $oldDatabase  The database holding the old tables (the copy).
 * @return array{move: array<string, mixed>, undecided: array<string, mixed>, verify: array<string, mixed>}
 */
function g2ml_ts_run_move(mysqli $site, string $oldDatabase): array
{
    global $g2mlTs;

    $move      = g2ml_move_move($site, $g2mlTs['sqlDir'], $oldDatabase, 'Salem874', null, '', true);
    $undecided = g2ml_move_verify($site, $g2mlTs['sqlDir'], $oldDatabase);
    $verify    = g2ml_move_verify($site, $g2mlTs['sqlDir'], $oldDatabase, true, true);

    return ['move' => $move, 'undecided' => $undecided, 'verify' => $verify];
}

/**
 * The overall word of a verification run.
 *
 * @param  array<string, mixed> $verify
 * @return string
 */
function g2ml_ts_verdict(array $verify): string
{
    $overall = g2ml_move_find($verify['resultSets'], '5. Overall');

    if ($overall === null)
    {
        return '(no overall line)';
    }

    return (string) $overall[0]['result'];
}

/**
 * Open the old server as the read-only user, the way the wizard will: encrypted
 * and the certificate checked against the old server's own certificate.
 *
 * @return mysqli
 */
function g2ml_ts_flow_old_link(): mysqli
{
    global $g2mlTs;

    $answer = g2ml_ts_open(g2ml_ts_settings(), $g2mlTs['roPassword']);

    if ($answer['ok'] !== true)
    {
        throw new RuntimeException('The old server could not be opened: ' . $answer['message']);
    }

    if ($answer['encrypted'] !== true)
    {
        throw new RuntimeException('The old connection is not encrypted');
    }

    return $answer['link'];
}

test('#383 L6 flow 1-2: the old server opens read-only and encrypted, the fit check passes, and the old database is not on the new server', function () use (&$g2mlTs): void
{
    $g2mlTs['flow'] = [];
    $link           = g2ml_ts_flow_old_link();

    $fit = g2ml_oldSourceFitRun($link, $g2mlTs['oldDb'], ['tblCustomerOrg.custNotes']);

    assert_true($fit['ok'], $fit['message']);
    assert_true($fit['check']['ok'], implode(' ', $fit['check']['sentences']));
    assert_true(isset($fit['check']['allow_list']['tblActivityLog']));

    $g2mlTs['flow']['allow'] = $fit['check']['allow_list'];
    $link->close();

    // Two servers: the new server has never heard of the old database.
    assert_same('0', (string) g2ml_ts_value(g2ml_ts_root('new'), "SELECT COUNT(*) FROM `information_schema`.`SCHEMATA` WHERE `SCHEMA_NAME` = '" . $g2mlTs['oldDb'] . "'"));
});

test('#383 L6 flow 3: an empty temporary database on the new server receives a copy that equals the old tables, zero dates and all', function () use (&$g2mlTs): void
{
    $g2mlTs['flow']['site'] = 'g2ml_ts_site1_' . $g2mlTs['suffix'];
    $g2mlTs['flow']['temp'] = 'g2ml_ts_tmp1_' . $g2mlTs['suffix'];

    $site = g2ml_ts_new_site($g2mlTs['flow']['site']);
    g2ml_ts_create_database('new', $g2mlTs['flow']['temp']);
    $g2mlTs['flow']['siteLink'] = $site;

    $newRoot = g2ml_ts_root('new');
    $oldRoot = g2ml_ts_root('old');
    $link    = g2ml_ts_flow_old_link();
    $allow   = $g2mlTs['flow']['allow'];

    $run = g2ml_oldCopyRun($link, $newRoot, $g2mlTs['oldDb'], $g2mlTs['flow']['temp'], $g2mlTs['flow']['site'], $allow, 120.0);

    assert_true($run['ok'], $run['message']);
    assert_true($run['done'], 'finished');
    assert_same(100, $run['percent']);

    $differences = g2ml_ts_copy_differences($oldRoot, $g2mlTs['oldDb'], $newRoot, $g2mlTs['flow']['temp'], $allow);
    assert_same([], $differences, 'the copy equals the old tables: ' . json_encode($differences));

    $old = (int) g2ml_ts_value($oldRoot, 'SELECT COUNT(*) FROM `' . $g2mlTs['oldDb'] . '`.`tblActivityLog`');
    assert_same((string) $old, (string) g2ml_ts_value($newRoot, 'SELECT COUNT(*) FROM `' . $g2mlTs['flow']['temp'] . '`.`tblActivityLog`'));
    assert_true($old > 2500, 'the history is large enough to need several batches (' . $old . ')');
    assert_true($run['steps'] >= 2, 'in several steps: ' . $run['steps']);

    $engines = g2ml_ts_rows($newRoot, "SELECT DISTINCT `ENGINE` AS `e` FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = '" . $g2mlTs['flow']['temp'] . "'");
    assert_same(1, count($engines));
    assert_same('InnoDB', $engines[0]['e']);

    // The old server's own zone is +05:00, so a TIMESTAMP is shown differently by it; the copy holds the same moments.
    $oldZone = g2ml_ts_value($oldRoot, 'SELECT @@global.time_zone');
    assert_same('+05:00', $oldZone);

    // The old password columns never crossed.
    $secret = g2ml_ts_rows($newRoot, "SELECT `COLUMN_NAME` AS `c` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = '" . $g2mlTs['flow']['temp'] . "' AND (`COLUMN_NAME` LIKE '%PassHash%' OR `COLUMN_NAME` LIKE '%Salt%' OR `COLUMN_NAME` LIKE '%Password%')");
    assert_same(0, count($secret), 'no password columns in the copy');

    $link->close();
});

test('#383 L6 flow 4a: the check before moving stops on the copy exactly as on the old tables (an organisation with no handle), and nothing is written to the new site', function () use (&$g2mlTs): void
{
    $site = $g2mlTs['flow']['siteLink'];
    $temp = $g2mlTs['flow']['temp'];

    $before = g2ml_ts_value($site, 'SELECT COUNT(*) FROM `tblOrganisations`') . '/' . g2ml_ts_value($site, 'SELECT COUNT(*) FROM `tblShortURLs`');

    $check = g2ml_move_check($site, $g2mlTs['sqlDir'], $temp, '', true);
    assert_false($check['ok'], 'the check stops');
    assert_contains('an old key is empty or repeated', $check['error']);

    $moved = g2ml_move_move($site, $g2mlTs['sqlDir'], $temp, 'Salem874', null, '', true);
    assert_false($moved['ok'], 'so the move does not start');
    assert_same(0, $moved['batches']);
    assert_same($before, g2ml_ts_value($site, 'SELECT COUNT(*) FROM `tblOrganisations`') . '/' . g2ml_ts_value($site, 'SELECT COUNT(*) FROM `tblShortURLs`'), 'nothing was written');
});

test('#383 L6 flow 4b: the owner fixes the old data, "Bring newer records" brings the fixed row, and then the check, move and verification pass', function () use (&$g2mlTs): void
{
    $site    = $g2mlTs['flow']['siteLink'];
    $temp    = $g2mlTs['flow']['temp'];
    $allow   = $g2mlTs['flow']['allow'];
    $oldRoot = g2ml_ts_root('old');
    $newRoot = g2ml_ts_root('new');
    $oldDb   = $g2mlTs['oldDb'];

    g2ml_ts_exec($oldRoot, 'UPDATE `' . $oldDb . "`.`tblCustomerOrg` SET `custOrgHandle` = 'fx-fixed-ts' WHERE `custOrgHandle` IS NULL");

    $link  = g2ml_ts_flow_old_link();
    $bring = g2ml_oldCopyBringNewer($newRoot, $temp, $allow);
    assert_true($bring['ok'], $bring['message']);
    $run = g2ml_oldCopyRun($link, $newRoot, $oldDb, $temp, $g2mlTs['flow']['site'], $allow, 120.0);
    assert_true($run['ok'], $run['message']);
    assert_true($run['done']);
    $link->close();

    assert_same('1', (string) g2ml_ts_value($newRoot, 'SELECT COUNT(*) FROM `' . $temp . "`.`tblCustomerOrg` WHERE `custOrgHandle` = 'fx-fixed-ts'"), 'the fixed row is in the copy');
    assert_same([], g2ml_ts_copy_differences($oldRoot, $oldDb, $newRoot, $temp, $allow));

    $check = g2ml_move_check($site, $g2mlTs['sqlDir'], $temp, '', true);
    assert_true($check['ok'], $check['error']);

    $result = g2ml_ts_run_move($site, $temp);

    assert_true($result['move']['ok'], $result['move']['error']);
    assert_true($result['move']['batches'] >= 1);

    echo 'NOTE flow first verification (before decisions): ' . g2ml_ts_verdict($result['undecided']) . '; after decisions: ' . g2ml_ts_verdict($result['verify']) . PHP_EOL;
    assert_true($result['verify']['ok'], $result['verify']['error']);
    assert_true(in_array(g2ml_ts_verdict($result['verify']), ['PASS', 'PASS (accepted)'], true), g2ml_ts_verdict($result['verify']));

    // The history arrived in the new site, every old row once.
    $old = (int) g2ml_ts_value($oldRoot, 'SELECT COUNT(*) FROM `' . $oldDb . '`.`tblActivityLog`');
    assert_same((string) $old, (string) g2ml_ts_value($site, "SELECT COUNT(*) FROM `tblActivityLog` WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') IS NOT NULL"));

    // A move that is run again changes nothing.
    $before = g2ml_ts_value($site, 'SELECT COUNT(*) FROM `tblLegacyImportMap`') . '/' . g2ml_ts_value($site, 'SELECT COUNT(*) FROM `tblShortURLs`');
    $again  = g2ml_move_move($site, $g2mlTs['sqlDir'], $temp, 'Salem874', null, '', true);
    assert_true($again['ok'], $again['error']);
    assert_same($before, g2ml_ts_value($site, 'SELECT COUNT(*) FROM `tblLegacyImportMap`') . '/' . g2ml_ts_value($site, 'SELECT COUNT(*) FROM `tblShortURLs`'), 'a second run adds nothing');

    $g2mlTs['flow']['firstHistory'] = $old;
});

test('#383 L6 flow 5: newer history rows and changed rows on the old server come across with "Bring newer records", then the move and the verification pass again', function () use (&$g2mlTs): void
{
    $site    = $g2mlTs['flow']['siteLink'];
    $temp    = $g2mlTs['flow']['temp'];
    $allow   = $g2mlTs['flow']['allow'];
    $oldRoot = g2ml_ts_root('old');
    $newRoot = g2ml_ts_root('new');
    $oldDb   = $g2mlTs['oldDb'];

    $firstLogs = (int) $g2mlTs['flow']['firstHistory'];
    $high      = (int) g2ml_ts_value($oldRoot, 'SELECT MAX(`logUID`) FROM `' . $oldDb . '`.`tblActivityLog`');

    // On the old server, as the old service would: newer history, a changed row in a small table, a new link.
    g2ml_ts_add_history($oldRoot, $oldDb, $high + 1, $high + 300);
    $linkNumber = (int) g2ml_ts_value($oldRoot, 'SELECT MIN(`urlUID`) FROM `' . $oldDb . '`.`tblShortURLs`');
    g2ml_ts_exec($oldRoot, 'UPDATE `' . $oldDb . "`.`tblShortURLs` SET `urlLong` = 'https://example.test/changed-after-the-first-copy' WHERE `urlUID` = " . $linkNumber);
    g2ml_ts_exec($oldRoot, 'INSERT INTO `' . $oldDb . "`.`tblShortURLs` (`urlOrgID`, `urlID`, `urlLong`, `urlDateAdded`) VALUES ('fx-acme', 'fx-later-ts', 'https://example.test/later-ts', '2024-06-01 00:00:00')");

    $link = g2ml_ts_flow_old_link();

    // Before bringing them: the comparison counts the rows the copy is behind by.
    $compare = g2ml_oldCopyCompare($link, $newRoot, $oldDb, $temp, $allow);
    assert_true($compare['ok'], $compare['message']);
    assert_same(300, $compare['newer_than_copy'], 'the copy is 300 history rows behind');

    $bring = g2ml_oldCopyBringNewer($newRoot, $temp, $allow);
    assert_true($bring['ok'], $bring['message']);

    $run = g2ml_oldCopyRun($link, $newRoot, $oldDb, $temp, $g2mlTs['flow']['site'], $allow, 120.0);
    assert_true($run['ok'], $run['message']);
    assert_true($run['done']);

    $differences = g2ml_ts_copy_differences($oldRoot, $oldDb, $newRoot, $temp, $allow);
    assert_same([], $differences, 'the copy equals the old tables again, including the changed rows: ' . json_encode($differences));

    $after = g2ml_oldCopyCompare($link, $newRoot, $oldDb, $temp, $allow);
    assert_same(0, $after['newer_than_copy'], 'nothing newer is left');
    $link->close();

    // Move again: the new rows arrive, the old ones are not duplicated.
    $result = g2ml_ts_run_move($site, $temp);
    assert_true($result['move']['ok'], $result['move']['error']);
    assert_same((string) ($firstLogs + 300), (string) g2ml_ts_value($site, "SELECT COUNT(*) FROM `tblActivityLog` WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') IS NOT NULL"), 'the 300 new history rows arrived and nothing twice');
    assert_same('1', (string) g2ml_ts_value($site, "SELECT COUNT(*) FROM `tblShortURLs` WHERE `shortCode` = 'fx-later-ts'"), 'the new link arrived; skipped: ' . json_encode(g2ml_ts_rows($site, 'SELECT `legacyTable`, `legacyKey`, `reason` FROM `tblLegacyImportSkipped`')));
    assert_true(g2ml_ts_value($site, 'SELECT `destinationURL` FROM `tblShortURLs` WHERE `urlUID` = ' . $linkNumber) !== 'https://example.test/changed-after-the-first-copy', 'a moved link is never overwritten');

    $differ = g2ml_move_find($result['verify']['resultSets'], '3a. Links that now differ');
    assert_same(1, count((array) $differ), 'the changed link is listed for a person to decide, not overwritten');

    echo 'NOTE flow second verification: ' . g2ml_ts_verdict($result['verify']) . PHP_EOL;
    assert_true($result['verify']['ok'], $result['verify']['error']);
    assert_true(in_array(g2ml_ts_verdict($result['verify']), ['PASS', 'PASS (accepted)'], true), g2ml_ts_verdict($result['verify']));
});

test('#383 L6 flow 5b: a history row the old service CHANGES after it was moved is copied into the copy, but the verification then says FAIL for exactly that row (current behaviour of the existing move)', function () use (&$g2mlTs): void
{
    $site    = $g2mlTs['flow']['siteLink'];
    $temp    = $g2mlTs['flow']['temp'];
    $allow   = $g2mlTs['flow']['allow'];
    $oldRoot = g2ml_ts_root('old');
    $newRoot = g2ml_ts_root('new');
    $oldDb   = $g2mlTs['oldDb'];

    $number = (int) g2ml_ts_value($oldRoot, 'SELECT MAX(`logUID`) FROM `' . $oldDb . '`.`tblActivityLog`') - 10;

    // The old service changes one history row in place (its last-update time moves on).
    g2ml_ts_exec($oldRoot, 'UPDATE `' . $oldDb . "`.`tblActivityLog` SET `logStatus` = 'Changed', `requestLastUpdate` = NOW() WHERE `logUID` = " . $number);

    $link  = g2ml_ts_flow_old_link();
    $bring = g2ml_oldCopyBringNewer($newRoot, $temp, $allow);
    assert_true($bring['ok'], $bring['message']);
    $run = g2ml_oldCopyRun($link, $newRoot, $oldDb, $temp, $g2mlTs['flow']['site'], $allow, 120.0);
    assert_true($run['ok'], $run['message']);
    $link->close();

    assert_same([], g2ml_ts_copy_differences($oldRoot, $oldDb, $newRoot, $temp, $allow), 'the changed row is in the copy');
    assert_same('Changed', g2ml_ts_value($newRoot, 'SELECT `logStatus` FROM `' . $temp . '`.`tblActivityLog` WHERE `logUID` = ' . $number));

    $result = g2ml_ts_run_move($site, $temp);
    assert_true($result['move']['ok'], $result['move']['error']);
    assert_false($result['verify']['ok'], 'the verification does not pass');
    assert_same('FAIL', g2ml_ts_verdict($result['verify']));

    $different = g2ml_move_find($result['verify']['resultSets'], '4. History rows that differ');
    assert_same(1, count((array) $different), 'exactly one history row is listed');
    assert_same((string) $number, (string) $different[0]['oldNumber']);
    $moved = g2ml_ts_value($site, "SELECT `logStatus` FROM `tblActivityLog` WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') = " . $number);
    assert_true($moved !== null && $moved !== 'Changed', 'the moved row was not overwritten (it still says ' . (string) $moved . ')');
});

test('#383 L6 flow 6: emptying the temporary database leaves no table in it and touches nothing else', function () use (&$g2mlTs): void
{
    $site    = $g2mlTs['flow']['siteLink'];
    $temp    = $g2mlTs['flow']['temp'];
    $newRoot = g2ml_ts_root('new');

    $siteBefore = g2ml_ts_value($site, 'SELECT COUNT(*) FROM `tblActivityLog`') . '/' . g2ml_ts_value($site, 'SELECT COUNT(*) FROM `tblShortURLs`') . '/' . g2ml_ts_value($site, 'SELECT COUNT(*) FROM `tblLegacyImportMap`');
    $oldBefore  = g2ml_ts_old_state();

    $emptied = g2ml_oldCopyEmpty($newRoot, $temp, $g2mlTs['flow']['site'], $g2mlTs['oldDb'], $g2mlTs['flow']['allow']);
    assert_true($emptied['ok'], $emptied['message']);
    assert_true(count($emptied['dropped']) > 1, 'tables were dropped');
    assert_same('0', (string) g2ml_ts_value($newRoot, "SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = '" . $temp . "'"), 'no table left in the temporary database');
    assert_same('1', (string) g2ml_ts_value($newRoot, "SELECT COUNT(*) FROM `information_schema`.`SCHEMATA` WHERE `SCHEMA_NAME` = '" . $temp . "'"), 'the database itself is left for the owner to delete in the hosting panel');

    $siteAfter = g2ml_ts_value($site, 'SELECT COUNT(*) FROM `tblActivityLog`') . '/' . g2ml_ts_value($site, 'SELECT COUNT(*) FROM `tblShortURLs`') . '/' . g2ml_ts_value($site, 'SELECT COUNT(*) FROM `tblLegacyImportMap`');
    assert_same($siteBefore, $siteAfter, 'the new site\'s own tables are unchanged');
    assert_same($oldBefore, g2ml_ts_old_state(), 'and so is the old database');

    // Emptying twice is harmless.
    $twice = g2ml_oldCopyEmpty($newRoot, $temp, $g2mlTs['flow']['site'], $g2mlTs['oldDb'], $g2mlTs['flow']['allow']);
    assert_true($twice['ok'], $twice['message']);

    // The new site's own database is never accepted as the temporary one.
    $refused = g2ml_oldCopyEmpty($newRoot, $g2mlTs['flow']['site'], $g2mlTs['flow']['site'], $g2mlTs['oldDb'], $g2mlTs['flow']['allow']);
    assert_false($refused['ok']);
    assert_same($siteBefore, g2ml_ts_value($site, 'SELECT COUNT(*) FROM `tblActivityLog`') . '/' . g2ml_ts_value($site, 'SELECT COUNT(*) FROM `tblShortURLs`') . '/' . g2ml_ts_value($site, 'SELECT COUNT(*) FROM `tblLegacyImportMap`'));
});
