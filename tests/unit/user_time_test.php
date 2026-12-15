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
 * 🧪 Unit tests — dates in the person's time zone (#353, D-068)
 * ============================================================================
 *
 * The shared helper, including both kinds of clock change, and checks on the
 * source text that the dashboard pages use it and the seed holds the words.
 * The pages themselves are tested in tests/integration/user_time_pages_test.php.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #353
 * ============================================================================
 */

// Types are checked strictly.
declare(strict_types=1);

// The functions under test.
require_once dirname(__DIR__, 2) . '/web/_functions/user_time.php';

test('user time: an empty, unknown or non-text zone means UTC; older names are kept (#353)', function (): void
{
    // Each of these cannot name a zone.
    foreach (['', 'Mars/Olympus', null, 5, ['Europe/London'], '+05:00', "Europe/London\n"] as $bad)
    {
        // All fall back.
        assert_same('UTC', g2ml_userZoneClean($bad));
    }

    // A current name and an older one both stay.
    assert_same('Europe/London', g2ml_userZoneClean('Europe/London'));
    // Some servers' own time zone data leaves the older names out (CI's PHP does), so ask the same list the code asks.
    $olderNameKnown = in_array('US/Eastern', DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true);
    // Where the older name is known it must stay; where it is not known, UTC is the right answer.
    if ($olderNameKnown)
    {
        // The older name is kept as it is.
        assert_same('US/Eastern', g2ml_userZoneClean('US/Eastern'));
    }
    else
    {
        // The older name is not known on this machine, so it falls back.
        assert_same('UTC', g2ml_userZoneClean('US/Eastern'));
    }
});

test('user time: stored UTC is shown on the person\'s clock, with the zone named (#353)', function (): void
{
    // Summer in London is one hour ahead.
    assert_same('1 Jul 2026, 13:30 BST', g2ml_userDateTime('2026-07-01 12:30:00', 'Europe/London'));
    // The date can change.
    assert_same('1 Jan 2027', g2ml_userDate('2026-12-31 23:30:00', 'Asia/Tokyo'));
    assert_same('31 Dec 2026', g2ml_userDate('2027-01-01 02:00:00', 'America/New_York'));
    // The machine-readable form stays UTC.
    assert_same('2026-07-01T12:30:00Z', g2ml_userTimeAttribute('2026-07-01 12:30:00'));
    // An unknown zone shows UTC.
    assert_same('1 Jul 2026, 12:30 UTC', g2ml_userDateTime('2026-07-01 12:30:00', 'Nowhere'));
});

test('user time: no value, a zero date and unreadable text show nothing (#353)', function (): void
{
    // None of these is a time.
    foreach ([null, '', '0000-00-00 00:00:00', 'not a date'] as $nothing)
    {
        // Empty text, never 1 January 1970.
        assert_same('', g2ml_userDateTime($nothing, 'Europe/London'));
        assert_same('', g2ml_userTimeInputValue($nothing, 'Europe/London'));
    }
});

test('user time: a typed time is stored as UTC and shown back unchanged (#353)', function (): void
{
    // Several zones, including a half hour, a quarter hour and the southern summer.
    foreach (['UTC', 'Europe/London', 'Asia/Kolkata', 'Asia/Kathmandu', 'Australia/Sydney', 'America/New_York', 'Pacific/Kiritimati'] as $zone)
    {
        // Convert what was typed.
        $result = g2ml_userTimeFromInput('2026-01-15T09:05', $zone);

        // Accepted, and the box shows the same text again.
        assert_true($result['ok'], $zone);
        assert_same('2026-01-15T09:05', g2ml_userTimeInputValue($result['utc'], $zone), $zone);
    }

    // A worked example.
    assert_same('2026-01-15 03:35:00', g2ml_userTimeFromInput('2026-01-15T09:05', 'Asia/Kolkata')['utc']);
    // An empty box stores nothing.
    assert_same(['ok' => true, 'utc' => null, 'problem' => ''], g2ml_userTimeFromInput('  ', 'Europe/London'));
});

test('user time: anything that is not a real date and time is refused (#353)', function (): void
{
    // Wrong shapes, impossible days and impossible clock readings.
    foreach (['tomorrow', '2026-02-30T10:00', '2026-13-01T10:00', '2026-01-01T24:00', '2026-01-01T10:60', '2026-01-01', '0999-01-01T10:00', '2026-01-01T10:00+01:00'] as $bad)
    {
        // Refused as invalid.
        assert_same('invalid', g2ml_userTimeFromInput($bad, 'Europe/London')['problem'], $bad);
    }

    // Converting could leave the years a database can hold.
    assert_same('invalid', g2ml_userTimeFromInput('9999-12-31T23:00', 'America/New_York')['problem']);
});

test('user time: a time the clocks jump over is refused; the minutes either side are not (#353)', function (): void
{
    // London goes forward at 01:00 on 29 March 2026.
    assert_same('gap', g2ml_userTimeFromInput('2026-03-29T01:00', 'Europe/London')['problem']);
    assert_same('gap', g2ml_userTimeFromInput('2026-03-29T01:59', 'Europe/London')['problem']);
    assert_same('2026-03-29 00:59:00', g2ml_userTimeFromInput('2026-03-29T00:59', 'Europe/London')['utc']);
    assert_same('2026-03-29 01:00:00', g2ml_userTimeFromInput('2026-03-29T02:00', 'Europe/London')['utc']);
    // New York, and Lord Howe Island, which moves by half an hour.
    assert_same('gap', g2ml_userTimeFromInput('2026-03-08T02:30', 'America/New_York')['problem']);
    assert_same('gap', g2ml_userTimeFromInput('2026-10-04T02:15', 'Australia/Lord_Howe')['problem']);
});

test('user time: a time that happens twice means the first, and an unchanged box keeps the stored one (#353)', function (): void
{
    // London goes back at 02:00 BST on 25 October 2026, so 01:30 happens at 00:30 and 01:30 UTC.
    $instants = g2ml_userTimeInstants('2026-10-25 01:30:00', 'Europe/London');
    assert_same(['2026-10-25 00:30:00', '2026-10-25 01:30:00'], [gmdate('Y-m-d H:i:s', $instants[0]), gmdate('Y-m-d H:i:s', $instants[1])]);
    // Newly typed: the first.
    assert_same('2026-10-25 00:30:00', g2ml_userTimeFromInput('2026-10-25T01:30', 'Europe/London')['utc']);
    // The second one, already stored, survives a save that does not touch it, seconds and all.
    assert_same('2026-10-25 01:30:45', g2ml_userTimeFromInput('2026-10-25T01:30', 'Europe/London', '2026-10-25 01:30:45')['utc']);
    // A changed box is converted afresh.
    assert_same('2026-10-25 00:31:00', g2ml_userTimeFromInput('2026-10-25T01:31', 'Europe/London', '2026-10-25 01:30:45')['utc']);
});

test('user time: an expiry date lasts to the end of that day where the person is (#353)', function (): void
{
    // West of UTC the day ends the next UTC morning.
    assert_same('2027-01-01 04:59:59', g2ml_userEndOfDay('2026-12-31', 'America/New_York'));
    // East of UTC it ends earlier.
    assert_same('2026-12-31 14:59:59', g2ml_userEndOfDay('2026-12-31', 'Asia/Tokyo'));
    // Unknown zone: UTC, as before.
    assert_same('2026-12-31 23:59:59', g2ml_userEndOfDay('2026-12-31', ''));
    // Beirut skips 00:00-01:00 on 29 March 2026, so the 28th ends at 23:59:59 (+02:00).
    assert_same('2026-03-28 21:59:59', g2ml_userEndOfDay('2026-03-28', 'Asia/Beirut'));
    // Santiago repeats 23:00-24:00 on 4 April 2026: the later one covers the whole day.
    assert_same('2026-04-05 03:59:59', g2ml_userEndOfDay('2026-04-04', 'America/Santiago'));
    // Samoa had no 30 December 2011: the key ends with the last second that existed.
    assert_same('2011-12-30 09:59:59', g2ml_userEndOfDay('2011-12-30', 'Pacific/Apia'));
    // Not dates.
    assert_same(null, g2ml_userEndOfDay('2026-02-30', 'UTC'));
    assert_same(null, g2ml_userEndOfDay('soon', 'UTC'));
});

test('user time: today, and the zone a form was drawn with (#353)', function (): void
{
    // 23:30 UTC on 30 November is already December in Tokyo.
    $moment = gmmktime(23, 30, 0, 11, 30, 2026);
    assert_same('2026-12-01', g2ml_userToday('Asia/Tokyo', $moment));
    assert_same('2026-11-30', g2ml_userToday('UTC', $moment));

    // Remember the session so the test leaves it as it was.
    if (isset($_SESSION))
    {
        $saved = $_SESSION; // A session exists, so keep it as it stands.
    }
    else
    {
        $saved = null; // No session exists yet, so remember there was none.
    }
    $_SESSION = ['user_timezone' => 'Asia/Tokyo'];

    try
    {
        // A real posted zone wins; anything else falls back to the profile's.
        assert_same('Europe/Paris', g2ml_userFormZone('Europe/Paris'));
        assert_same('Asia/Tokyo', g2ml_userFormZone('Nowhere'));
        assert_same('Asia/Tokyo', g2ml_userFormZone(null));
        assert_same('Asia/Tokyo', g2ml_userZoneName());
    }
    finally
    {
        // Put it back.
        $_SESSION = $saved;
    }
});

test('user time: no dashboard page formats a stored time itself (#353)', function (): void
{
    // Every PHP file under the dashboard's pages.
    $root  = dirname(__DIR__, 2) . '/web/Go2My.Link/_admin/public_html/pages';
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    $seen  = 0;

    foreach ($files as $file)
    {
        $seen++;
        // date() with strtotime() would show UTC, ignoring the profile.
        assert_same(0, preg_match('/\bdate\([^;]*strtotime\(/', (string) file_get_contents($file->getPathname())), $file->getPathname());
    }

    // The folder was really read.
    assert_true($seen > 20, 'The pages were not found');
});

test('user time: e-mails that give a time name the zone (#353)', function (): void
{
    // The two files that put a time into an e-mail.
    foreach (['auth.php' => 3, 'breach_response.php' => 1] as $file => $count)
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/' . $file);
        // T is the zone's name.
        assert_same($count, substr_count($source, "date('j M Y, H:i T')"), $file);
    }
});

// Check that seed 100 holds every new translation key, with the same English as the code uses.
test('user time: seed 100 holds every new key with the same English as the code (#353)', function (): void
{
    $root = dirname(__DIR__, 2) . '/web/';
    $seed = (string) file_get_contents($root . '_sql/seeds/100_user_time_zone_translations.sql');

    // The seed must insert into the translations table, and must hold exactly 20 sentences.
    assert_contains('INSERT IGNORE INTO `tblTranslations`', $seed);
    preg_match_all("/\\('en-GB', '([^']+)', '((?:[^']|'')*)'/", $seed, $matches, PREG_SET_ORDER);
    assert_same(20, count($matches), 'Seed 100 holds 20 sentences');

    // All the source that may use them.
    $source = '';

    // Add the text of the files that use these keys, starting with four named files.
    foreach (['Go2My.Link/_admin/public_html/analytics-export.php', 'Go2My.Link/public_html/pages/info/index.php', 'Go2My.Link/public_html/pages/help/short-links/index.php', 'Go2My.Link/public_html/pages/help/analytics/index.php'] as $file)
    {
        $source .= (string) file_get_contents($root . $file);
    }

    // Then add the text of every file under the dashboard pages.
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . 'Go2My.Link/_admin/public_html/pages', FilesystemIterator::SKIP_DOTS)) as $file)
    {
        $source .= (string) file_get_contents($file->getPathname());
    }

    foreach ($matches as $match)
    {
        // The key is used, and its English is in the code.
        assert_contains("'" . $match[1] . "'", $source, $match[1]);
        $english = str_replace("''", "'", $match[2]);
        assert_contains(str_replace("'", "\\'", $english), $source, 'The English differs for ' . $match[1]);
    }
});
