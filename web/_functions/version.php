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
 * 🏷️ Go2My.Link — Which version and build this code is, and which releases a copy takes
 * ============================================================================
 *
 * Piece U1 of the update plan (docs/plans/2026-12-01-install-upgrade-and-updater.md,
 * issue #384, decisions D-121 to D-125, and the owner's machine-wide rule
 * that build numbers count up for ever).
 *
 * THE VERSION NUMBER
 *
 * G2ML_VERSION is the one place the code says which version it is (standard
 * B12.1 point 3: one source for the version number). The release workflow
 * refuses to make a release whose number does not match it (piece U4).
 *
 * Version numbers follow Semantic Versioning (https://semver.org/) in the four
 * forms the standard allows, one for each branch:
 *
 *   1.4.0-alpha.3   from the alpha branch
 *   1.4.0-beta.1    from the beta branch
 *   1.4.0-rc.2      from the release-candidate branch
 *   1.4.0           from main (a "stable" release)
 *
 * Nothing else is accepted: no leading "v", no "-rc" without a number, no extra
 * labels after a "+". Refusing odd forms keeps the comparison below simple and
 * means a release can never sort somewhere nobody expected.
 *
 * THE BUILD NUMBER
 *
 * G2ML_BUILD is a second, separate number. It is one counter for the whole
 * product that only ever goes up. It is NEVER reset when the version changes:
 * build 72 of 0.24.0 is followed by build 73, even if that one is 0.25.0. Every
 * release gets a new, higher number, at every stage (alpha, beta, rc, stable).
 * It is the same number in the code, the release tag, the file name, the release
 * notes and whatever the site shows a person.
 *
 * A release is offered as an update only when its build number is higher AND its
 * version is not older (g2ml_releaseIsNewer()). The first keeps a re-sent old
 * release out; the second stops an urgent fix to an older line, built later,
 * from taking a copy back to an older version. g2ml_releaseMayBeOffered()
 * makes that check and the channel check below together; every caller that
 * decides whether to offer or install a release uses it (#384 U2).
 *
 * ORDER
 *
 * Numbers are compared part by part. For the same three numbers, the stages go
 * alpha, then beta, then release candidate, then stable, so 1.4.0-rc.9 is older
 * than 1.4.0. Within a stage the number after the dot counts up.
 *
 * CHANNELS
 *
 * A release belongs to one channel, named after its stage: alpha, beta, rc or
 * stable. Each copy of the site on the server (live, rc, beta, alpha; see
 * environment.php) follows the channels at its own level and above, so a
 * test copy also takes anything more finished than itself:
 *
 *   live   stable only
 *   rc     rc and stable
 *   beta   beta, rc and stable
 *   alpha  alpha, beta, rc and stable
 *
 * A copy nothing identifies ("unknown") follows nothing, so the install button
 * can never put a test release on a copy that might be the live site.
 *
 * No dependencies apart from environment.php (for the running copy's channel).
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @since      #384 (piece U1)
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
// The real paths are compared, not just the file names (#198).
$g2mlGuardScriptPath = ''; // The script being run, when the server says.

if (isset($_SERVER['SCRIPT_FILENAME'])) // The server named it.
{
    $g2mlGuardScriptPath = (string) $_SERVER['SCRIPT_FILENAME']; // Its path.
}

if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__)) // Opened directly.
{
    header('Location: https://go2my.link'); // Send the visitor to the site.
    exit; // Run nothing else.
}
unset($g2mlGuardScriptPath); // Tidy up.

// The running copy's channel comes from environment.php.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'environment.php'; // g2ml_currentCopyChannel().

// ============================================================================
// 🏷️ The version of this code
// ============================================================================
// The only release ever tagged is "v1.0.0-rc" (23 February 2026). That form has
// no number after "rc", which standard B12.1 requires, so it is written here as
// 1.0.0-rc.1. This is NOT a release number chosen by the owner: the owner sets
// the real number when the next release is made, and the release workflow
// refuses a release whose number differs from this line.
if (!defined('G2ML_VERSION')) // Not already set (a test may set its own first).
{
    define('G2ML_VERSION', '1.0.0-rc.1'); // The version of this code.
}

// ============================================================================
// 📏 The highest build number accepted
// ============================================================================
if (!defined('G2ML_BUILD_MAX')) // Not already set.
{
    define('G2ML_BUILD_MAX', 999999); // Far above any real count.
}

// ============================================================================
// 🔢 The build number of this code
// ============================================================================
// No build number existed before this piece, so the count starts at 1. Raise it
// by one for every release; never lower or restart it.
if (!defined('G2ML_BUILD')) // Not already set (a test may set its own first).
{
    define('G2ML_BUILD', 1); // The build number of this code.
}

/**
 * The stages a version can be at, from least to most finished. The position in
 * this list is the order used when two versions have the same three numbers.
 *
 * @return array<int, string>  'alpha', 'beta', 'rc', 'stable'
 */
function g2ml_versionStages(): array
{
    return ['alpha', 'beta', 'rc', 'stable']; // Least finished first.
}

/**
 * Split a version number into its parts, or say it is not a valid one.
 *
 * Only the four forms in the file header are accepted. Each number has at most
 * six digits and no leading zero (so "01.2.3" is refused), which keeps every
 * part well inside PHP's integer range.
 *
 * @param  string $version  For example '1.4.0-beta.2'.
 * @return array{major: int, minor: int, patch: int, stage: string, number: int}|null
 *         The parts ('number' is 0 for a stable version), or null when the
 *         text is not a valid version number.
 */
function g2ml_versionParse(string $version): ?array
{
    // One pattern for the whole text: three numbers, then optionally a stage
    // and its number. The D modifier stops "$" matching before a final newline.
    // 📖 https://www.php.net/manual/en/reference.pcre.pattern.modifiers.php
    $pattern = '/^(0|[1-9][0-9]{0,5})\.(0|[1-9][0-9]{0,5})\.(0|[1-9][0-9]{0,5})(?:-(alpha|beta|rc)\.([1-9][0-9]{0,5}))?$/D';

    $parts = []; // Filled by preg_match with the pieces in brackets.

    if (preg_match($pattern, $version, $parts) !== 1) // Not one of the allowed forms.
    {
        return null; // Not a version number.
    }

    $stage  = 'stable'; // With no stage written, the version is a stable one.
    $number = 0; // A stable version has no stage number.

    if (isset($parts[4]) && $parts[4] !== '') // A stage was written.
    {
        $stage  = $parts[4]; // alpha, beta or rc.
        $number = (int) $parts[5]; // The number after the stage.
    }

    return [
        'major'  => (int) $parts[1], // The first number.
        'minor'  => (int) $parts[2], // The second number.
        'patch'  => (int) $parts[3], // The third number.
        'stage'  => $stage,          // alpha, beta, rc or stable.
        'number' => $number,         // The stage number, 0 for stable.
    ];
}

/**
 * Whether a text is a valid version number.
 *
 * @param  string $version
 * @return bool
 */
function g2ml_versionIsValid(string $version): bool
{
    return (g2ml_versionParse($version) !== null); // Valid when it can be split.
}

/**
 * Compare two version numbers.
 *
 * @param  string $first
 * @param  string $second
 * @return int|null  -1 when the first is older, 0 when they are the same, 1
 *                   when the first is newer; null when either is not a valid
 *                   version number. A caller must treat null as "refuse".
 */
function g2ml_versionCompare(string $first, string $second): ?int
{
    $firstParts  = g2ml_versionParse($first); // The first version's parts.
    $secondParts = g2ml_versionParse($second); // The second version's parts.

    if ($firstParts === null || $secondParts === null) // Either one is not valid.
    {
        return null; // No answer; the caller refuses.
    }

    // The stage's position in the list stands for its rank (alpha lowest).
    $stages = g2ml_versionStages(); // alpha, beta, rc, stable.
    $firstParts['stage']  = (int) array_search($firstParts['stage'], $stages, true); // Rank of the first stage.
    $secondParts['stage'] = (int) array_search($secondParts['stage'], $stages, true); // Rank of the second stage.

    // Compare the parts in order; the first difference decides.
    foreach (['major', 'minor', 'patch', 'stage', 'number'] as $part) // Most important part first.
    {
        if ($firstParts[$part] < $secondParts[$part]) // The first is lower here.
        {
            return -1; // The first is older.
        }

        if ($firstParts[$part] > $secondParts[$part]) // The first is higher here.
        {
            return 1; // The first is newer.
        }
    }

    return 0; // Every part is the same.
}

/**
 * The channel a release belongs to, which is the stage of its version number.
 *
 * @param  string $version
 * @return string|null  'alpha', 'beta', 'rc' or 'stable'; null when the text is
 *                      not a valid version number.
 */
function g2ml_versionChannel(string $version): ?string
{
    $parts = g2ml_versionParse($version); // Split the number.

    if ($parts === null) // Not a valid version number.
    {
        return null; // No channel.
    }

    return $parts['stage']; // The stage names the channel.
}

/**
 * The release channels, from least to most finished. The same names as the
 * stages, because a release's channel is its stage.
 *
 * @return array<int, string>
 */
function g2ml_releaseChannels(): array
{
    return g2ml_versionStages(); // alpha, beta, rc, stable.
}

/**
 * The release channels a copy of the site follows.
 *
 * @param  string $copyChannel  From g2ml_copyChannel(): 'live', 'rc', 'beta',
 *                              'alpha' or 'unknown'.
 * @return array<int, string>   The release channels, least finished first.
 *                              Empty for 'unknown' or anything else, so such a
 *                              copy is offered nothing.
 */
function g2ml_copyFollowsChannels(string $copyChannel): array
{
    switch ($copyChannel) // Which copy this is.
    {
        case 'live': // The live site.
            return ['stable']; // Finished releases only.

        case 'rc': // The release-candidate test copy.
            return ['rc', 'stable']; // Release candidates and finished releases.

        case 'beta': // The beta test copy.
            return ['beta', 'rc', 'stable']; // Beta and anything more finished.

        case 'alpha': // The alpha test copy.
            return ['alpha', 'beta', 'rc', 'stable']; // Every channel.

        default: // 'unknown', or anything not recognised.
            return []; // Nothing; see the file header.
    }
}

/**
 * Whether a copy of the site follows a release channel.
 *
 * @param  string $copyChannel     From g2ml_copyChannel().
 * @param  string $releaseChannel  'alpha', 'beta', 'rc' or 'stable'.
 * @return bool
 */
function g2ml_copyFollowsChannel(string $copyChannel, string $releaseChannel): bool
{
    return in_array($releaseChannel, g2ml_copyFollowsChannels($copyChannel), true); // In the copy's list.
}

/**
 * The version of the code that is running.
 *
 * @return string
 */
function g2ml_currentVersion(): string
{
    return (string) constant('G2ML_VERSION'); // Set at the top of this file.
}

/**
 * The release channels the running copy follows.
 *
 * @return array<int, string>
 */
function g2ml_currentCopyFollowsChannels(): array
{
    return g2ml_copyFollowsChannels(g2ml_currentCopyChannel()); // Ask about this copy.
}

/**
 * Whether a value can be a build number: a whole number from 1 to 999999.
 *
 * The upper limit is there because one mistyped huge number, once released,
 * would stop every later update (#384 U2 review).
 *
 * Text such as '5' is refused on purpose. A release list is JSON, where a
 * number is written as a number, so text there means something is wrong.
 *
 * @param  mixed $build  The value to check.
 * @return bool          True for a whole number from 1 to G2ML_BUILD_MAX.
 */
function g2ml_buildIsValid(mixed $build): bool
{
    // is_int() is false for text and decimals: https://www.php.net/is_int
    return (is_int($build) && $build >= 1 && $build <= G2ML_BUILD_MAX); // Positive, and within the limit.
}

/**
 * The build number of the code that is running.
 *
 * @return int
 */
function g2ml_currentBuild(): int
{
    return (int) constant('G2ML_BUILD'); // Set near the top of this file.
}

/**
 * Whether a release is newer than what a copy runs, so it may be offered.
 *
 * It must have a higher build number AND a version that is the same or newer
 * (see the file header). This does not look at channels; a caller deciding
 * whether to offer or install a release uses g2ml_releaseMayBeOffered(),
 * which checks both, so neither check can be forgotten.
 *
 * The build numbers are taken as they arrived, not as whole numbers, so that a
 * caller cannot turn '5' or 5.7 into 5 by accident on the way in (#384 U2):
 * anything other than a whole number of 1 or more gives null.
 *
 * @param  string $version         The release's version number.
 * @param  mixed  $build           The release's build number, as it arrived.
 * @param  string $currentVersion  The version the copy runs.
 * @param  mixed  $currentBuild    The build number the copy runs.
 * @return bool|null  True when newer, false when not; null when any of the four
 *                    values is not valid. A caller must treat null as "refuse".
 */
function g2ml_releaseIsNewer(string $version, mixed $build, string $currentVersion, mixed $currentBuild): ?bool
{
    $order = g2ml_versionCompare($version, $currentVersion); // How the two versions sort.

    if ($order === null || !g2ml_buildIsValid($build) || !g2ml_buildIsValid($currentBuild)) // Something is not valid.
    {
        return null; // No answer; the caller refuses.
    }

    if ($build <= $currentBuild) // The same build, or an earlier one.
    {
        return false; // Not newer.
    }

    return ($order >= 0); // A later build is taken only when the version does not go backwards.
}

/**
 * Whether a release may be offered to (and installed on) a copy: the ONE
 * question every caller asks, so the version, build and channel checks are
 * always made together (#384 U2).
 *
 * The checks, in order:
 *   1. the copy knows which copy it is (an "unknown" copy is offered nothing);
 *   2. every value is valid: both version numbers, and both build numbers as
 *      they arrived (text such as '5', or 5.7, is refused, never rounded);
 *   3. the copy follows the release's channel (its version's stage);
 *   4. the release is newer: a higher build, and a version that does not go
 *      backwards (g2ml_releaseIsNewer()). The same version with a higher
 *      build IS newer: that is a rebuild of the same version, and it is how a
 *      fix ships without a new version number.
 *
 * @param  string $copyChannel     From g2ml_copyChannel(): 'live', 'rc',
 *                                 'beta', 'alpha' or 'unknown'.
 * @param  string $version         The release's version number.
 * @param  mixed  $build           The release's build number, as it arrived.
 * @param  string $currentVersion  The version the copy runs.
 * @param  mixed  $currentBuild    The build number the copy runs.
 * @return string  '' when it may be offered. Otherwise the reason, one of:
 *                 'copy-channel-unknown', 'release-version-invalid',
 *                 'release-build-invalid', 'current-version-invalid',
 *                 'current-build-invalid', 'wrong-channel',
 *                 'already-installed' (the same version and build),
 *                 'build-not-newer' (the same or a lower build), or
 *                 'older-version' (a higher build, but an older version).
 */
function g2ml_releaseMayBeOffered(string $copyChannel, string $version, mixed $build, string $currentVersion, mixed $currentBuild): string
{
    if (count(g2ml_copyFollowsChannels($copyChannel)) === 0) // A copy nothing identifies.
    {
        return 'copy-channel-unknown'; // Offered nothing.
    }

    $releaseChannel = g2ml_versionChannel($version); // The release's channel, or null when the version is not valid.

    if ($releaseChannel === null) // Not a version number.
    {
        return 'release-version-invalid'; // Refused.
    }

    if (!g2ml_buildIsValid($build)) // Not a whole number of 1 or more.
    {
        return 'release-build-invalid'; // Refused.
    }

    if (!g2ml_versionIsValid($currentVersion)) // The copy's own version is broken.
    {
        return 'current-version-invalid'; // Refused.
    }

    if (!g2ml_buildIsValid($currentBuild)) // The copy's own build number is broken.
    {
        return 'current-build-invalid'; // Refused.
    }

    if (!g2ml_copyFollowsChannel($copyChannel, $releaseChannel)) // A channel this copy does not take.
    {
        return 'wrong-channel'; // Refused.
    }

    if ($build === $currentBuild && $version === $currentVersion) // Exactly what the copy runs.
    {
        return 'already-installed'; // Nothing to do.
    }

    if ($build <= $currentBuild) // The same build with another version, or an earlier build.
    {
        return 'build-not-newer'; // Refused: build numbers only go up.
    }

    if (g2ml_releaseIsNewer($version, $build, $currentVersion, $currentBuild) !== true) // A later build that takes the version backwards.
    {
        return 'older-version'; // Refused.
    }

    return ''; // May be offered.
}

// ============================================================================
// 📤 What the last upload said arrived
// ============================================================================

/**
 * Read the copy's .g2ml-build file, which the GitHub upload
 * (scripts/sftp-deploy.sh) writes after a complete upload (#383 W9): three
 * lines, "commit=", "branch=" and "uploaded=". The update button (#384 U7,
 * update_switch.php) writes the same three lines and adds "via=install-button"
 * (and the version and build, which are not read here: version.php says them).
 * Anything that does not have the expected shape is left out, so nothing odd
 * in the file can reach a page.
 *
 * @param  string $copyRoot The copy's top folder.
 * @return array<string, string> Keys 'commit', 'branch', 'uploaded' and 'via'
 *                               ('' when not told; 'via' is 'install-button'
 *                               when the update button installed the code).
 */
function g2ml_buildStampRead(string $copyRoot): array
{
    $answer = array('commit' => '', 'branch' => '', 'uploaded' => '', 'via' => ''); // Nothing known yet.
    $file   = $copyRoot . DIRECTORY_SEPARATOR . '.g2ml-build'; // Where the upload writes it.

    if (!is_file($file) || !is_readable($file)) // No file.
    {
        return $answer; // Nothing known.
    }

    $text = (string) file_get_contents($file, false, null, 0, 500); // The file is tiny.
    $shapes = array( // What each value may look like.
        'commit'   => '/^commit=([0-9a-f]{7,40})$/m',
        'branch'   => '/^branch=([A-Za-z0-9._\/-]{1,100})$/m',
        'uploaded' => '/^uploaded=([0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z)$/m',
        'via'      => '/^via=(install-button)$/m', // Only the one value the update button writes.
    );

    foreach ($shapes as $key => $shape) // Each value.
    {
        if (preg_match($shape, $text, $found) === 1) // Well formed.
        {
            $answer[$key] = $found[1]; // Keep it.
        }
    }

    return $answer; // What was read.
}
