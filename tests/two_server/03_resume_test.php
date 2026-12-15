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
 * 🧪 Two-server tests — keeping the password and resuming (L6, #383)
 * ============================================================================
 *
 * The copy takes about 130 web requests, and each one has to reach the old
 * server again with the password held from the first request. Against the real
 * old server: type the password once (this counts as a try), keep it with the
 * split-key store, then resume 40 times (these do NOT count as tries); a
 * changed setting, a wrong or missing browser key, a wipe and the 60 minute
 * limit each stop a resume with a plain sentence.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383 (L6)
 * ============================================================================
 */

declare(strict_types=1);

/**
 * How many tries the session bag has recorded.
 *
 * @param  array<string, mixed> $session
 * @return int
 */
function g2ml_ts_tries_in(array $session): int
{
    if (!isset($session[G2ML_OLD_SOURCE_ATTEMPTS_KEY]) || !is_array($session[G2ML_OLD_SOURCE_ATTEMPTS_KEY]))
    {
        return 0;
    }

    return count($session[G2ML_OLD_SOURCE_ATTEMPTS_KEY]);
}

// The password is typed once and held; forty resumes over real connections do not count as tries.
test('#383 L6 resume: the password is typed once, held, and 40 resumes over real connections do not count as tries', function () use (&$g2mlTs): void
{
    $session = [];
    $daily   = g2ml_ts_daily_file();
    $now     = time();

    // The secret is stored BEFORE the typed-in open. Storing wipes the whole
    // secret record, including the note of which settings were used, and the
    // open writes that note again; the other order loses it and every resume is
    // then refused as "settings changed" (reported in the L6 findings).
    $key = g2ml_oldSourceSecretStore($session, $g2mlTs['roPassword'], $now);
    assert_true(is_string($key), 'the key for the cookie is given');
    assert_same(64, strlen((string) $key));

    // Open with the typed password and the settings.
    $settings = g2ml_ts_settings();
    $opened   = g2ml_oldSourceOpen($settings, $g2mlTs['roPassword'], $session, $daily, null, $now);

    // The open must have worked.
    assert_true($opened['ok'], $opened['message']);
    $opened['link']->close();

    // What is in the session bag holds neither the password nor the key.
    $bag = json_encode($session);
    assert_false(str_contains($bag, $g2mlTs['roPassword']), 'the password is not in the session bag');
    assert_false(str_contains($bag, (string) $key), 'the key is not in the session bag');
    assert_true(g2ml_oldSourceSecretHeld($session, $now));

    // Note the tries and the daily file before the resumes.
    $triesBefore = g2ml_ts_tries_in($session);
    $dailyBefore = '';

    // Keep what the daily file holds now, if it exists.
    if (is_file($daily))
    {
        $dailyBefore = (string) file_get_contents($daily);
    }

    // The typed-in open counted as one try.
    assert_same(1, $triesBefore, 'the typed-in open counted as one try');

    // Remember each separate server connection number.
    $serverIds = [];

    // Resume forty times, each a moment later.
    for ($index = 1; $index <= 40; $index = $index + 1)
    {
        $resumed = g2ml_oldSourceResume($settings, (string) $key, $session, null, $now + $index);

        // Each resume must work and be encrypted.
        assert_true($resumed['ok'], 'resume ' . $index . ': ' . $resumed['message']);
        assert_true($resumed['encrypted'], 'resume ' . $index . ' is encrypted too');

        // Read this connection's number from the old server, so separate connections can be counted.
        $read = g2ml_ts_guarded($resumed['link'], 'SELECT CONNECTION_ID() AS `id`, COUNT(*) AS `n` FROM `tblSettings`');
        assert_true($read['ok'], $read['message']);
        $serverIds[(string) $read['rows'][0]['id']] = true;

        // Close the resumed connection.
        $resumed['link']->close();
    }

    // Forty separate connections were made, and none was counted as a try.
    assert_same(40, count($serverIds), 'forty separate connections were made to the old server');
    assert_same($triesBefore, g2ml_ts_tries_in($session), 'the resumes were not counted in the session');

    // Read the daily file again.
    $dailyAfter = '';

    // Read the daily file again, if it exists.
    if (is_file($daily))
    {
        $dailyAfter = (string) file_get_contents($daily);
    }

    // The daily file is unchanged and the secret is still held.
    assert_same($dailyBefore, $dailyAfter, 'nor in the daily file');
    assert_true(g2ml_oldSourceSecretHeld($session, $now + 40), 'the secret is still held');

    // Keep the session and the key for the next test.
    $g2mlTs['resumeSession'] = $session;
    $g2mlTs['resumeKey']     = $key;
    $g2mlTs['resumeNow']     = $now;
});

// Changed settings, a wrong or missing key, a wipe and the 60 minute limit are each refused with a plain sentence.
test('#383 L6 resume: changed settings, a wrong or missing key, a wipe and the 60 minute limit are each refused with a plain sentence', function () use (&$g2mlTs): void
{
    $session  = $g2mlTs['resumeSession'];
    $key      = (string) $g2mlTs['resumeKey'];
    $now      = (int) $g2mlTs['resumeNow'];
    $settings = g2ml_ts_settings();

    // Settings that are not the typed-in ones: a different database, user, port, encryption, tick, certificate file.
    $changes = [
        ['database' => 'another_database'],
        ['user' => 'another_user'],
        ['port' => 3307],
        ['host' => 'another-host.example.test'],
        ['encryption' => G2ML_OLD_SOURCE_ENCRYPTION_NOVERIFY],
        ['private_network' => false],
        ['ca_file' => '/certs/another.pem'],
    ];

    // Each changed setting is refused.
    foreach ($changes as $change)
    {
        $try = g2ml_oldSourceResume(g2ml_ts_settings($change), $key, $session, null, $now + 50);

        // Each changed setting is refused with the plain sentence and no connection.
        assert_false($try['ok'], 'refused when changed: ' . json_encode($change));
        assert_same('settings_changed', $try['code'], json_encode($change));
        assert_same(g2ml_oldSourceRuleSentence('settings_changed'), $try['message']);
        assert_same(null, $try['link']);
    }

    // A wrong key, a key of the wrong shape and no key.
    $wrong = g2ml_oldSourceResume($settings, str_repeat('0', 64), $session, null, $now + 51);
    assert_false($wrong['ok']);
    assert_same('secret_missing', $wrong['code']);

    // A key of the wrong shape is refused.
    $shape = g2ml_oldSourceResume($settings, 'not-a-key', $session, null, $now + 51);
    assert_false($shape['ok']);

    // No key at all is refused as missing.
    $none = g2ml_oldSourceResume($settings, null, $session, null, $now + 51);
    assert_false($none['ok']);
    assert_same('secret_missing', $none['code']);

    // Wrong key attempts do not wipe: the right key still works.
    $again = g2ml_oldSourceResume($settings, $key, $session, null, $now + 52);
    assert_true($again['ok'], $again['message']);
    $again['link']->close();

    // The 60 minute limit: one second before is fine, at 3600 seconds it is forgotten.
    $late = g2ml_oldSourceResume($settings, $key, $session, null, $now + 3599);
    assert_true($late['ok'], 'one second short of 60 minutes: ' . $late['message']);
    $late['link']->close();

    // At exactly 3600 seconds the secret has expired, is wiped, and stays gone.
    $expired = g2ml_oldSourceResume($settings, $key, $session, null, $now + 3600);
    assert_false($expired['ok']);
    assert_same('secret_expired', $expired['code'], 'exactly 3600 seconds is expired');
    assert_same(g2ml_oldSourceRuleSentence('secret_expired'), $expired['message']);
    assert_false(g2ml_oldSourceSecretHeld($session, $now + 3600));
    assert_false(isset($session[G2ML_OLD_SOURCE_SESSION_KEY]), 'and the secret was wiped from the session');
    $afterExpiry = g2ml_oldSourceResume($settings, $key, $session, null, $now + 4000);
    assert_false($afterExpiry['ok'], 'and it stays gone');

    // Open first and store afterwards: resume works as well (the settings note is kept).
    $other    = [];
    $openOnly = g2ml_oldSourceOpen($settings, $g2mlTs['roPassword'], $other, g2ml_ts_daily_file(), null, $now);
    assert_true($openOnly['ok'], $openOnly['message']);
    $openOnly['link']->close();
    $otherKey = g2ml_oldSourceSecretStore($other, $g2mlTs['roPassword'], $now);
    $after    = g2ml_oldSourceResume($settings, (string) $otherKey, $other, null, $now + 1);
    assert_true($after['ok'], 'open then store: ' . $after['message']);
    $after['link']->close();

    // A new store and open, then an explicit wipe.
    $fresh = [];
    $newKey = g2ml_oldSourceSecretStore($fresh, $g2mlTs['roPassword'], $now);
    $open  = g2ml_oldSourceOpen($settings, $g2mlTs['roPassword'], $fresh, g2ml_ts_daily_file(), null, $now);
    assert_true($open['ok'], $open['message']);
    $open['link']->close();
    assert_true(g2ml_oldSourceResume($settings, (string) $newKey, $fresh, null, $now + 1)['ok'] === true);
    g2ml_oldSourceSecretWipe($fresh);
    $wiped = g2ml_oldSourceResume($settings, (string) $newKey, $fresh, null, $now + 2);
    assert_false($wiped['ok']);
    assert_same('secret_missing', $wiped['code']);
    assert_false(str_contains(json_encode($fresh), $g2mlTs['roPassword']));
});

// Typed-in tries are counted, and the eleventh in a window is refused before any connection is made.
test('#383 L6 resume: typed-in tries ARE counted, and the eleventh in a window is refused before any connection is made', function () use (&$g2mlTs): void
{
    $session = [];
    $daily   = g2ml_ts_daily_file();
    $now     = time();
    $before  = g2ml_ts_connections(g2ml_ts_root('old'));

    // Start with no last answer.
    $last = [];

    // Try ten times with a wrong password; each reaches the old server and is refused.
    for ($index = 1; $index <= 10; $index = $index + 1)
    {
        $last = g2ml_oldSourceOpen(g2ml_ts_settings(), $g2mlTs['roPassword'] . 'x', $session, $daily, null, $now + $index);
        assert_same('cannot_connect', $last['code'], 'try ' . $index . ' reached the old server and was refused for the wrong password');
        assert_same(1045, $last['number']);
    }

    // Ten tries were counted.
    assert_same(10, g2ml_ts_tries_in($session));

    // Count the old server's connections after the ten tries.
    $connectionsAfterTen = g2ml_ts_connections(g2ml_ts_root('old'));
    assert_true((int) $connectionsAfterTen >= (int) $before + 10, 'ten tries reached the old server');

    // Make an eleventh try with the right password in the same window.
    $eleventh = g2ml_oldSourceOpen(g2ml_ts_settings(), $g2mlTs['roPassword'], $session, $daily, null, $now + 11);

    // It is refused for too many tries, and makes no connection.
    assert_false($eleventh['ok']);
    assert_same('too_many_tries', $eleventh['code']);
    assert_same(g2ml_ts_connections(g2ml_ts_root('old')), $connectionsAfterTen, 'the eleventh made no connection at all');

    // A quarter of an hour later, the window has passed.
    $later = g2ml_oldSourceOpen(g2ml_ts_settings(), $g2mlTs['roPassword'], $session, $daily, null, $now + 11 + G2ML_OLD_SOURCE_WINDOW_SECONDS);
    assert_true($later['ok'], $later['message']);
    $later['link']->close();
});
