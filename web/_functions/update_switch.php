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
 * 🔁 Go2My.Link — Switching the site to a prepared release, and back (#384, U7)
 * ============================================================================
 *
 * Piece U7 of the update plan (docs/plans/2026-12-01-install-upgrade-and-updater.md,
 * decisions D-103, D-123 to D-129, D-139). U6 (update_stage.php) prepares a
 * complete, self-tested copy of a signed release in _upgrade/staging/. This
 * file puts that copy in place of the live site's code, checks the site still
 * works, and puts the old code back if anything is wrong. The moving itself is
 * in update_switch_core.php, which loads only the logger beside it so that it
 * keeps working when anything else is broken.
 *
 * THE TWO FUNCTIONS U8 CALLS (U8 adds the Updates screen, the password typed
 * again, the route marker, logging and e-mails; none of that is here):
 *
 *   g2ml_updateSwitchToStaged()  install the prepared release;
 *   g2ml_updateRollback()        put the kept previous release back;
 *
 * and g2ml_updateSwitchStatus() says what the Updates screen should show.
 *
 * WHAT AN INSTALL DOES, IN ORDER (all under the one lock, _upgrade/.stage.lock)
 *
 *   1. A swap left part-way by an earlier request is finished or reversed.
 *   2. The code on disk must be the code that is running (version.php says
 *      the version and build this request runs), and no release folder at the
 *      top of the copy may be a link.
 *   3. The prepared copy is found through _upgrade/staged.json ONLY, and is
 *      checked again in full: its signature against today's trusted keys,
 *      whether this copy may still take it (a newer release may have arrived
 *      by the GitHub upload meanwhile), and U6's whole self-test (every file's
 *      fingerprint, every PHP file readable as PHP, the step list, the server
 *      files and the hidden pass).
 *   4. The journal is written and the main site and the dashboard are put into
 *      maintenance mode (W5's file for this copy only; short links and
 *      LinksPage pages keep working). A hold someone else made (the setup
 *      wizard's own, or the old-data hold) stops the install instead.
 *   5. Server files the live site wrote since the copy was prepared (a new
 *      certificate check, a grown error log) are copied into it again, and
 *      staged.json is updated to match.
 *   6. A fresh .g2ml-build (what arrived, and when) and the escape hatch are
 *      written into the prepared copy.
 *   7. The folders are swapped (update_switch_core.php), the host is asked to
 *      forget its compiled copies of the old code, and the self-check runs:
 *      every file of the release is in place with its signed fingerprint,
 *      version.php says the new version and build, every carried server file
 *      is there, and the site's key pages answer. Any failure puts the old
 *      folders back at once.
 *   8. The site leaves maintenance mode. The database is NOT touched: its
 *      steps wait for an administrator in the setup wizard (D-129), and the
 *      new .g2ml-build makes the dashboard banner (W9) look again.
 *
 * NO COMMAND LINE (D-103). Everything is PHP: rename() for the swap, PHP's own
 * reader for the PHP check, and an ordinary web request for the pages.
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @since      #384 (U7)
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

require_once __DIR__ . DIRECTORY_SEPARATOR . 'update_stage.php'; // U6: the prepared copy, its self-test and the carry-over.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'update_switch_core.php'; // The moving, the journal and the escape hatch.

/** The most of a page the self-check reads, in bytes. */
const G2ML_UPDATE_PROBE_MAX_BYTES = 262144;

/** How long the self-check waits to connect to a page, in seconds. */
const G2ML_UPDATE_PROBE_CONNECT_SECONDS = 4;

/** How long the self-check waits for a whole page, in seconds. */
const G2ML_UPDATE_PROBE_TOTAL_SECONDS = 10;

// ============================================================================
// 🔎 Before the swap: the prepared copy, checked again
// ============================================================================

/**
 * Check that the code on disk is a given version and build. version.php is
 * read as text, never run.
 *
 * @param  string $copyRoot
 * @param  string $version
 * @param  int    $build
 * @return array  A result.
 */
function g2ml_updateCheckLiveVersion(string $copyRoot, string $version, int $build): array
{
    $path = $copyRoot . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'version.php'; // The live file.

    clearstatcache(true, $path); // Ask the disk.

    if (is_link($path) || !is_file($path) || (int) filesize($path) > G2ML_UPDATE_MANIFEST_MAX_BYTES) // Missing, a link or oddly large.
    {
        return g2ml_updateRefusal('live-version', 'The site has no readable _functions/version.php.'); // Refused.
    }

    return g2ml_updateCheckVersionSource((string) file_get_contents($path), $version, $build); // The U2 check.
}

/**
 * Find the prepared copy through staged.json and check it again in full.
 *
 * @param  string $copyRoot
 * @param  array  $context  Facts about this copy (g2ml_updateContextForThisCopy()).
 * @return array  A result. When ok, data has 'record' (staged.json), 'manifest',
 *                'folder' (its full path), 'folderName' and 'passCode'.
 */
function g2ml_updateSwitchPrepare(string $copyRoot, array $context): array
{
    $work   = g2ml_updateWorkPaths($copyRoot); // U6's places.
    $record = g2ml_updateReadStagedRecord($work['record']); // The record of the prepared copy.

    if (count($record) === 0) // None.
    {
        return g2ml_updateRefusal('staged-none', 'No release is prepared. Prepare one first.'); // Refused.
    }

    if (!isset($record['version'], $record['build'], $record['channel'], $record['carried']) || !is_string($record['version']) || !is_int($record['build']) || !is_string($record['channel'])) // Incomplete.
    {
        return g2ml_updateRefusal('staged-record', 'The record of the prepared release (staged.json) is incomplete. Prepare the release again.'); // Refused.
    }

    if ($record['channel'] !== $context['copyChannel']) // Made for another copy.
    {
        return g2ml_updateRefusal('staged-other-copy', 'The prepared release was made for the "' . $record['channel'] . '" copy, not this one.'); // Refused.
    }

    if (!g2ml_updateCarriedListIsValid($record['carried'])) // An odd list of server files.
    {
        return g2ml_updateRefusal('staged-record', 'The list of server files in staged.json is not valid. Prepare the release again.'); // Refused.
    }

    $folder = $work['staging'] . DIRECTORY_SEPARATOR . $record['folder']; // The prepared copy.

    clearstatcache(true, $folder); // Ask the disk.

    if (is_link($folder) || !is_dir($folder)) // Gone, or a link.
    {
        return g2ml_updateRefusal('staged-missing', 'The prepared release named in staged.json is no longer there. Prepare it again.'); // Refused.
    }

    $files = array(); // The signed manifest and its signature, as kept.

    foreach (array('release-manifest.json' => G2ML_UPDATE_MANIFEST_MAX_BYTES, 'release-manifest.json.sig' => G2ML_UPDATE_SIGNATURE_MAX_BYTES) as $name => $most) // Both files.
    {
        $path = $folder . DIRECTORY_SEPARATOR . $name; // Where it is.

        if (is_link($path) || !is_file($path) || (int) filesize($path) > $most) // Missing, a link or too big.
        {
            return g2ml_updateRefusal('staged-changed', 'The prepared release\'s ' . $name . ' is missing or changed. Prepare it again.'); // Refused.
        }

        $files[$name] = (string) file_get_contents($path); // Read.
    }

    // The signature against TODAY's trusted keys, the version and build the
    // record names, and whether this copy may still take it.
    $verified = g2ml_updateVerifyRelease($files['release-manifest.json'], $files['release-manifest.json.sig'], $context, $record['version'], $record['build']); // Checked.

    if (!$verified['ok']) // Refused.
    {
        return $verified; // With the U2 reason.
    }

    $manifest = $verified['data']['manifest']; // The checked fields.
    $passCode = ''; // The live copy has none.

    if ($context['copyChannel'] !== 'live') // A test copy: the code its .htaccess files carry.
    {
        $passPath = $folder . DIRECTORY_SEPARATOR . '.g2ml-static-pass'; // Where it is.

        if (!is_link($passPath) && is_file($passPath)) // There.
        {
            $passCode = rtrim((string) file_get_contents($passPath), "\n"); // The code (the self-test checks its form).
        }
    }

    $test = g2ml_updateSelfTestStaged($folder, $manifest, $record['carried'], $passCode, $context['copyChannel']); // U6's whole self-test again.

    if (!$test['ok']) // Changed since it was prepared.
    {
        $refused         = g2ml_updateRefusal('staged-changed', 'The prepared release changed since it was prepared, so it is not installed: ' . $test['message'] . ' Prepare it again.'); // Refused.
        $refused['data'] = $test['data']; // Every problem.

        return $refused; // Refused.
    }

    return g2ml_updateResult(true, '', 'The prepared release ' . $manifest['version'] . ' build ' . $manifest['build'] . ' was checked again and is whole.', array( // Passed.
        'record'     => $record, // staged.json.
        'manifest'   => $manifest, // The checked manifest.
        'folder'     => $folder, // Its full path.
        'folderName' => $record['folder'], // Its name.
        'passCode'   => $passCode, // The hidden-pass code ('' on live).
    )); // Passed.
}

/**
 * Copy into the prepared copy the server files the live site wrote or changed
 * since it was prepared, and remove from it the ones the live site no longer
 * has. The live site is only read. Release files are never touched: a carried
 * file only ever replaces an earlier copy of itself.
 *
 * @param  string $copyRoot     The live copy's top folder.
 * @param  string $stagingRoot  The prepared copy.
 * @param  array  $carried      The carried files staged.json lists.
 * @return array  A result. When ok, data has 'carried' (the new list),
 *                'copied', 'removed', 'refusedPhp' and 'notCarried'.
 */
function g2ml_updateCarryLate(string $copyRoot, string $stagingRoot, array $carried): array
{
    $plan = g2ml_updatePlanCarry($copyRoot); // What the live site holds now (refuses links and odd sizes).

    if (!$plan['ok']) // Refused.
    {
        return $plan; // With the reason.
    }

    $limits  = g2ml_updateCarryLimits(); // The size limits.
    $known   = array(); // Path => the entry staged.json had.
    $new     = array(); // The new list.
    $copied  = array(); // Copied now.
    $removed = array(); // Removed now.
    $made    = array(); // Folders made now: ['path', 'mode'].

    foreach ($carried as $item) // Each file carried when it was prepared.
    {
        $known[$item['path']] = $item; // Remembered.
    }

    foreach ($plan['data']['folders'] as $folder) // Each server folder, parents first.
    {
        $to = $stagingRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $folder['path']); // In the prepared copy.

        if (is_link($to)) // A link in the prepared copy.
        {
            return g2ml_updateRefusal('carry-link', '"' . $folder['path'] . '" in the prepared copy is a link.'); // Refused.
        }

        if (is_dir($to)) // Already there.
        {
            continue; // Next.
        }

        if (file_exists($to)) // A file is in the way.
        {
            return g2ml_updateRefusal('carry-collision', '"' . $folder['path'] . '" from the live site would land on a file in the prepared copy.'); // Refused.
        }

        if (!g2ml_updateMakeFolderChain($stagingRoot, dirname($folder['path']), 0755) || !@mkdir($to, 0700)) // Could not be made safely.
        {
            return g2ml_updateRefusal('carry-folder', 'The folder "' . $folder['path'] . '" could not be made in the prepared copy.'); // Refused.
        }

        $made[] = $folder; // Its permissions are set at the end.
    }

    foreach ($plan['data']['files'] as $file) // Each server file on the live site now.
    {
        $from = $copyRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $file['path']); // On the live site.
        $to   = $stagingRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $file['path']); // In the prepared copy.

        clearstatcache(true, $to); // Ask the disk.

        if (is_link($to) || is_dir($to)) // A link or a folder where the file goes.
        {
            return g2ml_updateRefusal('carry-collision', '"' . $file['path'] . '" in the prepared copy is a link or a folder.'); // Refused.
        }

        if (file_exists($to) && !isset($known[$file['path']])) // Something that was never carried (a release file) is there.
        {
            return g2ml_updateRefusal('carry-collision', '"' . $file['path'] . '" from the live site would land on a file of the release. Nothing is overwritten.'); // Refused.
        }

        $liveHash = (string) @hash_file('sha256', $from); // The live file's fingerprint now.

        if (isset($known[$file['path']]) && is_file($to) && $known[$file['path']]['size'] === $file['size'] && hash_equals($known[$file['path']]['sha256'], $liveHash)) // Unchanged since it was prepared.
        {
            $new[] = $known[$file['path']]; // Kept as it is.
            continue; // Next.
        }

        if (!g2ml_updateMakeFolderChain($stagingRoot, dirname($file['path']), 0755)) // The folders it sits in.
        {
            return g2ml_updateRefusal('carry-folder', 'A folder for "' . $file['path'] . '" could not be made safely in the prepared copy.'); // Refused.
        }

        $most = $limits['file']; // The most this file may hold.

        if ($file['log']) // A log.
        {
            $most = $limits['log']; // Its own limit.
        }

        $temporary = $to . '.' . bin2hex(random_bytes(4)) . '.g2ml-late'; // Written beside it first.
        $copy      = g2ml_updateCarryFile($from, $temporary, $most); // Copied.

        if (!$copy['ok']) // Failed.
        {
            @unlink($temporary); // Tidied.
            return g2ml_updateRefusal('carry-file', '"' . $file['path'] . '" could not be copied from the live site again (' . $copy['error'] . ').'); // Refused.
        }

        if (!@rename($temporary, $to)) // Could not be put in place.
        {
            @unlink($temporary); // Tidied.
            return g2ml_updateRefusal('carry-file', '"' . $file['path'] . '" could not be put in place in the prepared copy.'); // Refused.
        }

        $new[]    = array('path' => $file['path'], 'size' => $copy['bytes'], 'sha256' => $copy['sha256']); // Listed.
        $copied[] = $file['path']; // Copied now.
    }

    $listed = array(); // The paths now listed.

    foreach ($new as $item) // Each one.
    {
        $listed[$item['path']] = true; // Listed.
    }

    foreach ($known as $path => $item) // Each file carried when it was prepared.
    {
        if (isset($listed[$path])) // Still carried.
        {
            continue; // Kept.
        }

        $place = $stagingRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path); // In the prepared copy.

        if (is_file($place) && !is_link($place)) // An ordinary file.
        {
            @unlink($place); // The live site no longer has it (or it is now too big a log, or refused).
        }

        $removed[] = $path; // Noted.
    }

    foreach (array_reverse($made) as $folder) // Each folder made now, children first.
    {
        @chmod($stagingRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $folder['path']), $folder['mode']); // The same as on the live site.
    }

    usort($new, function (array $first, array $second): int // A fixed order.
    {
        return strcmp($first['path'], $second['path']); // By path.
    });

    return g2ml_updateResult(true, '', 'Server files brought up to date: ' . count($copied) . ' copied again, ' . count($removed) . ' removed.', array( // Passed.
        'carried'    => $new, // The new list.
        'copied'     => $copied, // Copied now.
        'removed'    => $removed, // Removed now.
        'refusedPhp' => $plan['data']['refusedPhp'], // Never carried.
        'notCarried' => $plan['data']['notCarried'], // Big logs left behind.
    )); // The answer.
}

/**
 * The branch a release channel comes from.
 *
 * @param  string $channel  'stable', 'rc', 'beta' or 'alpha'.
 * @return string
 */
function g2ml_updateChannelBranch(string $channel): string
{
    switch ($channel) // Which channel.
    {
        case 'stable': // Stable releases.
            return 'main'; // From main.

        case 'rc': // Release candidates.
            return 'release-candidate'; // From release-candidate.

        case 'beta': // Beta releases.
            return 'beta'; // From beta.

        default: // Alpha releases.
            return 'alpha'; // From alpha.
    }
}

/**
 * The text of a fresh .g2ml-build for an installed release: the three lines
 * the GitHub upload writes (commit, branch, uploaded), which
 * g2ml_buildStampRead() reads, plus three more saying how it arrived and which
 * version and build it is.
 *
 * @param  array $manifest  The checked manifest.
 * @param  int   $now
 * @return string
 */
function g2ml_updateBuildStampText(array $manifest, int $now): string
{
    $lines = array( // One line each.
        'commit=' . $manifest['commit'], // The commit it was built from.
        'branch=' . g2ml_updateChannelBranch($manifest['channel']), // The branch its channel comes from.
        'uploaded=' . gmdate('Y-m-d\TH:i:s\Z', $now), // When it arrived.
        'via=install-button', // How it arrived.
        'version=' . $manifest['version'], // Its version.
        'build=' . $manifest['build'], // Its build number.
    ); // The lines.

    return implode("\n", $lines) . "\n"; // The text.
}

// ============================================================================
// ✅ After the swap: the self-check
// ============================================================================

/**
 * Check the files now in place: every file of the release with its signed
 * size and fingerprint (the four .htaccess files of a test copy instead carry
 * the hidden-pass rule with the code now in .g2ml-static-pass), version.php
 * saying the signed version and build, and every carried server file.
 *
 * @param  string $copyRoot
 * @param  array  $manifest
 * @param  array  $carried
 * @param  string $channel
 * @return array  A result. data['problems'] lists what is wrong.
 */
function g2ml_updateCheckLiveFiles(string $copyRoot, array $manifest, array $carried, string $channel): array
{
    $problems = array(); // What is wrong.
    $cookie   = g2ml_updatePassCookie($channel); // '' on the live copy.
    $htaccess = array(); // The .htaccess files that carry the rule on a test copy.
    $passCode = ''; // The code now in place.

    if ($cookie !== '') // A test copy.
    {
        $passPath = $copyRoot . DIRECTORY_SEPARATOR . '.g2ml-static-pass'; // Where it is.

        if (!is_link($passPath) && is_file($passPath)) // There.
        {
            $passCode = rtrim((string) file_get_contents($passPath), "\n"); // The code.
        }

        if (preg_match('/^[0-9a-f]{64}$/D', $passCode) !== 1) // Missing or odd.
        {
            $problems[] = 'The hidden-pass code (.g2ml-static-pass) is missing or not in the expected form.'; // Noted.
        }

        foreach (g2ml_updatePassRoots() as $root) // Each web root.
        {
            $htaccess[$root . '/.htaccess'] = true; // Its .htaccess carries the rule.
        }
    }

    foreach ($manifest['files'] as $file) // Each file of the release.
    {
        $path = $copyRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $file['path']); // Where it is now.

        clearstatcache(true, $path); // Ask the disk.

        if (is_link($path) || !is_file($path)) // Missing, or a link.
        {
            $problems[] = $file['path'] . ' is missing.'; // Noted.
            continue; // Next.
        }

        if (isset($htaccess[$file['path']])) // Changed on purpose for the hidden pass.
        {
            $lines = explode("\n", (string) file_get_contents($path)); // Its lines.

            if (!in_array('RewriteCond %{HTTP_COOKIE} !(^|;\s*)' . $cookie . '=' . $passCode . '(;|$)', $lines, true)) // Not the code now in place.
            {
                $problems[] = $file['path'] . ' does not carry the hidden-pass code now in .g2ml-static-pass.'; // Noted.
            }

            continue; // Next.
        }

        if ((int) filesize($path) !== $file['size'] || !hash_equals($file['sha256'], (string) hash_file('sha256', $path))) // Not the signed file.
        {
            $problems[] = $file['path'] . ' does not match its signed size and fingerprint.'; // Noted.
        }

        if (count($problems) >= G2ML_UPDATE_MAX_PROBLEMS) // Enough to know.
        {
            break; // Stop looking.
        }
    }

    $version = g2ml_updateCheckLiveVersion($copyRoot, $manifest['version'], $manifest['build']); // version.php, read as text.

    if (!$version['ok']) // Not the new version and build.
    {
        $problems[] = $version['message']; // Noted.
    }

    foreach ($carried as $item) // Each carried server file.
    {
        // The live site keeps writing its logs, and the host's certificate
        // tool adds and removes files under .well-known/, even while the site
        // is closed; a change there says nothing about the release, so it
        // must not undo a good install.
        if (g2ml_switchIsLogPath($item['path']) || str_contains('/' . strtolower($item['path']) . '/', '/.well-known/')) // Written by the live site at any time.
        {
            continue; // Not checked.
        }

        $path = $copyRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $item['path']); // Where it is now.

        if (is_link($path) || !is_file($path) || (int) filesize($path) !== $item['size'] || !hash_equals($item['sha256'], (string) hash_file('sha256', $path))) // Missing or changed.
        {
            $problems[] = 'The server file ' . $item['path'] . ' is missing or changed.'; // Noted.
        }
    }

    if (count($problems) > 0) // Something is wrong.
    {
        $result         = g2ml_updateRefusal('live-files', 'The files in place are not the release: ' . $problems[0] . ' (' . count($problems) . ' problem(s) in all).'); // Refused.
        $result['data'] = array('problems' => $problems); // Every problem.

        return $result; // Refused.
    }

    return g2ml_updateResult(true, '', 'Every file of release ' . $manifest['version'] . ' build ' . $manifest['build'] . ' is in place.', array('problems' => array())); // Passed.
}

/**
 * Whether one page's answer shows the site's code is running: a page (2xx
 * with something in it), a redirect (3xx), a refusal the code made on
 * purpose (401 or 403, for example a test copy's gate), or "try again later"
 * (503, which the dashboard gives while maintenance mode is on). A missing
 * page (404), any other error (500 and the rest) and no answer at all fail.
 *
 * @param  array $answer  From the prober: 'ok', 'status', 'body', 'error'.
 * @return bool
 */
function g2ml_updateProbeAnswerIsGood(array $answer): bool
{
    if (!isset($answer['ok'], $answer['status']) || $answer['ok'] !== true || !is_int($answer['status'])) // No answer.
    {
        return false; // Failed.
    }

    $status = $answer['status']; // The status code.

    if ($status >= 200 && $status <= 299) // A page.
    {
        return (isset($answer['body']) && is_string($answer['body']) && trim($answer['body']) !== ''); // With something in it (a blank page is what a PHP fatal error often gives).
    }

    if ($status >= 300 && $status <= 399) // A redirect.
    {
        return true; // The code ran.
    }

    return in_array($status, array(401, 403, 503), true); // A deliberate refusal, or maintenance mode.
}

/**
 * Ask each key page once and say whether every one answered.
 *
 * @param  callable $prober  (string $url): array with 'ok', 'status', 'body', 'error'.
 * @param  array    $urls    The pages.
 * @return array  A result. data['pages'] lists ['url', 'status', 'good', 'error'].
 */
function g2ml_updateProbePages(callable $prober, array $urls): array
{
    $pages = array(); // What each page said.
    $bad   = array(); // The pages that failed.

    foreach ($urls as $url) // Each page.
    {
        $answer = $prober($url); // Asked once.

        if (!is_array($answer)) // Nothing sensible.
        {
            $answer = array('ok' => false, 'status' => 0, 'body' => '', 'error' => 'no-answer'); // Treated as no answer.
        }

        $good   = g2ml_updateProbeAnswerIsGood($answer); // Did it answer?
        $status = 0; // Unless told.
        $error  = ''; // Unless told.

        if (isset($answer['status']) && is_int($answer['status'])) // Told.
        {
            $status = $answer['status']; // The status.
        }

        if (isset($answer['error']) && is_string($answer['error'])) // Told.
        {
            $error = $answer['error']; // The error.
        }

        $pages[] = array('url' => $url, 'status' => $status, 'good' => $good, 'error' => $error); // Noted.

        if (!$good) // It did not.
        {
            $bad[] = $url . ' (status ' . $status . ')'; // Named.
        }
    }

    if (count($bad) > 0) // A page did not answer properly.
    {
        $result         = g2ml_updateRefusal('pages', 'Key pages did not answer properly after the swap: ' . implode(', ', $bad) . '.'); // Refused.
        $result['data'] = array('pages' => $pages); // Every page.

        return $result; // Refused.
    }

    return g2ml_updateResult(true, '', 'Every key page answered (' . count($pages) . ').', array('pages' => $pages)); // Passed.
}

/**
 * The key pages of a copy that the self-check asks for: the main site, short
 * links, LinksPage and the setup wizard (which does not load the shared page
 * start, so it shows a different part of the code works).
 *
 * @param  string $copyChannel  'live', 'alpha', 'beta' or 'rc'.
 * @return array<int, string>  Empty for a copy nothing identifies.
 */
function g2ml_updateKeyPageUrls(string $copyChannel): array
{
    $prefix = ''; // The live copy's addresses have none.

    if ($copyChannel === 'alpha' || $copyChannel === 'beta' || $copyChannel === 'rc') // A test copy.
    {
        $prefix = $copyChannel . '.'; // Its name in front (docs/DEPLOYMENT.md).
    }
    elseif ($copyChannel !== 'live') // Unknown.
    {
        return array(); // Nothing to ask.
    }

    return array( // The pages.
        'https://' . $prefix . 'go2my.link/', // The main site.
        'https://' . $prefix . 'g2my.link/', // Short links.
        'https://' . $prefix . 'lnks.page/', // LinksPage.
        'https://' . $prefix . 'admin.go2my.link/setup/', // The setup wizard.
    ); // The pages.
}

/**
 * Whether the real prober may ask for an address: https to one of this
 * site's own addresses, or plain http to this computer itself (for the
 * tests). Nothing else, so the self-check can never be used to reach
 * another server.
 *
 * @param  string $url
 * @return bool
 */
function g2ml_updateProbeUrlIsAllowed(string $url): bool
{
    // 📖 https://www.php.net/manual/en/function.parse-url.php
    $parts = parse_url($url); // Its parts.

    if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])) // Not a plain address.
    {
        return false; // Refused.
    }

    $scheme = strtolower($parts['scheme']); // Its scheme.
    $host   = strtolower($parts['host']); // Its host.

    if ($scheme === 'https') // Encrypted.
    {
        if (isset($parts['port'])) // An odd port.
        {
            return false; // Refused.
        }

        return (preg_match('/^((alpha|beta|rc)\.)?((admin\.)?go2my\.link|g2my\.link|lnks\.page)$/D', $host) === 1); // One of ours.
    }

    if ($scheme === 'http') // Plain.
    {
        return in_array($host, array('127.0.0.1', 'localhost', '[::1]'), true); // This computer only.
    }

    return false; // Anything else is refused.
}

/**
 * The real prober: ask for one page and report its status and the start of
 * its body. Redirects are never followed (a redirect is an answer). Uses curl
 * when PHP has it, otherwise PHP's own web reader.
 *
 * @param  string $url
 * @return array{ok: bool, status: int, body: string, error: string}
 */
function g2ml_updateHttpProbe(string $url): array
{
    $how = 'stream'; // PHP's own reader, unless...

    if (function_exists('curl_init')) // ...curl is there.
    {
        $how = 'curl'; // Used.
    }

    return g2ml_updateHttpProbeWith($url, $how); // Asked.
}

/**
 * The real prober, with the way of asking chosen (the tests try both).
 *
 * @param  string $url
 * @param  string $how  'curl' or 'stream'.
 * @return array{ok: bool, status: int, body: string, error: string}
 */
function g2ml_updateHttpProbeWith(string $url, string $how): array
{
    if (!g2ml_updateProbeUrlIsAllowed($url)) // Not one of ours.
    {
        return array('ok' => false, 'status' => 0, 'body' => '', 'error' => 'address-refused'); // Never asked.
    }

    if ($how === 'curl') // With curl.
    {
        return g2ml_updateHttpProbeCurl($url); // Asked.
    }

    return g2ml_updateHttpProbeStream($url); // Asked.
}

/**
 * Ask for a page with curl.
 *
 * @param  string $url
 * @return array{ok: bool, status: int, body: string, error: string}
 */
function g2ml_updateHttpProbeCurl(string $url): array
{
    $body   = ''; // What arrived.
    $handle = curl_init($url); // 📖 https://www.php.net/manual/en/function.curl-init.php

    if ($handle === false) // Could not start.
    {
        return array('ok' => false, 'status' => 0, 'body' => '', 'error' => 'curl-init'); // Failed.
    }

    // 📖 https://www.php.net/manual/en/function.curl-setopt.php
    curl_setopt($handle, CURLOPT_FOLLOWLOCATION, false); // A redirect is an answer.
    curl_setopt($handle, CURLOPT_CONNECTTIMEOUT, G2ML_UPDATE_PROBE_CONNECT_SECONDS); // Connecting.
    curl_setopt($handle, CURLOPT_TIMEOUT, G2ML_UPDATE_PROBE_TOTAL_SECONDS); // The whole page.
    curl_setopt($handle, CURLOPT_SSL_VERIFYPEER, true); // Check the certificate.
    curl_setopt($handle, CURLOPT_SSL_VERIFYHOST, 2); // And its name.
    curl_setopt($handle, CURLOPT_HTTPHEADER, array('Cache-Control: no-cache', 'User-Agent: Go2My.Link-update-self-check')); // Never a stored copy; say who asks.
    curl_setopt($handle, CURLOPT_WRITEFUNCTION, function ($curl, string $piece) use (&$body): int // Keep only the start.
    {
        $room = G2ML_UPDATE_PROBE_MAX_BYTES - strlen($body); // Space left.

        if ($room <= 0) // Full.
        {
            return 0; // Stop reading.
        }

        $body .= substr($piece, 0, $room); // Kept.

        return strlen($piece); // Carry on.
    }); // The reader.

    $done   = curl_exec($handle); // Asked.
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE); // The status code.
    $errno  = curl_errno($handle); // Any error.

    unset($handle); // Closed (curl_close is not needed from PHP 8).

    if ($done === false && $errno !== 23) // An error other than "stopped reading a long page" (23).
    {
        return array('ok' => false, 'status' => $status, 'body' => $body, 'error' => 'curl-' . $errno); // Failed.
    }

    if ($status <= 0) // No status.
    {
        return array('ok' => false, 'status' => 0, 'body' => $body, 'error' => 'no-status'); // Failed.
    }

    return array('ok' => true, 'status' => $status, 'body' => $body, 'error' => ''); // Answered.
}

/**
 * Ask for a page with PHP's own web reader.
 *
 * @param  string $url
 * @return array{ok: bool, status: int, body: string, error: string}
 */
function g2ml_updateHttpProbeStream(string $url): array
{
    // 📖 https://www.php.net/manual/en/context.http.php
    $context = stream_context_create(array( // How to ask.
        'http' => array( // For http and https.
            'method'          => 'GET', // Reading only.
            'timeout'         => G2ML_UPDATE_PROBE_TOTAL_SECONDS, // The whole page.
            'follow_location' => 0, // A redirect is an answer.
            'ignore_errors'   => true, // Read error pages too.
            'header'          => "Cache-Control: no-cache\r\nUser-Agent: Go2My.Link-update-self-check\r\n", // Never a stored copy; say who asks.
        ),
        'ssl'  => array( // For https.
            'verify_peer'      => true, // Check the certificate.
            'verify_peer_name' => true, // And its name.
        ),
    )); // The context.

    $body = @file_get_contents($url, false, $context, 0, G2ML_UPDATE_PROBE_MAX_BYTES); // The start of the page.

    if (!function_exists('http_get_last_response_headers')) // PHP older than 8.4 (not supported).
    {
        return array('ok' => false, 'status' => 0, 'body' => '', 'error' => 'no-headers'); // Cannot tell.
    }

    // 📖 https://www.php.net/manual/en/function.http-get-last-response-headers.php
    $headers = http_get_last_response_headers(); // The answer's headers.
    $status  = 0; // Unless found.

    if (is_array($headers) && isset($headers[0]) && preg_match('#^HTTP/[0-9.]+\s+([0-9]{3})#', (string) $headers[0], $found) === 1) // The status line.
    {
        $status = (int) $found[1]; // The status code.
    }

    if ($status <= 0) // No answer.
    {
        return array('ok' => false, 'status' => 0, 'body' => '', 'error' => 'no-answer'); // Failed.
    }

    if ($body === false) // Nothing read.
    {
        $body = ''; // Empty.
    }

    return array('ok' => true, 'status' => $status, 'body' => $body, 'error' => ''); // Answered.
}

// ============================================================================
// 🔁 Installing the prepared release
// ============================================================================

/**
 * Check the common arguments of an install or a rollback.
 *
 * @param  string $copyRoot
 * @param  array  $context
 * @param  array  $pageUrls
 * @return array  A result.
 */
function g2ml_updateSwitchArguments(string $copyRoot, array $context, array $pageUrls): array
{
    if (!g2ml_updateContextIsValid($context)) // Incomplete facts.
    {
        return g2ml_updateRefusal('context-invalid', 'The facts about this copy are incomplete, so nothing was changed.'); // Refused.
    }

    if (count($pageUrls) === 0 || !array_is_list($pageUrls)) // No pages to check.
    {
        return g2ml_updateRefusal('pages-none', 'The self-check needs at least one page of the site to ask for, so nothing was changed.'); // Refused.
    }

    foreach ($pageUrls as $url) // Each page.
    {
        if (!is_string($url) || $url === '') // Not an address.
        {
            return g2ml_updateRefusal('pages-none', 'A page for the self-check is not an address, so nothing was changed.'); // Refused.
        }
    }

    clearstatcache(true, $copyRoot); // Ask the disk.

    if (is_link($copyRoot) || !is_dir($copyRoot)) // Not a real folder.
    {
        return g2ml_updateRefusal('copy-root', 'The copy\'s folder is missing or is a link.'); // Refused.
    }

    if (g2ml_updateProtectedLists() === null) // No protected list.
    {
        return g2ml_updateRefusal('protected-list', 'The protected list (protected_paths.txt) cannot be read, so nothing was changed.'); // Refused.
    }

    return g2ml_updateResult(true, '', 'The arguments are fine.'); // Passed.
}

/**
 * Install the prepared release (the one staged.json names): check it again,
 * close the site, swap the folders, check the site, and open it again. On any
 * failure the old folders are put back before this returns. The database is
 * never touched.
 *
 * @param  string   $copyRoot  The copy's top folder.
 * @param  array    $context   Facts about this copy (g2ml_updateContextForThisCopy()).
 * @param  callable $prober    (string $url): array — g2ml_updateHttpProbe() in a real request.
 * @param  array    $pageUrls  The key pages (g2ml_updateKeyPageUrls()).
 * @param  array    $options   Tests only ('rename', 'afterStep'); never from a request.
 * @return array  A result. When ok, data has 'from', 'to', 'previous', 'hatch'
 *                ('urlPath', 'code' shown ONCE to the administrator, 'expires'),
 *                'handOver' ('setupPath', 'words'), 'late' and 'pages'.
 */
function g2ml_updateSwitchToStaged(string $copyRoot, array $context, callable $prober, array $pageUrls, array $options = array()): array
{
    $arguments = g2ml_updateSwitchArguments($copyRoot, $context, $pageUrls); // Checked.

    if (!$arguments['ok']) // Refused.
    {
        return $arguments; // With the reason.
    }

    $paths = g2ml_switchPaths($copyRoot); // The places.

    // A closed browser must not stop the swap half-way.
    // 📖 https://www.php.net/manual/en/function.ignore-user-abort.php
    ignore_user_abort(true); // Carry on regardless.

    $lock = g2ml_switchLockTake($paths); // The one lock.

    if ($lock['handle'] === null) // Busy, or no work folder.
    {
        if ($lock['reason'] === 'busy') // Another request.
        {
            return g2ml_updateRefusal('busy', 'Another request is preparing or installing a release. Try again in a few minutes.'); // Refused.
        }

        return g2ml_updateRefusal('staged-none', 'No release is prepared (the updater\'s work folder is missing or is a link).'); // Refused.
    }

    try // The lock is let go however this ends.
    {
        $result = g2ml_updateSwitchLocked($copyRoot, $context, $prober, $pageUrls, $options, $paths); // The work.
    }
    finally
    {
        g2ml_switchLockRelease($lock['handle']); // Let go.
    }

    if (!$result['ok'] && $result['reason'] !== 'stopped') // Refused or reversed.
    {
        g2ml_updateLogRefusal('installing the prepared release', $result); // One line in the server's log.
    }

    return $result; // The answer.
}

/**
 * The install, with the lock held.
 *
 * @param  string   $copyRoot
 * @param  array    $context
 * @param  callable $prober
 * @param  array    $pageUrls
 * @param  array    $options
 * @param  array    $paths
 * @return array
 */
function g2ml_updateSwitchLocked(string $copyRoot, array $context, callable $prober, array $pageUrls, array $options, array $paths): array
{
    // 1. A swap left part-way is dealt with first.
    $leftover = g2ml_switchRecoverLocked($copyRoot, $options); // Finished or reversed.

    if (!$leftover['ok']) // It could not be.
    {
        return g2ml_updateRefusal('leftover', 'An earlier swap was left part-way and could not be put right, so nothing new was started: ' . $leftover['message']); // Refused.
    }

    if (count(g2ml_switchDamagedJournals($paths)) > 0) // An earlier swap whose journal could not be read.
    {
        return g2ml_updateRefusal('journal-damaged', 'An earlier swap left a journal that could not be read (kept in _upgrade/ as switch-damaged-...json). A person must check the folders by hand and then delete that file (docs/DEPLOYMENT.md, "If the update button stops part-way").'); // Refused.
    }

    // 2. The code on disk is the code that is running, and nothing at the top is a link.
    $live = g2ml_updateCheckLiveVersion($copyRoot, $context['currentVersion'], $context['currentBuild']); // version.php.

    if (!$live['ok']) // Something else arrived meanwhile (the GitHub upload, for example).
    {
        return g2ml_updateRefusal('live-changed', 'The code on the server is not the version this page is running (' . $live['message'] . '). Reload the page and try again.'); // Refused.
    }

    foreach (g2ml_switchItemNames() as $name) // Each name that moves.
    {
        $place = $copyRoot . DIRECTORY_SEPARATOR . $name; // At the top of the copy.

        if (is_link($place)) // A link.
        {
            return g2ml_updateRefusal('live-link', 'On the live site, "' . $name . '" is a link. A person should look at it before anything is replaced.'); // Refused.
        }
    }

    foreach (array('.g2ml-static-pass', '.g2ml-build') as $name) // The two files that move.
    {
        if (is_dir($copyRoot . DIRECTORY_SEPARATOR . $name)) // A folder with a file's name.
        {
            return g2ml_updateRefusal('live-link', 'On the live site, "' . $name . '" is a folder. A person should look at it.'); // Refused.
        }
    }

    // A link (or an odd size) anywhere among the live server files stops the
    // install here, before the site is closed; it is looked at again later.
    $serverFiles = g2ml_updatePlanCarry($copyRoot); // The live site's server files, measured.

    if (!$serverFiles['ok']) // Refused.
    {
        return $serverFiles; // With the reason.
    }

    // 3. The prepared copy, from staged.json only, checked again in full.
    $prepared = g2ml_updateSwitchPrepare($copyRoot, $context); // Checked.

    if (!$prepared['ok']) // Refused.
    {
        return $prepared; // With the reason.
    }

    $manifest = $prepared['data']['manifest']; // The checked manifest.
    $staged   = $prepared['data']['folder']; // The prepared copy.
    $record   = $prepared['data']['record']; // staged.json.

    if (g2ml_switchMaintenanceRead($paths['maintenance'], time()) === 'other') // The setup wizard, the old-data move or a person has closed the site.
    {
        return g2ml_updateRefusal('site-held', 'The site is in maintenance mode for another reason (the setup wizard may be running database steps). Finish that first; nothing was changed.'); // Refused.
    }

    if (is_file($staged . DIRECTORY_SEPARATOR . '.g2ml-build') || is_link($staged . DIRECTORY_SEPARATOR . '.g2ml-build')) // Something is where the note goes.
    {
        return g2ml_updateRefusal('staged-changed', 'The prepared release already holds a .g2ml-build. Prepare it again.'); // Refused.
    }

    // The plan: every name that moves, and whether each side has it.
    $journal = array( // The plan.
        'schema'      => 1, // This form.
        'id'          => bin2hex(random_bytes(8)), // Its identity.
        'kind'        => 'switch', // An install.
        'state'       => 'prepared', // Nothing moved yet.
        'in'          => 'staging/' . $prepared['data']['folderName'], // The prepared copy comes in.
        'out'         => G2ML_SWITCH_PREVIOUS . '/' . $context['currentVersion'] . '-build' . $context['currentBuild'] . '-' . bin2hex(random_bytes(4)), // The live code is kept.
        'items'       => array(), // Filled in below.
        'from'        => array('version' => $context['currentVersion'], 'build' => $context['currentBuild']), // What is live now.
        'to'          => array('version' => $manifest['version'], 'build' => $manifest['build']), // What comes in.
        'maintenance' => '', // Not closed yet.
        'hatch'       => '', // Not written yet.
        'stamp'       => false, // Not written yet.
        'startedAt'   => time(), // When.
        'updatedAt'   => time(), // When.
    ); // The plan.

    foreach (g2ml_switchItemNames() as $name) // Each name that may move.
    {
        $old = g2ml_switchExists($copyRoot . DIRECTORY_SEPARATOR . $name); // Live now?
        $new = g2ml_switchExists($staged . DIRECTORY_SEPARATOR . $name); // In the prepared copy?

        if ($name === '.g2ml-build') // Written into the prepared copy below.
        {
            $new = true; // It will be there.
        }

        if ($old || $new) // Either.
        {
            $journal['items'][] = array('name' => $name, 'old' => $old, 'new' => $new); // It moves.
        }
    }

    // 4. The journal, and maintenance mode.
    $begun = g2ml_switchBegin($paths, $journal, $options); // Begun.

    if (!$begun['ok']) // Not begun (already undone).
    {
        return $begun; // Said why.
    }

    if (!g2ml_switchCarryOn($options, 'begun', 0)) // A test cut the power.
    {
        return g2ml_switchResult(false, 'stopped', 'Stopped after closing the site (test).'); // Dead.
    }

    // 5. Server files written since the copy was prepared.
    $late = g2ml_updateCarryLate($copyRoot, $staged, $record['carried']); // Brought up to date.

    if (!$late['ok']) // Refused.
    {
        return g2ml_switchFail($paths, $journal, $options, $late); // Undone.
    }

    $record['carried']    = $late['data']['carried']; // The new list.
    $record['refusedPhp'] = $late['data']['refusedPhp']; // As now.
    $record['notCarried'] = $late['data']['notCarried']; // As now.

    $recordJson = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE); // As U6 writes it.

    if ($recordJson === false || !g2ml_updateWriteSmallFile($paths['record'], $recordJson, 0600)) // staged.json must match the copy it describes.
    {
        return g2ml_switchFail($paths, $journal, $options, g2ml_updateRefusal('record', 'staged.json could not be updated with the server files copied again.')); // Undone.
    }

    if (!g2ml_switchCarryOn($options, 'late', 0)) // A test cut the power.
    {
        return g2ml_switchResult(false, 'stopped', 'Stopped after copying the late server files (test).'); // Dead.
    }

    // 6. The note of what arrived, then the escape hatch, each noted in the
    //    journal first so a stop in between is tidied by the next request.
    $journal['stamp'] = true; // About to be written.

    if (!g2ml_switchSaveJournal($paths, $journal, time()) || !g2ml_switchWriteFile($staged . DIRECTORY_SEPARATOR . '.g2ml-build', g2ml_updateBuildStampText($manifest, time()), 0644)) // Not written.
    {
        return g2ml_switchFail($paths, $journal, $options, g2ml_updateRefusal('stamp', 'The note of what arrived (.g2ml-build) could not be written.')); // Undone.
    }

    // An earlier install's escape hatch ends here: this install replaces its
    // record, so its page could only say "not available", and left in the
    // live folders it would be kept with the release moved out.
    $earlierHatch = g2ml_switchReadRecord($paths['hatch']); // The earlier hatch's record, if any.

    if (is_array($earlierHatch)) // There is one.
    {
        g2ml_switchRemoveHatch($paths, $earlierHatch); // Its page and record removed.
    }

    $journal['hatch'] = 'Go2My.Link/_admin/public_html/recover-' . bin2hex(random_bytes(16)) . '.php'; // Where it will be.

    if (!g2ml_switchSaveJournal($paths, $journal, time())) // Not noted.
    {
        return g2ml_switchFail($paths, $journal, $options, g2ml_updateRefusal('journal', 'The swap\'s journal could not be updated.')); // Undone.
    }

    $hatch = g2ml_switchWriteHatch($paths, $staged . DIRECTORY_SEPARATOR . 'Go2My.Link' . DIRECTORY_SEPARATOR . '_admin' . DIRECTORY_SEPARATOR . 'public_html', $journal['hatch'], $journal['id'], time()); // Written.

    if (!$hatch['ok']) // Not written.
    {
        return g2ml_switchFail($paths, $journal, $options, $hatch); // Undone.
    }

    if (!g2ml_switchCarryOn($options, 'hatch', 0)) // A test cut the power.
    {
        return g2ml_switchResult(false, 'stopped', 'Stopped after writing the escape hatch (test).'); // Dead.
    }

    // 7. The swap and the self-check (8 is in the after-steps).
    $channel = $context['copyChannel']; // This copy.
    $carried = $late['data']['carried']; // Every carried server file.
    $pages   = array(); // What each page said.

    $check = function () use ($copyRoot, $manifest, $carried, $channel, $prober, $pageUrls, &$pages): array // The self-check.
    {
        $files = g2ml_updateCheckLiveFiles($copyRoot, $manifest, $carried, $channel); // The files in place.

        if (!$files['ok']) // Not the release.
        {
            return $files; // Failed.
        }

        $asked = g2ml_updateProbePages($prober, $pageUrls); // The key pages.
        $pages = $asked['data']['pages']; // Kept for the answer.

        return $asked; // Passed or failed.
    }; // The check.

    $result = g2ml_switchProceed($paths, $journal, $check, $options, array('version' => $context['currentVersion'], 'build' => $context['currentBuild'], 'servers' => $serverFiles['data']['items'])); // Swapped, checked and tidied — or put back. The note says where the outgoing release's server files are (for a rollback, and before it is ever removed).

    if (!$result['ok']) // Put back (or stopped by a test).
    {
        return $result; // Said why.
    }

    $result['message'] = 'Version ' . $manifest['version'] . ' build ' . $manifest['build'] . ' is installed and the site answered its self-check. The database has not been changed: open the setup wizard to run any waiting database steps.'; // Plain words.
    $result['data']    = array( // What U8 shows.
        'from'     => $journal['from'], // What was live.
        'to'       => $journal['to'], // What is live now.
        'previous' => basename($journal['out']), // The kept release, in _upgrade/previous/.
        'hatch'    => array( // The escape hatch.
            'urlPath' => '/' . basename($journal['hatch']), // On the dashboard's address.
            'code'    => $hatch['data']['code'], // Shown ONCE to the administrator; only its fingerprint is kept.
            'expires' => $hatch['data']['expires'], // When it stops working.
        ),
        'handOver' => array( // The database steps wait for an administrator (D-129).
            'setupPath' => '/setup/', // On the dashboard's address.
            'words'     => 'The new files are in place. Database changes never run by themselves: open the setup wizard, sign in, and run the steps it lists.', // Said.
        ),
        'late'     => array('copied' => $late['data']['copied'], 'removed' => $late['data']['removed'], 'refusedPhp' => $late['data']['refusedPhp'], 'notCarried' => $late['data']['notCarried']), // Server files.
        'pages'    => $pages, // What each page said.
    ); // The answer.

    return $result; // Done.
}

// ============================================================================
// ⏪ Rollback from the dashboard
// ============================================================================

/**
 * Put the kept previous release back (files only: the database is never
 * rolled back; the add-only rule for database changes makes that safe). The
 * live code must still be the release the last install put there.
 *
 * @param  string   $copyRoot
 * @param  array    $context   Facts about this copy.
 * @param  callable $prober    As for g2ml_updateSwitchToStaged().
 * @param  array    $pageUrls
 * @param  array    $options   Tests only.
 * @return array  A result.
 */
function g2ml_updateRollback(string $copyRoot, array $context, callable $prober, array $pageUrls, array $options = array()): array
{
    $arguments = g2ml_updateSwitchArguments($copyRoot, $context, $pageUrls); // Checked.

    if (!$arguments['ok']) // Refused.
    {
        return $arguments; // With the reason.
    }

    $paths = g2ml_switchPaths($copyRoot); // The places.

    ignore_user_abort(true); // A closed browser must not stop it half-way.

    $lock = g2ml_switchLockTake($paths); // The one lock.

    if ($lock['handle'] === null) // Busy, or no work folder.
    {
        return g2ml_updateRefusal($lock['reason'], 'Another request is working on the site\'s files, or there is nothing to go back to. Nothing was changed.'); // Refused.
    }

    try // The lock is let go however this ends.
    {
        $result = g2ml_updateRollbackLocked($copyRoot, $context, $prober, $pageUrls, $options, $paths); // The work.
    }
    finally
    {
        g2ml_switchLockRelease($lock['handle']); // Let go.
    }

    if (!$result['ok'] && $result['reason'] !== 'stopped') // Refused or reversed.
    {
        g2ml_updateLogRefusal('rolling back to the previous release', $result); // One line in the server's log.
    }

    return $result; // The answer.
}

/**
 * The rollback, with the lock held.
 *
 * @param  string   $copyRoot
 * @param  array    $context
 * @param  callable $prober
 * @param  array    $pageUrls
 * @param  array    $options
 * @param  array    $paths
 * @return array
 */
function g2ml_updateRollbackLocked(string $copyRoot, array $context, callable $prober, array $pageUrls, array $options, array $paths): array
{
    $leftover = g2ml_switchRecoverLocked($copyRoot, $options); // A job left part-way first.

    if (!$leftover['ok']) // It could not be put right.
    {
        return g2ml_updateRefusal('leftover', 'An earlier swap was left part-way and could not be put right: ' . $leftover['message']); // Refused.
    }

    $last = g2ml_switchReadRecord($paths['last']); // The last finished job.

    if (!is_array($last) || !isset($last['kind'], $last['from'], $last['to']) || $last['kind'] !== 'switch' || !g2ml_switchPairIsValid($last['from']) || !g2ml_switchPairIsValid($last['to'])) // Nothing to go back from.
    {
        return g2ml_updateRefusal('rollback-none', 'There is no earlier version to go back to: the last change was not made with the install button, or it was already rolled back.'); // Refused.
    }

    $live = g2ml_updateCheckLiveVersion($copyRoot, $last['to']['version'], $last['to']['build']); // Is the live code still what the install put there?

    if (!$live['ok']) // Something else arrived since (the GitHub upload, for example).
    {
        return g2ml_updateRefusal('live-changed', 'The code on the server is no longer the version the install button put there, so the kept earlier version is not put back.'); // Refused.
    }

    $from  = $last['from']; // What comes back.
    $pages = array(); // What each page said.

    $check = function () use ($copyRoot, $from, $prober, $pageUrls, &$pages): array // The self-check.
    {
        $version = g2ml_updateCheckLiveVersion($copyRoot, $from['version'], $from['build']); // version.php says the earlier version.

        if (!$version['ok']) // It does not.
        {
            return $version; // Failed.
        }

        $asked = g2ml_updateProbePages($prober, $pageUrls); // The key pages.
        $pages = $asked['data']['pages']; // Kept for the answer.

        return $asked; // Passed or failed.
    }; // The check.

    // The live site's server files, measured again with U6's rules, so that
    // any written since the install (in a new place, too) come back with the
    // earlier version.
    $serverFiles = g2ml_updatePlanCarry($copyRoot); // Measured (refuses links and odd sizes).

    if (!$serverFiles['ok']) // Refused.
    {
        return $serverFiles; // With the reason.
    }

    $hatch  = g2ml_switchReadRecord($paths['hatch']); // The escape hatch of the install being undone, if any.
    $result = g2ml_switchRollbackLocked($copyRoot, $check, $options, $serverFiles['data']['items']); // Put back, with the server files.

    if (!$result['ok']) // Not done (and the newer release is back in place).
    {
        return $result; // Said why.
    }

    if (is_array($hatch)) // The install's escape hatch is of no further use.
    {
        g2ml_switchRemoveHatch($paths, $hatch); // Removed.
    }

    $result['message']       = 'Version ' . $from['version'] . ' build ' . $from['build'] . ' is back in place and the site answered its self-check. The database was not changed.'; // Plain words.
    $result['data']['pages'] = $pages; // What each page said.

    return $result; // Done.
}

// ============================================================================
// 📊 What the Updates screen (U8) shows
// ============================================================================

/**
 * What the updater's work folder says now. Reads only.
 *
 * @param  string $copyRoot
 * @param  int    $now
 * @return array  'inProgress' (a journal is there), 'damaged' (journals set
 *                aside), 'last' (the last finished install or rollback, or
 *                null), 'lastAttempt' (the last reversed one, or null),
 *                'rollbackAvailable', 'hatchExpires' (0 when none) and
 *                'staged' (version and build of the prepared release, or null).
 */
function g2ml_updateSwitchStatus(string $copyRoot, int $now): array
{
    $paths   = g2ml_switchPaths($copyRoot); // The places.
    $last    = g2ml_switchReadRecord($paths['last']); // The last finished job.
    $attempt = g2ml_switchReadRecord($paths['attempt']); // The last reversed one.
    $hatch   = g2ml_switchReadRecord($paths['hatch']); // The escape hatch.
    $staged  = g2ml_updateReadStagedRecord($paths['record']); // The prepared release.

    $rollback = false; // Unless there is one to go back to.

    if (is_array($last) && isset($last['kind'], $last['previous']) && $last['kind'] === 'switch' && is_string($last['previous']) && g2ml_switchIsReleaseName($last['previous'])) // The last job was an install.
    {
        $kept     = $paths['previous'] . DIRECTORY_SEPARATOR . $last['previous']; // The kept release.
        $rollback = (is_dir($kept) && !is_link($kept)); // Still there.
    }

    $hatchExpires = 0; // None.

    if (is_array($hatch) && isset($hatch['expires']) && is_int($hatch['expires']) && $hatch['expires'] > $now) // A working hatch.
    {
        $hatchExpires = $hatch['expires']; // Its end.
    }

    $stagedSummary = null; // None.

    if (count($staged) > 0 && isset($staged['version'], $staged['build'])) // A prepared release.
    {
        $stagedSummary = array('version' => $staged['version'], 'build' => $staged['build']); // Its version.
    }

    return array( // The state.
        'inProgress'        => g2ml_switchExists($paths['journal']), // A swap is running or was left part-way.
        'damaged'           => g2ml_switchDamagedJournals($paths), // Journals a person must look at.
        'last'              => $last, // The last finished job.
        'lastAttempt'       => $attempt, // The last reversed one.
        'rollbackAvailable' => $rollback, // Whether a rollback can be offered.
        'hatchExpires'      => $hatchExpires, // When the escape hatch stops working.
        'staged'            => $stagedSummary, // The prepared release.
    ); // The state.
}
