<?php
/**
 * Copyright (c) 2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * ============================================================================
 * 🧪 Database tests — three small follow-ups to erasing a link (#459)
 * ============================================================================
 *
 * 1. A history pass that starts just before the ten minutes end and finishes
 *    after them must not lose the one walk back over the request log.
 * 2. A code shaped like one of our API keys is hidden in the logged body, and a
 *    refused create that asked for it must still be emptied.
 * 3. In the shared [default] organisation, only the logged calls of the link
 *    owner's own keys are looked at.
 *
 * Uses the helpers of zz_link_erasure_447_test.php. Every value is invented.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #459
 * ============================================================================
 */

declare(strict_types=1); // Exact types only.

// Without a test database there is nothing to run.
if (!isset($db) || !($db instanceof mysqli)) // No database.
{
    return; // Nothing to run.
}

/**
 * Whether a logged row still holds its body.
 *
 * @param  mysqli $db   The test database.
 * @param  int    $row  requestUID.
 * @return bool
 */
function g2ml_459_holds(mysqli $db, int $row): bool
{
    return (g2mlErase447_count($db, 'SELECT COUNT(*) FROM `tblAPIRequestLog` WHERE `requestUID` = ' . $row . ' AND `requestBody` IS NOT NULL') === 1); // Kept or emptied.
}

/**
 * Move logged rows a day back, so the "made close to the link" rule does not
 * apply to them.
 *
 * @param  mysqli          $db
 * @param  array<int, int> $rows  requestUID values.
 * @return void
 */
function g2ml_459_dayOld(mysqli $db, array $rows): void
{
    g2ml_apiurls_test_exec($db, 'UPDATE `tblAPIRequestLog` SET `createdAt` = DATE_SUB(`createdAt`, INTERVAL 1 DAY) WHERE `requestUID` IN (' . implode(', ', $rows) . ')'); // Older.
}

test('#459: a pass that straddles the end of the ten-minute wait still walks the log again', function () use ($db): void
{
    $f    = g2mlErase447_fixture($db); // Keys.
    $code = g2mlErase447_link($f['key'], 'st' . $f['mark']); // A link.
    $made = g2ml_linkErase($code, $f['org'], (int) $f['keyUID'], (int) $f['keyKeyUID'], null, null, 'w459'); // Erase, history still to do.
    $uid  = (int) $made['erasureUID']; // Its record.
    $row  = g2mlErase447_log($db, (int) $f['keyKeyUID'], '/api/v1/urls/' . $code, 200, '{"title":"x"}'); // A call to walk over.
    $past = $row + 1000000; // As if the walk had already gone far past.

    // Five seconds before the wait ends, with an earlier attempt made inside it.
    g2ml_apiurls_test_exec($db, 'UPDATE `tblLinkErasures` SET `erasedAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 595 SECOND), `lastAttemptAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 590 SECOND), `requestLogCheckedUID` = ' . $past . ' WHERE `erasureUID` = ' . $uid);

    $second = g2mlErase447_second(); // Someone else.
    $second->query('LOCK TABLES `tblAPIRequestLog` WRITE'); // The pass stops between reading the record and counting itself.

    try // Let go whatever happens.
    {
        $started = g2mlErase447_start('g2ml_linkErasureFinishHistory(' . $uid . ', microtime(true) + 30);'); // The pass, begun before the end of the wait.
        sleep(8); // The wait ends while it is held.
    }
    finally // Always runs.
    {
        $second->query('UNLOCK TABLES'); // Let it go on.
        $second->close(); // Done.
    }

    g2mlErase447_finish($started); // Wait for it.

    $checked = g2mlErase447_count($db, 'SELECT `requestLogCheckedUID` FROM `tblLinkErasures` WHERE `erasureUID` = ' . $uid); // Where it got to.

    assert_true($checked < $past, 'the walk back was missed: still at ' . $checked); // Gone back.
});

test('#459: a refused create for a code shaped like an API key is still emptied', function () use ($db): void
{
    $f     = g2mlErase447_fixture($db); // Keys.
    $code  = g2mlErase447_link($f['key'], 'g2ml_abcdefgh_' . $f['mark'] . 'abcdefghijkl'); // The shape of a key.
    $reply = g2mlErase447_call($f['key'], 'POST', 'urls', ['destination_url' => 'https://example.com/secret-again', 'custom_code' => $code]); // Refused: taken.

    assert_same(409, $reply['status'], json_encode($reply['body'])); // Refused.

    $row   = g2mlErase447_count($db, "SELECT MAX(`requestUID`) FROM `tblAPIRequestLog` WHERE `apiKeyUID` = " . (int) $f['keyKeyUID'] . " AND `responseCode` = 409"); // Its log row.
    $other = g2mlErase447_log($db, (int) $f['keyKeyUID'], '/api/v1/urls', 409, (string) json_encode(['custom_code' => 'another-code'])); // Somebody's other refused create.
    g2ml_459_dayOld($db, [$row, $other]); // Long after the create.

    assert_same(200, g2mlErase447_erase($f['key'], $code)['status']); // Erase, with a first pass.
    assert_false(g2ml_459_holds($db, $row), 'the refused create still holds its body'); // Emptied.
    assert_true(g2ml_459_holds($db, $other), 'a create for another code was emptied'); // Kept.
});

test('#459: in the shared organisation only the link owner\'s logged calls are emptied', function () use ($db): void
{
    $f      = g2mlErase447_fixture($db); // Keys.
    $code   = g2mlErase447_link($f['shared'], 'sh' . $f['mark']); // One person's link.
    $mine   = g2mlErase447_log($db, (int) $f['sharedKeyUID'], '/api/v1/urls/' . $code, 200, '{"title":"mine"}'); // Their own call.
    $theirs = g2mlErase447_log($db, (int) $f['sharedBKeyUID'], '/api/v1/urls/' . $code, 404, '{"title":"theirs"}'); // Another person naming the code.
    $taken  = g2mlErase447_log($db, (int) $f['sharedBKeyUID'], '/api/v1/urls', 409, (string) json_encode(['custom_code' => $code, 'title' => 'theirs'])); // Another person asking for it.
    g2ml_459_dayOld($db, [$mine, $theirs, $taken]); // Long after the create.

    assert_same(200, g2mlErase447_erase($f['shared'], $code)['status']); // Erase.
    assert_false(g2ml_459_holds($db, $mine), 'the owner\'s own call'); // Emptied.
    assert_true(g2ml_459_holds($db, $theirs), 'another person\'s call was emptied'); // Kept.
    assert_true(g2ml_459_holds($db, $taken), 'another person\'s refused create was emptied'); // Kept.
});
