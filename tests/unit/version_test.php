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
 * 🧪 Check — version and build numbers, their order, and which releases a copy takes
 *    (#384, piece U1)
 * ============================================================================
 *
 * Covers web/_functions/version.php: which version texts are accepted, that
 * alpha < beta < release candidate < stable for the same numbers, and which
 * release channels each copy of the site (live, rc, beta, alpha, unknown)
 * follows, what counts as a build number, and when a release is newer.
 *
 * WHAT THIS CHECK CANNOT DO
 *
 * It does not check that G2ML_VERSION and G2ML_BUILD match a real release, or
 * that the build number was raised; the release workflow has to do that (U4).
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #384 (piece U1)
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/web/_functions/version.php'; // The functions under test.

test('#384 U1: the four version forms from standard B12 are accepted and split correctly', function (): void
{
    // Each accepted text and the parts it must split into.
    $cases = [
        '1.4.0'          => ['major' => 1, 'minor' => 4, 'patch' => 0, 'stage' => 'stable', 'number' => 0],
        '1.4.0-alpha.3'  => ['major' => 1, 'minor' => 4, 'patch' => 0, 'stage' => 'alpha', 'number' => 3],
        '1.4.0-beta.1'   => ['major' => 1, 'minor' => 4, 'patch' => 0, 'stage' => 'beta', 'number' => 1],
        '1.4.0-rc.2'     => ['major' => 1, 'minor' => 4, 'patch' => 0, 'stage' => 'rc', 'number' => 2],
        '0.0.0'          => ['major' => 0, 'minor' => 0, 'patch' => 0, 'stage' => 'stable', 'number' => 0],
        '999999.10.20'   => ['major' => 999999, 'minor' => 10, 'patch' => 20, 'stage' => 'stable', 'number' => 0],
    ];

    foreach ($cases as $text => $expected) // Each case.
    {
        assert_same($expected, g2ml_versionParse($text), $text); // Split as expected.
        assert_true(g2ml_versionIsValid($text), $text); // And called valid.
    }
});

test('#384 U1: every other way of writing a version is refused', function (): void
{
    // Texts that look nearly right but are not one of the four forms.
    $refused = [
        '',                // Nothing.
        'v1.0.0',          // A leading "v" (that belongs to the Git tag only).
        '1.0',             // Two numbers.
        '1.0.0.0',         // Four numbers.
        '1.0.0-rc',        // A stage without its number (the old v1.0.0-rc tag's form).
        '1.0.0-rc.0',      // Stage numbers start at 1.
        '1.0.0-rc.01',     // A leading zero.
        '01.0.0',          // A leading zero.
        '1.0.0-gamma.1',   // An unknown stage.
        '1.0.0-RC.1',      // Capitals.
        '1.0.0-beta.1.2',  // Extra parts.
        '1.0.0+build.5',   // Build labels.
        "1.0.0\n",         // A line break at the end.
        ' 1.0.0',          // A space in front.
        '1234567.0.0',     // Seven digits.
        '1.0.0-',          // A dash with nothing after it.
        '-1.0.0',          // A minus sign.
    ];

    foreach ($refused as $text) // Each text.
    {
        assert_same(null, g2ml_versionParse($text), var_export($text, true)); // Not split.
        assert_false(g2ml_versionIsValid($text), var_export($text, true)); // Not valid.
        assert_same(null, g2ml_versionCompare($text, '1.0.0'), var_export($text, true)); // Cannot be compared.
        assert_same(null, g2ml_versionCompare('1.0.0', $text), var_export($text, true)); // Either way round.
        assert_same(null, g2ml_versionChannel($text), var_export($text, true)); // Has no channel.
    }
});

test('#384 U1: versions sort alpha < beta < rc < stable, and by number within a stage', function (): void
{
    // Oldest first. Every pair is compared both ways round.
    $ordered = [
        '0.9.9',
        '1.0.0-alpha.1',
        '1.0.0-alpha.2',
        '1.0.0-alpha.10',
        '1.0.0-beta.1',
        '1.0.0-beta.2',
        '1.0.0-rc.1',
        '1.0.0-rc.2',
        '1.0.0',
        '1.0.1-alpha.1',
        '1.0.1',
        '1.0.10',
        '1.1.0-rc.9',
        '1.1.0',
        '2.0.0-alpha.1',
        '2.0.0',
        '10.0.0',
    ];

    foreach ($ordered as $earlier => $first) // Each version.
    {
        foreach ($ordered as $later => $second) // Against each version.
        {
            $expected = 0; // The same position.

            if ($earlier < $later) // The first comes earlier in the list.
            {
                $expected = -1; // So it is older.
            }

            if ($earlier > $later) // The first comes later in the list.
            {
                $expected = 1; // So it is newer.
            }

            assert_same($expected, g2ml_versionCompare($first, $second), $first . ' against ' . $second); // In order.
        }
    }
});

test('#384 U1: a release\'s channel is its stage', function (): void
{
    assert_same('stable', g2ml_versionChannel('1.2.3')); // No stage.
    assert_same('rc', g2ml_versionChannel('1.2.3-rc.4')); // Release candidate.
    assert_same('beta', g2ml_versionChannel('1.2.3-beta.4')); // Beta.
    assert_same('alpha', g2ml_versionChannel('1.2.3-alpha.4')); // Alpha.
    assert_same(['alpha', 'beta', 'rc', 'stable'], g2ml_releaseChannels()); // Least finished first.
});

test('#384 U1: each copy follows its own channel and every more finished one; an unknown copy follows none', function (): void
{
    assert_same(['stable'], g2ml_copyFollowsChannels('live')); // The live site: finished releases only.
    assert_same(['rc', 'stable'], g2ml_copyFollowsChannels('rc')); // Release-candidate copy.
    assert_same(['beta', 'rc', 'stable'], g2ml_copyFollowsChannels('beta')); // Beta copy.
    assert_same(['alpha', 'beta', 'rc', 'stable'], g2ml_copyFollowsChannels('alpha')); // Alpha copy.

    foreach (['unknown', '', 'production', 'stable', 'LIVE', 'release-candidate'] as $other) // Not copy names.
    {
        assert_same([], g2ml_copyFollowsChannels($other), var_export($other, true)); // Offered nothing.
    }

    assert_true(g2ml_copyFollowsChannel('alpha', 'stable')); // A test copy takes a finished release.
    assert_false(g2ml_copyFollowsChannel('live', 'rc')); // The live site never takes a release candidate.
    assert_false(g2ml_copyFollowsChannel('rc', 'beta')); // The rc copy never takes a beta.
    assert_false(g2ml_copyFollowsChannel('unknown', 'stable')); // An unknown copy takes nothing.
});

test('#384 U1: a copy\'s channels come from its folder name or its .g2ml-channel file', function (): void
{
    // A throwaway folder holding copies named like the server's.
    $base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'g2ml-version-test-' . bin2hex(random_bytes(6)); // Unique name.
    mkdir($base . DIRECTORY_SEPARATOR . 'beta', 0700, true); // A copy in a folder named beta.
    mkdir($base . DIRECTORY_SEPARATOR . 'site', 0700, true); // A copy marked by its file.
    file_put_contents($base . DIRECTORY_SEPARATOR . 'site' . DIRECTORY_SEPARATOR . '.g2ml-channel', "live\n"); // Marked live.
    mkdir($base . DIRECTORY_SEPARATOR . 'other', 0700, true); // A copy with no marker.

    try
    {
        assert_same(['beta', 'rc', 'stable'], g2ml_copyFollowsChannels(g2ml_copyChannel($base . DIRECTORY_SEPARATOR . 'beta'))); // From the folder.
        assert_same(['stable'], g2ml_copyFollowsChannels(g2ml_copyChannel($base . DIRECTORY_SEPARATOR . 'site'))); // From the file.
        assert_same([], g2ml_copyFollowsChannels(g2ml_copyChannel($base . DIRECTORY_SEPARATOR . 'other'))); // Nothing.
    }
    finally
    {
        unlink($base . DIRECTORY_SEPARATOR . 'site' . DIRECTORY_SEPARATOR . '.g2ml-channel'); // Remove the marker.
        rmdir($base . DIRECTORY_SEPARATOR . 'site'); // And the folders.
        rmdir($base . DIRECTORY_SEPARATOR . 'beta'); // The beta folder.
        rmdir($base . DIRECTORY_SEPARATOR . 'other'); // The unmarked folder.
        rmdir($base); // The throwaway folder itself.
    }
});

test('#384 U1: G2ML_VERSION is a valid version and g2ml_currentVersion() returns it', function (): void
{
    assert_true(defined('G2ML_VERSION')); // Set by version.php.
    assert_true(g2ml_versionIsValid(G2ML_VERSION), 'G2ML_VERSION must be one of the four B12 forms'); // Valid.
    assert_same(G2ML_VERSION, g2ml_currentVersion()); // The same value.
    assert_same(1, g2ml_versionCompare(G2ML_VERSION, '0.7.0'), 'Never older than the oldest tag, v0.7.0'); // Not behind the first tag.

    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/version.php'); // The file itself.
    assert_same(1, substr_count($source, "define('G2ML_VERSION'"), 'The version is set in exactly one place'); // One source.
});

test('#384 U1: a build number is a whole number of 1 or more', function (): void
{
    assert_true(g2ml_buildIsValid(1)); // The first build.
    assert_true(g2ml_buildIsValid(72000)); // A later one.

    foreach ([0, -1, '5', 1.0, null, true, []] as $other) // Not build numbers.
    {
        assert_false(g2ml_buildIsValid($other), var_export($other, true)); // Refused.
    }
});

test('#384 U1: a release is newer only with a higher build and a version that does not go back', function (): void
{
    assert_true(g2ml_releaseIsNewer('0.25.0', 73, '0.24.0', 72)); // New version, next build.
    assert_true(g2ml_releaseIsNewer('0.24.0', 73, '0.24.0', 72)); // Same version rebuilt.
    assert_true(g2ml_releaseIsNewer('1.0.0', 9, '1.0.0-rc.2', 8)); // The finished release after its candidate.

    assert_false(g2ml_releaseIsNewer('0.25.0', 72, '0.24.0', 72)); // The same build is never newer.
    assert_false(g2ml_releaseIsNewer('0.25.0', 71, '0.24.0', 72)); // A lower build is never newer, whatever the version.
    assert_false(g2ml_releaseIsNewer('1.0.1', 80, '1.1.0-rc.1', 75)); // A later fix to an older line.
    assert_false(g2ml_releaseIsNewer('1.0.0-rc.2', 80, '1.0.0', 75)); // Never from finished back to a candidate.

    assert_same(null, g2ml_releaseIsNewer('v1.0.0', 2, '1.0.0', 1)); // Bad release version.
    assert_same(null, g2ml_releaseIsNewer('1.0.0', 2, '1.0', 1)); // Bad current version.
    assert_same(null, g2ml_releaseIsNewer('1.0.0', 0, '1.0.0', 1)); // Bad release build.
    assert_same(null, g2ml_releaseIsNewer('1.0.0', 2, '1.0.0', 0)); // Bad current build.
});

test('#384 U1: G2ML_BUILD is a valid build number, set in one place', function (): void
{
    assert_true(g2ml_buildIsValid(G2ML_BUILD)); // Valid.
    assert_same(G2ML_BUILD, g2ml_currentBuild()); // The same value.

    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/version.php'); // The file itself.
    assert_same(1, substr_count($source, "define('G2ML_BUILD'"), 'The build number is set in exactly one place'); // One source.
});

test('#384 U2: build numbers are checked as they arrived; text and decimals are never turned into whole numbers', function (): void
{
    // Each value a careless caller might pass for a build number.
    foreach (['73', '73abc', 73.0, 73.7, true, null, [], '1e2'] as $raw) // Not whole numbers of 1 or more.
    {
        assert_same(null, g2ml_releaseIsNewer('1.1.0', $raw, '1.0.0', 72), 'release build ' . var_export($raw, true)); // No answer.
        assert_same(null, g2ml_releaseIsNewer('1.1.0', 80, '1.0.0', $raw), 'current build ' . var_export($raw, true)); // No answer.
        assert_same('release-build-invalid', g2ml_releaseMayBeOffered('live', '1.1.0', $raw, '1.0.0', 72), 'offer, release build ' . var_export($raw, true)); // Refused.
        assert_same('current-build-invalid', g2ml_releaseMayBeOffered('live', '1.1.0', 80, '1.0.0', $raw), 'offer, current build ' . var_export($raw, true)); // Refused.
    }
});

test('#384 U2: one function decides whether a release may be offered, joining the version, build and channel checks', function (): void
{
    // copy channel, release version, release build, current version, current build, expected answer.
    $cases = [
        ['live',    '1.1.0',         73, '1.0.0',         72, ''],                        // Newer stable on live.
        ['live',    '1.0.0',         73, '1.0.0',         72, ''],                        // The same version rebuilt (agrees with g2ml_releaseIsNewer()).
        ['live',    '1.0.0',         72, '1.0.0',         72, 'already-installed'],       // Exactly what runs.
        ['live',    '1.1.0',         72, '1.0.0',         72, 'build-not-newer'],         // Newer version, same build.
        ['live',    '1.1.0',         70, '1.0.0',         72, 'build-not-newer'],         // An old release sent again.
        ['live',    '1.0.1',         80, '1.1.0',         75, 'older-version'],           // A later fix to an older line.
        ['rc',      '1.0.0-rc.2',    80, '1.0.0',         75, 'older-version'],           // From finished back to a candidate.
        ['live',    '1.1.0-rc.1',    80, '1.0.0',         72, 'wrong-channel'],           // A candidate on live.
        ['rc',      '1.1.0-beta.1',  80, '1.0.0',         72, 'wrong-channel'],           // A beta on rc.
        ['beta',    '1.1.0-rc.1',    80, '1.0.0',         72, ''],                        // A candidate on beta.
        ['alpha',   '1.1.0-alpha.1', 80, '1.0.0',         72, ''],                        // An alpha on alpha.
        ['unknown', '1.1.0',         80, '1.0.0',         72, 'copy-channel-unknown'],    // A copy nothing identifies.
        ['staging', '1.1.0',         80, '1.0.0',         72, 'copy-channel-unknown'],    // A name that is not a copy.
        ['live',    'v1.1.0',        80, '1.0.0',         72, 'release-version-invalid'], // A bad release version.
        ['live',    '1.1.0',          0, '1.0.0',         72, 'release-build-invalid'],   // Build 0.
        ['live',    '1.1.0',         80, '1.0',           72, 'current-version-invalid'], // A bad own version.
        ['live',    '1.1.0',         80, '1.0.0',         -1, 'current-build-invalid'],   // A bad own build.
        // Two releases with no order (#384 point 3): each is offerable on its own;
        // which one U5 prefers is U5's rule.
        ['rc',      '1.5.0-rc.1',    75, '1.4.0',         70, ''],                        // Candidate of the next version.
        ['rc',      '1.4.1',         76, '1.4.0',         70, ''],                        // A fix to the current line, built later.
        ['rc',      '1.5.0-rc.1',    75, '1.4.1',         76, 'build-not-newer'],         // After the fix, the earlier-built candidate is not newer.
    ];

    foreach ($cases as $case) // Each case.
    {
        $label = implode(' ', array_map('strval', $case)); // For messages.
        assert_same($case[5], g2ml_releaseMayBeOffered($case[0], $case[1], $case[2], $case[3], $case[4]), $label); // The expected answer.

        if ($case[5] === '') // Offered: the two lower-level checks must agree.
        {
            assert_true(g2ml_releaseIsNewer($case[1], $case[2], $case[3], $case[4]), $label . ' (newer)'); // Newer.
            assert_true(g2ml_copyFollowsChannel($case[0], (string) g2ml_versionChannel($case[1])), $label . ' (channel)'); // Followed.
        }
    }
});
