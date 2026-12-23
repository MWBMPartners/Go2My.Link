<?php
/**
 * Copyright (c) 2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * Unit tests — the notice that upgrade steps are waiting (#383 W9): the
 * banner, the upload's note, and the daily check's private file.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383 (W9)
 */

declare(strict_types=1); // Strict types.

require_once dirname(__DIR__, 2) . '/web/_functions/upgrade_notice.php'; // The notice.
require_once dirname(__DIR__, 2) . '/web/_functions/version.php'; // The upload's note.

test('upgrade notice: no banner when nothing waits', function (): void
{
    assert_same('', g2ml_upgradeNoticeHtml(0)); // Empty.
    assert_same('', g2ml_upgradeNoticeHtml(-1)); // Empty.
});

test('upgrade notice: the banner names its region, gives the number and links to the wizard', function (): void
{
    $html = g2ml_upgradeNoticeHtml(3); // Three waiting.

    assert_contains('aria-labelledby="g2ml-upgrade-notice"', $html); // A named region.
    assert_contains('id="g2ml-upgrade-notice"', $html); // Its name.
    assert_contains('Steps waiting: 3.', $html); // The number.
    assert_contains('href="/setup/"', $html); // The wizard.
});

test('upgrade notice: the seed holds the same words as the code', function (): void
{
    $seed = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_sql/seeds/130_upgrade_notice_words.sql'); // The seed.
    $code = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/upgrade_notice.php'); // The code.

    foreach (array('upgrade_notice.title', 'upgrade_notice.body', 'upgrade_notice.link') as $key) // Each sentence.
    {
        assert_same(1, preg_match("/'en-GB', '" . preg_quote($key, '/') . "', '([^']*)'/", $seed, $found), $key); // In the seed.
        assert_contains("'" . $found[1] . "'", $code); // And in the code.
    }
});

test('upgrade notice: the upload note is read, and anything odd is left out', function (): void
{
    $folder = sys_get_temp_dir() . '/g2ml-un-' . bin2hex(random_bytes(6)); // A folder of its own.
    mkdir($folder, 0700); // Made.

    assert_same(array('commit' => '', 'branch' => '', 'uploaded' => '', 'via' => ''), g2ml_buildStampRead($folder)); // No file.

    file_put_contents($folder . '/.g2ml-build', "commit=0123456789abcdef0123456789abcdef01234567\nbranch=release-candidate\nuploaded=2026-12-15T10:11:12Z\n"); // As the upload writes it.
    assert_same(array('commit' => '0123456789abcdef0123456789abcdef01234567', 'branch' => 'release-candidate', 'uploaded' => '2026-12-15T10:11:12Z', 'via' => ''), g2ml_buildStampRead($folder)); // Read.

    file_put_contents($folder . '/.g2ml-build', "commit=0123456789abcdef0123456789abcdef01234567\nbranch=main\nuploaded=2026-12-15T10:11:12Z\nvia=install-button\nversion=1.0.1\nbuild=73\n"); // As the update button writes it (#384 U7).
    assert_same(array('commit' => '0123456789abcdef0123456789abcdef01234567', 'branch' => 'main', 'uploaded' => '2026-12-15T10:11:12Z', 'via' => 'install-button'), g2ml_buildStampRead($folder)); // Read, with how it arrived.

    file_put_contents($folder . '/.g2ml-build', "via=somewhere-else\n"); // An unknown way.
    assert_same('', g2ml_buildStampRead($folder)['via'], 'an unknown way of arriving is left out'); // Left out.

    file_put_contents($folder . '/.g2ml-build', "commit=unknown\nbranch=<b>x</b>\nuploaded=yesterday\n"); // Odd.
    assert_same(array('commit' => '', 'branch' => '', 'uploaded' => '', 'via' => ''), g2ml_buildStampRead($folder)); // Nothing kept.

    unlink($folder . '/.g2ml-build'); // Tidy.
    rmdir($folder); // Tidy.
});

test('upgrade notice: the daily mark changes with the day and with the code', function (): void
{
    $folder = sys_get_temp_dir() . '/g2ml-un-' . bin2hex(random_bytes(6)); // A folder of its own.
    mkdir($folder, 0700); // Made.
    $first = g2ml_upgradeCheckStamp($folder, 1797300000); // One day.

    assert_same($first, g2ml_upgradeCheckStamp($folder, 1797300000)); // The same again.
    assert_true($first !== g2ml_upgradeCheckStamp($folder, 1797300000 + 86400), 'the next day differs'); // Another day.

    file_put_contents($folder . '/.g2ml-build', "commit=abcdef1\n"); // An upload arrives.
    assert_true($first !== g2ml_upgradeCheckStamp($folder, 1797300000), 'new code differs'); // Checked again.

    unlink($folder . '/.g2ml-build'); // Tidy.
    rmdir($folder); // Tidy.
});

test('upgrade notice: with no database, or nowhere to note the check, nothing happens', function (): void
{
    assert_same(false, g2ml_upgradeReportWaiting(null, sys_get_temp_dir(), 'production', 1797300000)); // No database.
});

test('upgrade notice: the upload writes its note after the files, and never on a dry run', function (): void
{
    $script = (string) file_get_contents(dirname(__DIR__, 2) . '/scripts/sftp-deploy.sh'); // The upload.
    $remove = strpos($script, 'rm -f \"${TARGET}/.g2ml-build\"'); // Removed first.
    $mirror = strpos($script, 'echo "mirror --reverse --verbose'); // The files.
    $write  = strpos($script, '-o \"${TARGET}/.g2ml-build\"'); // Written.

    assert_true($remove !== false && $mirror !== false && $write !== false, 'all three lines are there'); // Present.
    assert_true($remove < $mirror && $mirror < $write, 'removed before the files, written after them'); // In order.
    assert_contains('if [[ -z "${DRY}" ]]', substr($script, $mirror, $write - $mirror)); // Guarded.
});
