<?php
/**
 * Copyright (c) 2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * Unit tests — the Updates screen and its rules (#384, U8).
 *
 * Covers web/_functions/update_admin.php, the dashboard page
 * Go2My.Link/_admin/public_html/pages/staff/updates/index.php, the route
 * marker check in scripts/sftp-deploy.sh, seed 131 and the menu entry.
 *
 * The file name sorts after update_stage_test.php and update_switch_test.php
 * on purpose, so their helpers (a prepared release, a fake page prober) are
 * already loaded when the install and rollback wrappers are tried. Every
 * folder is a new temporary one. No real network is used. The page is run in
 * a new PHP process with small stand-ins for the dashboard's own functions.
 *
 * NOT covered here, because it needs a browser or a real host: how the page
 * looks, and the real page prober asking the real addresses.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #384 (U8)
 */

declare(strict_types=1); // Strict types.

require_once dirname(__DIR__, 2) . '/web/_functions/update_admin.php'; // The code under test.
require_once dirname(__DIR__, 2) . '/web/_functions/security.php'; // g2ml_verifyPassword().

// ============================================================================
// Helpers (names start with _g2mlUa so they cannot clash with other tests)
// ============================================================================

/** The repository's root folder. */
function _g2mlUaRoot(): string
{
    return dirname(__DIR__, 2); // The repository.
}

/** The page's file. */
function _g2mlUaPagePath(): string
{
    return _g2mlUaRoot() . '/web/Go2My.Link/_admin/public_html/pages/staff/updates/index.php'; // The page.
}

/** A new temporary copy folder with the private folder in it. */
function _g2mlUaCopy(): string
{
    $folder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'g2ml-u8-' . bin2hex(random_bytes(6)); // Its own name.
    mkdir($folder, 0700); // Made.
    mkdir($folder . '/_auth_keys', 0700); // The private folder.

    return $folder; // The copy.
}

/** Remove a temporary folder, never following links. */
function _g2mlUaRemove(string $folder): void
{
    g2ml_updateRemoveTree($folder); // The code's own careful remover.
}

/** The password hash the page tests use. */
function _g2mlUaHash(): string
{
    return password_hash('right-password', PASSWORD_DEFAULT); // A hash.
}

// ============================================================================
// Text from a release
// ============================================================================

test('#384 U8: text from a release has no line break, control character or long hexadecimal run', function (): void
{
    assert_same('a?b?c', g2ml_updateAdminCleanText("a\nb\rc"), 'line breaks'); // No false log line.
    assert_same('a?b', g2ml_updateAdminCleanText("a\x00b"), 'a null byte'); // No control character.
    assert_same('x[hidden]y', g2ml_updateAdminCleanText('x' . str_repeat('a1', 20) . 'y'), 'a code or fingerprint'); // Hidden.
    assert_same('x' . str_repeat('a1', 7) . 'y', g2ml_updateAdminCleanText('x' . str_repeat('a1', 7) . 'y'), 'a short run is kept'); // Kept.
    assert_same(10, strlen(g2ml_updateAdminCleanText(str_repeat('z', 50), 10)), 'cut to the length asked'); // Short.
    assert_true(preg_match('//u', g2ml_updateAdminCleanText("name\xFF\xFE.php")) === 1, 'invalid UTF-8 comes out valid'); // Valid.
    assert_same('<b>', g2ml_updateAdminCleanText('<b>'), 'HTML is left for the page to escape'); // Escaped where printed.
    assert_same(array('a?b', 'ok'), g2ml_updateAdminCleanNames(array("a\nb", 'ok', 5)), 'names: text only, cleaned'); // A list.
    assert_same(2, count(g2ml_updateAdminCleanNames(array('a', 'b', 'c'), 2)), 'names: limited'); // Limited.
});

// ============================================================================
// The log file
// ============================================================================

test('#384 U8: the log gets one clean line per event, never a secret, and is made when missing', function (): void
{
    $copy = _g2mlUaCopy(); // A copy.
    $code = bin2hex(random_bytes(16)); // Something that looks like the hatch's code.

    assert_true(g2ml_updateAdminLog($copy, 'Installed', "from 1.0.0\nFAKE LINE | user 9 | code " . $code, 7, 1797300000), 'written'); // Written, folder made.

    $lines = file($copy . '/_logs/upgrade.log', FILE_IGNORE_NEW_LINES); // What was written.
    assert_same(1, count($lines), 'one line, whatever the text held'); // One.
    assert_contains('2026-12-15', $lines[0]); // The date.
    assert_contains(' | installed | user 7 | ', $lines[0]); // The event and the account.
    assert_false(str_contains($lines[0], $code), 'the code is not in the log'); // Hidden.
    assert_contains('[hidden]', $lines[0]); // Said so.

    assert_true(g2ml_updateAdminLog($copy, 'x', 'second', 0, 1797300001), 'a second line'); // Added.
    assert_same(2, count(file($copy . '/_logs/upgrade.log')), 'added, not replaced'); // Two.

    _g2mlUaRemove($copy); // Tidy up.
});

test('#384 U8: the log is not written through a link, and a big one is moved aside', function (): void
{
    $copy = _g2mlUaCopy(); // A copy.

    if (function_exists('symlink')) // Links can be made here.
    {
        mkdir($copy . '/elsewhere'); // Somewhere else.
        symlink($copy . '/elsewhere', $copy . '/_logs'); // _logs is a link.
        assert_false(g2ml_updateAdminLog($copy, 'x', 'text'), 'refused through a linked folder'); // Refused.
        assert_same(array(), array_values(array_diff(scandir($copy . '/elsewhere'), array('.', '..'))), 'nothing written there'); // Nothing.
        unlink($copy . '/_logs'); // Tidy the link.
    }

    mkdir($copy . '/_logs'); // A real folder.
    file_put_contents($copy . '/_logs/upgrade.log', str_repeat('x', G2ML_UPDATE_ADMIN_LOG_MAX_BYTES + 10)); // Too big.
    assert_true(g2ml_updateAdminLog($copy, 'x', 'fresh'), 'written'); // Written.
    assert_true(is_file($copy . '/_logs/upgrade.log.1'), 'the old lines are kept once'); // Kept.
    assert_true(filesize($copy . '/_logs/upgrade.log') < 200, 'a fresh log was started'); // Small again.

    _g2mlUaRemove($copy); // Tidy up.
});

// ============================================================================
// The route marker and the install switch
// ============================================================================

test('#384 U8: the route marker: missing means the upload; anything unknown is refused; a link is never written through', function (): void
{
    $copy = _g2mlUaCopy(); // A copy.

    assert_same('github-upload', g2ml_updateAdminRouteRead($copy), 'missing means the normal route'); // Default.
    assert_true(g2ml_updateAdminRouteWrite($copy, 'install-button'), 'written'); // On.
    assert_same('install-button', g2ml_updateAdminRouteRead($copy)); // Read back.
    assert_same("install-button\n", (string) file_get_contents($copy . '/_auth_keys/.update-mode'), 'the file the upload script reads'); // The form.
    assert_true(g2ml_updateAdminRouteWrite($copy, 'github-upload'), 'switched back'); // Off.
    assert_false(file_exists($copy . '/_auth_keys/.update-mode'), 'the normal route is the missing file'); // Gone.
    assert_false(g2ml_updateAdminRouteWrite($copy, 'something-else'), 'an unknown route is refused'); // Refused.

    file_put_contents($copy . '/_auth_keys/.update-mode', "maybe\n"); // Garbage.
    assert_same('unknown', g2ml_updateAdminRouteRead($copy), 'garbage is unknown, not the default'); // Not trusted.
    file_put_contents($copy . '/_auth_keys/.update-mode', str_repeat('x', 500)); // Too big.
    assert_same('unknown', g2ml_updateAdminRouteRead($copy), 'a big file is unknown'); // Not trusted.
    unlink($copy . '/_auth_keys/.update-mode'); // Tidy.

    if (function_exists('symlink')) // Links can be made here.
    {
        file_put_contents($copy . '/target', "install-button\n"); // A file elsewhere.
        symlink($copy . '/target', $copy . '/_auth_keys/.update-mode'); // The marker is a link.
        assert_same('unknown', g2ml_updateAdminRouteRead($copy), 'a link is not trusted'); // Not trusted.
        assert_false(g2ml_updateAdminRouteWrite($copy, 'install-button'), 'never written through a link'); // Refused.
        assert_same("install-button\n", (string) file_get_contents($copy . '/target'), 'the target is untouched'); // Untouched.
    }

    _g2mlUaRemove($copy); // Tidy up.
});

test('#384 U8: the install button is on only when the setting, this copy\'s marker and signature checking all say so', function (): void
{
    $copy = _g2mlUaCopy(); // A copy.

    assert_same('setting-off', g2ml_updateAdminInstallState($copy, false, true)['reason'], 'the safe default is off'); // Off.
    assert_same('setting-off', g2ml_updateAdminInstallState($copy, 'true', true)['reason'], 'only a real "on" counts'); // Off.
    assert_same('setting-off', g2ml_updateAdminInstallState($copy, 1, true)['reason'], 'a number is not "on"'); // Off.
    assert_same('route-upload', g2ml_updateAdminInstallState($copy, true, true)['reason'], 'a copy updated by the upload is off'); // Off.

    g2ml_updateAdminRouteWrite($copy, 'install-button'); // This copy opts in.
    assert_same('sodium', g2ml_updateAdminInstallState($copy, true, false)['reason'], 'no signature check, no install'); // Off.
    assert_true(g2ml_updateAdminInstallState($copy, true, true)['allowed'], 'all three say yes'); // On.
    assert_same('setting-off', g2ml_updateAdminInstallState($copy, false, true)['reason'], 'the marker alone is not enough'); // Off.

    file_put_contents($copy . '/_auth_keys/.update-mode', "garbage\n"); // Unreadable marker.
    assert_same('route-unknown', g2ml_updateAdminInstallState($copy, true, true)['reason'], 'when unsure, off'); // Off.

    assert_false(g2ml_updateAdminSettingIsOn(), 'without the site\'s settings code the setting is off'); // Off.

    _g2mlUaRemove($copy); // Tidy up.
});

test('#384 U8: switching the install button on writes the marker first and undoes it when the setting cannot be saved', function (): void
{
    $copy  = _g2mlUaCopy(); // A copy.
    $saved = array(); // What was saved.

    $good = function (string $id, bool $value) use (&$saved): bool // A setting that saves.
    {
        $saved[$id] = $value; // Kept.
        return true; // Saved.
    };

    $bad = function (string $id, bool $value): bool // A setting that does not save.
    {
        return false; // Not saved.
    };

    $refused = g2ml_updateAdminSetRoute($copy, true, $bad); // The setting fails.
    assert_false($refused['ok'], 'refused'); // Refused.
    assert_same('github-upload', g2ml_updateAdminRouteRead($copy), 'nothing is half switched on'); // Back.

    $worked = g2ml_updateAdminSetRoute($copy, true, $good); // Works.
    assert_true($worked['ok'], $worked['message']); // On.
    assert_same(array('updates.install_button' => true), $saved, 'the shared setting was switched on'); // Saved.
    assert_same('install-button', g2ml_updateAdminRouteRead($copy), 'this copy is marked'); // Marked.

    $saved = array(); // Reset.
    $off   = g2ml_updateAdminSetRoute($copy, false, $good); // Back to the upload.
    assert_true($off['ok'], $off['message']); // Off.
    assert_same(array(), $saved, 'switching off leaves the shared setting alone'); // Other copies keep theirs.
    assert_same('github-upload', g2ml_updateAdminRouteRead($copy), 'this copy is the upload\'s again'); // Back.

    _g2mlUaRemove($copy); // Tidy up.
});

// ============================================================================
// The password typed again
// ============================================================================

test('#384 U8: the password is checked every time, wrong tries are counted and lock the screen, and a locked screen ignores even the right password', function (): void
{
    $copy = _g2mlUaCopy(); // A copy.
    $hash = _g2mlUaHash(); // The account's hash.
    $now  = 1797300000; // A time.

    assert_same('empty', g2ml_updateAdminReauth($copy, 5, '', $hash, $now)['reason'], 'nothing typed'); // Refused.
    assert_false(file_exists($copy . '/_auth_keys/.update_reauth'), 'an empty box is not counted'); // Not counted.
    assert_true(g2ml_updateAdminReauth($copy, 5, 'right-password', $hash, $now)['ok'], 'the right password'); // Proved.

    for ($try = 1; $try < G2ML_UPDATE_ADMIN_REAUTH_MAX; $try = $try + 1) // Wrong ones, one short of the limit.
    {
        assert_same('wrong', g2ml_updateAdminReauth($copy, 5, 'nope', $hash, $now + $try)['reason'], 'wrong ' . $try); // Counted.
    }

    assert_true(g2ml_updateAdminReauth($copy, 5, 'right-password', $hash, $now + 10)['ok'], 'the right one still works below the limit, and clears the count'); // Proved.

    for ($try = 1; $try <= G2ML_UPDATE_ADMIN_REAUTH_MAX; $try = $try + 1) // Now enough to lock.
    {
        g2ml_updateAdminReauth($copy, 5, 'nope', $hash, $now + 20); // Wrong.
    }

    $locked = g2ml_updateAdminReauth($copy, 5, 'right-password', $hash, $now + 21); // The right password while locked.
    assert_false($locked['ok'], 'locked, so even the right password is refused'); // Refused.
    assert_same('locked', $locked['reason']); // Said so.
    assert_true($locked['wait'] > 0 && $locked['wait'] <= G2ML_UPDATE_ADMIN_REAUTH_LOCK, 'it says how long'); // A wait.
    assert_true(g2ml_updateAdminReauth($copy, 6, 'right-password', $hash, $now + 21)['ok'], 'another account is not locked'); // Separate.
    assert_true(g2ml_updateAdminReauth($copy, 5, 'right-password', $hash, $now + 20 + G2ML_UPDATE_ADMIN_REAUTH_LOCK + 1)['ok'], 'after the lock the right password works again'); // Open.
    assert_same(0, (int) (strpos((string) file_get_contents($copy . '/_auth_keys/.update_reauth'), 'right-password') !== false), 'no password is ever written down'); // Never.
    assert_same('600', decoct(fileperms($copy . '/_auth_keys/.update_reauth') & 0777), 'the count file is private'); // Private.

    assert_same('wrong', g2ml_updateAdminReauth($copy, 7, 'right-password', '', $now)['reason'], 'no stored hash means no'); // Refused.

    _g2mlUaRemove($copy); // Tidy up.
});

test('#384 U8: a wrong password is never allowed to go uncounted', function (): void
{
    $copy = _g2mlUaCopy(); // A copy.

    mkdir($copy . '/_auth_keys/.update_reauth'); // The count file is a folder, so it cannot be written.
    assert_same('unavailable', g2ml_updateAdminReauth($copy, 5, 'nope', _g2mlUaHash(), 1797300000)['reason'], 'refused when the count cannot be kept'); // Refused.

    _g2mlUaRemove($copy); // Tidy up.
});

// ============================================================================
// Check now, and what the check found
// ============================================================================

/** A context for the check tests: needs the U6 helpers. */
function _g2mlUaContext(array $changes = array()): array
{
    return _g2mlStgContext(_g2mlStgKey(), $changes); // A live copy on 1.0.0 build 72.
}

test('#384 U8: "Check now" can be used once in five minutes, and says when the answer cannot be kept', function (): void
{
    if (!function_exists('_g2mlStgContext')) // The U6 helpers did not load.
    {
        echo 'SKIPPED (check now): the U6 test helpers are not loaded' . PHP_EOL; // Say so.
        return; // Skip.
    }

    $copy    = _g2mlUaCopy(); // A copy.
    $context = _g2mlUaContext(array('copyChannel' => 'unknown')); // Nothing is fetched for a copy nothing identifies.
    $asked   = 0; // Network calls.
    $fetcher = function (string $url, int $maxBytes) use (&$asked): array // Must never be called.
    {
        $asked = $asked + 1; // Counted.
        return array('ok' => false, 'status' => 0, 'body' => '', 'error' => 'no'); // Fails.
    };
    $now = 1797300000; // A time.

    $first = g2ml_updateAdminCheckNow($copy, $now, $fetcher, $context); // The first press.
    assert_true($first['ok'], $first['reason'] . ' ' . $first['message']); // Ran.
    assert_same('none', $first['data']['answer']['status']); // The answer.

    $second = g2ml_updateAdminCheckNow($copy, $now + 60, $fetcher, $context); // A minute later.
    assert_false($second['ok'], 'too soon'); // Refused.
    assert_same('too-soon', $second['reason']); // Said so.
    assert_same(G2ML_UPDATE_ADMIN_CHECK_GAP - 60, $second['data']['wait'], 'it says how long to wait'); // A wait.

    assert_true(g2ml_updateAdminCheckNow($copy, $now + G2ML_UPDATE_ADMIN_CHECK_GAP + 1, $fetcher, $context)['ok'], 'allowed again after the gap'); // Ran.
    assert_same(0, $asked, 'no network call for a copy that follows nothing'); // None.

    chmod($copy . '/_auth_keys', 0500); // Nothing can be written there now.
    $blocked = g2ml_updateAdminCheckNow($copy, $now + 9999, $fetcher, $context); // Try.
    chmod($copy . '/_auth_keys', 0700); // Open again for tidying.

    if (function_exists('posix_geteuid') && posix_geteuid() !== 0) // Not root (root can write anywhere).
    {
        assert_false($blocked['ok'], 'refused when the answer cannot be kept'); // Refused.
        assert_same('not-run', $blocked['reason']); // Said so.
    }

    _g2mlUaRemove($copy); // Tidy up.
});

test('#384 U8: what the check found is judged by the one shared rule against what the copy runs', function (): void
{
    if (!function_exists('_g2mlStgContext')) // The U6 helpers did not load.
    {
        echo 'SKIPPED (offer): the U6 test helpers are not loaded' . PHP_EOL; // Say so.
        return; // Skip.
    }

    $copy    = _g2mlUaCopy(); // A copy.
    $context = _g2mlUaContext(); // 1.0.0 build 72, live.
    $keep    = function (array $answer) use ($copy): void // Keep an answer as the daily check would.
    {
        g2ml_updateWriteMemory($copy, array('checkedAt' => 1797300000, 'nextAt' => 1797386400, 'result' => $answer, 'seen' => array('created' => 0, 'builds' => array())));
    };

    assert_same('never', g2ml_updateAdminOffer($copy, $context)['state'], 'no check yet'); // Never.

    $keep(g2ml_updateFoundAnswer('github', 'live', '1.0.1', 73, true)); // Newer.
    $offer = g2ml_updateAdminOffer($copy, $context); // Judged.
    assert_same('found', $offer['state']); // Offered.
    assert_same(1797300000, $offer['checkedAt']); // When.

    $keep(g2ml_updateFoundAnswer('github', 'live', '1.0.0', 72, true)); // The same.
    assert_same('refused', g2ml_updateAdminOffer($copy, $context)['state'], 'the same build is not offered'); // Refused.
    assert_same('already-installed', g2ml_updateAdminOffer($copy, $context)['reason']); // Why.

    $keep(g2ml_updateFoundAnswer('github', 'alpha', '1.1.0-alpha.1', 80, true)); // A channel this copy does not take.
    assert_same('wrong-channel', g2ml_updateAdminOffer($copy, $context)['reason'], 'a test release is not for the live copy'); // Refused.

    $keep(g2ml_updateAnswer('none')); // Nothing newer.
    assert_same('none', g2ml_updateAdminOffer($copy, $context)['state']); // None.

    $keep(g2ml_updateAnswer('unreachable', array('error' => 'x'))); // A failed check.
    assert_same('failed', g2ml_updateAdminOffer($copy, $context)['state']); // Failed.

    _g2mlUaRemove($copy); // Tidy up.
});

// ============================================================================
// Prepare, install and roll back
// ============================================================================

test('#384 U8: "Prepare" needs a found release and prepares it with the real U6 job', function (): void
{
    if (!function_exists('_g2mlSwPrepared') || !class_exists('ZipArchive')) // The U6 and U7 helpers did not load, or this PHP has no zip extension.
    {
        echo 'SKIPPED (prepare): the U6 and U7 test helpers are not loaded, or this PHP has no zip extension' . PHP_EOL; // Say so.
        return; // Skip.
    }

    $setup = _g2mlStgSetup('1.0.1', 73); // A release and a live copy.
    $live  = $setup['live']; // The copy.
    $log   = array(); // Small downloads.
    $zip   = array(); // Archive downloads.
    $small = _g2mlStgFetcher($setup['small'], $log); // Fake manifest fetcher.
    $files = _g2mlStgFileFetcher($setup['files'], $zip); // Fake archive fetcher.

    $none = g2ml_updateAdminPrepare($live, $setup['context'], $small, $files); // Nothing was found yet.
    assert_false($none['ok'], 'nothing to prepare'); // Refused.
    assert_same('no-offer', $none['reason']); // Said so.
    assert_same(array(), $log, 'nothing was downloaded'); // Quiet.

    g2ml_updateWriteMemory($live, array('checkedAt' => 1797300000, 'nextAt' => 1797386400, 'result' => _g2mlStgOffer('1.0.1', 73), 'seen' => array('created' => 0, 'builds' => array()))); // The daily check found it.

    $done = g2ml_updateAdminPrepare($live, $setup['context'], $small, $files); // Prepared.
    assert_true($done['ok'], $done['reason'] . ' ' . $done['message']); // Prepared.
    assert_same('1.0.1', $done['data']['version']); // The release.
    assert_same(73, $done['data']['build']); // Its build.
    assert_same('1.0.1', g2ml_updateSwitchStatus($live, time())['staged']['version'], 'the screen can say what is prepared'); // Shown.

    _g2mlStgRm($live); // Tidy up.
    _g2mlStgRm($setup['work']); // And the release.
});

test('#384 U8: the install button changes nothing while it is off, and installs and rolls back once it is on', function (): void
{
    if (!function_exists('_g2mlSwPrepared') || !class_exists('ZipArchive')) // The U6 and U7 helpers did not load, or this PHP has no zip extension.
    {
        echo 'SKIPPED (install): the U6 and U7 test helpers are not loaded, or this PHP has no zip extension' . PHP_EOL; // Say so.
        return; // Skip.
    }

    $setup = _g2mlSwPrepared(); // A live copy with a prepared release.
    $live  = $setup['live']; // The copy.
    $asked = array(); // Pages asked.
    $probe = _g2mlSwProber($asked); // A fake prober.

    $off = g2ml_updateAdminInstall($live, $setup['context'], false, $probe); // The setting is off.
    assert_false($off['ok'], 'off'); // Refused.
    assert_same('install-off', $off['reason']); // Said so.

    $upload = g2ml_updateAdminInstall($live, $setup['context'], true, $probe); // The setting is on but this copy is the upload's.
    assert_same('install-off', $upload['reason'], 'this copy is not marked'); // Refused.
    assert_same(array(), $asked, 'no page was asked'); // Nothing happened.
    _g2mlSwAssertOld($setup, 'while off'); // Nothing moved.

    g2ml_updateAdminRouteWrite($live, 'install-button'); // This copy opts in.
    $setup['before'] = _g2mlStgSnapshot($live); // The copy as it is now, with the marker.

    $nosodium = $setup['context']; // A server that cannot check signatures.
    $nosodium['sodium'] = false; // So.
    assert_same('install-off', g2ml_updateAdminInstall($live, $nosodium, true, $probe)['reason'], 'no signature check, no install'); // Refused.
    _g2mlSwAssertOld($setup, 'with no signature check'); // Nothing moved.

    $result = g2ml_updateAdminInstall($live, $setup['context'], true, $probe); // On.
    assert_true($result['ok'], $result['reason'] . ' ' . $result['message']); // Installed.
    assert_same(_g2mlSwUrls(), $asked, 'the key pages came from the code, not from a caller'); // Fixed.
    assert_same(32, strlen($result['data']['hatch']['code']), 'the hatch code is returned to be shown once'); // A code.
    assert_same('install-button', g2ml_updateAdminRouteRead($live), 'the marker survives the swap'); // Kept.
    _g2mlSwAssertNew($setup, 'after the install'); // New code.

    $status = g2ml_updateSwitchStatus($live, time()); // What the screen shows.
    assert_true($status['rollbackAvailable'], 'a rollback is offered'); // Offered.

    $asked = array(); // Reset.
    $back  = g2ml_updateAdminRollback($live, $setup['context'], _g2mlSwProber($asked)); // Back.
    assert_true($back['ok'], $back['reason'] . ' ' . $back['message']); // Rolled back.
    assert_same(_g2mlSwUrls(), $asked, 'the pages again came from the code'); // Fixed.

    _g2mlSwTidy($setup); // Tidy up.
});

test('#384 U8: a set-aside journal is deleted only by a name the updater gave, and never while another job holds the lock', function (): void
{
    $copy = _g2mlUaCopy(); // A copy.
    mkdir($copy . '/_upgrade', 0700); // The work folder.
    touch($copy . '/_upgrade/.stage.lock'); // The lock file.
    $name = 'switch-damaged-20261215-101500-ab12.json'; // A name the updater gives.
    file_put_contents($copy . '/_upgrade/' . $name, '{}'); // A set-aside journal.
    file_put_contents($copy . '/_upgrade/switch.json', '{}'); // The live journal: never deleted from here.
    file_put_contents($copy . '/_upgrade/staged.json', '{}'); // Another file.

    foreach (array('switch.json', 'staged.json', '../_auth_keys', 'switch-damaged-20261215-101500-ab12.json/../x', 'switch-damaged-20261215-101500-zz99.json', '') as $bad) // Names that are not listed.
    {
        assert_same('journal-unknown', g2ml_updateAdminDeleteJournal($copy, $bad)['reason'], 'refused: ' . $bad); // Refused.
    }

    assert_true(is_file($copy . '/_upgrade/switch.json') && is_file($copy . '/_upgrade/staged.json'), 'nothing else was deleted'); // Kept.

    $paths = g2ml_switchPaths($copy); // The places.
    $lock  = g2ml_switchLockTake($paths); // Another job holds the lock.
    assert_same('busy', g2ml_updateAdminDeleteJournal($copy, $name)['reason'], 'busy'); // Refused.
    g2ml_switchLockRelease($lock['handle']); // Let go.

    $deleted = g2ml_updateAdminDeleteJournal($copy, $name); // Now.
    assert_true($deleted['ok'], $deleted['message']); // Deleted.
    assert_false(file_exists($copy . '/_upgrade/' . $name), 'gone'); // Gone.
    assert_same(array(), g2ml_switchDamagedJournals($paths), 'the screen no longer lists it'); // Not listed.

    _g2mlUaRemove($copy); // Tidy up.
});

// ============================================================================
// E-mails and the log of events
// ============================================================================

test('#384 U8: each e-mail has plain words, cleaned reasons, and never the escape hatch code or a stray line break', function (): void
{
    $code = bin2hex(random_bytes(16)); // A code that must never appear.

    foreach (array('prepared', 'installed', 'rolled-back', 'failed') as $kind) // Each kind.
    {
        $parts = g2ml_updateAdminEmailParts($kind, array('version' => '1.0.1', 'build' => 73, 'action' => 'install', 'reason' => "bad\nreason " . $code)); // The words.
        assert_true(is_array($parts), $kind); // Known.
        assert_false(str_contains($parts['subject'], "\n"), $kind . ': no line break in the subject'); // Safe.
        assert_false(str_contains(json_encode($parts), $code), $kind . ': no code'); // Never.
        assert_false(str_contains(json_encode($parts), '{version}'), $kind . ': every gap filled'); // Filled.
    }

    $installed = g2ml_updateAdminEmailParts('installed', array('version' => '1.0.1', 'build' => 73)); // One.
    assert_contains('1.0.1', $installed['data']['mailLines'][0]); // The version.
    assert_contains('73', $installed['data']['mailLines'][0]); // The build.
    assert_same(null, g2ml_updateAdminEmailParts('nonsense', array()), 'an unknown kind'); // None.
});

test('#384 U8: every global administrator is e-mailed one by one, and a failing send never stops the work', function (): void
{
    $sent = array(); // What was sent.

    $sender = function (string $to, string $subject, string $template, array $data) use (&$sent): bool // A fake mailer.
    {
        if ($to === 'broken@example.invalid') // One that throws.
        {
            throw new RuntimeException('mail down'); // A fault.
        }

        $sent[] = array($to, $template); // Kept.

        return ($to !== 'refused@example.invalid'); // One refused.
    };

    $count = g2ml_updateAdminNotify('installed', array('version' => '1.0.1', 'build' => 73), array('a@example.invalid', 'broken@example.invalid', 'refused@example.invalid', 'b@example.invalid'), $sender); // Told.
    assert_same(array('sent' => 2, 'failed' => 2), $count, 'two went, two did not, nothing threw'); // Counted.
    assert_same('update_event', $sent[0][1], 'the template'); // The template.
    assert_same(array('sent' => 0, 'failed' => 0), g2ml_updateAdminNotify('nonsense', array(), array('a@example.invalid'), $sender), 'an unknown kind sends nothing'); // None.
    assert_same(array('sent' => 0, 'failed' => 0), g2ml_updateAdminNotify('installed', array(), array(), $sender), 'nobody to tell'); // None.
    assert_true(is_file(_g2mlUaRoot() . '/web/_includes/email_templates/update_event.php'), 'the template exists'); // There.
});

test('#384 U8: the report writes the log line with cleaned names, and a failed install is reported with its reason', function (): void
{
    $copy = _g2mlUaCopy(); // A copy.

    g2ml_updateAdminReport($copy, 'install-failed', 3, array('reason' => 'files-differ', 'text' => "a file named x\nINJECTED | user 1 | y", 'version' => '1.0.1', 'build' => 73), false); // A failure.

    $lines = file($copy . '/_logs/upgrade.log', FILE_IGNORE_NEW_LINES); // The log.
    assert_same(1, count($lines), 'one line'); // One.
    assert_contains('install-failed', $lines[0]); // The event.
    assert_contains('reason=files-differ', $lines[0]); // The reason.
    assert_contains('version=1.0.1', $lines[0]); // The version.
    assert_contains('x?INJECTED', $lines[0], 'the line break became a plain character'); // Cleaned.

    _g2mlUaRemove($copy); // Tidy up.
});

// ============================================================================
// The answer after an install
// ============================================================================

test('#384 U8: the answer after an install shows the hatch address and code once, escaped, and a rollback shows neither', function (): void
{
    $words = array('installed_heading' => 'Installed', 'rolled_heading' => 'Back', 'database' => 'DB', 'wizard' => 'Wizard', 'back' => 'Back to it', 'hatch_heading' => 'Hatch', 'hatch_intro' => 'Intro', 'hatch_address' => 'Address', 'hatch_code' => 'Code', 'hatch_expires' => 'Until {time} UTC', 'previous' => 'Kept'); // The words.
    $data  = array('hatch' => array('urlPath' => '/recover-abc.php', 'code' => 'c0de<script>', 'expires' => 1797303600), 'handOver' => array('setupPath' => '/setup/')); // U7's answer.

    $html = g2ml_updateAdminDoneHtml('installed', $data, 'Version <b>1</b> is in place', $words, 'https://admin.go2my.link'); // After an install.
    assert_contains('https://admin.go2my.link/recover-abc.php', $html, 'the address'); // Shown.
    assert_contains('c0de&lt;script&gt;', $html, 'the code is escaped'); // Escaped.
    assert_false(str_contains($html, '<script>'), 'no raw tag'); // Safe.
    assert_contains('Version &lt;b&gt;1&lt;/b&gt;', $html, 'the message is escaped'); // Escaped.
    assert_contains('Until 2026-12-15 03:00 UTC', $html, 'when it stops'); // Shown.
    assert_contains('href="/setup/"', $html, 'the wizard'); // Linked.

    $odd = g2ml_updateAdminDoneHtml('installed', array('handOver' => array('setupPath' => 'javascript:alert(1)')), 'm', $words, 'https://admin.go2my.link'); // A bad path.
    assert_false(str_contains($odd, 'javascript:'), 'only a plain path is linked'); // Safe.

    $rolled = g2ml_updateAdminDoneHtml('rolled-back', array('previous' => 'x'), 'Back in place', $words, 'https://admin.go2my.link'); // After a rollback.
    assert_false(str_contains($rolled, 'recover-'), 'no hatch after a rollback'); // None.
    assert_contains('Back', $rolled); // Its heading.
});

// ============================================================================
// The page: access, token, password, and what it can never choose
// ============================================================================

/**
 * Run the page in a new PHP process with stand-ins for the dashboard's own
 * functions. Returns the output and the folder's state.
 *
 * @param  string $copy      The copy folder (G2ML_ROOT).
 * @param  array  $options   'loggedIn' (bool), 'role', 'method', 'post' (array).
 * @return array{output: string, csrfAsked: string}
 */
function _g2mlUaRunPage(string $copy, array $options): array
{
    $stubs = '<?php' . "\n"
        . 'define("G2ML_ROOT", ' . var_export($copy, true) . ');' . "\n"
        . 'define("G2ML_INCLUDES", ' . var_export($copy . '/_includes', true) . ');' . "\n"
        . '$_SERVER["REQUEST_METHOD"] = ' . var_export($options['method'], true) . ';' . "\n"
        . '$_POST = ' . var_export($options['post'], true) . ';' . "\n"
        . '$_SESSION = array("user_role" => ' . var_export($options['role'], true) . ', "user_uid" => 9);' . "\n"
        . 'function requireAuth(string $r = "User"): void { if (' . var_export($options['loggedIn'], true) . ' !== true) { echo "SIGNIN-PAGE"; exit; } }' . "\n"
        . 'function hasMinimumRole(string $a, string $b): bool { return ($a === "GlobalAdmin"); }' . "\n"
        . 'function logActivity(string $a, ?string $s = null, ?int $c = null, array $x = array()): bool { file_put_contents(G2ML_ROOT . "/activity.txt", $a . "|" . $s . "\n", FILE_APPEND); return true; }' . "\n"
        . 'function g2ml_words(string $k, string $e, array $r = array()): string { foreach ($r as $n => $v) { $e = str_replace("{" . $n . "}", (string) $v, $e); } return $e; }' . "\n"
        . 'function g2ml_renderAccessDenied(string $m): void { echo "ACCESS-DENIED"; }' . "\n"
        . 'function g2ml_sanitiseOutput(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES, "UTF-8"); }' . "\n"
        . 'function g2ml_postedText(string $n): string { if (isset($_POST[$n]) && is_string($_POST[$n])) { return $_POST[$n]; } return ""; }' . "\n"
        . 'function g2ml_validateCSRFToken(string $t, string $f): bool { file_put_contents(G2ML_ROOT . "/csrf.txt", $f . "\n", FILE_APPEND); return ($t === "goodtoken"); }' . "\n"
        . 'function g2ml_csrfField(string $f = "default"): string { return "<input type=\"hidden\" name=\"_csrf_token\" value=\"goodtoken\">"; }' . "\n"
        . 'function g2ml_currentSiteURL(string $s, string $p = ""): string { return "https://admin.go2my.link" . $p; }' . "\n"
        . 'function dbSelectOne(string $q, string $t = "", array $p = array()) { return array("passwordHash" => ' . var_export(_g2mlUaHash(), true) . '); }' . "\n"
        . 'function g2ml_verifyPassword(string $p, string $h): bool { return password_verify($p, $h); }' . "\n"
        . 'function getSetting(string $i, mixed $d = null): mixed { return $d; }' . "\n"
        . 'require ' . var_export(_g2mlUaPagePath(), true) . ';' . "\n";

    $file = $copy . '/stubs.php'; // The stand-ins and the page.
    file_put_contents($file, $stubs); // Written.

    $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=1 ' . escapeshellarg($file) . ' 2>&1'); // Run.
    $csrf   = ''; // What form names were asked for.

    if (is_file($copy . '/csrf.txt')) // Asked.
    {
        $csrf = trim((string) file_get_contents($copy . '/csrf.txt')); // The names.
    }

    return array('output' => $output, 'csrfAsked' => $csrf); // The answer.
}

test('#384 U8: a visitor who is not signed in, and a signed-in person who is not a global administrator, can use no action', function (): void
{
    if (!function_exists('shell_exec')) // Switched off.
    {
        echo 'SKIPPED (page access): shell_exec is switched off here' . PHP_EOL; // Say so.
        return; // Skip.
    }

    foreach (array('check', 'prepare', 'install', 'rollback', 'route_on', 'route_off', 'journal') as $action) // Every action.
    {
        $post = array('action' => $action, '_csrf_token' => 'goodtoken', 'current_password' => 'right-password', 'journal_checked' => '1', 'journal_name' => 'switch-damaged-20261215-101500-ab12.json'); // A perfect request.

        $copy = _g2mlUaCopy(); // A copy.
        $out  = _g2mlUaRunPage($copy, array('loggedIn' => false, 'role' => 'User', 'method' => 'POST', 'post' => $post)); // Logged out.
        assert_same('SIGNIN-PAGE', trim($out['output']), $action . ': a visitor is sent to sign in'); // Stopped.
        assert_same(array('stubs.php'), array_values(array_diff(scandir($copy), array('.', '..', '_auth_keys'))), $action . ': nothing was written for a visitor'); // Nothing.
        assert_same(array(), array_values(array_diff(scandir($copy . '/_auth_keys'), array('.', '..'))), $action . ': the private folder is untouched'); // Nothing.
        _g2mlUaRemove($copy); // Tidy up.

        foreach (array('User', 'Admin') as $role) // Anyone below a global administrator.
        {
            $copy = _g2mlUaCopy(); // A copy.
            $out  = _g2mlUaRunPage($copy, array('loggedIn' => true, 'role' => $role, 'method' => 'POST', 'post' => $post)); // Signed in.
            assert_contains('ACCESS-DENIED', $out['output'], $action . ' as ' . $role . ': refused'); // Refused.
            assert_same('', $out['csrfAsked'], $action . ' as ' . $role . ': the form token was not even looked at'); // Nothing ran.
            assert_same(array('activity.txt', 'stubs.php'), array_values(array_diff(scandir($copy), array('.', '..', '_auth_keys'))), $action . ' as ' . $role . ': only the refusal was recorded'); // Only that.
            assert_same(array(), array_values(array_diff(scandir($copy . '/_auth_keys'), array('.', '..'))), $action . ' as ' . $role . ': the private folder is untouched'); // Nothing.
            _g2mlUaRemove($copy); // Tidy up.
        }
    }
});

test('#384 U8: for a global administrator every action needs the form token and the password typed again', function (): void
{
    if (!function_exists('shell_exec')) // Switched off.
    {
        echo 'SKIPPED (page actions): shell_exec is switched off here' . PHP_EOL; // Say so.
        return; // Skip.
    }

    $base = array('action' => 'check', 'journal_checked' => '1'); // The action.

    // No token: nothing happens, and the password is not even looked at.
    $copy = _g2mlUaCopy(); // A copy.
    $out  = _g2mlUaRunPage($copy, array('loggedIn' => true, 'role' => 'GlobalAdmin', 'method' => 'POST', 'post' => $base + array('_csrf_token' => 'forged', 'current_password' => 'right-password'))); // Forged.
    assert_contains('this form was open too long', $out['output'], 'a forged token is refused'); // Said so.
    assert_same('updates_check', $out['csrfAsked'], 'the token is the one made for this action'); // Per action.
    assert_false(is_file($copy . '/_auth_keys/.update_check'), 'no check ran'); // Nothing.
    assert_false(is_file($copy . '/_auth_keys/.update_reauth'), 'the password was not counted'); // Not reached.
    _g2mlUaRemove($copy); // Tidy up.

    // A token for another action is not accepted for this one.
    $copy = _g2mlUaCopy(); // A copy.
    $out  = _g2mlUaRunPage($copy, array('loggedIn' => true, 'role' => 'GlobalAdmin', 'method' => 'POST', 'post' => array('action' => 'nonsense', '_csrf_token' => 'goodtoken', 'current_password' => 'right-password'))); // An unknown action.
    assert_contains('not known to this page', $out['output'], 'an unknown button is refused'); // Said so.
    assert_same('', $out['csrfAsked'], 'before any token or password'); // Early.
    _g2mlUaRemove($copy); // Tidy up.

    // Token, wrong password: counted, nothing done.
    $copy = _g2mlUaCopy(); // A copy.
    $out  = _g2mlUaRunPage($copy, array('loggedIn' => true, 'role' => 'GlobalAdmin', 'method' => 'POST', 'post' => $base + array('_csrf_token' => 'goodtoken', 'current_password' => 'wrong'))); // Wrong.
    assert_contains('The password is not right', $out['output'], 'a wrong password is refused'); // Said so.
    assert_false(is_file($copy . '/_auth_keys/.update_check'), 'no check ran'); // Nothing.
    assert_contains('"fails":1', (string) file_get_contents($copy . '/_auth_keys/.update_reauth'), 'the wrong try was counted'); // Counted.
    assert_contains('update_action|wrong_password', (string) file_get_contents($copy . '/activity.txt'), 'and recorded'); // Recorded.
    assert_contains('refused', (string) file_get_contents($copy . '/_logs/upgrade.log'), 'and put in the log file'); // Logged.
    _g2mlUaRemove($copy); // Tidy up.

    // No password at all.
    $copy = _g2mlUaCopy(); // A copy.
    $out  = _g2mlUaRunPage($copy, array('loggedIn' => true, 'role' => 'GlobalAdmin', 'method' => 'POST', 'post' => $base + array('_csrf_token' => 'goodtoken'))); // None.
    assert_contains('Type your password', $out['output'], 'an empty password is refused'); // Said so.
    assert_false(is_file($copy . '/_auth_keys/.update_check'), 'no check ran'); // Nothing.
    _g2mlUaRemove($copy); // Tidy up.

    // Token and right password: it runs.
    $copy = _g2mlUaCopy(); // A copy.
    $out  = _g2mlUaRunPage($copy, array('loggedIn' => true, 'role' => 'GlobalAdmin', 'method' => 'POST', 'post' => $base + array('_csrf_token' => 'goodtoken', 'current_password' => 'right-password'))); // Right.
    assert_false(str_contains($out['output'], 'Fatal error'), 'no fault: ' . substr($out['output'], 0, 400)); // Ran.
    assert_true(is_file($copy . '/_auth_keys/.update_check'), 'the check ran and its answer was kept'); // Done.
    assert_true(is_file($copy . '/_logs/upgrade.log'), 'and logged'); // Logged.
    assert_contains('update_action|success', (string) file_get_contents($copy . '/activity.txt'), 'and recorded'); // Recorded.
    _g2mlUaRemove($copy); // Tidy up.
});

test('#384 U8: a global administrator who only looks sees the screen, with no install button while it is off, and everything escaped', function (): void
{
    if (!function_exists('shell_exec')) // Switched off.
    {
        echo 'SKIPPED (page view): shell_exec is switched off here' . PHP_EOL; // Say so.
        return; // Skip.
    }

    $copy = _g2mlUaCopy(); // A copy.
    $out  = _g2mlUaRunPage($copy, array('loggedIn' => true, 'role' => 'GlobalAdmin', 'method' => 'GET', 'post' => array())); // Looking.

    assert_false(str_contains($out['output'], 'Fatal error') || str_contains($out['output'], 'Warning:'), 'no fault: ' . substr($out['output'], 0, 400)); // Ran cleanly.
    assert_contains('Check now', $out['output']); // The check button.
    assert_contains('Installed version', $out['output']); // The facts.
    assert_contains('Off. It is off until it is switched on below', $out['output'], 'it says why the install button is off'); // Why.
    assert_false(str_contains($out['output'], 'value="install"'), 'no install button while it is off'); // None.
    assert_false(str_contains($out['output'], 'value="rollback"'), 'no rollback button with nothing to go back to'); // None.
    assert_contains('value="route_on"', $out['output'], 'the switch to turn it on'); // Offered.
    assert_same(2, substr_count($out['output'], 'type="password"'), 'a password box for the check and one for the route switch'); // Two boxes.
    assert_false(is_file($copy . '/_auth_keys/.update_check'), 'looking changes nothing'); // Nothing.
    _g2mlUaRemove($copy); // Tidy up.
});

test('#384 U8: the page never passes U7 options or a prober, and never reads U7 directly', function (): void
{
    $page = (string) file_get_contents(_g2mlUaPagePath()); // The page.
    $code = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/update_admin.php'); // The rules.

    foreach (array('afterStep', "'rename'", '$prober', 'g2ml_updateSwitchToStaged(', 'g2ml_updateRollback(', 'g2ml_updateStageRelease(', 'g2ml_updateHttpProbe', 'testOptions', 'fileFetcher') as $forbidden) // Things only the rules file may use.
    {
        assert_false(str_contains($page, $forbidden), 'the page must not contain ' . $forbidden); // Not there.
    }

    assert_same(1, preg_match('/g2ml_updateAdminInstall\(\$copyRoot, \$updatesContext, g2ml_updateAdminSettingIsOn\(\)\)/', $page), 'the install is called with three fixed arguments'); // Fixed.
    assert_same(1, preg_match('/g2ml_updateAdminRollback\(\$copyRoot, \$updatesContext\)/', $page), 'the rollback is called with two fixed arguments'); // Fixed.
    assert_same(1, preg_match('/g2ml_updateAdminPrepare\(\$copyRoot, \$updatesContext\)/', $page), 'prepare is called with two fixed arguments'); // Fixed.

    $stripped = (string) preg_replace('#^\s*(//|\*|/\*).*$#m', '', $code); // The rules without comment lines.
    assert_same(0, preg_match('/\$_(GET|POST|REQUEST|COOKIE|FILES)\b/', $stripped), 'the rules never read a request'); // Never.
    assert_true(str_contains($code, 'g2ml_updateSwitchToStaged($copyRoot, $context, $prober, g2ml_updateKeyPageUrls((string) $context[\'copyChannel\']), $testOptions)'), 'the pages come from the copy\'s own list'); // Fixed.
});

test('#384 U8: the page checks the role first, then the token, then the password, and each form has its own token name', function (): void
{
    $page = (string) file_get_contents(_g2mlUaPagePath()); // The page.

    $role     = strpos($page, "hasMinimumRole(\$updatesUserRole, 'GlobalAdmin')"); // The role check.
    $post     = strpos($page, "\$_SERVER['REQUEST_METHOD'] === 'POST'"); // The action section.
    $token    = strpos($page, "g2ml_validateCSRFToken(g2ml_postedText('_csrf_token'), 'updates_' . \$updatesAction)"); // The token check.
    $password = strpos($page, 'g2ml_updateAdminReauthFromDatabase('); // The password check.
    $doing    = strpos($page, 'g2ml_updateAdminCheckNow('); // The first action.

    assert_true($role !== false && $post !== false && $token !== false && $password !== false && $doing !== false, 'all the steps are there'); // Present.
    assert_true($role < $post && $post < $token && $token < $password && $password < $doing, 'in the order: role, token, password, action'); // Ordered.
    assert_same(1, preg_match('/return; \/\/ Stop here\./', $page), 'a refused person stops at the role check'); // Stops.

    preg_match_all("/g2ml_csrfField\('(updates_[a-z_]+)'\)/", $page, $found); // Each form's token name.
    assert_same(array_values(array_unique($found[1])), $found[1], 'no token name is used twice'); // Unique.
    assert_same(array('updates_check', 'updates_prepare', 'updates_install', 'updates_rollback', 'updates_journal', 'updates_route_off', 'updates_route_on'), $found[1], 'one for each form'); // All.

    preg_match_all('/name="current_password"/', $page, $boxes); // The password boxes.
    assert_same(6, count($boxes[0]), 'a password box on every form (the two route forms share one box)'); // One each.
});

test('#384 U8: every value the page prints is escaped, or is a whole number, or is the site\'s own markup', function (): void
{
    $page = (string) file_get_contents(_g2mlUaPagePath()); // The page.

    preg_match_all('/<\?php\s+echo\s+(.*?);\s*(?:\/\/[^?]*)?\?>/s', $page, $found); // Every echo in the markup.
    assert_true(count($found[1]) > 40, 'the scan found the page\'s echo statements'); // Found.

    $allowed = array('g2ml_sanitiseOutput(', '$say(', '(int) ', 'g2ml_csrfField(', '$updatesChromeTop', '$updatesChromeBottom', 'g2ml_updateAdminDoneHtml('); // Safe starts.

    foreach ($found[1] as $statement) // Each echo.
    {
        $safe = false; // Until it starts safely.

        foreach ($allowed as $start) // Each safe start.
        {
            if (str_starts_with(trim($statement), $start)) // It does.
            {
                $safe = true; // Safe.
            }
        }

        assert_true($safe, 'echo is not escaped: ' . $statement); // Safe.
    }
});

test('#384 U8: the words in the page and in the e-mails are in seed 131 with the same English, and the seed is listed with the other steps', function (): void
{
    $page = (string) file_get_contents(_g2mlUaPagePath()); // The page.
    $seed = (string) file_get_contents(_g2mlUaRoot() . '/web/_sql/seeds/131_updates_screen_words.sql'); // The seed.

    preg_match_all("/(?:\\\$say|\\\$sayPlain|g2ml_words)\(\s*'(updates\.[a-z0-9_]+)'\s*,\s*'((?:[^'\\\\]|\\\\.)*)'/", $page, $in, PREG_SET_ORDER); // The page's words.
    assert_true(count($in) > 60, 'the scan found the page\'s words'); // Found.

    preg_match_all("/\('en-GB', '([^']+)', '((?:[^']|'')*)', '[^']*', 1\)/", $seed, $rows, PREG_SET_ORDER); // The seed's words.
    $stored = array(); // Key => English.

    foreach ($rows as $row) // Each row.
    {
        $stored[$row[1]] = str_replace("''", "'", $row[2]); // Unquoted.
    }

    foreach ($in as $word) // Each page word.
    {
        $english = str_replace("\\'", "'", $word[2]); // As written.
        assert_true(isset($stored[$word[1]]), 'seed 131 lacks ' . $word[1]); // Present.
        assert_same($english, $stored[$word[1]], $word[1] . ': the page and the seed say the same'); // Same.
    }

    foreach (g2ml_updateAdminEmailWords() as $kind => $words) // The e-mails.
    {
        foreach ($words as $key => $english) // Each sentence.
        {
            assert_true(isset($stored[$key]), 'seed 131 lacks ' . $key); // Present.
            assert_same($english, $stored[$key], $key . ': the code and the seed say the same'); // Same.
        }
    }

    assert_same('Staff: updates', $stored['nav.staff_updates'], 'the menu words'); // Menu.
    assert_contains("'updates.install_button', 'Default', NULL, '0', '0'", $seed, 'the install switch starts off'); // Off.

    $steps = (string) file_get_contents(_g2mlUaRoot() . '/web/_sql/steps.json'); // The step list.
    assert_contains('seeds/131_updates_screen_words.sql', $steps, 'the seed is listed'); // Listed.
    assert_true(json_decode($steps, true) !== null, 'the list is still valid JSON'); // Valid.
});

test('#384 U8: the menu entry is for global administrators only, and the staff action is always kept in the activity log', function (): void
{
    $nav = (string) file_get_contents(_g2mlUaRoot() . '/web/_includes/nav.php'); // The menu.
    $at  = strpos($nav, "'/staff/updates'"); // The entry.

    assert_true($at !== false, 'the entry exists'); // There.
    assert_contains("hasMinimumRole(\$_SESSION['user_role'], 'GlobalAdmin')", substr($nav, (int) $at - 400, 400), 'only for a global administrator'); // Guarded.

    require_once _g2mlUaRoot() . '/web/_functions/activity_logger.php'; // The logger.
    assert_true(in_array('update_action', g2ml_activityStaffActions(), true), 'always kept'); // Kept.
});

// ============================================================================
// The upload script's route check
// ============================================================================

/**
 * Run scripts/sftp-deploy.sh with a stand-in lftp that answers from the
 * environment. Returns the output and the exit status.
 *
 * @param  array<string, string> $fake  FAKE_LIST ('missing', 'broken', 'none', 'present') and FAKE_ROUTE (the file's text).
 * @return array{output: string, status: int}
 */
function _g2mlUaRunUpload(array $fake): array
{
    $folder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'g2ml-u8-up-' . bin2hex(random_bytes(6)); // Its own folder.
    mkdir($folder, 0700); // Made.
    mkdir($folder . '/bin', 0700); // Stand-in programs.

    $lftp = "#!/bin/sh\n"
        . "file=\"\$2\"\n"
        . "if grep -q 'g2ml-service-folder' \"\$file\"; then\n"
        . "  out=\$(sed -n 's/^get .* -o \"\\(.*\\)\"\$/\\1/p' \"\$file\")\n"
        . "  printf 'go2mylink-service-folder\\n' > \"\$out\"\n"
        . "  exit 0\n"
        . "fi\n"
        . "if grep -q '^cls -1' \"\$file\"; then\n"
        . "  case \"\$FAKE_LIST\" in\n"
        . "    missing) echo 'cls: Access failed: No such file (/x)' >&2; exit 1;;\n"
        . "    broken) echo 'Fatal error: connection reset' >&2; exit 1;;\n"
        . "    present) echo '.update-mode'; exit 0;;\n"
        . "    *) exit 0;;\n"
        . "  esac\n"
        . "fi\n"
        . "if grep -q 'update-mode' \"\$file\"; then\n"
        . "  out=\$(sed -n 's/^get .* -o \"\\(.*\\)\"\$/\\1/p' \"\$file\")\n"
        . "  printf '%s\\n' \"\$FAKE_ROUTE\" > \"\$out\"\n"
        . "  exit 0\n"
        . "fi\n"
        . "echo 'UPLOAD-WOULD-RUN'\n"
        . "exit 0\n"; // The stand-in lftp.

    file_put_contents($folder . '/bin/lftp', $lftp); // Written.
    chmod($folder . '/bin/lftp', 0755); // Runs.

    $keyFile = $folder . '/hostkey'; // A made-up server key.
    shell_exec('ssh-keygen -q -t ed25519 -N "" -f ' . escapeshellarg($keyFile) . ' 2>&1'); // Made.
    $hostKey = 'example.invalid ' . trim((string) file_get_contents($keyFile . '.pub')); // The known_hosts line.
    $parts   = explode(' ', $hostKey); // Its fields.
    $hostKey = $parts[0] . ' ' . $parts[1] . ' ' . $parts[2]; // Without the comment.

    $environment = 'env -i PATH=' . escapeshellarg($folder . '/bin:' . (string) getenv('PATH')) // Only what the script needs.
        . ' DEPLOY_REF=refs/heads/main DEPLOY_EVENT=workflow_dispatch DEPLOY_DRY_INPUT=true'
        . ' SFTP_HOST=example.invalid SFTP_USER=u SFTP_BASE_PATH=/home/u/go2mylink SFTP_PASSWORD=pw'
        . ' SFTP_KNOWN_HOSTS=' . escapeshellarg($hostKey)
        . ' FAKE_LIST=' . escapeshellarg($fake['FAKE_LIST']) . ' FAKE_ROUTE=' . escapeshellarg($fake['FAKE_ROUTE']); // The stand-in's answers.

    $output = array(); // What it printed.
    $status = 0; // How it ended.
    exec('cd ' . escapeshellarg(_g2mlUaRoot()) . ' && ' . $environment . ' bash scripts/sftp-deploy.sh 2>&1', $output, $status); // Run.

    g2ml_updateRemoveTree($folder); // Tidy up.

    return array('output' => implode("\n", $output), 'status' => $status); // The answer.
}

test('#384 U8: the upload refuses a copy marked for the install button, and carries on for the normal route', function (): void
{
    $have = (string) shell_exec('command -v ssh-keygen bash 2>/dev/null'); // The tools.

    if (!function_exists('exec') || !function_exists('shell_exec') || substr_count($have, "\n") < 2) // Not here.
    {
        echo 'SKIPPED (upload route check): exec, bash or ssh-keygen is missing' . PHP_EOL; // Say so.
        return; // Skip.
    }

    $button = _g2mlUaRunUpload(array('FAKE_LIST' => 'present', 'FAKE_ROUTE' => 'install-button')); // A copy that updates itself.
    assert_true($button['status'] !== 0, 'refused'); // Refused.
    assert_contains('install button', $button['output'], 'it says why'); // Said so.
    assert_false(str_contains($button['output'], 'UPLOAD-WOULD-RUN'), 'nothing was uploaded'); // Stopped.

    $unknown = _g2mlUaRunUpload(array('FAKE_LIST' => 'present', 'FAKE_ROUTE' => 'something-new')); // A marker it does not know.
    assert_true($unknown['status'] !== 0, 'an unknown marker is refused too'); // Refused.
    assert_contains('does not know', $unknown['output']); // Said so.

    $broken = _g2mlUaRunUpload(array('FAKE_LIST' => 'broken', 'FAKE_ROUTE' => '')); // The listing fails for another reason.
    assert_true($broken['status'] !== 0, 'when it cannot look, it stops'); // Stopped.
    assert_contains('Could not look for the route marker', $broken['output']); // Said so.

    foreach (array(array('missing', ''), array('none', ''), array('present', 'github-upload')) as $normal) // The normal route, three ways.
    {
        $ok = _g2mlUaRunUpload(array('FAKE_LIST' => $normal[0], 'FAKE_ROUTE' => $normal[1])); // Normal.
        assert_same(0, $ok['status'], 'carries on (' . $normal[0] . '/' . $normal[1] . '): ' . substr($ok['output'], -300)); // Went on.
        assert_contains('Copy on the server: live', $ok['output']); // Past the check.
    }
});

test('#384 U8: the route check comes before any file is built or sent, and it also runs on a rehearsal', function (): void
{
    $script = (string) file_get_contents(_g2mlUaRoot() . '/scripts/sftp-deploy.sh'); // The upload.
    $check  = strpos($script, '.update-mode'); // The check.
    $build  = strpos($script, 'EXCLUDE_FLAGS=""'); // The start of building the upload.
    $dry    = strpos($script, 'if [[ -n "${DRY}" ]]'); // The first rehearsal-only branch.

    assert_true($check !== false && $build !== false, 'both are there'); // Present.
    assert_true($check < $build, 'checked before the upload is built'); // Ordered.
    assert_false(str_contains(substr($script, (int) $check, (int) $build - (int) $check), 'if [[ -z "${DRY}" ]]'), 'not skipped on a rehearsal'); // Always.
    assert_true($dry !== false, 'the rehearsal branch exists'); // There.
});

// ============================================================================
// Review fixes: wrong-password window, lock file, e-mail copy, plain words
// ============================================================================

test('#384 U8: wrong passwords older than the lock time are forgotten, so slips over days never lock, and counting is done under a lock file', function (): void
{
    $copy = _g2mlUaCopy(); // A copy.
    $hash = _g2mlUaHash(); // The account's hash.
    $now  = 1797300000; // A time.

    for ($try = 1; $try < G2ML_UPDATE_ADMIN_REAUTH_MAX; $try = $try + 1) // One short of the limit.
    {
        g2ml_updateAdminReauth($copy, 5, 'nope', $hash, $now + $try); // Wrong.
    }

    $later = $now + 5 + G2ML_UPDATE_ADMIN_REAUTH_LOCK + 1; // Well after those slips.
    assert_same('wrong', g2ml_updateAdminReauth($copy, 5, 'nope', $hash, $later)['reason'], 'one more slip, long after'); // Counted as the first.

    $counts = g2ml_updateAdminReauthRead($copy); // What is kept.
    assert_same(1, $counts['5']['fails'], 'only the last 15 minutes count'); // Forgotten.
    assert_same(0, $counts['5']['until'], 'not locked'); // Open.
    assert_same($later, $counts['5']['last'], 'the time of the last slip is kept'); // Recorded.
    assert_true(g2ml_updateAdminReauth($copy, 5, 'right-password', $hash, $later + 1)['ok'], 'the right password works'); // Open.

    assert_true(is_file($copy . '/_auth_keys/' . G2ML_UPDATE_ADMIN_REAUTH_FILE . '.lock'), 'the lock file is used'); // Locked while counting.
    assert_same('600', decoct(fileperms($copy . '/_auth_keys/' . G2ML_UPDATE_ADMIN_REAUTH_FILE . '.lock') & 0777), 'the lock file is private'); // Private.

    $page = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/update_admin.php'); // The code.
    assert_contains('flock($handle, LOCK_EX)', $page, 'the read, check and write are done while holding the lock'); // Held.

    _g2mlUaRemove($copy); // Tidy up.
});

test('#384 U8: writing the counts drops rows that no longer matter, and keeps locks and recent slips', function (): void
{
    $copy = _g2mlUaCopy(); // A copy.
    $now  = 1797300000; // A time.
    $file = $copy . '/_auth_keys/' . G2ML_UPDATE_ADMIN_REAUTH_FILE; // The count file.
    $old  = $now - G2ML_UPDATE_ADMIN_REAUTH_LOCK - 1; // More than 15 minutes ago.

    file_put_contents($file, json_encode(array(
        '11' => array('fails' => 2, 'until' => 0, 'last' => $old),        // An old slip.
        '12' => array('fails' => 5, 'until' => $now - 1, 'last' => $old), // A lock that has ended.
        '13' => array('fails' => 5, 'until' => $now + 60, 'last' => $old), // Still locked.
        '14' => array('fails' => 1, 'until' => 0, 'last' => $now - 60),   // A recent slip.
    ))); // Kept so far.

    g2ml_updateAdminReauth($copy, 5, 'nope', _g2mlUaHash(), $now); // Another account writes.

    $kept = json_decode((string) file_get_contents($file), true); // What is left.
    ksort($kept); // In order.
    assert_same(array(5, 13, 14), array_keys($kept), 'only rows that still matter are kept'); // Pruned.

    _g2mlUaRemove($copy); // Tidy up.
});

test('#384 U8: a large count file does not unlock anybody, and an impossibly large one refuses everybody', function (): void
{
    $copy = _g2mlUaCopy(); // A copy.
    $hash = _g2mlUaHash(); // The account's hash.
    $now  = 1797300000; // A time.
    $file = $copy . '/_auth_keys/' . G2ML_UPDATE_ADMIN_REAUTH_FILE; // The count file.
    $rows = array('5' => array('fails' => 5, 'until' => $now + 60, 'last' => $now)); // Locked.

    for ($other = 1000; $other < 3000; $other = $other + 1) // Many recent slips, well over 64 KB.
    {
        $rows[$other] = array('fails' => 1, 'until' => 0, 'last' => $now); // One each.
    }

    file_put_contents($file, json_encode($rows)); // Kept.
    assert_true(filesize($file) > 65536, 'the file is large'); // The case under test.
    assert_same('locked', g2ml_updateAdminReauth($copy, 5, 'right-password', $hash, $now)['reason'], 'still locked'); // Read.

    file_put_contents($file, str_repeat(' ', G2ML_UPDATE_ADMIN_REAUTH_FILE_MAX_BYTES + 1)); // Too large to read.
    assert_same('unavailable', g2ml_updateAdminReauth($copy, 5, 'right-password', $hash, $now)['reason'], 'refused when the count cannot be read'); // Not forgotten.

    _g2mlUaRemove($copy); // Tidy up.
});

test('#384 U8: a count that cannot be written leaves one line in the server log', function (): void
{
    $copy = _g2mlUaCopy(); // A copy.
    $log  = $copy . '/server.log'; // Where the server log goes for this test.
    mkdir($copy . '/_auth_keys/' . G2ML_UPDATE_ADMIN_REAUTH_FILE); // The count file is a folder, so it cannot be written.
    $previous = ini_set('error_log', $log); // Caught.

    g2ml_updateAdminReauth($copy, 5, 'nope', _g2mlUaHash(), 1797300000); // A wrong password.

    ini_set('error_log', (string) $previous); // Put back.
    $lines = array_values(array_filter(explode("\n", (string) @file_get_contents($log)))); // What was logged.
    assert_same(1, count($lines), 'one line'); // Just one.
    assert_contains('wrong passwords', $lines[0]); // It says what.

    _g2mlUaRemove($copy); // Tidy up.
});

test('#384 U8: the e-mails say which copy they are about, and the install e-mail is queued after the page when asked', function (): void
{
    foreach (array('prepared', 'installed', 'rolled-back', 'failed') as $kind) // Each kind.
    {
        $parts = g2ml_updateAdminEmailParts($kind, array('version' => '1.0.1', 'build' => 73, 'action' => 'install', 'reason' => 'x', 'copy' => 'beta')); // On the beta copy.
        assert_contains('beta', $parts['subject'], $kind . ': the subject names the copy'); // Named.
        assert_contains('beta', $parts['data']['mailLines'][0], $kind . ': the sentence names the copy'); // Named.
        assert_false(str_contains(json_encode($parts), '{copy}'), $kind . ': the gap is filled'); // Filled.
    }

    $sent = array(); // What was sent.

    $sender = function (string $to, string $subject, string $template, array $data) use (&$sent): bool // A fake mailer.
    {
        $sent[] = $subject; // Kept.

        return true; // Accepted.
    };

    g2ml_updateAdminNotify('installed', array('version' => '1.0.1', 'build' => 73), array('a@example.invalid'), $sender); // No copy given.
    assert_contains('(', $sent[0], 'a copy name is added when the caller gave none'); // Added.
    assert_same('live', g2ml_updateAdminCopyName(), 'with no test copy in play this is the live copy'); // Live.

    $code = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/update_admin.php'); // The code.
    assert_contains('register_shutdown_function', $code, 'the install e-mail can wait for the page'); // Queued.
    assert_true(strpos($code, 'fastcgi_finish_request') !== false, 'the browser is let go before the mail is sent'); // Released.

    $page = (string) file_get_contents(_g2mlUaPagePath()); // The page.
    assert_contains("\$mailAfterPage = (\$updatesWhat === 'installed')", $page, 'the page asks for it after an install'); // Asked.
});

test('#384 U8: the page shows plain sentences, never internal code words, labels each password box with its action, and says what Install and Roll back will do', function (): void
{
    $page = (string) file_get_contents(_g2mlUaPagePath()); // The page.

    foreach (array('(setting-off)', 'route marker', 'route-unknown)', '({reason})') as $word) // Words only the log may hold.
    {
        assert_false(str_contains($page, $word), 'the page does not print ' . $word); // Not shown.
    }

    $update = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/update_admin.php'); // Messages that reach the screen.
    assert_false(str_contains($update, "'The route marker could not"), 'no message shown to the administrator says route marker'); // Plain.

    assert_false(str_contains($page, "'updates.label_password',"), 'no password box has the same bare label'); // Each has its own.

    foreach (array('check', 'prepare', 'install', 'rollback', 'journal', 'route_on', 'route_off') as $action) // Each action's box.
    {
        assert_contains("updates.label_password_" . $action, $page, 'a label for ' . $action); // Named.
    }

    assert_contains('aria-describedby="updates-install-confirm"', $page, 'Install is described by its sentence'); // Linked.
    assert_contains('aria-describedby="updates-rollback-confirm"', $page, 'Roll back is described by its sentence'); // Linked.
    assert_contains('Pressing Install will replace', $page, 'what Install does'); // Said.
    assert_contains('Pressing Roll back will replace', $page, 'what Roll back does'); // Said.
    assert_contains("\$updatesStatus['hatchExpires']", $page, 'whether an escape hatch is active is shown'); // Shown.
    assert_contains("\$updatesOk = g2ml_updateAdminCleanText((string) \$updatesResult['message'], 1200)", $page, 'what Prepare left behind is kept'); // Kept.
});

test('#463 review: when the count of wrong passwords cannot be written, no password is checked', function (): void
{
    $copy = _g2mlUaCopy(); // A copy.
    $file = $copy . '/_auth_keys/' . G2ML_UPDATE_ADMIN_REAUTH_FILE; // The count file.
    $hash = _g2mlUaHash(); // The stored password.
    $now  = 1797300000; // A time.
    mkdir($file); // A folder where the file belongs: the lock can be made, the count cannot be written.

    assert_same('unavailable', g2ml_updateAdminReauth($copy, 7, 'wrong', $hash, $now)['reason']); // Not counted.
    $right = g2ml_updateAdminReauth($copy, 7, 'right-password', $hash, $now); // The right one.
    assert_false($right['ok'], 'the right password is not accepted either'); // Or guesses would be free.
    assert_same('unavailable', $right['reason']); // Said so.
    rmdir($file); // Out of the way.

    file_put_contents($file, '{}'); // A real file...
    chmod($file, 0400); // ...that may not be changed.

    if (function_exists('posix_geteuid') && posix_geteuid() !== 0) // Not root (root can write anywhere).
    {
        assert_false(g2ml_updateAdminReauth($copy, 7, 'right-password', $hash, $now)['ok'], 'refused when read-only'); // Refused.
    }

    chmod($file, 0600); // Open again for tidying.
    assert_true(g2ml_updateAdminReauth($copy, 7, 'right-password', $hash, $now)['ok'], 'accepted once it can be written'); // Back.
    _g2mlUaRemove($copy); // Tidy up.
});
