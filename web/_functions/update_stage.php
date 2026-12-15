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
 * 📦 Go2My.Link — Download a release, unpack it safely and test the copy (#384, U6)
 * ============================================================================
 *
 * Piece U6 of the update plan (docs/plans/2026-12-01-install-upgrade-and-updater.md,
 * decisions D-123, D-124, D-125, D-139 and D-153).
 *
 * WHAT THIS FILE DOES
 *
 * It takes the release that the daily check offered (update_sources.php, U5)
 * and makes a complete, tested copy of it in a NEW folder beside the live site:
 *
 *   1. downloads the release's manifest and signature and checks them with
 *      the U2 checks, passing the version and build the signed channel list
 *      named, so a different release can never be slipped in;
 *   2. downloads the archive (zip file) to disk, never into memory, only from
 *      the GitHub hosts on the U5 host list, never more than its signed size,
 *      and checks its SHA-256 fingerprint. A download cut short can carry on
 *      from where it stopped in a later request;
 *   3. unpacks it, one file at a time, into
 *      <copy>/_upgrade/staging/<version>-build<N>-<random>.partial/ (made
 *      fresh, private to the site's own user). Every entry is checked BEFORE
 *      anything is written, and each file is checked against its fingerprint
 *      after. The folder keeps its ".partial" ending until every check below
 *      has passed and staged.json names it; only then is it renamed;
 *   4. checks that the unpacked version.php says the signed version and build;
 *   5. copies the server's own files (credentials, certificate files, the
 *      GeoIP database and the rest of the protected list) from the live site
 *      into the new copy, reading the live site and never changing it, within
 *      size limits (a log over 5 MiB is left behind; any other file over
 *      128 MiB, or over 512 MiB in all, refuses the job). A PHP script, or a
 *      file of rules (.htaccess, .user.ini), found among them inside a public
 *      web root (public_html) is never copied: it is reported by name,
 *      because the release does not contain it;
 *   6. for a test copy, writes the "hidden pass" rule into the four .htaccess
 *      files with a new random code, the same way scripts/test-copy-pass.sh
 *      does for the GitHub upload;
 *   7. tests the new copy: every PHP file reads as PHP (checked by the running
 *      PHP without running the file), the required files are there, the list
 *      of database steps loads, every carried-over file arrived intact, and
 *      nothing unexpected is in the folder.
 *
 * When staged.json already names a ready copy of the same release (the same
 * signed manifest, for the same copy) and that copy still passes the
 * self-test, it is used again: nothing is downloaded or unpacked. At most the
 * two newest finished copies are kept; an older one that this code made and
 * listed in staged.json is removed when a new one is recorded. Half-made
 * ".partial" folders and unfinished downloads of other releases, left by a
 * run that stopped part-way, are removed at the start of the next run.
 *
 * WHAT IT NEVER DOES
 *
 * It never changes the live site's files, never switches the live site to the
 * new copy, never touches the database and never installs anything. Switching
 * over is piece U7; the screens and the button are U8. Every path comes in as
 * an argument; nothing here works out the real site folder by itself.
 *
 * WHICH SERVER FILES ARE CARRIED OVER, AND WHICH STAY WHERE THEY ARE
 *
 * A release holds only the folders in g2ml_updateReleaseTopFolders()
 * (Go2My.Link, G2My.Link, Lnks.page, _functions, _includes, _libraries,
 * _schemas, _sql and assets). Every protected item found INSIDE those folders
 * on the live site (web/_functions/protected_paths.txt, its [exclude] list
 * apart from the [include] exceptions) is copied into the same place in the
 * new copy: for example Go2My.Link/.auth/, a certificate check under
 * public_html/.well-known/, _libraries/maxminddb/*.mmdb and any error_log.
 * Items at the top of the copy (_auth_keys/, _uploads/, _backups/, _logs/,
 * _sessions/, .g2ml-channel and the rest) are NOT copied: they stay where they
 * are, because the switch (U7) replaces only the release's own folders. The
 * [release-only] items (the updater's own _upgrade/ folder and .g2ml-build)
 * are never copied: they describe the old code or hold this very work.
 *
 * WHAT U7 RELIES ON (update_switch.php and update_switch_core.php do each)
 *
 * - Trust ONLY <copy>/_upgrade/staged.json to find a ready copy. Never pick a
 *   folder from _upgrade/staging/ by its name: one ending ".partial" was never
 *   finished, and one not named in staged.json may be old or broken.
 * - A ready copy is recorded in <copy>/_upgrade/staged.json. Its folder holds
 *   the release's folders, the signed release-manifest.json and its .sig (so
 *   the signature and every fingerprint can be checked again just before the
 *   switch), and, for a test copy, a new .g2ml-static-pass whose code matches
 *   the new .htaccess files. That file and those four .htaccess files must be
 *   put in place together.
 * - Files carried from the live site are copied at staging time. Anything the
 *   site writes into those folders afterwards (a new certificate check, for
 *   example) must be copied again, or left in place, by the switch.
 * - Staging holds the lock file <copy>/_upgrade/.stage.lock while it works;
 *   the switch must take the same lock, so the two never overlap.
 * - staged.json's "kept" list names the finished copies this code keeps
 *   (newest first, at most two). The next staging run removes a listed copy
 *   it no longer keeps, so when U7 moves a ready copy out of _upgrade/staging/
 *   it must update staged.json in the same step.
 * - Staging refuses to start while U7's journal (_upgrade/switch.json) is
 *   there: a swap left part-way is put right first by the next page request.
 *
 * TESTING
 *
 * Every function that touches the network takes the fetcher as a parameter.
 * The small files use U5's fetcher shape: (string $url, int $maxBytes): array
 * with 'ok', 'status', 'body' and 'error'. The archive uses a file fetcher:
 * (string $url, string $path, int $offset, int $maxBytes): array with 'ok',
 * 'status' and 'error', which adds bytes to the file at $path starting at
 * $offset. The tests give fake ones. The real ones are g2ml_updateHttpFetch()
 * (U5) and g2ml_updateHttpDownload() (here).
 *
 * Every result has the shape of update_verify.php's results: 'ok', 'reason'
 * (a short code), 'message' (plain English, safe to log) and 'data'.
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @since      #384 (U6)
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

require_once __DIR__ . DIRECTORY_SEPARATOR . 'update_sources.php'; // The host list, the fetchers, and (through it) the U2 checks.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php'; // g2ml_serverLog().
require_once __DIR__ . DIRECTORY_SEPARATOR . 'update_switch_core.php'; // U7's journal, so staging never starts while a swap is unfinished.

/** The updater's work folder at the top of a copy. Protected from the upload and from releases. */
const G2ML_UPDATE_WORK_FOLDER = '_upgrade';

/** How long one archive download request may take, in seconds. A longer download carries on in the next request. */
const G2ML_UPDATE_DOWNLOAD_SECONDS = 25;

/** Free disk space needed, at least, as a multiple of the archive's size (the download, the unpacked copy and room to spare). */
const G2ML_UPDATE_DISK_FACTOR = 3;

/** How much is read or written at a time, in bytes. */
const G2ML_UPDATE_CHUNK_BYTES = 65536;

/** The most entries the walk of the live site may look at before it gives up. */
const G2ML_UPDATE_MAX_WALK_ENTRIES = 200000;

/** The most problems the self-test lists before it stops looking. */
const G2ML_UPDATE_MAX_PROBLEMS = 50;

/** The name of the record of a ready copy, in the work folder. */
const G2ML_UPDATE_STAGED_RECORD = 'staged.json';

/** The marker line each web root's .htaccess holds where the hidden-pass rule goes (#357). */
const G2ML_UPDATE_PASS_MARKER = '# G2ML-TEST-PASS-RULE';

/** The end of the name of a new copy that is still being made. Only staged.json names a finished one. */
const G2ML_UPDATE_PARTIAL_SUFFIX = '.partial';

/** How many finished copies are kept: the newest and the one before it. */
const G2ML_UPDATE_KEEP_COPIES = 2;

/** A log file (error_log, *.log) bigger than this, 5 MiB, is not carried into a new copy; the old copy keeps it. */
const G2ML_UPDATE_CARRY_LOG_BYTES = 5242880;

/** Any other carried file bigger than this, 128 MiB, refuses the job (the GeoIP databases are well under it). */
const G2ML_UPDATE_CARRY_FILE_BYTES = 134217728;

/** All carried files together bigger than this, 512 MiB, refuse the job. */
const G2ML_UPDATE_CARRY_TOTAL_BYTES = 536870912;

/**
 * When the host does not let PHP measure free disk space, a release whose
 * files add up to more than this, 64 MiB, is refused. Today's whole site
 * folder, server files included, is about 21.6 MB, so a normal release
 * still goes ahead.
 */
const G2ML_UPDATE_UNMEASURED_MAX_BYTES = 67108864;

// ============================================================================
// 📁 Which folders a release holds, and which files must be in it
// ============================================================================

/**
 * The folders a release may hold at its top. Nothing else may be at the top
 * of a release: no other folder and no file. A unit test checks this list
 * against the repository's web/ folder, so a new folder there is noticed.
 *
 * @return array<int, string>
 */
function g2ml_updateReleaseTopFolders(): array
{
    return array( // The list.
        'G2My.Link',   // The short-link site.
        'Go2My.Link',  // The main site and the dashboard.
        'Lnks.page',   // LinksPage.
        '_functions',  // Shared code.
        '_includes',   // Shared page parts.
        '_libraries',  // Third-party code.
        '_schemas',    // Data descriptions.
        '_sql',        // Database steps.
        'assets',      // Brand pictures.
    ); // End of the list.
}

/**
 * Files a release must contain for the new copy to work and to be checkable.
 *
 * @return array<int, string>  Paths relative to the copy's top folder.
 */
function g2ml_updateRequiredFiles(): array
{
    return array( // The list.
        '_functions/version.php',                 // Says which version and build the code is.
        '_functions/update_verify.php',           // The release checks.
        '_functions/update_keys.php',             // The trusted release keys.
        '_functions/protected_paths.txt',         // The shared protected list.
        '_functions/environment.php',             // Which copy this is.
        '_functions/setup/steps_manifest.php',    // Reads the list of database steps.
        '_includes/page_init.php',                // Every page starts here.
        '_sql/steps.json',                        // The list of database steps.
        'Go2My.Link/public_html/index.php',       // The main site.
        'Go2My.Link/public_html/.htaccess',       // Its web server rules.
        'Go2My.Link/_admin/public_html/index.php', // The dashboard.
        'Go2My.Link/_admin/public_html/.htaccess', // Its web server rules.
        'G2My.Link/public_html/index.php',        // Short links.
        'G2My.Link/public_html/.htaccess',        // Its web server rules.
        'Lnks.page/public_html/index.php',        // LinksPage.
        'Lnks.page/public_html/.htaccess',        // Its web server rules.
    ); // End of the list.
}

/**
 * The web roots whose .htaccess carries the hidden-pass rule on a test copy.
 * The same list as ROOTS in scripts/test-copy-pass.sh.
 *
 * @return array<int, string>
 */
function g2ml_updatePassRoots(): array
{
    return array( // The list.
        'Go2My.Link/public_html',        // The main site.
        'Go2My.Link/_admin/public_html', // The dashboard.
        'G2My.Link/public_html',         // Short links.
        'Lnks.page/public_html',         // LinksPage.
    ); // End of the list.
}

/**
 * The places of a copy's updater work folder.
 *
 * @param  string $copyRoot  The copy's top folder.
 * @return array{root: string, staging: string, downloads: string, lock: string, record: string}
 */
function g2ml_updateWorkPaths(string $copyRoot): array
{
    $root = rtrim($copyRoot, '/' . DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . G2ML_UPDATE_WORK_FOLDER; // <copy>/_upgrade.

    return array( // Every place.
        'root'      => $root, // The work folder.
        'staging'   => $root . DIRECTORY_SEPARATOR . 'staging', // New copies are made in here.
        'downloads' => $root . DIRECTORY_SEPARATOR . 'downloads', // Archives are downloaded in here.
        'lock'      => $root . DIRECTORY_SEPARATOR . '.stage.lock', // Only one request stages at a time.
        'record'    => $root . DIRECTORY_SEPARATOR . G2ML_UPDATE_STAGED_RECORD, // Which copy is ready.
    ); // The places.
}

// ============================================================================
// 🗂️ Folders and files, without ever following a link
// ============================================================================

/**
 * Make sure a folder exists, is a real folder (not a link) and is private.
 *
 * @param  string $path
 * @return bool  False when it is a link, a file, or cannot be made.
 */
function g2ml_updateMakePrivateFolder(string $path): bool
{
    if (is_link($path)) // A link could lead anywhere.
    {
        return false; // Refused.
    }

    if (file_exists($path) && !is_dir($path)) // A file has that name.
    {
        return false; // Refused.
    }

    if (!is_dir($path) && !@mkdir($path, 0700)) // Missing, and cannot be made.
    {
        return false; // Refused.
    }

    @chmod($path, 0700); // Only the site's own user may look inside.

    return (is_dir($path) && !is_link($path)); // A real folder now.
}

/**
 * Make each folder of a path inside a root, one at a time, refusing any part
 * that is a link or a file.
 *
 * @param  string $root      A real folder this code made or already checked.
 * @param  string $relative  Folders under it, separated by "/" ('' for none).
 * @param  int    $mode      The permissions of each new folder.
 * @return bool
 */
function g2ml_updateMakeFolderChain(string $root, string $relative, int $mode = 0755): bool
{
    if ($relative === '' || $relative === '.') // Nothing below the root.
    {
        return true; // Done.
    }

    $path = $root; // Where we are.

    foreach (explode('/', $relative) as $segment) // Each folder in turn.
    {
        $path .= DIRECTORY_SEPARATOR . $segment; // One deeper.

        if (is_link($path)) // A link would let a write land elsewhere.
        {
            return false; // Refused.
        }

        if (is_dir($path)) // Already there (made earlier in this run).
        {
            continue; // Next.
        }

        if (file_exists($path)) // A file is in the way.
        {
            return false; // Refused.
        }

        if (!@mkdir($path, $mode)) // Could not be made.
        {
            return false; // Refused.
        }

        @chmod($path, $mode); // The umask may have changed it.
    }

    return true; // Every folder exists.
}

/**
 * Remove a folder and everything in it, never following a link: a link is
 * removed itself, never what it points at. Used only on folders this code
 * made in this run (a copy that failed its checks).
 *
 * @param  string $path
 * @return bool  True when nothing is left.
 */
function g2ml_updateRemoveTree(string $path): bool
{
    if (is_link($path) || is_file($path)) // A link or a file.
    {
        return @unlink($path); // Removed itself.
    }

    if (!is_dir($path)) // Nothing there.
    {
        return true; // Nothing to do.
    }

    $names = @scandir($path); // What is inside.

    if ($names === false) // Cannot be read.
    {
        return false; // Left alone.
    }

    foreach ($names as $name) // Each entry.
    {
        if ($name === '.' || $name === '..') // The folder itself and its parent.
        {
            continue; // Skipped.
        }

        if (!g2ml_updateRemoveTree($path . DIRECTORY_SEPARATOR . $name)) // Could not be removed.
        {
            return false; // Stop.
        }
    }

    return @rmdir($path); // The folder, now empty.
}

/**
 * Copy one file from an open source into a NEW file, keeping a running
 * fingerprint and never writing more than a limit.
 *
 * @param  resource $source    Open for reading.
 * @param  string   $target    Must not exist; mode "x" refuses an existing name, link or not.
 * @param  int      $maxBytes  The most to write; one byte more is a failure.
 * @return array{ok: bool, bytes: int, sha256: string, error: string}
 */
function g2ml_updateCopyStreamToNewFile($source, string $target, int $maxBytes): array
{
    $answer = array('ok' => false, 'bytes' => 0, 'sha256' => '', 'error' => ''); // Not done yet.

    // Mode "x" creates the file and fails if anything (even a link) has that name.
    // 📖 https://www.php.net/manual/en/function.fopen.php
    $handle = @fopen($target, 'xb'); // A new file.

    if ($handle === false) // Exists already, or cannot be made.
    {
        $answer['error'] = 'cannot-create'; // Reason.
        return $answer; // Failed.
    }

    $hash    = hash_init('sha256'); // The running fingerprint.
    $written = 0; // Bytes written so far.
    $failed  = ''; // Why it stopped, if it did.

    while (!feof($source)) // Until the end of the source.
    {
        // "@" keeps a damaged archive's warning (a CRC error, for example) out
        // of the page; the failure itself is caught just below.
        $piece = @fread($source, G2ML_UPDATE_CHUNK_BYTES); // The next part.

        if ($piece === false) // A read error (a damaged archive, for example).
        {
            $failed = 'read-failed'; // Reason.
            break; // Stop.
        }

        if ($piece === '') // Nothing more for now.
        {
            break; // Done (feof may lag behind).
        }

        if ($written + strlen($piece) > $maxBytes) // More than allowed: a file that is bigger than it claims.
        {
            $failed = 'too-large'; // Reason.
            break; // Stop before writing it.
        }

        if (fwrite($handle, $piece) !== strlen($piece)) // A full disk, for example.
        {
            $failed = 'write-failed'; // Reason.
            break; // Stop.
        }

        hash_update($hash, $piece); // Add it to the fingerprint.
        $written += strlen($piece); // Count it.
    }

    fclose($handle); // Close the new file.

    $answer['bytes']  = $written; // How much was written.
    $answer['sha256'] = hash_final($hash); // Its fingerprint.
    $answer['error']  = $failed; // The reason, if any.
    $answer['ok']     = ($failed === ''); // Done when nothing went wrong.

    return $answer; // The result.
}

/**
 * Write a small file in one step (a new name, then renamed into place), so a
 * reader never sees half a file. The target must not be a link.
 *
 * @param  string $path
 * @param  string $text
 * @param  int    $mode
 * @return bool
 */
function g2ml_updateWriteSmallFile(string $path, string $text, int $mode): bool
{
    if (is_link($path) || is_dir($path)) // Never write through a link or over a folder.
    {
        return false; // Refused.
    }

    $temporary = $path . '.' . bin2hex(random_bytes(4)) . '.tmp'; // A name of its own.
    $handle    = @fopen($temporary, 'xb'); // A new file.

    if ($handle === false) // Could not be made.
    {
        return false; // Refused.
    }

    $written = fwrite($handle, $text); // Write it.
    fclose($handle); // Close it.

    if ($written !== strlen($text)) // Not all written.
    {
        @unlink($temporary); // Tidy up.
        return false; // Refused.
    }

    @chmod($temporary, $mode); // Its permissions.

    if (!@rename($temporary, $path)) // Could not be put in place.
    {
        @unlink($temporary); // Tidy up.
        return false; // Refused.
    }

    return true; // Written.
}

// ============================================================================
// 📥 Downloading the archive
// ============================================================================

/**
 * The archive's web address: the same release folder as the manifest, with the
 * archive's name in place of "release-manifest.json".
 *
 * @param  string $manifestUrl  Already on the host list.
 * @param  string $archiveName  From the signed manifest (already checked).
 * @return string  '' when the manifest address does not end the expected way.
 */
function g2ml_updateArchiveUrl(string $manifestUrl, string $archiveName): string
{
    $tail = '/release-manifest.json'; // How a manifest address ends.

    if (!str_ends_with($manifestUrl, $tail)) // Some other address.
    {
        return ''; // No answer.
    }

    if (preg_match('/^[A-Za-z0-9._\-]{1,120}\.zip$/D', $archiveName) !== 1) // Not a plain zip file name.
    {
        return ''; // No answer.
    }

    return substr($manifestUrl, 0, -strlen($tail)) . '/' . rawurlencode($archiveName); // The same folder.
}

/**
 * The real file fetcher: download into a file, following only redirects that
 * stay on the host list, starting at $offset (a "Range" request) and never
 * writing more than $maxBytes beyond it. Never throws and prints nothing.
 *
 * @param  string $url       https, on the host list.
 * @param  string $path      The file to add to (made when missing; never a link).
 * @param  int    $offset    How many bytes the file already holds.
 * @param  int    $maxBytes  The most to add.
 * @return array{ok: bool, status: int, error: string}
 */
function g2ml_updateHttpDownload(string $url, string $path, int $offset, int $maxBytes): array
{
    $current = $url; // The address now being fetched.

    for ($hop = 0; $hop <= G2ML_UPDATE_MAX_REDIRECTS; $hop++) // The first request and each redirect.
    {
        if (!g2ml_updateUrlIsAllowed($current)) // Not https, or not a listed host.
        {
            return array('ok' => false, 'status' => 0, 'error' => 'address-not-allowed'); // Refused before any request.
        }

        $one = g2ml_updateHttpDownloadOne($current, $path, $offset, $maxBytes); // One request, no redirect followed.

        if ($one['redirect'] === '') // Not a redirect.
        {
            return array('ok' => $one['ok'], 'status' => $one['status'], 'error' => $one['error']); // The answer.
        }

        $current = $one['redirect']; // Checked again at the top of the loop.
    }

    return array('ok' => false, 'status' => 0, 'error' => 'too-many-redirects'); // Gave up.
}

/**
 * One download request, with redirects NOT followed. Uses curl when there is
 * one, otherwise a PHP stream. Only an answer of 200 (the whole file) or 206
 * (the part asked for, starting exactly at $offset) is written to the file.
 *
 * @param  string $url
 * @param  string $path
 * @param  int    $offset
 * @param  int    $maxBytes
 * @return array{ok: bool, status: int, error: string, redirect: string}
 */
function g2ml_updateHttpDownloadOne(string $url, string $path, int $offset, int $maxBytes): array
{
    $answer = array('ok' => false, 'status' => 0, 'error' => 'not-fetched', 'redirect' => ''); // Nothing yet.

    if (is_link($path) || is_dir($path)) // Never write through a link.
    {
        $answer['error'] = 'target-not-a-file'; // Reason.
        return $answer; // Failed.
    }

    // Mode "c" opens for writing, makes the file when missing and does not empty it.
    $file = @fopen($path, 'cb'); // The download file.

    if ($file === false) // Cannot be opened.
    {
        $answer['error'] = 'cannot-open-target'; // Reason.
        return $answer; // Failed.
    }

    ftruncate($file, $offset); // Exactly the bytes we already have.
    fseek($file, $offset); // Add after them.

    $host    = (string) parse_url($url, PHP_URL_HOST); // The host, already checked.
    $headers = g2ml_updateRequestHeaders($host); // From the one place (update_sources.php).

    if ($offset > 0) // Carry on from where the last request stopped.
    {
        $headers[] = 'Range: bytes=' . $offset . '-'; // The rest of the file.
    }

    // What the answer says, filled in as it arrives.
    $state = array('status' => 0, 'location' => '', 'range' => '', 'started' => false, 'limit' => $maxBytes, 'written' => 0, 'refused' => ''); // Nothing yet.

    // Decide, once the first bytes arrive, whether and where to write them.
    $begin = function (int $status) use (&$state, $file, $offset, $maxBytes): bool // True when the body may be written.
    {
        $state['status']  = $status; // Keep it.
        $state['started'] = true; // Decided now.

        if ($status === 206 && $offset > 0) // The part asked for.
        {
            if (preg_match('/^bytes ([0-9]+)-/', $state['range'], $found) !== 1 || (int) $found[1] !== $offset) // Not starting where we asked.
            {
                $state['refused'] = 'range-mismatch'; // Reason.
                return false; // Not written.
            }

            return true; // Written after the bytes we have.
        }

        if ($status === 206) // A part nobody asked for.
        {
            $state['refused'] = 'range-unexpected'; // Reason.
            return false; // Not written.
        }

        if ($status === 200) // The whole file.
        {
            ftruncate($file, 0); // Start again from nothing.
            fseek($file, 0); // At the start.
            $state['limit'] = $offset + $maxBytes; // The whole file's limit.
            return true; // Written from the start.
        }

        return false; // A redirect or an error page: nothing is written.
    };

    if (function_exists('curl_init')) // curl is there.
    {
        $handle = curl_init($url); // Open it.

        if ($handle === false) // Could not be opened.
        {
            fclose($file); // Close the file.
            $answer['error'] = 'curl-init-failed'; // Reason.
            return $answer; // Failed.
        }

        curl_setopt($handle, CURLOPT_FOLLOWLOCATION, false); // Redirects are checked by hand.
        curl_setopt($handle, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS); // https only.
        curl_setopt($handle, CURLOPT_CONNECTTIMEOUT, G2ML_UPDATE_CONNECT_SECONDS); // Short.
        curl_setopt($handle, CURLOPT_TIMEOUT, G2ML_UPDATE_DOWNLOAD_SECONDS); // One request's share; the rest comes next time.
        curl_setopt($handle, CURLOPT_HTTPHEADER, $headers); // From the one place.
        curl_setopt($handle, CURLOPT_SSL_VERIFYPEER, true); // Check the certificate.
        curl_setopt($handle, CURLOPT_SSL_VERIFYHOST, 2); // Check the name.
        curl_setopt($handle, CURLOPT_HEADERFUNCTION, function ($unused, string $line) use (&$state): int // Notes the headers.
        {
            if (stripos($line, 'location:') === 0) // A redirect's target.
            {
                $state['location'] = trim(substr($line, 9)); // Its value.
            }
            elseif (stripos($line, 'content-range:') === 0) // Which part this is.
            {
                $state['range'] = trim(substr($line, 14)); // Its value.
            }

            return strlen($line); // Taken.
        }); // To see the redirect and the part.
        curl_setopt($handle, CURLOPT_WRITEFUNCTION, function ($curl, string $piece) use (&$state, $file, $begin): int // Writes the body.
        {
            if (!$state['started']) // The first bytes of the body.
            {
                $begin((int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE)); // Decide whether and where to write.
            }

            if ($state['refused'] !== '') // A wrong part.
            {
                return 0; // Stop.
            }

            if ($state['status'] !== 200 && $state['status'] !== 206) // Not a file body.
            {
                return strlen($piece); // Read and thrown away.
            }

            if ($state['written'] + strlen($piece) > $state['limit']) // Bigger than the signed size.
            {
                $state['refused'] = 'too-large'; // Reason.
                return 0; // Stop.
            }

            if (fwrite($file, $piece) !== strlen($piece)) // A full disk, for example.
            {
                $state['refused'] = 'write-failed'; // Reason.
                return 0; // Stop.
            }

            $state['written'] += strlen($piece); // Count it.

            return strlen($piece); // All taken.
        }); // Writes the body.

        $worked = curl_exec($handle); // Do it.

        if (!$state['started']) // No body arrived (a redirect with no body, for example).
        {
            $state['status'] = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE); // The status.
        }

        $error = curl_error($handle); // Its words, if any.

        if ($worked === false && $state['refused'] === '') // Cut off (a time limit, for example); what arrived is kept.
        {
            fclose($file); // Close the file.
            $answer['status'] = $state['status']; // What it said.
            $answer['error']  = 'network: ' . substr($error, 0, 100); // Short reason.
            return $answer; // Failed, but can carry on next time.
        }
    }
    else // No curl: a stream.
    {
        $streamContext = stream_context_create(array('http' => array( // The settings of the stream.
            'method'          => 'GET', // Reading only.
            'header'          => implode("\r\n", $headers), // From the one place.
            'timeout'         => G2ML_UPDATE_DOWNLOAD_SECONDS, // One request's share.
            'follow_location' => 0, // Redirects are checked by hand.
            'ignore_errors'   => true, // Give the status of an error too.
        ), 'ssl' => array('verify_peer' => true, 'verify_peer_name' => true))); // Check the certificate.

        $stream = @fopen($url, 'rb', false, $streamContext); // Open it.

        if ($stream === false) // Could not be opened.
        {
            fclose($file); // Close the file.
            $answer['error'] = 'network'; // Reason.
            return $answer; // Failed.
        }

        $status          = 0; // Not known yet.
        $responseHeaders = http_get_last_response_headers(); // PHP 8.4 or newer: the headers of that request.

        if (is_array($responseHeaders)) // PHP filled it in.
        {
            foreach ($responseHeaders as $line) // Each header line.
            {
                if (preg_match('#^HTTP/\S+ ([0-9]{3})#', $line, $found) === 1) // A status line.
                {
                    $status = (int) $found[1]; // Keep it.
                }
                elseif (stripos($line, 'location:') === 0) // A redirect's target.
                {
                    $state['location'] = trim(substr($line, 9)); // Its value.
                }
                elseif (stripos($line, 'content-range:') === 0) // Which part this is.
                {
                    $state['range'] = trim(substr($line, 14)); // Its value.
                }
            }
        }

        stream_set_timeout($stream, G2ML_UPDATE_DOWNLOAD_SECONDS); // Short reads.

        if ($begin($status)) // A file body to write.
        {
            while (!feof($stream)) // Until the end.
            {
                $piece = fread($stream, G2ML_UPDATE_CHUNK_BYTES); // The next part.

                if ($piece === false || $piece === '') // Nothing more, or cut off.
                {
                    break; // Stop.
                }

                if ($state['written'] + strlen($piece) > $state['limit']) // Bigger than the signed size.
                {
                    $state['refused'] = 'too-large'; // Reason.
                    break; // Stop.
                }

                if (fwrite($file, $piece) !== strlen($piece)) // A full disk, for example.
                {
                    $state['refused'] = 'write-failed'; // Reason.
                    break; // Stop.
                }

                $state['written'] += strlen($piece); // Count it.
            }
        }

        fclose($stream); // Done with the connection.
    }

    fflush($file); // Make sure it is on disk.
    fclose($file); // Close the file.

    $answer['status'] = $state['status']; // What the server said.

    if ($state['refused'] !== '') // Stopped on purpose.
    {
        $answer['error'] = $state['refused']; // Reason.
        return $answer; // Failed.
    }

    if (in_array($state['status'], array(301, 302, 303, 307, 308), true)) // A redirect.
    {
        $location = $state['location']; // Where to.

        if ($location === '') // Nowhere given.
        {
            $answer['error'] = 'redirect-without-location'; // Reason.
            return $answer; // Failed.
        }

        if ($location[0] === '/') // Only the path was given.
        {
            $location = 'https://' . $host . $location; // On the same host.
        }

        $answer['redirect'] = $location; // The caller checks it against the host list.
        $answer['error']    = ''; // Not a failure.

        return $answer; // Follow it.
    }

    if ($state['status'] === 200 || $state['status'] === 206) // A file body.
    {
        $answer['ok']    = true; // Worked.
        $answer['error'] = ''; // No reason.
        return $answer; // Done.
    }

    $answer['error'] = 'status-' . $state['status']; // Reason.

    return $answer; // Failed.
}

/**
 * Download an archive into a ".part" file, carrying on from what an earlier
 * request already fetched, then check its size and fingerprint.
 *
 * One call makes at most one request. A download that is not finished yet
 * answers 'download-incomplete' with data['resumable'] = true; call again to
 * carry on. A file of the wrong size or fingerprint is removed.
 *
 * @param  string   $url          The archive's address (checked against the host list here).
 * @param  string   $partPath     The download file (never a link).
 * @param  int      $size         The signed size in bytes.
 * @param  string   $sha256       The signed fingerprint.
 * @param  callable $fileFetcher  (string $url, string $path, int $offset, int $maxBytes): array.
 * @return array  A result. When ok, data['path'] is the finished file.
 */
function g2ml_updateDownloadArchive(string $url, string $partPath, int $size, string $sha256, callable $fileFetcher): array
{
    if (!g2ml_updateUrlIsAllowed($url)) // Not https, or not on the host list.
    {
        return g2ml_updateRefusal('archive-address', 'The archive\'s address is not an https address on the list of GitHub hosts.'); // Refused.
    }

    if ($size < 1 || $size > G2ML_UPDATE_MAX_ARCHIVE_BYTES || !g2ml_updateIsHex($sha256, 64)) // Not signed values.
    {
        return g2ml_updateRefusal('archive-values', 'The archive\'s size or fingerprint is not valid.'); // Refused.
    }

    if (is_link($partPath) || is_dir($partPath)) // Never write through a link.
    {
        return g2ml_updateRefusal('archive-target', 'The download file\'s name is taken by a link or a folder.'); // Refused.
    }

    clearstatcache(true, $partPath); // Fresh sizes.
    $have = 0; // Bytes already downloaded.

    if (is_file($partPath)) // An earlier request started it.
    {
        $have = (int) filesize($partPath); // How much it holds.
    }

    if ($have > $size) // More than the whole archive: not ours to trust.
    {
        @unlink($partPath); // Start again.
        $have = 0; // Nothing.
    }

    if ($have < $size) // Something still to fetch.
    {
        $answer = array('ok' => false, 'error' => 'fetcher-threw'); // If the fetcher throws.

        try // A fetcher must never break the page.
        {
            $answer = $fileFetcher($url, $partPath, $have, $size - $have); // One request.
        }
        catch (Throwable $problem) // It threw.
        {
            $answer = array('ok' => false, 'error' => 'fetcher-threw'); // A failure.
        }

        clearstatcache(true, $partPath); // The size may have changed.

        if (is_link($partPath)) // Something put a link there meanwhile.
        {
            return g2ml_updateRefusal('archive-target', 'The download file was replaced by a link.'); // Refused.
        }

        $now = 0; // Bytes now held.

        if (is_file($partPath)) // The file exists.
        {
            $now = (int) filesize($partPath); // Its size.
        }

        if ($now > $size) // Bigger than signed: refuse and start again next time.
        {
            @unlink($partPath); // Removed.
            return g2ml_updateRefusal('archive-too-large', 'The archive is bigger than its signed size. The download was removed.'); // Refused.
        }

        if ($now < $size) // Not finished.
        {
            $why = ''; // The fetcher's reason, if it gave one.

            if (is_array($answer) && isset($answer['error']) && is_string($answer['error'])) // It did.
            {
                $why = substr($answer['error'], 0, 100); // Short.
            }

            $result = g2ml_updateRefusal('download-incomplete', 'The archive is not fully downloaded yet (' . $now . ' of ' . $size . ' bytes). Try again to carry on.'); // Not finished.

            $result['data'] = array('resumable' => true, 'downloaded' => $now, 'size' => $size, 'error' => $why); // What is known.

            return $result; // Call again to carry on.
        }
    }

    // 📖 https://www.php.net/manual/en/function.hash-file.php
    $actual = hash_file('sha256', $partPath); // The downloaded file's fingerprint.

    if ($actual === false || !hash_equals($sha256, $actual)) // Not the signed archive.
    {
        @unlink($partPath); // Removed, so the next try starts clean.
        return g2ml_updateRefusal('archive-hash', 'The downloaded archive does not match its signed fingerprint. It was removed.'); // Refused.
    }

    return g2ml_updateResult(true, '', 'The archive is downloaded and matches its signed fingerprint.', array('path' => $partPath)); // Passed.
}

// ============================================================================
// 🔏 The release's manifest, checked against what was offered
// ============================================================================

/**
 * Fetch and check the manifest of the release that was offered. The version
 * and build the offer named (from the signed channel list) MUST match the
 * signed manifest, so nothing else can be slipped in (#384 U2 point 3).
 *
 * @param  array    $offer    A "found" answer from update_sources.php.
 * @param  array    $context  Facts about this copy (g2ml_updateContextIsValid()).
 * @param  callable $fetcher  (string $url, int $maxBytes): array.
 * @return array  A result. When ok, data has 'manifest' (checked), 'manifestBytes',
 *                'signatureText' and 'manifestUrl'.
 */
function g2ml_updateFetchVerifiedManifest(array $offer, array $context, callable $fetcher): array
{
    if (!isset($offer['status']) || $offer['status'] !== 'found') // Nothing was offered.
    {
        return g2ml_updateRefusal('no-offer', 'No release is on offer to this copy.'); // Refused.
    }

    if (!isset($offer['version']) || !is_string($offer['version']) || !g2ml_versionIsValid($offer['version'])) // No version said.
    {
        return g2ml_updateRefusal('offer-invalid', 'The offer does not name a valid version.'); // Refused.
    }

    if (!isset($offer['build']) || !g2ml_buildIsValid($offer['build'])) // No build said.
    {
        return g2ml_updateRefusal('offer-invalid', 'The offer does not name a valid build number.'); // Refused.
    }

    if (!isset($offer['manifestUrl']) || !is_string($offer['manifestUrl']) || !g2ml_updateUrlIsAllowed($offer['manifestUrl']) || !str_ends_with($offer['manifestUrl'], '/release-manifest.json')) // Not a manifest address on the host list.
    {
        return g2ml_updateRefusal('offer-address', 'The offer\'s manifest address is not an https address on the list of GitHub hosts.'); // Refused.
    }

    if (!isset($offer['signatureUrl']) || $offer['signatureUrl'] !== $offer['manifestUrl'] . '.sig') // The signature is always beside the manifest.
    {
        return g2ml_updateRefusal('offer-address', 'The offer\'s signature address is not the manifest\'s address with ".sig" added.'); // Refused.
    }

    $limited = g2ml_updateLimitedFetcher($fetcher, 2); // Two downloads: the manifest and its signature.

    $manifest = $limited($offer['manifestUrl'], G2ML_UPDATE_MANIFEST_MAX_BYTES); // The manifest.

    if (!$manifest['ok']) // Not got.
    {
        return g2ml_updateRefusal('manifest-unreachable', 'The release\'s manifest could not be downloaded (' . $manifest['error'] . ').'); // Refused.
    }

    $signature = $limited($offer['signatureUrl'], G2ML_UPDATE_SIGNATURE_MAX_BYTES); // Its signature.

    if (!$signature['ok']) // Not got.
    {
        return g2ml_updateRefusal('manifest-unreachable', 'The release\'s signature could not be downloaded (' . $signature['error'] . ').'); // Refused.
    }

    $checked = g2ml_updateVerifyRelease($manifest['body'], $signature['body'], $context, $offer['version'], $offer['build']); // Signature, form, keys, and this copy, with the expected version and build.

    if (!$checked['ok']) // Refused.
    {
        return $checked; // With the U2 reason.
    }

    return g2ml_updateResult(true, '', $checked['message'], array( // Passed.
        'manifest'      => $checked['data']['manifest'], // The checked fields.
        'manifestBytes' => $manifest['body'], // The exact signed bytes, kept for U7.
        'signatureText' => $signature['body'], // The signature, kept for U7.
        'manifestUrl'   => $offer['manifestUrl'], // Where it came from.
    )); // Passed.
}

// ============================================================================
// 📂 Unpacking, one file at a time, into a new folder
// ============================================================================

/**
 * Check one entry name (from the archive or the manifest): every U2 path rule
 * (no absolute path, no "..", a short list of characters, no protected name
 * as a file OR as a folder at any level), and it must sit inside one of the
 * release's top folders.
 *
 * @param  string $name
 * @return string  '' when fine, otherwise a reason.
 */
function g2ml_updateCheckEntryName(string $name): string
{
    $problem = g2ml_updateCheckPath($name); // Every U2 path rule.

    if ($problem !== '') // Refused there.
    {
        return $problem; // Its reason.
    }

    $slash = strpos($name, '/'); // Where the top folder's name ends.

    if ($slash === false) // A file at the very top of the release.
    {
        return 'path-top-level-file'; // Refused.
    }

    if (!in_array(substr($name, 0, $slash), g2ml_updateReleaseTopFolders(), true)) // Not one of the release's folders (the case must match).
    {
        return 'path-top-folder'; // Refused.
    }

    return ''; // Fine.
}

/**
 * Look at every entry of an open archive WITHOUT writing anything, and refuse
 * the whole archive at the first problem.
 *
 * @param  ZipArchive $zip       Open for reading.
 * @param  array      $expected  Path => manifest file entry.
 * @return array  A result. When ok, data['order'] maps each index to its path.
 */
function g2ml_updateCheckArchiveEntries(ZipArchive $zip, array $expected): array
{
    $seen       = array(); // Names met so far.
    $seenLower  = array(); // The same names in lower case.
    $folderCase = array(); // Each folder in lower case => how it was written.
    $order      = array(); // Index => path.

    for ($index = 0; $index < $zip->numFiles; $index++) // Each entry in turn.
    {
        // 📖 https://www.php.net/manual/en/ziparchive.statindex.php
        $stat = $zip->statIndex($index, ZipArchive::FL_UNCHANGED); // Its details as stored.

        if ($stat === false || !isset($stat['name']) || !is_string($stat['name'])) // Unreadable.
        {
            return g2ml_updateRefusal('zip-entry-unreadable', 'Entry ' . ($index + 1) . ' of the archive cannot be read.'); // Refused.
        }

        $name    = $stat['name']; // Its name, as stored.
        $problem = g2ml_updateCheckEntryName($name); // Is the name safe?

        if ($problem !== '') // No.
        {
            return g2ml_updateRefusal('zip-entry-path', 'Entry ' . ($index + 1) . ' of the archive has a name that is refused (' . $problem . ').'); // Refused.
        }

        if (isset($seen[$name])) // The same name twice.
        {
            return g2ml_updateRefusal('zip-entry-duplicate', 'The archive holds "' . $name . '" more than once.'); // Refused.
        }

        $lower = strtolower($name); // For the capital-letter check.

        if (isset($seenLower[$lower])) // Two names that differ only in capitals (one would overwrite the other on some disks).
        {
            return g2ml_updateRefusal('zip-entry-case-clash', 'The archive holds two names that differ only in capital letters ("' . $name . '").'); // Refused.
        }

        // The same for folders: "a/B/x" beside "a/b/y" would be one folder on
        // some disks and two on others, so the copy would differ by server.
        $folderSoFar = ''; // The leading folders gathered so far.

        foreach (array_slice(explode('/', $name), 0, -1) as $segment) // Each folder of the path (not the file name).
        {
            $folderSoFar = ltrim($folderSoFar . '/' . $segment, '/'); // One folder longer.
            $folderLower = strtolower($folderSoFar); // In lower case.

            if (isset($folderCase[$folderLower]) && $folderCase[$folderLower] !== $folderSoFar) // Met before with other capitals.
            {
                return g2ml_updateRefusal('zip-entry-case-clash', 'The archive holds two folder names that differ only in capital letters ("' . $folderSoFar . '").'); // Refused.
            }

            $folderCase[$folderLower] = $folderSoFar; // Remember how it was written.
        }

        if (!isset($expected[$name])) // Not in the signed list.
        {
            return g2ml_updateRefusal('zip-entry-unlisted', 'The archive holds "' . $name . '", which the signed manifest does not list.'); // Refused.
        }

        $opsys      = 0; // Filled in below.
        $attributes = 0; // Filled in below.

        // 📖 https://www.php.net/manual/en/ziparchive.getexternalattributesindex.php
        if (!$zip->getExternalAttributesIndex($index, $opsys, $attributes, ZipArchive::FL_UNCHANGED) || $opsys !== ZipArchive::OPSYS_UNIX) // Not written the way release builds write it.
        {
            return g2ml_updateRefusal('zip-entry-kind', '"' . $name . '" does not carry Unix file details, as every release file does.'); // Refused.
        }

        $unixMode = ($attributes >> 16) & 0xFFFF; // The Unix type and permissions.

        if (($unixMode & 0170000) !== 0100000) // Not an ordinary file: a link, a folder or something else.
        {
            return g2ml_updateRefusal('zip-entry-kind', '"' . $name . '" is not an ordinary file (it may be a link or a folder).'); // Refused.
        }

        if (($unixMode & 0777) !== (int) octdec($expected[$name]['mode'])) // Permissions differ from the signed list.
        {
            return g2ml_updateRefusal('zip-entry-mode', '"' . $name . '" has other permissions than the signed manifest says.'); // Refused.
        }

        if (!isset($stat['encryption_method']) || $stat['encryption_method'] !== ZipArchive::EM_NONE) // Locked with a password.
        {
            return g2ml_updateRefusal('zip-entry-encrypted', '"' . $name . '" is encrypted.'); // Refused.
        }

        if (!isset($stat['comp_method']) || ($stat['comp_method'] !== ZipArchive::CM_STORE && $stat['comp_method'] !== ZipArchive::CM_DEFLATE)) // An unusual way of packing.
        {
            return g2ml_updateRefusal('zip-entry-method', '"' . $name . '" is packed in a way releases never use.'); // Refused.
        }

        if (!isset($stat['size']) || $stat['size'] !== $expected[$name]['size']) // Claims another size than the signed list.
        {
            return g2ml_updateRefusal('zip-entry-size', '"' . $name . '" claims another size than the signed manifest says.'); // Refused.
        }

        $seen[$name]       = true; // Remember the name.
        $seenLower[$lower] = true; // And in lower case.
        $order[$index]     = $name; // Unpacked in this order.
    }

    if (count($seen) !== count($expected)) // Some listed file is missing (cannot happen when the counts match, but checked anyway).
    {
        return g2ml_updateRefusal('zip-entry-missing', 'The archive lacks files the signed manifest lists.'); // Refused.
    }

    return g2ml_updateResult(true, '', 'Every entry of the archive is listed and safe.', array('order' => $order)); // Passed.
}

/**
 * Unpack an archive into a NEW folder, one file at a time, never with
 * ZipArchive::extractTo().
 *
 * Refused: an archive whose size or fingerprint differs from the signed
 * manifest; a staging folder that already exists (or is a link); a parent
 * folder that is a link; any entry that is a link, a folder, unlisted,
 * repeated, differing from another only in capitals, outside the release's
 * folders, protected (as a file or as a folder at any level), encrypted, with
 * other permissions or another size than signed; more entries than files;
 * any file that unpacks bigger than signed or to another fingerprint. On any
 * refusal the new folder is removed again, so nothing half-made is left.
 *
 * @param  string $zipPath      The downloaded archive.
 * @param  array  $manifest     The checked manifest (g2ml_updateParseManifest()).
 * @param  string $stagingRoot  The folder to make (must not exist).
 * @return array  A result. When ok, data has 'files' and 'bytes'.
 */
function g2ml_updateUnpackArchive(string $zipPath, array $manifest, string $stagingRoot): array
{
    if (!class_exists('ZipArchive')) // No zip support in this PHP.
    {
        return g2ml_updateRefusal('zip-missing', 'This server\'s PHP has no zip extension, so a release cannot be unpacked.'); // Refused.
    }

    if (!isset($manifest['files'], $manifest['archive']) || g2ml_updateCheckManifestFiles($manifest['files']) !== '') // Not a checked manifest.
    {
        return g2ml_updateRefusal('manifest-files', 'The manifest\'s file list is not valid.'); // Refused.
    }

    $expected = array(); // Path => file entry.

    foreach ($manifest['files'] as $file) // Each listed file.
    {
        $problem = g2ml_updateCheckEntryName($file['path']); // The same rules as the archive's names.

        if ($problem !== '') // A listed file outside the release's folders.
        {
            return g2ml_updateRefusal('manifest-files', 'The manifest lists "' . $file['path'] . '", which is refused (' . $problem . ').'); // Refused.
        }

        $expected[$file['path']] = $file; // Remember it.
    }

    if (!is_file($zipPath) || is_link($zipPath)) // No archive.
    {
        return g2ml_updateRefusal('archive-missing', 'The archive file is not there.'); // Refused.
    }

    clearstatcache(true, $zipPath); // Fresh size.

    if ((int) filesize($zipPath) !== $manifest['archive']['size']) // Another size than signed.
    {
        return g2ml_updateRefusal('archive-size', 'The archive is not its signed size.'); // Refused.
    }

    $actual = hash_file('sha256', $zipPath); // Its fingerprint, checked again just before use.

    if ($actual === false || !hash_equals($manifest['archive']['sha256'], $actual)) // Not the signed archive.
    {
        return g2ml_updateRefusal('archive-hash', 'The archive does not match its signed fingerprint.'); // Refused.
    }

    $parent = dirname($stagingRoot); // The folder the new one goes in.

    if (is_link($parent) || !is_dir($parent)) // Missing, or a link that could lead anywhere.
    {
        return g2ml_updateRefusal('staging-parent', 'The folder the new copy goes in is missing or is a link.'); // Refused.
    }

    if (file_exists($stagingRoot) || is_link($stagingRoot)) // Never reuse a folder (or a link) that is already there.
    {
        return g2ml_updateRefusal('staging-exists', 'The folder for the new copy already exists. A new copy is always made in a new folder.'); // Refused.
    }

    $zip = new ZipArchive(); // 📖 https://www.php.net/manual/en/class.ziparchive.php

    // CHECKCONS asks libzip for extra checks that the archive is consistent.
    if ($zip->open($zipPath, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) // Not a readable archive.
    {
        return g2ml_updateRefusal('zip-unreadable', 'The archive is not a readable zip file.'); // Refused.
    }

    $entryCount = $zip->numFiles; // How many entries the archive says it holds.

    if ($entryCount !== count($expected)) // More or fewer entries than listed files (a pile of extra entries is refused here, before anything is read).
    {
        $zip->close(); // Done with it.
        return g2ml_updateRefusal('zip-entry-count', 'The archive holds ' . $entryCount . ' entries but the signed manifest lists ' . count($expected) . ' files.'); // Refused.
    }

    $entries = g2ml_updateCheckArchiveEntries($zip, $expected); // Every entry, before anything is written.

    if (!$entries['ok']) // Something wrong.
    {
        $zip->close(); // Done with it.
        return $entries; // Refused.
    }

    if (!@mkdir($stagingRoot, 0700)) // The new folder (fails if anything appeared there meanwhile).
    {
        $zip->close(); // Done with it.
        return g2ml_updateRefusal('staging-create', 'The folder for the new copy could not be made.'); // Refused.
    }

    @chmod($stagingRoot, 0700); // Private to the site's own user.

    $total = 0; // Bytes written in all.

    foreach ($entries['data']['order'] as $index => $name) // Each entry, in the archive's order.
    {
        $file   = $expected[$name]; // Its signed details.
        $folder = dirname($name); // The folders it sits in.

        if (!g2ml_updateMakeFolderChain($stagingRoot, $folder, 0755)) // Make them, refusing links.
        {
            $zip->close(); // Done with it.
            g2ml_updateRemoveTree($stagingRoot); // Leave nothing half-made.
            return g2ml_updateRefusal('unpack-folder', 'A folder for "' . $name . '" could not be made safely.'); // Refused.
        }

        // 📖 https://www.php.net/manual/en/ziparchive.getstreamindex.php
        $stream = $zip->getStreamIndex($index, ZipArchive::FL_UNCHANGED); // Read the one file.

        if ($stream === false) // Cannot be read.
        {
            $zip->close(); // Done with it.
            g2ml_updateRemoveTree($stagingRoot); // Leave nothing half-made.
            return g2ml_updateRefusal('unpack-read', '"' . $name . '" cannot be read from the archive.'); // Refused.
        }

        $target = $stagingRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $name); // Where it goes.
        $copied = g2ml_updateCopyStreamToNewFile($stream, $target, $file['size']); // Never more than its signed size.
        fclose($stream); // Done with it.

        if (!$copied['ok'] || $copied['bytes'] !== $file['size'] || !hash_equals($file['sha256'], $copied['sha256'])) // Bigger, smaller or other than signed.
        {
            $zip->close(); // Done with it.
            g2ml_updateRemoveTree($stagingRoot); // Leave nothing half-made.
            return g2ml_updateRefusal('unpack-file', '"' . $name . '" did not unpack to its signed size and fingerprint (' . $copied['error'] . ').'); // Refused.
        }

        $info = @lstat($target); // The new file's own details.

        if ($info === false || $info['nlink'] !== 1 || is_link($target)) // A link, or shared with another name (a hard link).
        {
            $zip->close(); // Done with it.
            g2ml_updateRemoveTree($stagingRoot); // Leave nothing half-made.
            return g2ml_updateRefusal('unpack-link', '"' . $name . '" is linked to another file.'); // Refused.
        }

        @chmod($target, (int) octdec($file['mode'])); // 0644, or 0755 for a program.
        $total += $copied['bytes']; // Count it.
    }

    $zip->close(); // Done with the archive.

    return g2ml_updateResult(true, '', 'The release was unpacked: ' . count($expected) . ' files.', array('files' => count($expected), 'bytes' => $total)); // Passed.
}

/**
 * Check that the unpacked version.php says the signed version and build
 * (#384 U2 point 7). The file is read as text, never run.
 *
 * @param  string $stagingRoot
 * @param  array  $manifest
 * @return array  A result.
 */
function g2ml_updateCheckStagedVersion(string $stagingRoot, array $manifest): array
{
    $path = $stagingRoot . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'version.php'; // The unpacked file.

    if (!is_file($path) || is_link($path) || filesize($path) > G2ML_UPDATE_MANIFEST_MAX_BYTES) // Missing, a link or oddly large.
    {
        return g2ml_updateRefusal('version-file-unreadable', 'The new copy has no readable version.php.'); // Refused.
    }

    return g2ml_updateCheckVersionSource((string) file_get_contents($path), $manifest['version'], $manifest['build']); // The U2 check.
}

// ============================================================================
// 🧳 Carrying the server's own files over from the live site
// ============================================================================

/**
 * Whether one path of the live site is a server file to carry over: matched
 * by the upload's protected list (apart from its exceptions), and not one of
 * the updater's own [release-only] items.
 *
 * @param  string $relative  Relative to the copy's top folder.
 * @return bool
 */
function g2ml_updateIsCarriedPath(string $relative): bool
{
    $soFar = array(); // The leading parts gathered so far.

    foreach (explode('/', $relative) as $segment) // Each part of the path.
    {
        $soFar[] = $segment; // One part longer.
        $name    = implode('/', $soFar); // The leading part.

        foreach (g2ml_updateExtraProtectedPatterns() as $pattern) // The updater's own items.
        {
            if (preg_match('~' . $pattern . '~i', $name) === 1 || preg_match('~' . $pattern . '~i', $name . '/') === 1) // It is one.
            {
                return false; // Never carried.
            }
        }
    }

    // The shared rule tests every leading part both as a file and as a
    // folder, so it needs no hint about which this is.
    return g2ml_updateIsProtectedPath($relative); // Protected by the upload's list (the updater's own items were left out above).
}

/**
 * Find the server files inside the release's folders on the live site.
 *
 * Any link met inside those folders refuses the whole job: the repository and
 * the upload never make links, so one there means something unusual that a
 * person should look at before anything is replaced.
 *
 * @param  string $liveRoot  The live copy's top folder.
 * @return array  A result. When ok, data['items'] is a list of
 *                ['path' => string, 'kind' => 'file'|'folder'], and
 *                data['skipped'] lists entries that are neither (sockets).
 */
function g2ml_updateFindCarriedItems(string $liveRoot): array
{
    $items   = array(); // What to carry.
    $skipped = array(); // Odd entries left alone.
    $stack   = array(); // Folders still to look in (relative paths).
    $visited = 0; // Entries looked at.

    foreach (g2ml_updateReleaseTopFolders() as $top) // Each release folder.
    {
        $path = $liveRoot . DIRECTORY_SEPARATOR . $top; // On the live site.

        if (is_link($path)) // A release folder that is a link.
        {
            return g2ml_updateRefusal('carry-link', 'On the live site, "' . $top . '" is a link. A person should look at it before anything is replaced.'); // Refused.
        }

        if (is_dir($path)) // Present.
        {
            $stack[] = $top; // Look inside.
        }
    }

    while (count($stack) > 0) // Folders left.
    {
        $relative = array_pop($stack); // The next one.
        $names    = @scandir($liveRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative)); // What is in it.

        if ($names === false) // Cannot be read.
        {
            return g2ml_updateRefusal('carry-unreadable', 'On the live site, "' . $relative . '" cannot be read.'); // Refused.
        }

        foreach ($names as $name) // Each entry.
        {
            if ($name === '.' || $name === '..') // The folder and its parent.
            {
                continue; // Skipped.
            }

            $visited++; // Count it.

            if ($visited > G2ML_UPDATE_MAX_WALK_ENTRIES) // Far more than a site holds.
            {
                return g2ml_updateRefusal('carry-too-many', 'The live site\'s folders hold more entries than expected.'); // Refused.
            }

            $child = $relative . '/' . $name; // Its relative path.
            $full  = $liveRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $child); // Its real path.

            if (is_link($full)) // A link.
            {
                return g2ml_updateRefusal('carry-link', 'On the live site, "' . $child . '" is a link. A person should look at it before anything is replaced.'); // Refused.
            }

            if (is_dir($full)) // A folder.
            {
                if (g2ml_updateIsCarriedPath($child)) // A server folder: carried whole.
                {
                    $items[] = array('path' => $child, 'kind' => 'folder'); // Remember it.
                }
                else // An ordinary folder.
                {
                    $stack[] = $child; // Look inside it later.
                }

                continue; // Next entry.
            }

            if (!is_file($full)) // Neither a file nor a folder.
            {
                $skipped[] = $child; // Left alone, and reported.
                continue; // Next entry.
            }

            if (g2ml_updateIsCarriedPath($child)) // A server file.
            {
                $items[] = array('path' => $child, 'kind' => 'file'); // Remember it.
            }
        }
    }

    usort($items, function (array $first, array $second): int // A fixed order.
    {
        return strcmp($first['path'], $second['path']); // By path.
    });

    return g2ml_updateResult(true, '', 'Found ' . count($items) . ' server items to carry over.', array('items' => $items, 'skipped' => $skipped)); // Passed.
}

/**
 * The size limits on the server files carried into a new copy. A caller may
 * lower them (the tests do, so they need no huge files); unknown names and
 * values that are not whole numbers of bytes are ignored.
 *
 * @param  array $changes  Any of 'log', 'file' and 'total' => bytes.
 * @return array{log: int, file: int, total: int}
 */
function g2ml_updateCarryLimits(array $changes = array()): array
{
    $limits = array( // The usual limits.
        'log'   => G2ML_UPDATE_CARRY_LOG_BYTES, // A bigger log file is left behind.
        'file'  => G2ML_UPDATE_CARRY_FILE_BYTES, // A bigger file of any other kind refuses the job.
        'total' => G2ML_UPDATE_CARRY_TOTAL_BYTES, // All of them together.
    ); // The limits.

    foreach ($changes as $name => $value) // Each change asked for.
    {
        if (isset($limits[$name]) && is_int($value) && $value >= 0) // A known limit, as a whole number of bytes.
        {
            $limits[$name] = $value; // Used instead.
        }
    }

    return $limits; // The limits.
}

/**
 * Whether a carried file is a log the site or PHP writes (error_log, or a name
 * ending ".log"). A big log is not worth copying: the old copy keeps it.
 *
 * @param  string $relative
 * @return bool
 */
function g2ml_updateIsLogPath(string $relative): bool
{
    $name = strtolower(basename($relative)); // The file's own name.

    if ($name === 'error_log' || str_ends_with($name, '.log')) // A log.
    {
        return true; // Yes.
    }

    return false; // No.
}

/**
 * Whether a file found among the server files is a PHP script, or a file of
 * rules that changes how the web server or PHP treat files (.htaccess or
 * .user.ini), inside a public web root (a "public_html" folder). The release
 * never holds such a file among the server files (the protected list keeps
 * every protected name out of a release), so one there was put on the server
 * by someone else, and copying it would let it run, or keep changing how other
 * files run, from the new copy. It is never carried; it is reported by name
 * instead, and the old copy (kept by the switch, U7) still has it.
 *
 * The web roots' own .htaccess and .user.ini files are not server files: the
 * repository owns them and the release brings them. Only one inside a server
 * folder (for example public_html/.well-known/) is refused here. Decided in U7
 * (#384): such a file could make an uploaded or planted file run as PHP, and
 * nothing the site writes there needs one.
 *
 * @param  string $relative
 * @return bool
 */
function g2ml_updateIsRefusedCarryPath(string $relative): bool
{
    $parts = explode('/', strtolower($relative)); // Each part, in small letters.

    if (!in_array('public_html', array_slice($parts, 0, -1), true)) // Not inside a public web root.
    {
        return false; // Carried as usual.
    }

    $name = end($parts); // The file's own name.

    // Apache reads .htaccess in every folder it serves, and PHP reads .user.ini
    // in every folder it runs a script from.
    // 📖 https://httpd.apache.org/docs/2.4/howto/htaccess.html
    // 📖 https://www.php.net/manual/en/configuration.file.per-user.php
    if ($name === '.htaccess' || $name === '.user.ini') // A file of rules.
    {
        return true; // Refused.
    }

    // Every name the web server may run as PHP.
    // 📖 https://www.php.net/manual/en/install.unix.apache2.php
    return (preg_match('/\.(php[0-9]*|phtml|pht|phar)$/D', $name) === 1); // A PHP script.
}

/**
 * Work out, without copying anything, which server files would be carried
 * into a new copy and how many bytes they take. Used for the disk estimate
 * before the download, and again by g2ml_updateCarryProtected() itself.
 *
 * - A PHP script inside a public web root is never carried (data['refusedPhp']).
 * - A log bigger than the log limit is not carried (data['notCarried']); the
 *   old copy keeps it.
 * - Any other file bigger than the file limit, or all of them together bigger
 *   than the total limit, refuses the job, because something is wrong.
 * - A link anywhere refuses the job (as g2ml_updateFindCarriedItems() does).
 *
 * @param  string $liveRoot      The live copy's top folder.
 * @param  array  $limitChanges  See g2ml_updateCarryLimits().
 * @return array  A result. When ok, data has 'folders' (['path', 'mode'], each
 *                after its parent), 'files' (['path', 'size', 'log']), 'bytes',
 *                'refusedPhp', 'notCarried', 'skipped' and 'items'.
 */
function g2ml_updatePlanCarry(string $liveRoot, array $limitChanges = array()): array
{
    $limits = g2ml_updateCarryLimits($limitChanges); // The size limits.
    $found  = g2ml_updateFindCarriedItems($liveRoot); // What the protected list matches.

    if (!$found['ok']) // Refused.
    {
        return $found; // With the reason.
    }

    $folders    = array(); // Folders to make.
    $files      = array(); // Files to copy.
    $bytes      = 0; // Their total size.
    $refusedPhp = array(); // PHP scripts in a web root, never carried.
    $notCarried = array(); // Big logs, left behind.
    $skipped    = $found['data']['skipped']; // Odd entries left alone.
    $visited    = 0; // Entries looked at inside carried folders.
    $work       = array(); // Paths still to look at: ['path', 'kind'].

    foreach ($found['data']['items'] as $item) // Each item, in path order.
    {
        $work[] = $item; // To look at.
    }

    while (count($work) > 0) // Until everything is looked at.
    {
        $one  = array_shift($work); // The next path (first in, first out, so a folder comes before what is in it).
        $full = $liveRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $one['path']); // On the live site.

        if (is_link($full)) // A link (also checked when found; it may have appeared since).
        {
            return g2ml_updateRefusal('carry-link', 'On the live site, "' . $one['path'] . '" is a link. A person should look at it before anything is replaced.'); // Refused.
        }

        if ($one['kind'] === 'folder') // A folder: make it, and look inside.
        {
            $perms = @fileperms($full); // Its permissions.
            $mode  = 0755; // Unless known.

            if ($perms !== false) // Known.
            {
                $mode = $perms & 0777; // The same.
            }

            $folders[] = array('path' => $one['path'], 'mode' => $mode); // To make.
            $names     = @scandir($full); // What is in it.

            if ($names === false) // Cannot be read.
            {
                return g2ml_updateRefusal('carry-unreadable', 'On the live site, "' . $one['path'] . '" cannot be read.'); // Refused.
            }

            foreach ($names as $name) // Each entry.
            {
                if ($name === '.' || $name === '..') // The folder and its parent.
                {
                    continue; // Skipped.
                }

                $visited++; // Count it.

                if ($visited > G2ML_UPDATE_MAX_WALK_ENTRIES) // Far more than a server folder holds.
                {
                    return g2ml_updateRefusal('carry-too-many', 'The server folders on the live site hold more entries than expected.'); // Refused.
                }

                $child     = $one['path'] . '/' . $name; // Its relative path.
                $childFull = $full . DIRECTORY_SEPARATOR . $name; // Its real path.

                if (is_link($childFull)) // A link inside a server folder.
                {
                    return g2ml_updateRefusal('carry-link', 'On the live site, "' . $child . '" is a link. A person should look at it before anything is replaced.'); // Refused.
                }

                if (is_dir($childFull)) // A folder inside.
                {
                    $work[] = array('path' => $child, 'kind' => 'folder'); // Looked at later.
                }
                elseif (is_file($childFull)) // A file inside.
                {
                    $work[] = array('path' => $child, 'kind' => 'file'); // Looked at later.
                }
                else // Neither (a socket, for example).
                {
                    $skipped[] = $child; // Left alone, and reported.
                }
            }

            continue; // Next path.
        }

        if (g2ml_updateIsRefusedCarryPath($one['path'])) // A PHP script in a public web root.
        {
            $refusedPhp[] = $one['path']; // Never carried; reported by name.
            continue; // Next path.
        }

        clearstatcache(true, $full); // A fresh size.
        $size = @filesize($full); // Its size.

        if ($size === false) // Cannot be read.
        {
            return g2ml_updateRefusal('carry-unreadable', 'On the live site, the size of "' . $one['path'] . '" cannot be read.'); // Refused.
        }

        $isLog = g2ml_updateIsLogPath($one['path']); // A log file?

        if ($isLog && $size > $limits['log']) // A big log.
        {
            $notCarried[] = $one['path']; // Left behind (the old copy keeps it), and reported.
            continue; // Next path.
        }

        if ($size > $limits['file']) // Far bigger than any server file should be.
        {
            return g2ml_updateRefusal('carry-too-large', 'On the live site, "' . $one['path'] . '" is ' . $size . ' bytes; a server file inside the release folders may be at most ' . $limits['file'] . ' bytes. A person should look at it.'); // Refused.
        }

        $bytes += $size; // Added up.

        if ($bytes > $limits['total']) // Too much in all.
        {
            return g2ml_updateRefusal('carry-too-large', 'The server files inside the release folders add up to more than ' . $limits['total'] . ' bytes. A person should look at them.'); // Refused.
        }

        $files[] = array('path' => $one['path'], 'size' => $size, 'log' => $isLog); // To copy.
    }

    return g2ml_updateResult(true, '', 'Planned ' . count($files) . ' server files (' . $bytes . ' bytes) to carry over.', array( // Passed.
        'folders'    => $folders, // Folders to make.
        'files'      => $files, // Files to copy.
        'bytes'      => $bytes, // Their total size.
        'refusedPhp' => $refusedPhp, // PHP scripts never carried.
        'notCarried' => $notCarried, // Big logs left behind.
        'skipped'    => $skipped, // Odd entries.
        'items'      => $found['data']['items'], // What the protected list matched.
    )); // The plan.
}

/**
 * Copy one file from the live site into the new copy, keeping its
 * permissions and time. The live file is only read.
 *
 * @param  string $from      The live file (not a link).
 * @param  string $to        The new name (must not exist).
 * @param  int    $maxBytes  The most it may hold (it may have grown since it was measured).
 * @return array{ok: bool, bytes: int, sha256: string, error: string}
 */
function g2ml_updateCarryFile(string $from, string $to, int $maxBytes): array
{
    $source = @fopen($from, 'rb'); // Read only.

    if ($source === false) // Cannot be read.
    {
        return array('ok' => false, 'bytes' => 0, 'sha256' => '', 'error' => 'cannot-read'); // Failed.
    }

    $copied = g2ml_updateCopyStreamToNewFile($source, $to, $maxBytes); // A new file, never over an old one.
    fclose($source); // Done with it.

    if ($copied['ok']) // Copied.
    {
        $perms = @fileperms($from); // The live file's permissions.

        if ($perms !== false) // Known.
        {
            @chmod($to, $perms & 0777); // The same, so a private file stays private.
        }

        $time = @filemtime($from); // When the live file last changed.

        if ($time !== false) // Known.
        {
            @touch($to, $time); // The same.
        }
    }

    return $copied; // The result.
}

/**
 * Copy the server files found inside the release's folders on the live site
 * into the same places in the new copy, following g2ml_updatePlanCarry(). The
 * live site is only read. An item that would land on something already in the
 * new copy refuses the job: nothing is ever overwritten.
 *
 * @param  string $liveRoot      The live copy's top folder.
 * @param  string $stagingRoot   The new copy (made by g2ml_updateUnpackArchive()).
 * @param  array  $limitChanges  See g2ml_updateCarryLimits().
 * @return array  A result. When ok, data['carried'] lists every file copied as
 *                ['path', 'size', 'sha256'], and data has 'refusedPhp',
 *                'notCarried', 'skipped' and 'items' from the plan.
 */
function g2ml_updateCarryProtected(string $liveRoot, string $stagingRoot, array $limitChanges = array()): array
{
    if (g2ml_updateProtectedLists() === null) // No list to go by.
    {
        return g2ml_updateRefusal('protected-list', 'The protected list (protected_paths.txt) cannot be read.'); // Refused.
    }

    $plan = g2ml_updatePlanCarry($liveRoot, $limitChanges); // What to carry.

    if (!$plan['ok']) // Refused.
    {
        return $plan; // With the reason.
    }

    $limits  = g2ml_updateCarryLimits($limitChanges); // The size limits.
    $carried = array(); // Every file copied.
    $total   = 0; // Bytes copied.

    // The folders first, each made private until everything is in it.
    foreach ($plan['data']['folders'] as $folder) // Each folder, parents first.
    {
        $from = $liveRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $folder['path']); // On the live site.
        $to   = $stagingRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $folder['path']); // In the new copy.

        if (!g2ml_updateMakeFolderChain($stagingRoot, dirname($folder['path']), 0755)) // The folders it sits in.
        {
            return g2ml_updateRefusal('carry-folder', 'A folder for "' . $folder['path'] . '" could not be made safely in the new copy.'); // Refused.
        }

        if (file_exists($to) || is_link($to)) // Something is already there.
        {
            return g2ml_updateRefusal('carry-collision', '"' . $folder['path'] . '" from the live site would land on something already in the new copy. Nothing is overwritten.'); // Refused.
        }

        if (is_link($from)) // A link appeared meanwhile.
        {
            return g2ml_updateRefusal('carry-link', 'On the live site, "' . $folder['path'] . '" is a link.'); // Refused.
        }

        if (!@mkdir($to, 0700)) // Made private first.
        {
            return g2ml_updateRefusal('carry-folder', 'The folder "' . $folder['path'] . '" could not be made in the new copy.'); // Refused.
        }
    }

    foreach ($plan['data']['files'] as $file) // Each file.
    {
        $from = $liveRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $file['path']); // On the live site.
        $to   = $stagingRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $file['path']); // In the new copy.

        if (!g2ml_updateMakeFolderChain($stagingRoot, dirname($file['path']), 0755)) // The folders it sits in.
        {
            return g2ml_updateRefusal('carry-folder', 'A folder for "' . $file['path'] . '" could not be made safely in the new copy.'); // Refused.
        }

        if (file_exists($to) || is_link($to)) // Something is already there.
        {
            return g2ml_updateRefusal('carry-collision', '"' . $file['path'] . '" from the live site would land on something already in the new copy. Nothing is overwritten.'); // Refused.
        }

        if (is_link($from)) // A link appeared meanwhile.
        {
            return g2ml_updateRefusal('carry-link', 'On the live site, "' . $file['path'] . '" is a link.'); // Refused.
        }

        $most = $limits['file']; // The most this file may hold.

        if ($file['log']) // A log.
        {
            $most = $limits['log']; // Its own limit.
        }

        $copied = g2ml_updateCarryFile($from, $to, $most); // Copy the file.

        if (!$copied['ok'] && $copied['error'] === 'too-large') // It grew past its limit since it was measured.
        {
            return g2ml_updateRefusal('carry-too-large', '"' . $file['path'] . '" grew past ' . $most . ' bytes while it was being copied.'); // Refused.
        }

        if (!$copied['ok']) // Failed.
        {
            return g2ml_updateRefusal('carry-file', '"' . $file['path'] . '" could not be copied from the live site (' . $copied['error'] . ').'); // Refused.
        }

        $total += $copied['bytes']; // Added up.

        if ($total > $limits['total']) // The files grew past the total since they were measured.
        {
            return g2ml_updateRefusal('carry-too-large', 'The server files grew past ' . $limits['total'] . ' bytes while they were being copied.'); // Refused.
        }

        $carried[] = array('path' => $file['path'], 'size' => $copied['bytes'], 'sha256' => $copied['sha256']); // Remember it.
    }

    // Each folder gets its own permissions last, deepest first, so a folder
    // that is read-only on the live site never stops its own files being copied.
    foreach (array_reverse($plan['data']['folders']) as $folder) // Each folder, children first.
    {
        @chmod($stagingRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $folder['path']), $folder['mode']); // The same as on the live site.
    }

    return g2ml_updateResult(true, '', 'Carried ' . count($carried) . ' server files over from the live site.', array( // Passed.
        'carried'    => $carried, // Every file copied.
        'refusedPhp' => $plan['data']['refusedPhp'], // PHP scripts never carried.
        'notCarried' => $plan['data']['notCarried'], // Big logs left behind.
        'items'      => $plan['data']['items'], // What the protected list matched.
        'skipped'    => $plan['data']['skipped'], // Odd entries.
    )); // The answer.
}

// ============================================================================
// 🔐 The hidden pass for a test copy (the PHP version of scripts/test-copy-pass.sh)
// ============================================================================

/**
 * The cookie that carries a test copy's hidden pass.
 *
 * @param  string $channel  'alpha', 'beta' or 'rc'.
 * @return string  '' for any other copy.
 */
function g2ml_updatePassCookie(string $channel): string
{
    switch ($channel) // Which copy.
    {
        case 'alpha': // The alpha test copy.
            return 'G2ML_TEST_PASS_ALPHA'; // Its cookie.

        case 'beta': // The beta test copy.
            return 'G2ML_TEST_PASS_BETA'; // Its cookie.

        case 'rc': // The release-candidate test copy.
            return 'G2ML_TEST_PASS_RC'; // Its cookie.

        default: // live, unknown or anything else.
            return ''; // None.
    }
}

/**
 * The lines that take the marker's place: exactly what the awk program in
 * scripts/test-copy-pass.sh prints. A unit test runs both and compares.
 *
 * @param  string $cookie
 * @param  string $code    64 lower-case hexadecimal characters.
 * @return array<int, string>
 */
function g2ml_updatePassRuleLines(string $cookie, string $code): array
{
    return array( // The rule, one line at a time.
        '# G2ML-TEST-PASS-RULE written for this test copy by scripts/test-copy-pass.sh (#357)', // Says where it came from.
        'RewriteCond %{REQUEST_URI} !^/\.well-known/', // .well-known stays open.
        'RewriteCond %{REQUEST_FILENAME} -f', // Only real files.
        'RewriteCond %{REQUEST_FILENAME} !\.php$', // PHP files are left to PHP.
        'RewriteCond %{HTTP_COOKIE} !(^|;\s*)' . $cookie . '=' . $code . '(;|$)', // Without the right cookie...
        'RewriteRule ^ - [F]', // ...refused.
    ); // The rule.
}

/**
 * Put the rule in place of the marker line, the way awk reads and prints
 * lines: each line ends with one line break, and a last line without one gets
 * one. A line counts as the marker only when it is exactly the marker (a
 * Windows line ending makes it a different line, as it does for grep -x).
 *
 * @param  string $text    The .htaccess file.
 * @param  string $cookie
 * @param  string $code
 * @return string|null  The new text, or null when the marker is not there
 *                      exactly once.
 */
function g2ml_updateApplyPassRule(string $text, string $cookie, string $code): ?string
{
    $lines = explode("\n", $text); // One line each.

    if (end($lines) === '') // The text ended with a line break.
    {
        array_pop($lines); // That is not another line.
    }

    $count = 0; // Marker lines found.
    $out   = ''; // The new text.

    foreach ($lines as $line) // Each line.
    {
        if ($line === G2ML_UPDATE_PASS_MARKER) // The marker.
        {
            $count++; // Count it.
            $out .= implode("\n", g2ml_updatePassRuleLines($cookie, $code)) . "\n"; // The rule instead.
            continue; // Next line.
        }

        $out .= $line . "\n"; // Any other line, as it was.
    }

    if ($count !== 1) // Not exactly once.
    {
        return null; // Refused.
    }

    return $out; // The new text.
}

/**
 * Write the hidden-pass rule for a test copy: the PHP version of
 * scripts/test-copy-pass.sh (#357, D-087). For the live copy it does nothing.
 *
 * It differs from the shell script in one way on purpose: the pass file must
 * not exist yet, so nothing is ever written through a link.
 *
 * @param  string $channel    'live', 'alpha', 'beta' or 'rc'.
 * @param  string $webFolder  The copy to change (a new copy, never the live site).
 * @param  string $passFile   Where to write the code (must not exist).
 * @param  string $code       For tests: the code to use; '' makes a new random one.
 * @return array  A result. data['written'] says whether anything was written,
 *                data['code'] holds the code (for the self-test only; never shown).
 */
function g2ml_updateWriteTestCopyPass(string $channel, string $webFolder, string $passFile, string $code = ''): array
{
    if ($channel === 'live') // The live copy is never gated.
    {
        return g2ml_updateResult(true, '', 'The live copy gets no hidden-pass rule.', array('written' => false, 'code' => '')); // Nothing done.
    }

    $cookie = g2ml_updatePassCookie($channel); // The cookie for this copy.

    if ($cookie === '') // Not a known copy.
    {
        return g2ml_updateRefusal('pass-channel', 'Unknown copy "' . $channel . '". Only live, alpha, beta and rc are known.'); // Refused.
    }

    if (!is_dir($webFolder) || is_link($webFolder)) // No folder.
    {
        return g2ml_updateRefusal('pass-folder', 'The folder to protect is not there.'); // Refused.
    }

    if ($code === '') // Make a new one.
    {
        $code = bin2hex(random_bytes(32)); // 32 random bytes as 64 hexadecimal characters.
    }

    if (preg_match('/^[0-9a-f]{64}$/D', $code) !== 1) // Not the expected form.
    {
        return g2ml_updateRefusal('pass-code', 'The random code is not 64 lower-case hexadecimal characters.'); // Refused.
    }

    $expected = 'RewriteCond %{HTTP_COOKIE} !(^|;\s*)' . $cookie . '=' . $code . '(;|$)'; // The line that proves the rule is there.

    foreach (g2ml_updatePassRoots() as $root) // Each web root.
    {
        $file = $webFolder . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $root) . DIRECTORY_SEPARATOR . '.htaccess'; // Its .htaccess.

        if (!is_file($file) || is_link($file)) // Missing (or a link).
        {
            return g2ml_updateRefusal('pass-htaccess', $root . '/.htaccess is missing, so this test copy cannot be protected.'); // Refused.
        }

        $new = g2ml_updateApplyPassRule((string) file_get_contents($file), $cookie, $code); // The rule in place of the marker.

        if ($new === null) // No marker, or more than one.
        {
            return g2ml_updateRefusal('pass-marker', $root . '/.htaccess must hold the line "' . G2ML_UPDATE_PASS_MARKER . '" exactly once.'); // Refused.
        }

        if (!g2ml_updateWriteSmallFile($file, $new, 0644)) // Written in one step.
        {
            return g2ml_updateRefusal('pass-write', 'The hidden-pass rule could not be written to ' . $root . '/.htaccess.'); // Refused.
        }

        $lines = explode("\n", (string) file_get_contents($file)); // Read back.

        if (!in_array($expected, $lines, true) || in_array(G2ML_UPDATE_PASS_MARKER, $lines, true)) // The rule is missing, or the marker is still there.
        {
            return g2ml_updateRefusal('pass-write', 'The hidden-pass rule was not written to ' . $root . '/.htaccess.'); // Refused.
        }
    }

    if (file_exists($passFile) || is_link($passFile)) // Never write through a link or over an old code.
    {
        return g2ml_updateRefusal('pass-file', 'The hidden-pass file already exists in the new copy.'); // Refused.
    }

    if (!g2ml_updateWriteSmallFile($passFile, $code . "\n", 0644)) // The code, as printf '%s\n' writes it.
    {
        return g2ml_updateRefusal('pass-file', 'The hidden-pass code could not be written.'); // Refused.
    }

    if ((string) file_get_contents($passFile) !== $code . "\n") // Read back.
    {
        return g2ml_updateRefusal('pass-file', 'The hidden-pass code could not be written.'); // Refused.
    }

    return g2ml_updateResult(true, '', 'The hidden-pass rule was written for the ' . $channel . ' copy.', array('written' => true, 'code' => $code)); // Passed.
}

// ============================================================================
// 🧪 The self-test of the new copy
// ============================================================================

/**
 * Check that a PHP file reads as PHP, without running it. The running PHP's
 * own reader does it (token_get_all with TOKEN_PARSE), so no command line is
 * needed (D-103).
 *
 * @param  string $path
 * @return string  '' when it reads, otherwise the problem in a few words.
 */
function g2ml_updateSyntaxProblem(string $path): string
{
    $code = @file_get_contents($path); // The file.

    if ($code === false) // Cannot be read.
    {
        return 'cannot be read'; // The problem.
    }

    try
    {
        // TOKEN_PARSE makes PHP read the whole file as it would before running
        // it, and throw a ParseError at the first mistake. Nothing is run.
        // 📖 https://www.php.net/manual/en/function.token-get-all.php
        token_get_all($code, TOKEN_PARSE); // Read it.
    }
    catch (ParseError $error) // A mistake in the PHP.
    {
        return 'line ' . $error->getLine() . ': ' . substr($error->getMessage(), 0, 120); // Where and what.
    }
    catch (Throwable $error) // Anything else.
    {
        return 'could not be read as PHP'; // The problem.
    }

    return ''; // Fine.
}

/**
 * Test the new copy before anything else may use it.
 *
 * Checked: every listed file is there with its signed size and fingerprint
 * (the four .htaccess files of a test copy instead must carry the hidden-pass
 * rule); every PHP file reads as PHP; the required files are there;
 * version.php says the signed version and build; the step list matches its
 * signed fingerprint and loads; every file carried from the live site is
 * there unchanged; for a test copy the pass file matches the rule; and the
 * folder holds nothing else and no link.
 *
 * @param  string $stagingRoot  The new copy.
 * @param  array  $manifest     The checked manifest.
 * @param  array  $carried      From g2ml_updateCarryProtected(): data['carried'].
 * @param  string $passCode     The hidden-pass code ('' for the live copy).
 * @param  string $channel      The copy: 'live', 'alpha', 'beta' or 'rc'.
 * @return array  A result. data['problems'] lists what is wrong; data['phpFiles']
 *                counts the PHP files read.
 */
function g2ml_updateSelfTestStaged(string $stagingRoot, array $manifest, array $carried, string $passCode, string $channel): array
{
    $problems = array(); // What is wrong.
    $phpFiles = 0; // PHP files read.
    $allowed  = array(); // Every path the folder may hold => true.
    $htaccess = array(); // The .htaccess files that carry the rule on a test copy.
    $cookie   = g2ml_updatePassCookie($channel); // '' on the live copy.

    if ($channel !== 'live' && ($cookie === '' || preg_match('/^[0-9a-f]{64}$/D', $passCode) !== 1)) // A test copy without its code.
    {
        $problems[] = 'The hidden-pass code for the ' . $channel . ' copy is missing.'; // Noted.
    }

    if ($cookie !== '') // A test copy.
    {
        foreach (g2ml_updatePassRoots() as $root) // Each web root.
        {
            $htaccess[$root . '/.htaccess'] = true; // Its .htaccess carries the rule.
        }
    }

    foreach ($manifest['files'] as $file) // Each listed file.
    {
        $path = $stagingRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $file['path']); // On disk.
        $allowed[$file['path']] = true; // It belongs here.

        if (!is_file($path) || is_link($path)) // Missing, or a link.
        {
            $problems[] = $file['path'] . ' is missing.'; // Noted.
            continue; // Next.
        }

        if (isset($htaccess[$file['path']])) // A .htaccess changed on purpose.
        {
            $lines = explode("\n", (string) file_get_contents($path)); // Its lines.

            if (!in_array('RewriteCond %{HTTP_COOKIE} !(^|;\s*)' . $cookie . '=' . $passCode . '(;|$)', $lines, true) || in_array(G2ML_UPDATE_PASS_MARKER, $lines, true)) // The rule is missing or the marker remains.
            {
                $problems[] = $file['path'] . ' does not carry the hidden-pass rule.'; // Noted.
            }

            continue; // Its fingerprint changed on purpose.
        }

        clearstatcache(true, $path); // Fresh size.

        if ((int) filesize($path) !== $file['size'] || !hash_equals($file['sha256'], (string) hash_file('sha256', $path))) // Changed since unpacking.
        {
            $problems[] = $file['path'] . ' does not match its signed size and fingerprint.'; // Noted.
            continue; // Next.
        }

        if (str_ends_with(strtolower($file['path']), '.php')) // A PHP file.
        {
            $phpFiles++; // Count it.
            $syntax = g2ml_updateSyntaxProblem($path); // Does it read as PHP?

            if ($syntax !== '') // No.
            {
                $problems[] = $file['path'] . ' is not valid PHP (' . $syntax . ').'; // Noted.
            }
        }

        if (count($problems) >= G2ML_UPDATE_MAX_PROBLEMS) // Enough to know it is broken.
        {
            break; // Stop looking.
        }
    }

    foreach (g2ml_updateRequiredFiles() as $required) // Each required file.
    {
        if (!isset($allowed[$required])) // Not in the release.
        {
            $problems[] = 'The release lacks ' . $required . ', which every release needs.'; // Noted.
        }
    }

    $version = g2ml_updateCheckStagedVersion($stagingRoot, $manifest); // version.php against the signed values.

    if (!$version['ok']) // Wrong.
    {
        $problems[] = $version['message']; // Noted.
    }

    $stepsPath = $stagingRoot . DIRECTORY_SEPARATOR . '_sql' . DIRECTORY_SEPARATOR . 'steps.json'; // The step list.

    if (is_file($stepsPath) && !is_link($stepsPath)) // There (its absence is reported above).
    {
        if (!hash_equals($manifest['stepsSha256'], (string) hash_file('sha256', $stepsPath))) // Not what the manifest signed.
        {
            $problems[] = '_sql/steps.json does not match the signed stepsSha256.'; // Noted.
        }

        // The running code's reader checks the new list (the list's own rules
        // must stay readable by the version before it).
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'setup' . DIRECTORY_SEPARATOR . 'steps_manifest.php'; // g2ml_stepsLoad().
        $steps = g2ml_stepsLoad($stepsPath, $stagingRoot . DIRECTORY_SEPARATOR . '_sql'); // Read and check it.

        if (!$steps['ok']) // It does not load.
        {
            $first = ''; // The first problem, if named.

            if (isset($steps['errors'][0])) // Named.
            {
                $first = ' (' . substr((string) $steps['errors'][0], 0, 150) . ')'; // Short.
            }

            $problems[] = 'The list of database steps does not load' . $first . '.'; // Noted.
        }
    }

    foreach ($carried as $item) // Each file carried from the live site.
    {
        $path = $stagingRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $item['path']); // In the new copy.
        $allowed[$item['path']] = true; // It belongs here.

        if (!is_file($path) || is_link($path) || (int) filesize($path) !== $item['size'] || !hash_equals($item['sha256'], (string) hash_file('sha256', $path))) // Missing or changed.
        {
            $problems[] = 'The server file ' . $item['path'] . ' is missing from the new copy or changed.'; // Noted.
        }
    }

    $allowed['release-manifest.json']     = true; // The signed manifest, kept for U7.
    $allowed['release-manifest.json.sig'] = true; // Its signature.

    if ($cookie !== '') // A test copy.
    {
        $allowed['.g2ml-static-pass'] = true; // The new code.
        $passPath = $stagingRoot . DIRECTORY_SEPARATOR . '.g2ml-static-pass'; // Where it is.

        if (!is_file($passPath) || is_link($passPath) || (string) file_get_contents($passPath) !== $passCode . "\n") // Missing or another code.
        {
            $problems[] = 'The new copy\'s .g2ml-static-pass does not hold the code in its .htaccess files.'; // Noted.
        }
    }

    // Nothing else may be in the folder, and nothing in it may be a link.
    $stack = array(''); // Folders to look in (relative).

    while (count($stack) > 0 && count($problems) < G2ML_UPDATE_MAX_PROBLEMS) // Until done, or enough is wrong.
    {
        $relative = array_pop($stack); // The next folder.
        $folder   = $stagingRoot; // Its real path.

        if ($relative !== '') // Below the top.
        {
            $folder .= DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative); // Add it.
        }

        $names = @scandir($folder); // What is in it.

        if ($names === false) // Cannot be read.
        {
            $problems[] = 'The folder ' . $relative . ' of the new copy cannot be read.'; // Noted.
            continue; // Next.
        }

        foreach ($names as $name) // Each entry.
        {
            if ($name === '.' || $name === '..') // The folder and its parent.
            {
                continue; // Skipped.
            }

            $child = ltrim($relative . '/' . $name, '/'); // Its relative path.
            $full  = $folder . DIRECTORY_SEPARATOR . $name; // Its real path.

            if (is_link($full)) // A link.
            {
                $problems[] = $child . ' in the new copy is a link.'; // Noted.
            }
            elseif (is_dir($full)) // A folder.
            {
                $stack[] = $child; // Look inside.
            }
            elseif (!isset($allowed[$child])) // A file nobody put there on purpose.
            {
                $problems[] = $child . ' is in the new copy but is neither in the release nor a server file.'; // Noted.
            }
        }
    }

    if (count($problems) > 0) // Something is wrong.
    {
        $result = g2ml_updateRefusal('self-test', 'The new copy failed its self-test: ' . $problems[0] . ' (' . count($problems) . ' problem(s) in all).'); // Refused.
        $result['data'] = array('problems' => $problems, 'phpFiles' => $phpFiles); // Every problem.

        return $result; // Refused.
    }

    return g2ml_updateResult(true, '', 'The new copy passed its self-test (' . $phpFiles . ' PHP files read).', array('problems' => array(), 'phpFiles' => $phpFiles)); // Passed.
}

// ============================================================================
// 🧭 The whole job, in a safe order
// ============================================================================

/**
 * Download, check, unpack, carry over, protect and test the offered release,
 * leaving a ready copy in a new folder. The live site is never changed; the
 * database is never touched; nothing is switched or installed.
 *
 * One call does at most one archive request. When the download is not
 * finished, the answer is 'download-incomplete' with data['resumable'] = true:
 * call again (from another request) to carry on.
 *
 * @param  array    $offer        A "found" answer from update_sources.php (g2ml_updateLastAnswer()).
 * @param  string   $copyRoot     The copy's top folder (the live site, read only, apart from its _upgrade/ folder).
 * @param  array    $context      Facts about this copy (g2ml_updateContextForThisCopy()).
 * @param  callable $fetcher      (string $url, int $maxBytes): array — the manifest and signature.
 * @param  callable $fileFetcher  (string $url, string $path, int $offset, int $maxBytes): array — the archive.
 * @return array  A result. When ok, data has 'staging' (the finished folder),
 *                'version', 'build', 'commit', 'carried', 'refusedPhp' (PHP
 *                scripts in a public web root, never copied), 'notCarried'
 *                (big logs left behind), 'skipped', 'phpFiles' and 'reused'
 *                (true when an earlier ready copy was used again).
 */
function g2ml_updateStageRelease(array $offer, string $copyRoot, array $context, callable $fetcher, callable $fileFetcher): array
{
    $result = g2ml_updateStageReleaseSteps($offer, $copyRoot, $context, $fetcher, $fileFetcher); // The work.

    if (!$result['ok'] && $result['reason'] !== 'download-incomplete') // Refused (an unfinished download is not a refusal).
    {
        $what = 'staging'; // How the release is named in the log.

        if (isset($offer['version'], $offer['build']) && is_string($offer['version']) && g2ml_versionIsValid($offer['version']) && g2ml_buildIsValid($offer['build'])) // Named properly.
        {
            $what = 'staging release ' . $offer['version'] . ' build ' . $offer['build']; // With its version.
        }

        g2ml_updateLogRefusal($what, $result); // One line in the server's log.
    }

    if ($result['ok'] && count($result['data']['refusedPhp']) > 0) // PHP scripts in a web root were left behind.
    {
        // json_encode() escapes line breaks and other control characters, so
        // an odd file name cannot add a false line to the log.
        g2ml_serverLog('Go2My.Link update: PHP files or rule files (.htaccess, .user.ini) among the server files in a public web folder were NOT copied into the new copy (a person should look at them on the live site): ' . (string) json_encode($result['data']['refusedPhp'], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)); // One line in the server's log.
    }

    return $result; // The answer.
}

/**
 * The steps of g2ml_updateStageRelease(), under its lock.
 *
 * @param  array    $offer
 * @param  string   $copyRoot
 * @param  array    $context
 * @param  callable $fetcher
 * @param  callable $fileFetcher
 * @return array
 */
function g2ml_updateStageReleaseSteps(array $offer, string $copyRoot, array $context, callable $fetcher, callable $fileFetcher): array
{
    if (!class_exists('ZipArchive')) // No zip support.
    {
        return g2ml_updateRefusal('zip-missing', 'This server\'s PHP has no zip extension, so a release cannot be unpacked. The GitHub upload still works.'); // Refused.
    }

    if (g2ml_updateProtectedLists() === null) // No list to protect the server's files by.
    {
        return g2ml_updateRefusal('protected-list', 'The protected list (protected_paths.txt) cannot be read, so nothing is staged.'); // Refused.
    }

    if (!g2ml_updateContextIsValid($context)) // Incomplete facts.
    {
        return g2ml_updateRefusal('context-invalid', 'The facts about this copy are incomplete, so nothing can be checked.'); // Refused.
    }

    if (!is_dir($copyRoot) || is_link($copyRoot)) // Not a real folder.
    {
        return g2ml_updateRefusal('copy-root', 'The copy\'s folder is missing or is a link.'); // Refused.
    }

    $paths = g2ml_updateWorkPaths($copyRoot); // The work folder's places.

    foreach (array('root' => G2ML_UPDATE_WORK_FOLDER, 'staging' => G2ML_UPDATE_WORK_FOLDER . '/staging', 'downloads' => G2ML_UPDATE_WORK_FOLDER . '/downloads') as $which => $label) // Each work folder, outermost first.
    {
        if (!g2ml_updateMakePrivateFolder($paths[$which])) // Missing and cannot be made, or a link.
        {
            return g2ml_updateRefusal('work-folder', 'The updater\'s work folder ' . $label . ' is a link or cannot be made.'); // Refused.
        }
    }

    if (is_link($paths['lock'])) // Never open a link.
    {
        return g2ml_updateRefusal('work-folder', 'The updater\'s lock file is a link.'); // Refused.
    }

    $lock = @fopen($paths['lock'], 'cb'); // The lock file.

    if ($lock === false) // Cannot be opened.
    {
        return g2ml_updateRefusal('work-folder', 'The updater\'s lock file cannot be opened.'); // Refused.
    }

    // LOCK_NB: if another request holds it, give up at once rather than wait.
    // 📖 https://www.php.net/manual/en/function.flock.php
    if (!flock($lock, LOCK_EX | LOCK_NB)) // Another request is staging.
    {
        fclose($lock); // Let go.
        return g2ml_updateRefusal('busy', 'Another request is already preparing a release. Try again in a few minutes.'); // Refused.
    }

    try // The lock is let go however the work ends.
    {
        $result = g2ml_updateStageReleaseLocked($offer, $copyRoot, $context, $fetcher, $fileFetcher, $paths); // The work.
    }
    finally
    {
        flock($lock, LOCK_UN); // Let go.
        fclose($lock); // Close it.
    }

    return $result; // The answer.
}

/**
 * The steps that run while the lock is held.
 *
 * @param  array    $offer
 * @param  string   $copyRoot
 * @param  array    $context
 * @param  callable $fetcher
 * @param  callable $fileFetcher
 * @param  array    $paths  From g2ml_updateWorkPaths().
 * @return array
 */
function g2ml_updateStageReleaseLocked(array $offer, string $copyRoot, array $context, callable $fetcher, callable $fileFetcher, array $paths): array
{
    // 0. A swap (U7) left part-way must be put right first: until then the
    //    prepared copy may be half moved, and staged.json may not describe it.
    //    Every page request does that (page_init.php), so this is rare.
    if (g2ml_switchExists(g2ml_switchPaths($copyRoot)['journal'])) // A swap's journal is still there.
    {
        return g2ml_updateRefusal('switch-unfinished', 'An earlier install was left part-way. Load any page of the site (which puts it right), then try again.'); // Refused.
    }

    //    Half-made copies left by an earlier run that stopped part-way (the
    //    lock is held, so none of them is still being made).
    g2ml_updateRemovePartialCopies($paths); // Tidied.

    // 1. The manifest: genuine, the release offered, and allowed on this copy.
    $verified = g2ml_updateFetchVerifiedManifest($offer, $context, $fetcher); // Checked.

    if (!$verified['ok']) // Refused.
    {
        return $verified; // With the reason.
    }

    $manifest = $verified['data']['manifest']; // The checked fields.
    $archive  = $manifest['archive']; // Name, size and fingerprint.
    $url      = g2ml_updateArchiveUrl($verified['data']['manifestUrl'], $archive['name']); // Beside the manifest.
    $part     = $paths['downloads'] . DIRECTORY_SEPARATOR . $archive['name'] . '.part'; // The download file.

    if ($url === '') // Could not be worked out.
    {
        return g2ml_updateRefusal('archive-address', 'The archive\'s address could not be worked out from the manifest\'s.'); // Refused.
    }

    // Unfinished downloads of other releases are of no further use.
    g2ml_updateRemoveStaleDownloads($paths, $archive['name'] . '.part'); // Tidied.

    // 2. A ready copy of this very release, still whole, is used again rather
    //    than made a second time.
    $previous = g2ml_updateReadStagedRecord($paths['record']); // What the last finished run recorded (empty when nothing).
    $reuse    = g2ml_updateReuseStaged($previous, $paths, $manifest, $verified['data']['manifestBytes'], $context['copyChannel']); // Can it be used?
    $broken   = ''; // A recorded copy of this release that failed its self-test again.

    if ($reuse['ok']) // Yes.
    {
        @unlink($part); // Any download of it is not needed.
        return $reuse; // Ready, as before.
    }

    if ($reuse['reason'] === 'reuse-failed') // The recorded copy of this release is no longer whole.
    {
        $broken = (string) $previous['folder']; // Not kept.
    }

    // 3. The server files, measured first, so a problem with them stops the
    //    job before anything is downloaded.
    $plan = g2ml_updatePlanCarry($copyRoot); // What would be carried.

    if (!$plan['ok']) // Refused.
    {
        return $plan; // With the reason.
    }

    // 4. Room on the disk.
    $unpacked = 0; // The size of every release file, unpacked.

    foreach ($manifest['files'] as $file) // Each listed file.
    {
        $unpacked += $file['size']; // Added up (at most 256 MB, checked by U2).
    }

    $free = false; // Unknown unless measured.

    if (function_exists('disk_free_space')) // Some hosts switch it off.
    {
        $free = @disk_free_space($paths['downloads']); // Free bytes.
    }

    $room = g2ml_updateCheckDiskRoom($free, $archive['size'], $unpacked, $plan['data']['bytes']); // Enough?

    if (!$room['ok']) // No.
    {
        return $room; // With the reason.
    }

    // 5. The archive, to disk, carrying on from an earlier request.
    $download = g2ml_updateDownloadArchive($url, $part, $archive['size'], $archive['sha256'], $fileFetcher); // One request at most.

    if (!$download['ok']) // Not finished, or refused.
    {
        return $download; // With the reason.
    }

    // 6. A new folder of its own, with a random part so an old failed attempt
    //    never blocks a new one. It carries the ".partial" ending until it has
    //    passed every check and been recorded.
    $final   = $manifest['version'] . '-build' . $manifest['build'] . '-' . bin2hex(random_bytes(4)); // The finished name.
    $staging = $paths['staging'] . DIRECTORY_SEPARATOR . $final . G2ML_UPDATE_PARTIAL_SUFFIX; // Where it is made.
    $unpack  = g2ml_updateUnpackArchive($part, $manifest, $staging); // Every entry checked first, then one file at a time.

    if (!$unpack['ok']) // Refused (the folder is already removed).
    {
        if ($unpack['reason'] === 'archive-hash' || $unpack['reason'] === 'archive-size') // The download changed on disk.
        {
            @unlink($part); // Fetch it again next time.
        }

        return $unpack; // With the reason.
    }

    // 7 to 10 run on the new folder; any refusal removes it again.
    $finished = g2ml_updateFinishStaging($staging, $manifest, $copyRoot, $context['copyChannel'], $verified['data']); // The rest.

    if (!$finished['ok']) // Refused.
    {
        g2ml_updateRemoveTree($staging); // Leave nothing half-made.
        return $finished; // With the reason.
    }

    // 11. Record it, then give it its finished name.
    $ready = g2ml_updateRecordAndRename($paths, $staging, $final, $previous, $broken, $manifest, $context, $finished['data']); // Recorded and renamed.

    if (!$ready['ok']) // Refused (the folder is already removed and the old record put back).
    {
        return $ready; // With the reason.
    }

    @unlink($part); // The archive is no longer needed: the copy is unpacked and checked.

    // 12. Older finished copies this code made and listed, beyond the newest two.
    g2ml_updateRemoveSupersededCopies($paths, $previous, $ready['data']['kept']); // Tidied.

    $message = 'Release ' . $manifest['version'] . ' build ' . $manifest['build'] . ' is unpacked, checked and ready to be switched to. Nothing on the live site has changed.'; // The answer.
    $message .= g2ml_updateNotCarriedWords($finished['data']['refusedPhp'], $finished['data']['notCarried']); // Anything left behind.

    return g2ml_updateResult(true, '', $message, array( // Passed.
        'staging'    => $paths['staging'] . DIRECTORY_SEPARATOR . $final, // The new copy.
        'version'    => $manifest['version'], // Its version.
        'build'      => $manifest['build'], // Its build.
        'commit'     => $manifest['commit'], // Its commit.
        'carried'    => $finished['data']['carried'], // Server files carried over.
        'refusedPhp' => $finished['data']['refusedPhp'], // PHP scripts in a web root, never carried.
        'notCarried' => $finished['data']['notCarried'], // Big logs left behind.
        'skipped'    => $finished['data']['skipped'], // Odd entries left alone.
        'phpFiles'   => $finished['data']['phpFiles'], // PHP files read.
        'reused'     => false, // Made in this run.
    )); // The answer.
}

/**
 * Plain words about server files that were not carried, for the end of a
 * message. The names themselves are in the result's data and in staged.json.
 *
 * @param  array $refusedPhp
 * @param  array $notCarried
 * @return string  '' when everything was carried.
 */
function g2ml_updateNotCarriedWords(array $refusedPhp, array $notCarried): string
{
    $words = ''; // Nothing to add yet.

    if (count($refusedPhp) > 0) // PHP scripts in a web root.
    {
        $words .= ' ' . count($refusedPhp) . ' PHP file(s) or rule file(s) (.htaccess, .user.ini) found among the server files in a public web folder were NOT copied, because the release does not contain them; a person should look at them on the live site.'; // Said.
    }

    if (count($notCarried) > 0) // Big logs.
    {
        $words .= ' ' . count($notCarried) . ' large log file(s) were not copied; the old copy keeps them.'; // Said.
    }

    return $words; // The words.
}

/**
 * Whether a name is one this code gives a finished copy:
 * <version>-build<N>-<8 hexadecimal characters>.
 *
 * @param  string $name
 * @return bool
 */
function g2ml_updateIsStagedCopyName(string $name): bool
{
    return (preg_match('/^[0-9A-Za-z.\-]{1,64}-build[0-9]{1,9}-[0-9a-f]{8}$/D', $name) === 1); // The shape.
}

/**
 * Remove every half-made copy (a name this code gives, ending ".partial") in
 * the staging folder. Called with the lock held, so none is still being made.
 *
 * @param  array $paths  From g2ml_updateWorkPaths().
 * @return void
 */
function g2ml_updateRemovePartialCopies(array $paths): void
{
    $names = @scandir($paths['staging']); // What is there.

    if ($names === false) // Cannot be read.
    {
        return; // Nothing to do.
    }

    foreach ($names as $name) // Each entry.
    {
        if (!str_ends_with($name, G2ML_UPDATE_PARTIAL_SUFFIX)) // Not half-made.
        {
            continue; // Left alone.
        }

        if (!g2ml_updateIsStagedCopyName(substr($name, 0, 0 - strlen(G2ML_UPDATE_PARTIAL_SUFFIX)))) // Not a name this code gives.
        {
            continue; // Left alone.
        }

        g2ml_updateRemoveTree($paths['staging'] . DIRECTORY_SEPARATOR . $name); // Removed (a link is removed itself, never followed).
    }
}

/**
 * Remove unfinished downloads of other releases from the downloads folder.
 * Only names this code gives (go2mylink-<version>-build<N>.zip.part) are removed.
 *
 * @param  array  $paths  From g2ml_updateWorkPaths().
 * @param  string $keep   The current release's download name.
 * @return void
 */
function g2ml_updateRemoveStaleDownloads(array $paths, string $keep): void
{
    $names = @scandir($paths['downloads']); // What is there.

    if ($names === false) // Cannot be read.
    {
        return; // Nothing to do.
    }

    foreach ($names as $name) // Each entry.
    {
        if ($name === $keep) // The current release's download.
        {
            continue; // Kept, to carry on with.
        }

        if (preg_match('/^' . preg_quote(G2ML_UPDATE_PRODUCT, '/') . '-[0-9A-Za-z.\-]{1,64}-build[0-9]{1,9}\.zip\.part$/D', $name) !== 1) // Not a name this code gives.
        {
            continue; // Left alone.
        }

        $full = $paths['downloads'] . DIRECTORY_SEPARATOR . $name; // Its path.

        if (is_file($full) || is_link($full)) // A file (or a link, which is removed itself).
        {
            @unlink($full); // Removed.
        }
    }
}

/**
 * Read the record of the last finished copy.
 *
 * @param  string $path  <copy>/_upgrade/staged.json.
 * @return array  The record, or an empty array when there is none, it is a
 *                link, it is too big or it does not read as a record.
 */
function g2ml_updateReadStagedRecord(string $path): array
{
    if (is_link($path) || !is_file($path)) // None, or a link.
    {
        return array(); // Nothing.
    }

    clearstatcache(true, $path); // A fresh size.

    if ((int) @filesize($path) > 1048576) // Far bigger than a record (1 MiB).
    {
        return array(); // Not trusted.
    }

    $record = json_decode((string) @file_get_contents($path), true); // Its fields.

    if (!is_array($record) || !isset($record['folder']) || !is_string($record['folder']) || !g2ml_updateIsStagedCopyName($record['folder'])) // Not a record this code wrote.
    {
        return array(); // Not trusted.
    }

    return $record; // The record.
}

/**
 * Whether a carried-file list read from a record is well formed.
 *
 * @param  mixed $carried
 * @return bool
 */
function g2ml_updateCarriedListIsValid(mixed $carried): bool
{
    if (!is_array($carried) || !array_is_list($carried)) // Not a list.
    {
        return false; // No.
    }

    foreach ($carried as $item) // Each entry.
    {
        if (!is_array($item) || !isset($item['path'], $item['size'], $item['sha256']) || !is_string($item['path']) || !is_int($item['size']) || !is_string($item['sha256']) || preg_match('/^[0-9a-f]{64}$/D', $item['sha256']) !== 1) // Not the right shape.
        {
            return false; // No.
        }

        // Server files may have any name, so only the path's shape is checked:
        // relative, no backslash or zero byte, and no empty, "." or ".." part.
        if (str_starts_with($item['path'], '/') || str_contains($item['path'], '\\') || str_contains($item['path'], "\0")) // Absolute, or an odd character.
        {
            return false; // No.
        }

        foreach (explode('/', $item['path']) as $segment) // Each part.
        {
            if ($segment === '' || $segment === '.' || $segment === '..') // Empty, or a step out.
            {
                return false; // No.
            }
        }
    }

    return true; // Yes.
}

/**
 * Use the recorded finished copy again when it is this very release (the
 * same signed manifest, version, build and copy) and still passes the
 * self-test. Nothing is downloaded or unpacked then.
 *
 * @param  array  $record         From g2ml_updateReadStagedRecord().
 * @param  array  $paths          From g2ml_updateWorkPaths().
 * @param  array  $manifest       The checked manifest.
 * @param  string $manifestBytes  The signed manifest, as fetched.
 * @param  string $channel        This copy.
 * @return array  A result. When ok, the same data as a fresh run, with
 *                'reused' => true. Otherwise reason 'reuse-none' (nothing
 *                to reuse) or 'reuse-failed' (it was this release, but no
 *                longer whole).
 */
function g2ml_updateReuseStaged(array $record, array $paths, array $manifest, string $manifestBytes, string $channel): array
{
    if (count($record) === 0) // No record.
    {
        return g2ml_updateRefusal('reuse-none', 'No ready copy is recorded.'); // Nothing to reuse.
    }

    if (!isset($record['version'], $record['build'], $record['channel']) || $record['version'] !== $manifest['version'] || $record['build'] !== $manifest['build'] || $record['channel'] !== $channel) // Another release, or another copy.
    {
        return g2ml_updateRefusal('reuse-none', 'The recorded copy is of another release.'); // Nothing to reuse.
    }

    $folder = $paths['staging'] . DIRECTORY_SEPARATOR . $record['folder']; // Its folder.

    if (is_link($folder) || !is_dir($folder) || !isset($record['carried']) || !g2ml_updateCarriedListIsValid($record['carried'])) // Gone, a link, or an unreadable record.
    {
        return g2ml_updateRefusal('reuse-failed', 'The recorded copy of this release is missing or its record is incomplete.'); // Made again.
    }

    $kept = $folder . DIRECTORY_SEPARATOR . 'release-manifest.json'; // The manifest kept with it.

    if (is_link($kept) || !is_file($kept) || !hash_equals($manifestBytes, (string) @file_get_contents($kept))) // Not the manifest just fetched.
    {
        return g2ml_updateRefusal('reuse-failed', 'The recorded copy was made from a different manifest.'); // Made again.
    }

    $passCode = ''; // The live copy has none.

    if ($channel !== 'live') // A test copy: the code its .htaccess files carry.
    {
        $passPath = $folder . DIRECTORY_SEPARATOR . '.g2ml-static-pass'; // Where it is.

        if (!is_link($passPath) && is_file($passPath)) // There.
        {
            $passCode = rtrim((string) @file_get_contents($passPath), "\n"); // The code (the self-test checks its form and the file's exact contents).
        }
    }

    $test = g2ml_updateSelfTestStaged($folder, $manifest, $record['carried'], $passCode, $channel); // Is it still whole?

    if (!$test['ok']) // No.
    {
        return g2ml_updateRefusal('reuse-failed', 'The recorded copy of this release no longer passes its self-test: ' . $test['message']); // Made again.
    }

    $refusedPhp = array(); // As recorded.
    $notCarried = array(); // As recorded.

    if (isset($record['refusedPhp']) && is_array($record['refusedPhp'])) // Recorded.
    {
        $refusedPhp = $record['refusedPhp']; // Used.
    }

    if (isset($record['notCarried']) && is_array($record['notCarried'])) // Recorded.
    {
        $notCarried = $record['notCarried']; // Used.
    }

    $message = 'Release ' . $manifest['version'] . ' build ' . $manifest['build'] . ' was already unpacked; the ready copy was checked again and is still whole. Nothing was downloaded and nothing on the live site has changed.'; // The answer.
    $message .= g2ml_updateNotCarriedWords($refusedPhp, $notCarried); // Anything left behind.

    return g2ml_updateResult(true, '', $message, array( // Passed.
        'staging'    => $folder, // The ready copy.
        'version'    => $manifest['version'], // Its version.
        'build'      => $manifest['build'], // Its build.
        'commit'     => $manifest['commit'], // Its commit.
        'carried'    => $record['carried'], // Server files carried over when it was made.
        'refusedPhp' => $refusedPhp, // PHP scripts never carried.
        'notCarried' => $notCarried, // Big logs left behind.
        'skipped'    => array(), // Not looked for again.
        'phpFiles'   => $test['data']['phpFiles'], // PHP files read.
        'reused'     => true, // Made by an earlier run.
    )); // The answer.
}

/**
 * Whether there is room on the disk for the download, the new copy and the
 * server files carried into it.
 *
 * Needed: the larger of three times the archive, or twice the archive plus
 * the unpacked files; plus the carried server files. When the host does not
 * let PHP measure free space, a release whose files add up to more than
 * G2ML_UPDATE_UNMEASURED_MAX_BYTES (64 MiB) is refused; a smaller one goes
 * ahead, and a full disk is still caught by the checks of every write.
 *
 * @param  int|float|false $free           Free bytes, or false when unknown.
 * @param  int             $archiveBytes   The archive's size.
 * @param  int             $unpackedBytes  The release's files, added up.
 * @param  int             $carriedBytes   The server files to carry, added up.
 * @return array  A result. data['needed'] is the estimate.
 */
function g2ml_updateCheckDiskRoom(int|float|false $free, int $archiveBytes, int $unpackedBytes, int $carriedBytes): array
{
    $needed = max(G2ML_UPDATE_DISK_FACTOR * $archiveBytes, (2 * $archiveBytes) + $unpackedBytes) + $carriedBytes; // Bytes needed.

    if ($free === false) // Not measured.
    {
        if ($unpackedBytes > G2ML_UPDATE_UNMEASURED_MAX_BYTES) // Too big to try blind.
        {
            $result = g2ml_updateRefusal('disk-space-unknown', 'This host does not let PHP measure free disk space, and this release (' . $unpackedBytes . ' bytes unpacked) is bigger than the ' . G2ML_UPDATE_UNMEASURED_MAX_BYTES . ' bytes the updater will try without measuring. Use the GitHub upload instead.'); // Refused.
            $result['data'] = array('needed' => $needed); // The estimate.

            return $result; // Refused.
        }

        return g2ml_updateResult(true, '', 'Free disk space could not be measured; the release is small enough to go ahead.', array('needed' => $needed)); // Passed.
    }

    if ($free < $needed) // Too little.
    {
        $result = g2ml_updateRefusal('disk-space', 'There is not enough free disk space: about ' . $needed . ' bytes are needed.'); // Refused.
        $result['data'] = array('needed' => $needed); // The estimate.

        return $result; // Refused.
    }

    return g2ml_updateResult(true, '', 'There is enough free disk space.', array('needed' => $needed)); // Passed.
}

/**
 * Record a finished copy in staged.json, then give its folder its finished
 * name. Only staged.json names a finished copy; a folder that still ends
 * ".partial" was never finished. If the rename fails, the old record is put
 * back and the folder removed.
 *
 * @param  array  $paths     From g2ml_updateWorkPaths().
 * @param  string $staging   The folder, still with its ".partial" name.
 * @param  string $final     Its finished name.
 * @param  array  $previous  The record before this run (empty when none).
 * @param  string $broken    A recorded copy of this release that failed its self-test ('' when none): not kept.
 * @param  array  $manifest  The checked manifest.
 * @param  array  $context   Facts about this copy.
 * @param  array  $finished  data from g2ml_updateFinishStaging().
 * @return array  A result. When ok, data['kept'] lists the copies kept.
 */
function g2ml_updateRecordAndRename(array $paths, string $staging, string $final, array $previous, string $broken, array $manifest, array $context, array $finished): array
{
    $target = $paths['staging'] . DIRECTORY_SEPARATOR . $final; // The finished name.
    $kept   = array($final); // The newest copy first.

    // The copy before it is kept too, when it was recorded, is still there and is not the broken one.
    if (isset($previous['folder']) && $previous['folder'] !== $broken && $previous['folder'] !== $final) // A different, good copy.
    {
        $before = $paths['staging'] . DIRECTORY_SEPARATOR . $previous['folder']; // Its folder.

        if (is_dir($before) && !is_link($before) && count($kept) < G2ML_UPDATE_KEEP_COPIES) // Still there, and room to keep it.
        {
            $kept[] = $previous['folder']; // Kept.
        }
    }

    if (file_exists($target) || is_link($target)) // The finished name is taken (the random part should make this impossible).
    {
        g2ml_updateRemoveTree($staging); // Leave nothing half-made.
        return g2ml_updateRefusal('record', 'The new copy\'s finished name is already taken.'); // Refused.
    }

    $record = array( // What U7 needs to find the ready copy.
        'folder'     => $final, // Inside _upgrade/staging/.
        'version'    => $manifest['version'], // The release.
        'build'      => $manifest['build'], // Its build.
        'commit'     => $manifest['commit'], // Its commit.
        'channel'    => $context['copyChannel'], // The copy it was made for.
        'stagedAt'   => $context['now'], // When.
        'carried'    => $finished['carried'], // Server files carried over: path, size and fingerprint.
        'refusedPhp' => $finished['refusedPhp'], // PHP scripts in a web root, never carried.
        'notCarried' => $finished['notCarried'], // Big logs left behind.
        'kept'       => $kept, // Finished copies this code made and keeps, newest first.
    ); // The record.

    $oldBytes = null; // The old record, to put back if needed.

    if (is_file($paths['record']) && !is_link($paths['record'])) // There is one.
    {
        $oldBytes = (string) @file_get_contents($paths['record']); // Kept in memory.
    }

    // A server file whose name is not valid UTF-8 is written with a stand-in
    // character, so the record can always be written; such a copy is simply
    // not reused later (its self-test would not find the name).
    $json = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE); // The record as text.

    if ($json === false || !g2ml_updateWriteSmallFile($paths['record'], $json, 0600)) // Could not be noted.
    {
        g2ml_updateRemoveTree($staging); // A copy nobody can find is no use.
        return g2ml_updateRefusal('record', 'The record of the ready copy could not be written.'); // Refused.
    }

    if (!@rename($staging, $target)) // Could not be given its finished name.
    {
        if ($oldBytes === null) // There was no record before.
        {
            @unlink($paths['record']); // None again.
        }
        else // There was.
        {
            g2ml_updateWriteSmallFile($paths['record'], $oldBytes, 0600); // Put back.
        }

        g2ml_updateRemoveTree($staging); // Leave nothing half-made.
        return g2ml_updateRefusal('record', 'The new copy could not be given its finished name.'); // Refused.
    }

    return g2ml_updateResult(true, '', 'Recorded.', array('kept' => $kept)); // Passed.
}

/**
 * Remove finished copies that the previous record listed and the new one
 * does not keep. Only names this code gives, inside the staging folder, are
 * ever removed; a folder nobody listed is left alone.
 *
 * @param  array $paths     From g2ml_updateWorkPaths().
 * @param  array $previous  The record before this run (empty when none).
 * @param  array $kept      The folders the new record keeps.
 * @return void
 */
function g2ml_updateRemoveSupersededCopies(array $paths, array $previous, array $kept): void
{
    $listed = array(); // Folders the previous record listed.

    if (isset($previous['folder']) && is_string($previous['folder'])) // Its own copy.
    {
        $listed[] = $previous['folder']; // Listed.
    }

    if (isset($previous['kept']) && is_array($previous['kept'])) // The copies it kept.
    {
        foreach ($previous['kept'] as $name) // Each one.
        {
            if (is_string($name)) // A name.
            {
                $listed[] = $name; // Listed.
            }
        }
    }

    foreach (array_unique($listed) as $name) // Each listed folder.
    {
        if (in_array($name, $kept, true) || !g2ml_updateIsStagedCopyName($name)) // Kept, or not a name this code gives.
        {
            continue; // Left alone.
        }

        g2ml_updateRemoveTree($paths['staging'] . DIRECTORY_SEPARATOR . $name); // Removed (a link is removed itself, never followed).
    }
}

/**
 * Steps 7 to 10 on the new (still ".partial") folder: version.php, the server
 * files, the hidden pass and the self-test. The caller removes the folder on
 * a refusal.
 *
 * @param  string $staging
 * @param  array  $manifest
 * @param  string $copyRoot
 * @param  string $channel
 * @param  array  $verified  data from g2ml_updateFetchVerifiedManifest().
 * @return array  A result. When ok, data has 'carried', 'refusedPhp',
 *                'notCarried', 'skipped' and 'phpFiles'.
 */
function g2ml_updateFinishStaging(string $staging, array $manifest, string $copyRoot, string $channel, array $verified): array
{
    // 7. The code says what the signature says.
    $version = g2ml_updateCheckStagedVersion($staging, $manifest); // version.php.

    if (!$version['ok']) // Not the signed version and build.
    {
        return $version; // Refused.
    }

    // 8. The server's own files, read from the live site and never changed there.
    $carry = g2ml_updateCarryProtected($copyRoot, $staging); // Copied in, within the usual size limits.

    if (!$carry['ok']) // Refused.
    {
        return $carry; // With the reason.
    }

    // The signed manifest and signature, so U7 can check everything again just before the switch.
    foreach (array('release-manifest.json' => $verified['manifestBytes'], 'release-manifest.json.sig' => $verified['signatureText']) as $name => $bytes) // Both files.
    {
        if (!g2ml_updateWriteSmallFile($staging . DIRECTORY_SEPARATOR . $name, $bytes, 0600)) // Kept private.
        {
            return g2ml_updateRefusal('record', 'The signed manifest could not be kept with the new copy.'); // Refused.
        }
    }

    // 9. The hidden pass on a test copy, with a new random code.
    $pass = g2ml_updateWriteTestCopyPass($channel, $staging, $staging . DIRECTORY_SEPARATOR . '.g2ml-static-pass'); // Nothing for live.

    if (!$pass['ok']) // Refused.
    {
        return $pass; // With the reason.
    }

    // 10. The self-test.
    $test = g2ml_updateSelfTestStaged($staging, $manifest, $carry['data']['carried'], $pass['data']['code'], $channel); // Everything checked.

    if (!$test['ok']) // Failed.
    {
        return $test; // With every problem.
    }

    return g2ml_updateResult(true, '', $test['message'], array( // Passed.
        'carried'    => $carry['data']['carried'], // Server files carried over.
        'refusedPhp' => $carry['data']['refusedPhp'], // PHP scripts in a web root, never carried.
        'notCarried' => $carry['data']['notCarried'], // Big logs left behind.
        'skipped'    => $carry['data']['skipped'], // Odd entries left alone.
        'phpFiles'   => $test['data']['phpFiles'], // PHP files read.
    )); // The answer.
}
