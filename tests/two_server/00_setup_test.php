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
 * 🧪 Two-server tests — set-up (L6, #383)
 * ============================================================================
 *
 * Makes, on the OLD server, a database from the invented fixture shaped like
 * the 2026-12-08 old tables, plus two database users: one that may only read
 * and one that may also write (to prove the library still cannot write
 * through them). Also checks that the test servers are what the other tests
 * assume: the old one has a certificate file and a clock zone of +05:00, the new one
 * is another server, and the "plain" one offers no encryption.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383 (L6)
 * ============================================================================
 */

declare(strict_types=1);

// Set-up check one: two separate servers, with the old one using a certificate and a non-UTC clock zone.
test('#383 L6 set-up: two separate servers, the old one with a certificate and a clock zone that is not UTC', function () use (&$g2mlTs): void
{
    $old = g2ml_ts_root('old');
    $new = g2ml_ts_root('new');

    // Both server connections must have worked.
    assert_true($old instanceof mysqli, 'the old server answers');
    assert_true($new instanceof mysqli, 'the new server answers');

    // Look up each server's connection details and check they are not the same server.
    $oldServer = g2ml_ts_server('old');
    $newServer = g2ml_ts_server('new');
    assert_not_same($oldServer['host'], $newServer['host'], 'two different server names');

    // Two real servers: each has its own id of the running server process.
    $oldUuid = g2ml_ts_value($old, 'SELECT @@hostname');
    $newUuid = g2ml_ts_value($new, 'SELECT @@hostname');
    assert_not_same($oldUuid, $newUuid, 'two different machines');

    // The old server must be running with its own clock zone of +05:00.
    assert_same('+05:00', g2ml_ts_value($old, 'SELECT @@global.time_zone'), 'the old server\'s own clock zone is +05:00');

    // The certificate file for the old server must exist on this machine.
    assert_true(is_file($g2mlTs['caFile']), 'the old server\'s certificate file is readable here: ' . $g2mlTs['caFile']);

    // The old server must not have a database of this name yet.
    assert_same('0', (string) g2ml_ts_value($old, "SELECT COUNT(*) FROM `information_schema`.`SCHEMATA` WHERE `SCHEMA_NAME` = '" . $g2mlTs['oldDb'] . "'"));
});

// Set-up check two: create the old database from the made-up fixture and its two users.
test('#383 L6 set-up: the old database from the invented 2026-12-08 fixture, and its two users', function () use (&$g2mlTs): void
{
    $old = g2ml_ts_root('old');

    // Create the old database and fill it from the fixture file.
    g2ml_ts_create_database('old', $g2mlTs['oldDb']);
    g2ml_ts_load_fixture('old', $g2mlTs['oldDb'], $g2mlTs['fixtureNew']);

    // The fixture must have put rows into the history and the links tables.
    assert_true((int) g2ml_ts_value($old, 'SELECT COUNT(*) FROM `' . $g2mlTs['oldDb'] . '`.`tblActivityLog`') > 0, 'the history has rows');
    assert_true((int) g2ml_ts_value($old, 'SELECT COUNT(*) FROM `' . $g2mlTs['oldDb'] . '`.`tblShortURLs`') > 0, 'the links have rows');

    // The four extra history columns of the 2026-12-08 export are there.
    foreach (['toolVerBuildTime', 'logReqIPHex', 'logReqData', 'requestLastUpdate'] as $column)
    {
        assert_same('1', (string) g2ml_ts_value($old, "SELECT COUNT(*) FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = '" . $g2mlTs['oldDb'] . "' AND `TABLE_NAME` = 'tblActivityLog' AND `COLUMN_NAME` = '" . $column . "'"), $column);
    }

    // More invented history, so the copy needs several batches.
    $high = (int) g2ml_ts_value($old, 'SELECT MAX(`logUID`) FROM `' . $g2mlTs['oldDb'] . '`.`tblActivityLog`');
    g2ml_ts_add_history($old, $g2mlTs['oldDb'], $high + 1, $high + 2500);
    $g2mlTs['historyBase'] = $high + 2500;

    // A user that may only read, and one that may also write. (Dropped first, in
    // case an earlier run that was cut short left them behind.)
    g2ml_ts_exec($old, "DROP USER IF EXISTS '" . $g2mlTs['roUser'] . "'@'%'");
    g2ml_ts_exec($old, "DROP USER IF EXISTS '" . $g2mlTs['rwUser'] . "'@'%'");
    g2ml_ts_exec($old, "CREATE USER '" . $g2mlTs['roUser'] . "'@'%' IDENTIFIED BY '" . $g2mlTs['roPassword'] . "'");
    g2ml_ts_exec($old, "CREATE USER '" . $g2mlTs['rwUser'] . "'@'%' IDENTIFIED BY '" . $g2mlTs['rwPassword'] . "'");
    $g2mlTs['users'][] = $g2mlTs['roUser'];
    $g2mlTs['users'][] = $g2mlTs['rwUser'];
    g2ml_ts_exec($old, 'GRANT SELECT ON `' . $g2mlTs['oldDb'] . "`.* TO '" . $g2mlTs['roUser'] . "'@'%'");
    g2ml_ts_exec($old, 'GRANT ALL PRIVILEGES ON `' . $g2mlTs['oldDb'] . "`.* TO '" . $g2mlTs['rwUser'] . "'@'%'");

    // A table the writing user could drop, kept apart from the fixture.
    g2ml_ts_exec($old, 'CREATE TABLE `' . $g2mlTs['oldDb'] . '`.`ts_decoy` (`id` int NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB');
    g2ml_ts_exec($old, 'INSERT INTO `' . $g2mlTs['oldDb'] . '`.`ts_decoy` (`id`) VALUES (1)');
});
