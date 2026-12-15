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
 * 📡 Go2My.Link — Where updates come from, and the daily check (#384, U5)
 * ============================================================================
 *
 * Piece U5 of the update plan (docs/plans/2026-12-01-install-upgrade-and-updater.md,
 * decisions D-123, D-124, D-125, D-139 and D-153).
 *
 * WHAT THIS FILE DOES
 *
 * It finds out whether a newer release exists for this copy of the site. It
 * does NOT download an archive, unpack anything or install anything (that is
 * U6 and U7). The most it fetches is the small channel list, its signature,
 * and, in the fallback route, a release's manifest and signature.
 *
 * THE SOURCES, in the order they are asked
 *
 *   1. "mwbm-updater": the later MWBM Updater service. It has no code yet, so
 *      this is an empty interface that always says "not available" and the
 *      next source is asked (D-123).
 *   2. "github": the signed channel list (channels.json, attached to the
 *      release tagged update-index) is read first. Reading it costs two
 *      downloads from GitHub's file servers and does not use the GitHub API's
 *      limit of 60 calls an hour, which on shared hosting is shared with every
 *      other site on the same address. Only if the list cannot be read or fails
 *      its checks is the API asked for the list of releases. Anything it names
 *      is then proved genuine by its own signed manifest before it is offered.
 *
 * A source answers "found" or "none" (taken as the answer), or "unreachable"
 * or "invalid" (the next source is asked).
 *
 * WHAT IS NEVER TRUSTED
 *
 * - The channel list is read only after its signature checks
 *   (g2ml_updateVerifyChannelIndex()).
 * - An old list sent again, or a list that now names an older build in a
 *   channel, is refused: the newest "created" time and the highest build in
 *   each channel are remembered in a private file.
 * - Every offer is decided by g2ml_releaseMayBeOffered() (version.php), the one
 *   shared rule, and by nothing else.
 * - Every web address is https and on a short list of GitHub's own hosts
 *   (g2ml_updateAllowedHosts()), also after every redirect.
 * - Tags contain a plus sign (v1.2.0+build73), so every part of an address is
 *   percent-encoded.
 *
 * FOR A PRIVATE REPOSITORY LATER (D-153, D-154)
 *
 * The repository is public now, so downloads need no password. Every request
 * the real fetcher makes takes its headers from ONE small function,
 * g2ml_updateRequestHeaders(), so an access token can be added there later
 * without touching anything else. The token feature is NOT built.
 *
 * THE DAILY CHECK
 *
 * g2ml_updateCheckIsDue() only looks at one small private file
 * (web/_auth_keys/.update_check), like upgrade_notice.php, so almost every
 * request does no more than that. The check itself runs after the page has
 * been sent, only where the server can do that (g2ml_updateScheduleDailyCheck()),
 * on the main site only, never on
 * a shortlink or LinksPage request. All network calls have short timeouts and
 * fail quietly; the result is kept in the file for the dashboard to show later.
 *
 * TESTING
 *
 * Every function that touches the network takes the fetcher as a parameter:
 * a callable (string $url, int $maxBytes): array with the keys 'ok' (bool),
 * 'status' (int), 'body' (string) and 'error' (string). The tests give it a
 * fake one. The real one is g2ml_updateHttpFetch().
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @since      #384 (U5)
 * ============================================================================
 */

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

require_once __DIR__ . DIRECTORY_SEPARATOR . 'update_verify.php'; // The checks, version.php and log_redaction.php.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php'; // g2ml_serverLog().
require_once __DIR__ . DIRECTORY_SEPARATOR . 'environment.php'; // Which copy this is.

/** The GitHub repository the releases are in. */
const G2ML_UPDATE_GITHUB_REPO = 'MWBMPartners/Go2My.Link';

/** The tag of the fixed release that holds channels.json and channels.json.sig. */
const G2ML_UPDATE_INDEX_TAG = 'update-index';

/** The largest answer read from GitHub's API (1 MB). */
const G2ML_UPDATE_API_MAX_BYTES = 1048576;

/** How many releases the API fallback asks for. */
const G2ML_UPDATE_API_RELEASES = 30;

/** How long a connection may take to open, in seconds. */
const G2ML_UPDATE_CONNECT_SECONDS = 4;

/** How long one download may take in all, in seconds. */
const G2ML_UPDATE_TOTAL_SECONDS = 8;

/** How many redirects one download may follow, each one checked again. */
const G2ML_UPDATE_MAX_REDIRECTS = 5;

/** The most downloads one whole check may make (index 2, API 1, two releases 4). */
const G2ML_UPDATE_MAX_REQUESTS = 7;

/** How many releases the API fallback may prove by their manifests in one check. */
const G2ML_UPDATE_MAX_FALLBACK_RELEASES = 2;

/** After an answer of "found" or "none", seconds before the next check. */
const G2ML_UPDATE_CHECK_INTERVAL = 86400;

/** After "unreachable" or "invalid", seconds before another try. */
const G2ML_UPDATE_RETRY_INTERVAL = 21600;

/** While one request does the check, seconds before another may try. */
const G2ML_UPDATE_CLAIM_SECONDS = 900;

/** The name of the daily check's private file, in web/_auth_keys. */
const G2ML_UPDATE_CHECK_FILE = '.update_check';

/** The largest the private file may be when read (64 KB). */
const G2ML_UPDATE_CHECK_FILE_MAX_BYTES = 65536;

// ============================================================================
// 🌐 Web addresses: the host list, tags and file names
// ============================================================================

/**
 * The hosts a download may come from (the plan's host list).
 *
 * @return array<int, string>
 */
function g2ml_updateAllowedHosts(): array
{
    return array( // The list of hosts.
        'github.com', // The release pages and their asset links.
        'api.github.com', // The fallback list of releases.
        'objects.githubusercontent.com', // Where GitHub keeps release files.
        'release-assets.githubusercontent.com', // Where GitHub keeps release files (newer name).
    ); // End of the list.
}

/**
 * Whether a web address may be fetched: https only, a host on the list, the
 * normal port, no user name or password, and nothing odd in it.
 *
 * @param  string $url
 * @return bool
 */
function g2ml_updateUrlIsAllowed(string $url): bool
{
    if (strlen($url) > 2000 || preg_match('/^[\x21-\x7e]+$/D', $url) !== 1) // Too long, or spaces, control characters or non-ASCII.
    {
        return false; // Refused.
    }

    $parts = parse_url($url); // Split it up.

    if (!is_array($parts) || !isset($parts['scheme']) || !isset($parts['host'])) // Not a full address.
    {
        return false; // Refused.
    }

    if ($parts['scheme'] !== 'https') // Not https (the case matters: "HTTPS" is refused, never guessed).
    {
        return false; // Refused.
    }

    if (isset($parts['user']) || isset($parts['pass'])) // A name or password in the address.
    {
        return false; // Refused.
    }

    if (isset($parts['port']) && $parts['port'] !== 443) // Not the normal port.
    {
        return false; // Refused.
    }

    return in_array($parts['host'], g2ml_updateAllowedHosts(), true); // Exactly a listed host (lower case only).
}

/**
 * The tag a release has: the version and the build number, for example
 * v1.2.0+build73 (D-139). The same form as scripts/release-lib.php.
 *
 * @param  string $version
 * @param  int    $build
 * @return string
 */
function g2ml_updateTagName(string $version, int $build): string
{
    return 'v' . $version . '+build' . $build; // The one form.
}

/**
 * The web address of a file attached to a release. Every part is encoded, so a
 * plus sign in a tag becomes %2B and nothing can add a slash or a query.
 *
 * @param  string $tag   A release tag: the index tag, or v<version>+build<N>.
 * @param  string $file  A file name such as release-manifest.json.
 * @return string        The address, or '' when the tag or file name is not an expected form.
 */
function g2ml_updateReleaseFileUrl(string $tag, string $file): string
{
    $tagIsIndex   = ($tag === G2ML_UPDATE_INDEX_TAG); // The fixed tag.
    $tagIsRelease = (preg_match('/^v[0-9A-Za-z.\-]{1,60}\+build[0-9]{1,6}$/D', $tag) === 1); // A release tag.

    if (!$tagIsIndex && !$tagIsRelease) // Neither.
    {
        return ''; // No address.
    }

    if (preg_match('/^[A-Za-z0-9._\-]{1,100}$/D', $file) !== 1 || $file === '.' || $file === '..') // Not a plain file name.
    {
        return ''; // No address.
    }

    return 'https://github.com/' . G2ML_UPDATE_GITHUB_REPO . '/releases/download/' . rawurlencode($tag) . '/' . rawurlencode($file); // Encoded part by part.
}

/**
 * The address of the API's list of releases.
 *
 * @return string
 */
function g2ml_updateApiListUrl(): string
{
    return 'https://api.github.com/repos/' . G2ML_UPDATE_GITHUB_REPO . '/releases?per_page=' . G2ML_UPDATE_API_RELEASES; // The fallback.
}

// ============================================================================
// 🔑 The ONE place request headers are made (a token could be added here later)
// ============================================================================

/**
 * The headers sent with every download. The repository is public (D-153), so
 * no password or token is sent today.
 *
 * Later, if the repository becomes private (D-154), this is the one function to
 * change: add an "Authorization" header for the hosts that need it, and ONLY
 * for 'github.com' and 'api.github.com' (never for a host a redirect leads to,
 * which is why the host is a parameter). The token feature is NOT built.
 *
 * @param  string $host  The host this request goes to.
 * @return array<int, string>  Header lines.
 */
function g2ml_updateRequestHeaders(string $host): array
{
    return array( // The header lines.
        'User-Agent: Go2My.Link-updater', // GitHub's API refuses requests with no agent name.
        'Accept: */*', // Any kind of file.
    ); // No token (D-153).
}

// ============================================================================
// 📥 The real fetcher (not used by the tests)
// ============================================================================

/**
 * Fetch one web address with short timeouts, following only redirects that
 * stay on the host list, and never reading more than $maxBytes.
 *
 * It never throws and prints nothing. Anything wrong comes back as ok = false
 * with a short reason.
 *
 * @param  string $url       The address (https, on the host list).
 * @param  int    $maxBytes  The most to read; a larger answer is a failure.
 * @return array{ok: bool, status: int, body: string, error: string}
 */
function g2ml_updateHttpFetch(string $url, int $maxBytes): array
{
    $current = $url; // The address now being fetched.

    for ($hop = 0; $hop <= G2ML_UPDATE_MAX_REDIRECTS; $hop++) // The first request and each redirect.
    {
        if (!g2ml_updateUrlIsAllowed($current)) // Not https, or not a listed host.
        {
            return array('ok' => false, 'status' => 0, 'body' => '', 'error' => 'address-not-allowed'); // Refused before any request.
        }

        $one = g2ml_updateHttpFetchOne($current, $maxBytes); // One request, no redirect followed.

        if ($one['redirect'] === '') // Not a redirect.
        {
            return array('ok' => $one['ok'], 'status' => $one['status'], 'body' => $one['body'], 'error' => $one['error']); // The answer.
        }

        $current = $one['redirect']; // Check it again at the top of the loop.
    }

    return array('ok' => false, 'status' => 0, 'body' => '', 'error' => 'too-many-redirects'); // Gave up.
}

/**
 * One request, with redirects NOT followed. Uses curl when there is one,
 * otherwise a PHP stream.
 *
 * @param  string $url
 * @param  int    $maxBytes
 * @return array{ok: bool, status: int, body: string, error: string, redirect: string}
 */
function g2ml_updateHttpFetchOne(string $url, int $maxBytes): array
{
    $answer = array('ok' => false, 'status' => 0, 'body' => '', 'error' => 'not-fetched', 'redirect' => ''); // Nothing yet.
    $host   = (string) parse_url($url, PHP_URL_HOST); // The host, already checked.
    $headers = g2ml_updateRequestHeaders($host); // From the one place.
    $location = ''; // A redirect's target, if the answer has one.

    if (function_exists('curl_init')) // curl is there.
    {
        $handle = curl_init($url); // Open it.

        if ($handle === false) // Could not be opened.
        {
            $answer['error'] = 'curl-init-failed'; // Reason.
            return $answer; // Failed.
        }

        $body     = ''; // What has arrived.
        $tooLarge = false; // Whether it went over the limit.

        curl_setopt($handle, CURLOPT_FOLLOWLOCATION, false); // Redirects are checked by hand.
        curl_setopt($handle, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS); // https only.
        curl_setopt($handle, CURLOPT_CONNECTTIMEOUT, G2ML_UPDATE_CONNECT_SECONDS); // Short.
        curl_setopt($handle, CURLOPT_TIMEOUT, G2ML_UPDATE_TOTAL_SECONDS); // Short.
        curl_setopt($handle, CURLOPT_HTTPHEADER, $headers); // From the one place.
        curl_setopt($handle, CURLOPT_SSL_VERIFYPEER, true); // Check the certificate.
        curl_setopt($handle, CURLOPT_SSL_VERIFYHOST, 2); // Check the name.
        curl_setopt($handle, CURLOPT_WRITEFUNCTION, function ($unused, string $piece) use (&$body, &$tooLarge, $maxBytes): int // Never reads more than the limit.
        {
            if (strlen($body) + strlen($piece) > $maxBytes) // Over the limit.
            {
                $tooLarge = true; // Note it.
                return 0; // Stop the download.
            }

            $body .= $piece; // Keep it.

            return strlen($piece); // All taken.
        }); // Never reads more than the limit.
        curl_setopt($handle, CURLOPT_HEADERFUNCTION, function ($unused, string $line) use (&$location): int // Looks for a redirect.
        {
            if (stripos($line, 'location:') === 0) // The redirect header.
            {
                $location = trim(substr($line, 9)); // Its value.
            }

            return strlen($line); // Taken.
        }); // To see where a redirect leads.

        $worked = curl_exec($handle); // Do it.
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE); // The status.
        $error  = curl_error($handle); // Its words, if any.

        if ($tooLarge) // Too big.
        {
            $answer['error'] = 'too-large'; // Reason.
            return $answer; // Failed.
        }

        if ($worked === false) // No answer at all.
        {
            $answer['error'] = 'network: ' . substr($error, 0, 100); // Short reason.
            return $answer; // Failed.
        }

        $answer['status'] = $status; // Keep it.
        $answer['body']   = $body; // Keep it.
    }
    else // No curl: a stream.
    {
        $streamContext = stream_context_create(array('http' => array( // The settings of the stream.
            'method'          => 'GET', // Reading only.
            'header'          => implode("\r\n", $headers), // From the one place.
            'timeout'         => G2ML_UPDATE_TOTAL_SECONDS, // Short.
            'follow_location' => 0, // Redirects are checked by hand.
            'ignore_errors'   => true, // Give the body of a 404 too.
        ), 'ssl' => array('verify_peer' => true, 'verify_peer_name' => true))); // Check the certificate.

        $stream = @fopen($url, 'rb', false, $streamContext); // Open it.

        if ($stream === false) // Could not be opened.
        {
            $answer['error'] = 'network'; // Reason.
            return $answer; // Failed.
        }

        stream_set_timeout($stream, G2ML_UPDATE_TOTAL_SECONDS); // Short reads.
        $body = (string) stream_get_contents($stream, $maxBytes + 1); // One more than the limit, to notice it.
        fclose($stream); // Done.

        $status = 0; // Not known yet.

        $responseHeaders = http_get_last_response_headers(); // PHP 8.4 or newer: the headers of that request.

        if (is_array($responseHeaders)) // PHP filled it in.
        {
            foreach ($responseHeaders as $line) // Each header line.
            {
                if (preg_match('#^HTTP/\S+ ([0-9]{3})#', $line, $found) === 1) // A status line (the last one wins).
                {
                    $status = (int) $found[1]; // Keep it.
                }
                elseif (stripos($line, 'location:') === 0) // The redirect header.
                {
                    $location = trim(substr($line, 9)); // Its value.
                }
            }
        }

        if (strlen($body) > $maxBytes) // Too big.
        {
            $answer['error'] = 'too-large'; // Reason.
            return $answer; // Failed.
        }

        $answer['status'] = $status; // Keep it.
        $answer['body']   = $body; // Keep it.
    }

    if (in_array($answer['status'], array(301, 302, 303, 307, 308), true)) // A redirect.
    {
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
        $answer['body']     = ''; // Nothing to use.

        return $answer; // Follow it.
    }

    $answer['ok']    = ($answer['status'] === 200); // Only 200 is an answer.
    $answer['error'] = ''; // No reason, it worked.

    if (!$answer['ok']) // Another status.
    {
        $answer['error'] = 'status-' . $answer['status']; // Reason.
        $answer['body']  = ''; // Not used.
    }

    return $answer; // Done.
}

/**
 * Wrap a fetcher so that it refuses once a whole check has made too many
 * requests, and so that an address off the list is never sent to it.
 *
 * @param  callable $fetcher      (string $url, int $maxBytes): array
 * @param  int      $maxRequests  The most requests allowed.
 * @return callable
 */
function g2ml_updateLimitedFetcher(callable $fetcher, int $maxRequests): callable
{
    $used = 0; // Requests made so far.

    return function (string $url, int $maxBytes) use ($fetcher, $maxRequests, &$used): array // The fetcher handed back.
    {
        $failed = array('ok' => false, 'status' => 0, 'body' => '', 'error' => ''); // The shape of a failure.

        if (!g2ml_updateUrlIsAllowed($url)) // Not https, or not a listed host.
        {
            $failed['error'] = 'address-not-allowed'; // Reason.
            return $failed; // Never sent.
        }

        if ($used >= $maxRequests) // The check has made enough.
        {
            $failed['error'] = 'too-many-requests'; // Reason.
            return $failed; // Not sent.
        }

        $used++; // Count it.

        try // A fetcher must never break the page.
        {
            $answer = $fetcher($url, $maxBytes); // Ask.
        }
        catch (Throwable $problem) // It threw.
        {
            $failed['error'] = 'fetcher-threw'; // Reason.
            return $failed; // Treated as a failure.
        }

        if (!is_array($answer) || !isset($answer['ok']) || !isset($answer['body']) || !is_string($answer['body'])) // Not the agreed shape.
        {
            $failed['error'] = 'fetcher-bad-answer'; // Reason.
            return $failed; // Treated as a failure.
        }

        if ($answer['ok'] !== true || strlen($answer['body']) > $maxBytes) // Failed, or more than was allowed.
        {
            $failed['error'] = 'fetch-failed'; // Reason.

            if (isset($answer['error']) && is_string($answer['error'])) // The fetcher gave one.
            {
                $failed['error'] = substr($answer['error'], 0, 100); // Short.
            }

            if ($answer['ok'] === true) // Too large.
            {
                $failed['error'] = 'too-large'; // Reason.
            }

            return $failed; // A failure.
        }

        return array('ok' => true, 'status' => 200, 'body' => $answer['body'], 'error' => ''); // Good.
    };
}

// ============================================================================
// 📦 Answers
// ============================================================================

/**
 * Make an answer in the one shape every source uses.
 *
 * @param  string $status  'found', 'none', 'unreachable' or 'invalid'.
 * @param  array  $fields  version, build, channel, manifestUrl, signatureUrl,
 *                         notes, required, error, source, verified.
 * @return array
 */
function g2ml_updateAnswer(string $status, array $fields = array()): array
{
    $answer = array( // Every field with its starting value.
        'status'       => $status, // found, none, unreachable or invalid.
        'source'       => '', // Which source gave it.
        'version'      => '', // The offered version.
        'build'        => 0, // The offered build.
        'channel'      => '', // Its channel.
        'manifestUrl'  => '', // Where its manifest is.
        'signatureUrl' => '', // Where the manifest's signature is (manifestUrl . '.sig').
        'notes'        => '', // Words about it (none from GitHub's channel list).
        'required'     => false, // Shown only, never forces.
        'verified'     => false, // True when its own signed manifest has been checked here.
        'error'        => '', // A short reason when not found.
    ); // Every field.

    foreach ($fields as $name => $value) // Each given field.
    {
        if (array_key_exists($name, $answer)) // Only known fields.
        {
            $answer[$name] = $value; // Set it.
        }
    }

    return $answer; // The answer.
}

/**
 * Make a "found" answer for one release.
 *
 * @param  string $source
 * @param  string $channel
 * @param  string $version
 * @param  int    $build
 * @param  bool   $verified
 * @return array
 */
function g2ml_updateFoundAnswer(string $source, string $channel, string $version, int $build, bool $verified): array
{
    $tag = g2ml_updateTagName($version, $build); // Its tag.
    $manifestUrl = g2ml_updateReleaseFileUrl($tag, 'release-manifest.json'); // Its manifest.

    return g2ml_updateAnswer('found', array( // The answer with the release filled in.
        'source'       => $source,
        'version'      => $version,
        'build'        => $build,
        'channel'      => $channel,
        'manifestUrl'  => $manifestUrl,
        'signatureUrl' => $manifestUrl . '.sig', // The plan: the signature is the manifest's address plus .sig.
        'verified'     => $verified,
    )); // Found.
}

/**
 * Choose the one release to offer from several that may each be offered.
 *
 * THE RULE FOR RELEASES WITH NO ORDER (#384 U2 review, point 3). Some pairs
 * cannot be put in order by version and build together: 1.5.0-rc.1 build 75
 * against 1.4.1 build 76. Both pass g2ml_releaseMayBeOffered() on their own
 * (each has a higher build than the copy, and neither takes the version
 * backwards). The one that is offered is the one with the higher VERSION, because
 * a copy that follows several channels wants the furthest forward release it
 * follows; if the versions are equal (a rebuild), the higher build wins. The
 * copy then runs the higher version, and the other release is refused later by
 * g2ml_releaseMayBeOffered() as 'older-version', so the two never swap places.
 *
 * @param  array $candidates  Each with 'channel', 'version' and 'build'.
 * @return array|null         The chosen one, or null for an empty list.
 */
function g2ml_updatePickBest(array $candidates): ?array
{
    if (count($candidates) === 0) // Nothing to choose from.
    {
        return null; // None.
    }

    usort($candidates, function (array $first, array $second): int // Highest version first.
    {
        $order = g2ml_versionCompare($second['version'], $first['version']); // Higher version first.

        if ($order === null || $order === 0) // Not comparable (cannot happen for valid versions), or the same version.
        {
            return $second['build'] <=> $first['build']; // Higher build first.
        }

        return $order; // By version.
    });

    return $candidates[0]; // The best.
}

// ============================================================================
// 🧠 What is remembered between checks (replay protection)
// ============================================================================

/**
 * What a check remembers when nothing has been remembered yet.
 *
 * @return array
 */
function g2ml_updateEmptyMemory(): array
{
    return array( // Nothing remembered.
        'checkedAt' => 0, // When the last check finished.
        'nextAt'    => 0, // When the next may start.
        'result'    => null, // The last answer.
        'seen'      => array('created' => 0, 'builds' => array()), // The newest list time, and the highest build seen per channel.
    ); // Nothing yet.
}

/**
 * Where the private file is.
 *
 * @param  string $copyRoot
 * @return string
 */
function g2ml_updateCheckFilePath(string $copyRoot): string
{
    return $copyRoot . DIRECTORY_SEPARATOR . '_auth_keys' . DIRECTORY_SEPARATOR . G2ML_UPDATE_CHECK_FILE; // In the private folder.
}

/**
 * Read what is remembered. Anything odd in the file is dropped, so nothing in
 * it can reach a page unchecked.
 *
 * @param  string $copyRoot
 * @return array  As g2ml_updateEmptyMemory().
 */
function g2ml_updateReadMemory(string $copyRoot): array
{
    $memory = g2ml_updateEmptyMemory(); // Start empty.
    $file   = g2ml_updateCheckFilePath($copyRoot); // The file.

    if (!is_file($file) || !is_readable($file) || filesize($file) > G2ML_UPDATE_CHECK_FILE_MAX_BYTES) // None, unreadable or too large.
    {
        return $memory; // Nothing remembered.
    }

    $decoded = json_decode((string) file_get_contents($file, false, null, 0, G2ML_UPDATE_CHECK_FILE_MAX_BYTES), true, 8); // Read it.

    if (!is_array($decoded)) // Not JSON.
    {
        return $memory; // Nothing remembered.
    }

    foreach (array('checkedAt', 'nextAt') as $name) // The two times.
    {
        if (isset($decoded[$name]) && is_int($decoded[$name]) && $decoded[$name] >= 0) // A whole number.
        {
            $memory[$name] = $decoded[$name]; // Keep it.
        }
    }

    if (isset($decoded['seen']) && is_array($decoded['seen'])) // The replay memory.
    {
        if (isset($decoded['seen']['created']) && is_int($decoded['seen']['created']) && $decoded['seen']['created'] >= 0) // A time.
        {
            $memory['seen']['created'] = $decoded['seen']['created']; // Keep it.
        }

        if (isset($decoded['seen']['builds']) && is_array($decoded['seen']['builds'])) // The builds.
        {
            foreach (g2ml_releaseChannels() as $channel) // Only the four channels.
            {
                if (isset($decoded['seen']['builds'][$channel]) && g2ml_buildIsValid($decoded['seen']['builds'][$channel])) // A valid build.
                {
                    $memory['seen']['builds'][$channel] = $decoded['seen']['builds'][$channel]; // Keep it.
                }
            }
        }
    }

    if (isset($decoded['result']) && is_array($decoded['result'])) // The last answer.
    {
        $shape = g2ml_updateAnswer('unreachable'); // The known fields.
        $clean = array(); // The ones that have the right type.

        foreach ($shape as $name => $default) // Each known field.
        {
            if (isset($decoded['result'][$name]) && gettype($decoded['result'][$name]) === gettype($default)) // Same type as the default.
            {
                $clean[$name] = $decoded['result'][$name]; // Keep it.
            }
        }

        if (isset($clean['status']) && in_array($clean['status'], array('found', 'none', 'unreachable', 'invalid'), true)) // A known status.
        {
            $memory['result'] = g2ml_updateAnswer($clean['status'], $clean); // Keep it.
        }
    }

    return $memory; // What was read.
}

/**
 * Write what is remembered, in one step so a reader never sees half a file.
 *
 * @param  string $copyRoot
 * @param  array  $memory
 * @return bool   False when it could not be written.
 */
function g2ml_updateWriteMemory(string $copyRoot, array $memory): bool
{
    $file = g2ml_updateCheckFilePath($copyRoot); // The file.
    $text = json_encode($memory, JSON_UNESCAPED_SLASHES); // As JSON.

    if (!is_string($text) || strlen($text) > G2ML_UPDATE_CHECK_FILE_MAX_BYTES) // Could not be made, or too large.
    {
        return false; // Not written.
    }

    $temporary = $file . '.' . bin2hex(random_bytes(4)) . '.tmp'; // A name of its own.

    if (@file_put_contents($temporary, $text, LOCK_EX) === false) // Could not be written.
    {
        return false; // Not written.
    }

    @chmod($temporary, 0600); // Private.

    if (!@rename($temporary, $file)) // Could not be put in place.
    {
        @unlink($temporary); // Tidy up.
        return false; // Not written.
    }

    return true; // Written.
}

/**
 * Whether a channel list may be accepted given what is remembered, and the new
 * memory if it is.
 *
 * Refused: a list made earlier than the newest one seen (an old list sent
 * again), and a list that names a lower build in a channel than was seen before
 * (an older, possibly faulty release offered again). A fixed release always has
 * a HIGHER build (D-139), so neither can happen to a real list.
 *
 * @param  array $index  The checked list (data['index']).
 * @param  array $seen   What was remembered.
 * @param  int   $now    The time now, as Unix seconds.
 * @return array         ['ok' => bool, 'reason' => string, 'seen' => array].
 */
function g2ml_updateReplayCheck(array $index, array $seen, int $now): array
{
    $created = g2ml_updateParseTime($index['created']); // When the list was made.

    if ($created === null || $created < $seen['created']) // Not a time, or older than one already seen.
    {
        return array('ok' => false, 'reason' => 'index-older', 'seen' => $seen); // Refused.
    }

    if ($created > $now + 86400) // Made more than a day from now: a wrong time that would block every later list.
    {
        return array('ok' => false, 'reason' => 'index-future', 'seen' => $seen); // Refused.
    }

    foreach ($index['channels'] as $channel => $entry) // Each channel.
    {
        if ($entry !== null && isset($seen['builds'][$channel]) && $entry['build'] < $seen['builds'][$channel]) // A lower build than seen.
        {
            return array('ok' => false, 'reason' => 'index-rollback', 'seen' => $seen); // Refused.
        }
    }

    $seen['created'] = $created; // Remember the newest time.

    foreach ($index['channels'] as $channel => $entry) // Each channel again.
    {
        if ($entry !== null && (!isset($seen['builds'][$channel]) || $entry['build'] > $seen['builds'][$channel])) // A new highest.
        {
            $seen['builds'][$channel] = $entry['build']; // Remember it.
        }
    }

    return array('ok' => true, 'reason' => '', 'seen' => $seen); // Accepted.
}

// ============================================================================
// 🐙 The GitHub source
// ============================================================================

/**
 * The GitHub source: the signed channel list first, the API as the fallback.
 *
 * @param  array    $context  Facts about this copy (g2ml_updateContextIsValid()).
 * @param  callable $fetcher  (string $url, int $maxBytes): array.
 * @param  array    $seen     What is remembered; updated when a list or release is accepted.
 * @return array              An answer (g2ml_updateAnswer()).
 */
function g2ml_updateSourceGithub(array $context, callable $fetcher, array &$seen): array
{
    $first = g2ml_updateGithubFromIndex($context, $fetcher, $seen); // The channel list.

    if ($first['status'] === 'found' || $first['status'] === 'none') // An answer.
    {
        return $first; // Taken.
    }

    $second = g2ml_updateGithubFromApi($context, $fetcher, $seen); // The fallback.

    if ($second['status'] === 'found' || $second['status'] === 'none') // An answer.
    {
        return $second; // Taken.
    }

    if ($second['status'] === 'invalid' || $first['status'] === 'invalid') // Something was wrong rather than missing.
    {
        return g2ml_updateAnswer('invalid', array('source' => 'github', 'error' => 'index: ' . $first['error'] . '; api: ' . $second['error'])); // Both reasons.
    }

    return g2ml_updateAnswer('unreachable', array('source' => 'github', 'error' => 'index: ' . $first['error'] . '; api: ' . $second['error'])); // Both reasons.
}

/**
 * The first route: channels.json and channels.json.sig from the index release.
 *
 * @param  array    $context
 * @param  callable $fetcher
 * @param  array    $seen
 * @return array
 */
function g2ml_updateGithubFromIndex(array $context, callable $fetcher, array &$seen): array
{
    $indexUrl = g2ml_updateReleaseFileUrl(G2ML_UPDATE_INDEX_TAG, 'channels.json'); // The list.
    $sigUrl   = g2ml_updateReleaseFileUrl(G2ML_UPDATE_INDEX_TAG, 'channels.json.sig'); // Its signature.

    $list = $fetcher($indexUrl, G2ML_UPDATE_INDEX_MAX_BYTES); // The list.

    if (!$list['ok']) // Not got.
    {
        return g2ml_updateAnswer('unreachable', array('source' => 'github', 'error' => 'channel list: ' . $list['error'])); // Next route.
    }

    $signature = $fetcher($sigUrl, G2ML_UPDATE_SIGNATURE_MAX_BYTES); // Its signature.

    if (!$signature['ok']) // Not got.
    {
        return g2ml_updateAnswer('unreachable', array('source' => 'github', 'error' => 'channel list signature: ' . $signature['error'])); // Next route.
    }

    $checked = g2ml_updateVerifyChannelIndex($list['body'], $signature['body'], $context); // Signature first, then the form.

    if (!$checked['ok']) // Not genuine, or badly formed.
    {
        return g2ml_updateAnswer('invalid', array('source' => 'github', 'error' => 'channel list refused: ' . $checked['reason'])); // Next route.
    }

    $index  = $checked['data']['index']; // The checked list.
    $replay = g2ml_updateReplayCheck($index, $seen, $context['now']); // An old list, or an older build, sent again?

    if (!$replay['ok']) // Yes.
    {
        return g2ml_updateAnswer('invalid', array('source' => 'github', 'error' => 'channel list refused: ' . $replay['reason'])); // Next route.
    }

    $seen = $replay['seen']; // Remember the newest time and builds.

    $candidates = array(); // Releases this copy may be offered.

    foreach (g2ml_copyFollowsChannels($context['copyChannel']) as $channel) // Each channel the copy follows.
    {
        $entry = $index['channels'][$channel]; // The newest release there.

        if ($entry === null) // None.
        {
            continue; // Next.
        }

        $why = g2ml_releaseMayBeOffered($context['copyChannel'], $entry['version'], $entry['build'], $context['currentVersion'], $context['currentBuild']); // The one shared rule.

        if ($why === '') // May be offered.
        {
            $candidates[] = array('channel' => $channel, 'version' => $entry['version'], 'build' => $entry['build']); // A candidate.
        }
    }

    $best = g2ml_updatePickBest($candidates); // The one to offer.

    if ($best === null) // Nothing newer.
    {
        return g2ml_updateAnswer('none', array('source' => 'github')); // Up to date.
    }

    return g2ml_updateFoundAnswer('github', $best['channel'], $best['version'], $best['build'], false); // The manifest is checked later (U6), against this version and build.
}

/**
 * The fallback route: GitHub's list of releases. The list itself is not signed,
 * so a release it names is offered only after its own signed manifest has
 * been checked here, against the version and build the tag gave.
 *
 * @param  array    $context
 * @param  callable $fetcher
 * @param  array    $seen
 * @return array
 */
function g2ml_updateGithubFromApi(array $context, callable $fetcher, array &$seen): array
{
    $list = $fetcher(g2ml_updateApiListUrl(), G2ML_UPDATE_API_MAX_BYTES); // The list of releases.

    if (!$list['ok']) // Not got.
    {
        return g2ml_updateAnswer('unreachable', array('source' => 'github', 'error' => 'release list: ' . $list['error'])); // Failed.
    }

    $releases = json_decode($list['body'], true, 8); // Read it.

    if (!is_array($releases)) // Not a list.
    {
        return g2ml_updateAnswer('invalid', array('source' => 'github', 'error' => 'release list: not JSON')); // Failed.
    }

    $candidates = array(); // Releases this copy may be offered.

    foreach (array_slice($releases, 0, G2ML_UPDATE_API_RELEASES) as $release) // Each release named.
    {
        if (!is_array($release) || !isset($release['tag_name']) || !is_string($release['tag_name'])) // Not a release.
        {
            continue; // Skip.
        }

        if (isset($release['draft']) && $release['draft'] === true) // Not published.
        {
            continue; // Skip.
        }

        if (preg_match('/^v([0-9A-Za-z.\-]{1,60})\+build([1-9][0-9]{0,5})$/D', $release['tag_name'], $found) !== 1) // Not a release tag (the index tag is skipped here).
        {
            continue; // Skip.
        }

        $version = $found[1]; // The version the tag gives.
        $build   = (int) $found[2]; // The build the tag gives.
        $channel = g2ml_versionChannel($version); // Its channel.

        if ($channel === null || !g2ml_buildIsValid($build)) // Not valid.
        {
            continue; // Skip.
        }

        if (isset($seen['builds'][$channel]) && $build < $seen['builds'][$channel]) // Older than a build already seen in that channel.
        {
            continue; // Not offered again.
        }

        if (g2ml_releaseMayBeOffered($context['copyChannel'], $version, $build, $context['currentVersion'], $context['currentBuild']) !== '') // The one shared rule.
        {
            continue; // Skip.
        }

        $candidates[] = array('channel' => $channel, 'version' => $version, 'build' => $build); // A candidate.
    }

    // Best first, then at most a few proved by their manifests.
    $proved  = 0; // How many were tried.
    $problem = ''; // What went wrong last.
    $sawBad  = false; // Whether a manifest was refused (not just missing).

    while (count($candidates) > 0 && $proved < G2ML_UPDATE_MAX_FALLBACK_RELEASES) // Until none are left or the limit.
    {
        $best = g2ml_updatePickBest($candidates); // The best of what is left.

        $remaining = array(); // Without it.

        foreach ($candidates as $one) // Each candidate.
        {
            if ($one['version'] !== $best['version'] || $one['build'] !== $best['build']) // Not the chosen one.
            {
                $remaining[] = $one; // Keep it for later.
            }
        }

        $candidates = $remaining; // The rest.
        $proved++; // One more tried.

        $tag         = g2ml_updateTagName($best['version'], $best['build']); // Its tag.
        $manifestUrl = g2ml_updateReleaseFileUrl($tag, 'release-manifest.json'); // Its manifest.
        $manifest    = $fetcher($manifestUrl, G2ML_UPDATE_MANIFEST_MAX_BYTES); // Fetch it.

        if (!$manifest['ok']) // Not got.
        {
            $problem = 'manifest of ' . $best['version'] . ': ' . $manifest['error']; // Note it.
            continue; // Next best.
        }

        $signature = $fetcher($manifestUrl . '.sig', G2ML_UPDATE_SIGNATURE_MAX_BYTES); // Its signature.

        if (!$signature['ok']) // Not got.
        {
            $problem = 'signature of ' . $best['version'] . ': ' . $signature['error']; // Note it.
            continue; // Next best.
        }

        $checked = g2ml_updateVerifyRelease($manifest['body'], $signature['body'], $context, $best['version'], $best['build']); // Expected version and build passed in.

        if (!$checked['ok']) // Refused.
        {
            $sawBad  = true; // Note it.
            $problem = 'release ' . $best['version'] . ' refused: ' . $checked['reason']; // Note it.
            continue; // Next best.
        }

        if (!isset($seen['builds'][$best['channel']]) || $best['build'] > $seen['builds'][$best['channel']]) // A new highest.
        {
            $seen['builds'][$best['channel']] = $best['build']; // Remember it.
        }

        return g2ml_updateFoundAnswer('github', $best['channel'], $best['version'], $best['build'], true); // Proved here.
    }

    if ($problem === '') // Nothing was tried.
    {
        return g2ml_updateAnswer('none', array('source' => 'github')); // Up to date.
    }

    if ($sawBad) // A release was refused.
    {
        return g2ml_updateAnswer('invalid', array('source' => 'github', 'error' => $problem)); // Failed.
    }

    return g2ml_updateAnswer('unreachable', array('source' => 'github', 'error' => $problem)); // Failed.
}

// ============================================================================
// 🏛️ The MWBM Updater source (an empty interface, D-123)
// ============================================================================

/**
 * The later MWBM Updater service. It has no code yet, so it always says it is
 * not available and the next source is asked. When it exists it will map its
 * update address to a manifest address and its channel names to ours, and
 * "found" and "none" from it will be taken as the answer.
 *
 * @return array
 */
function g2ml_updateSourceMwbmUpdater(): array
{
    return g2ml_updateAnswer('unreachable', array('source' => 'mwbm-updater', 'error' => 'not available')); // Nothing built.
}

/**
 * The sources, in the order they are asked.
 *
 * @return array<int, string>
 */
function g2ml_updateSourceOrder(): array
{
    return array('mwbm-updater', 'github'); // The Updater first (when it exists), GitHub as the fallback.
}

/**
 * Ask ONE named source for the newest release this copy may be offered.
 *
 * @param  string   $source   'github' or 'mwbm-updater'.
 * @param  array    $context  Facts about this copy.
 * @param  callable $fetcher  (string $url, int $maxBytes): array, already limited.
 * @param  array    $seen     What is remembered.
 * @return array              An answer: status 'found', 'none', 'unreachable' or 'invalid'.
 */
function g2ml_updateSourceLatest(string $source, array $context, callable $fetcher, array &$seen): array
{
    if (!g2ml_updateContextIsValid($context)) // Incomplete facts.
    {
        return g2ml_updateAnswer('invalid', array('source' => $source, 'error' => 'context-invalid')); // Nothing is asked.
    }

    if ($source === 'github') // GitHub.
    {
        return g2ml_updateSourceGithub($context, $fetcher, $seen); // Its answer.
    }

    if ($source === 'mwbm-updater') // The later service.
    {
        return g2ml_updateSourceMwbmUpdater(); // Not available.
    }

    return g2ml_updateAnswer('invalid', array('source' => $source, 'error' => 'unknown-source')); // Not a source.
}

/**
 * Ask the sources in order and give the first real answer.
 *
 * "found" and "none" end the search (so MWBM Updater can hold a release back);
 * "unreachable" and "invalid" move on to the next source.
 *
 * @param  array    $context
 * @param  callable $fetcher  (string $url, int $maxBytes): array.
 * @param  array    $seen     What is remembered; updated.
 * @return array              An answer.
 */
function g2ml_updateCheckLatest(array $context, callable $fetcher, array &$seen): array
{
    $limited = g2ml_updateLimitedFetcher($fetcher, G2ML_UPDATE_MAX_REQUESTS); // Counts requests, checks addresses.
    $last    = g2ml_updateAnswer('unreachable', array('error' => 'no source')); // If none is asked.
    $notes   = array(); // What each failed source said.

    foreach (g2ml_updateSourceOrder() as $source) // Each source.
    {
        $answer = g2ml_updateSourceLatest($source, $context, $limited, $seen); // Ask.

        if ($answer['status'] === 'found' || $answer['status'] === 'none') // An answer.
        {
            return $answer; // Taken.
        }

        $notes[] = $source . ': ' . $answer['error']; // Remember why.
        $last    = $answer; // The latest failure.
    }

    $last['source'] = ''; // No single source answered.
    $last['error']  = substr(implode(' | ', $notes), 0, 400); // All reasons, kept short.

    return $last; // The last failure's kind.
}

// ============================================================================
// 📅 The daily check
// ============================================================================

/**
 * Whether the daily check still has to run. It only looks at one file, so a
 * request can ask this before it connects to anything.
 *
 * @param  string $copyRoot  The copy's top folder.
 * @param  int    $now       The time, as Unix seconds.
 * @return bool              False when it has run lately, is switched off, or
 *                           could not be noted.
 */
function g2ml_updateCheckIsDue(string $copyRoot, int $now): bool
{
    if (defined('G2ML_UPDATE_CHECK_OFF') && G2ML_UPDATE_CHECK_OFF === true) // Switched off in the credentials file.
    {
        return false; // Not due.
    }

    $folder = $copyRoot . DIRECTORY_SEPARATOR . '_auth_keys'; // The private folder.

    if (!is_dir($folder) || !is_writable($folder)) // Nowhere to note it.
    {
        return false; // Not due, or every request would repeat the work.
    }

    $file = g2ml_updateCheckFilePath($copyRoot); // The note.

    if (is_file($file) && !is_writable($file)) // It could not be changed.
    {
        return false; // Not due.
    }

    if (!is_file($file)) // Never checked.
    {
        return true; // Due.
    }

    $memory = g2ml_updateReadMemory($copyRoot); // What it says.

    if ($memory['nextAt'] > $now + G2ML_UPDATE_CHECK_INTERVAL) // A time further ahead than any wait this code sets (a wrong clock, or a damaged file).
    {
        return true; // Due, or the check could be stuck for good.
    }

    return ($now >= $memory['nextAt']); // Due when the wait is over.
}

/**
 * Run the daily check once, if it is due, and keep the answer in the private
 * file. Nothing is downloaded beyond the small files named at the top of this
 * file, and nothing is installed.
 *
 * The file is written BEFORE any network call (a claim for a few minutes), so
 * only one request does the work; and if it cannot be written, the work is
 * not done at all.
 *
 * @param  string        $copyRoot  The copy's top folder.
 * @param  int           $now       The time, as Unix seconds.
 * @param  callable|null $fetcher   (string $url, int $maxBytes): array; the real one when null.
 * @param  array|null    $context   Facts about this copy; this copy's own when null.
 * @return bool                     True when a check ran and was noted.
 */
function g2ml_updateRunDailyCheck(string $copyRoot, int $now, ?callable $fetcher = null, ?array $context = null): bool
{
    if (!g2ml_updateCheckIsDue($copyRoot, $now)) // Nothing to do.
    {
        return false; // Not run.
    }

    $memory = g2ml_updateReadMemory($copyRoot); // What is remembered.

    $claimed = $memory; // The claim.
    $claimed['nextAt'] = $now + G2ML_UPDATE_CLAIM_SECONDS; // Others wait.

    if (!g2ml_updateWriteMemory($copyRoot, $claimed)) // Could not be noted.
    {
        return false; // Not run.
    }

    if ($fetcher === null) // The real one.
    {
        $fetcher = 'g2ml_updateHttpFetch'; // By name.
    }

    if ($context === null) // This copy.
    {
        $context = g2ml_updateContextForThisCopy(); // Its facts.
    }

    $seen = $memory['seen']; // What is remembered about lists and builds.

    if (!g2ml_updateContextIsValid($context)) // Incomplete facts.
    {
        $answer = g2ml_updateAnswer('invalid', array('error' => 'context-invalid')); // Nothing is asked.
    }
    elseif (count(g2ml_copyFollowsChannels($context['copyChannel'])) === 0) // A copy nothing identifies is offered nothing.
    {
        $answer = g2ml_updateAnswer('none', array('error' => 'copy-channel-unknown')); // No network.
    }
    elseif ($context['sodium'] !== true) // Signatures cannot be checked here.
    {
        $answer = g2ml_updateAnswer('invalid', array('error' => 'sodium-missing')); // No network.
    }
    else // Ask the sources.
    {
        $answer = g2ml_updateCheckLatest($context, $fetcher, $seen); // Fails quietly.
    }

    $wait = G2ML_UPDATE_CHECK_INTERVAL; // A day after a real answer.

    if ($answer['status'] === 'unreachable' || $answer['status'] === 'invalid') // Failed.
    {
        $wait = G2ML_UPDATE_RETRY_INTERVAL; // Try again sooner, but not at once.
    }

    $done = array( // What is kept.
        'checkedAt' => $now, // When.
        'nextAt'    => $now + $wait, // The next one.
        'result'    => $answer, // The answer.
        'seen'      => $seen, // The replay memory.
    ); // What is kept.

    return g2ml_updateWriteMemory($copyRoot, $done); // Noted.
}

/**
 * The last answer the daily check kept, for a page to show.
 *
 * @param  string $copyRoot
 * @return array|null  An answer, or null when no check has run.
 */
function g2ml_updateLastAnswer(string $copyRoot): ?array
{
    $memory = g2ml_updateReadMemory($copyRoot); // What is kept.

    return $memory['result']; // The answer, or null.
}

/**
 * Run the daily check AFTER the visitor has had the page, so it cannot slow it.
 *
 * Only possible where the server can send the answer early
 * (g2ml_responseFinisher(): PHP-FPM or LiteSpeed). Elsewhere (mod_php, plain
 * CGI) the page is held back until every shutdown step has finished, so the check
 * is NOT run on a visitor's request at all, and this returns false. Such a copy
 * is not checked until a timed job takes this over (see docs/DEPLOYMENT.md).
 *
 * The work is kept with g2ml_afterResponse() and run by g2ml_runAfterResponse(),
 * which the main site's index.php calls last (component A only).
 *
 * @param  string        $copyRoot  The copy's top folder.
 * @param  string|null   $finisher  g2ml_responseFinisher()'s answer; looked up when null.
 * @param  callable|null $fetcher   For tests: the fetcher the work uses.
 * @param  array|null    $context   For tests: the facts the work uses.
 * @return bool                     True when the check was kept to run after the page.
 */
function g2ml_updateScheduleDailyCheck(string $copyRoot, ?string $finisher = null, ?callable $fetcher = null, ?array $context = null): bool
{
    if (!function_exists('g2ml_afterResponse') || !function_exists('g2ml_responseFinisher')) // The page start-up code is not loaded.
    {
        return false; // Never run on a visitor's request.
    }

    if ($finisher === null) // Not given.
    {
        $finisher = g2ml_responseFinisher(); // Ask the server.
    }

    if ($finisher === '') // The page cannot be sent early here.
    {
        return false; // Never on a visitor's request.
    }

    g2ml_afterResponse(function () use ($copyRoot, $fetcher, $context): void // Kept until the page has been sent.
    {
        try // Never break anything at the end of a request.
        {
            g2ml_updateRunDailyCheck($copyRoot, time(), $fetcher, $context); // The check.
        }
        catch (Throwable $problem) // Anything at all.
        {
            g2ml_serverLog('Update check failed: ' . get_class($problem)); // Quietly, without the details.
        }
    }, $finisher); // Kept until the page has been sent.

    return true; // Kept.
}
