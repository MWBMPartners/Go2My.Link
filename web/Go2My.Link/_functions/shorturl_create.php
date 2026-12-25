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
 * ✨ Go2My.Link — Short URL Creation Logic (Component A)
 * ============================================================================
 *
 * Provides functions for creating short URLs and rate limiting anonymous
 * creation. (The CAPTCHA check is in web/_functions/captcha.php, #334.)
 *
 * Functions:
 *   - createShortURL()           — Create a new short URL
 *   - g2ml_anonymousLinkReserve() — The home page form's per-address limit
 *   - getDefaultShortDomain()    — Get the default short domain for an org
 *   - g2ml_linkUsesSharedShortCodes() — Whether a new link uses the shared
 *                                  g2my.link codes (#289)
 *   - g2ml_findLinkForInfo()     — Find the link the public info page shows (#289)
 *
 * Dependencies: db_query.php, settings.php, security.php, activity_logger.php,
 *               entitlements.php (all loaded via page_init.php), link_limit.php
 *
 * @package    Go2My.Link
 * @subpackage ComponentA
 * @author     MWBM Partners Ltd (MWservices)
 * @version    0.4.0
 * @since      Phase 3
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
// Compares the real resolved paths, not just the file names. Comparing names
// wrongly fired when a different file with the same name (for example the
// admin cron.php endpoint loading the shared cron.php library) was the script
// being run, which redirected before the endpoint's jobs could run (#198).
// realpath('') returns the current folder, hence the empty check.
if (isset($_SERVER['SCRIPT_FILENAME'])) // The web server told us which script is running.
{
    $g2mlGuardRawScript = $_SERVER['SCRIPT_FILENAME']; // Use the reported path.
}
else // Not reported, for example when run from the command line in some set-ups.
{
    $g2mlGuardRawScript = ''; // Treat it as empty so the guard does nothing.
}
$g2mlGuardScriptPath = (string) $g2mlGuardRawScript; // Always a string for the path comparison below.
unset($g2mlGuardRawScript); // Keep the global scope clean.
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__))
{
    header('Location: https://go2my.link');
    exit;
}
unset($g2mlGuardScriptPath);

// g2ml_serverLog(): the server's log, with e-mail addresses masked (#347)
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'log_redaction.php';

// The limit on switched-on links (#327), used by createShortURL() and by the
// dashboard's edit page.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'link_limit.php';
// g2ml_linkNotErasedSQL(): an erased link is not described (#447).
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'link_erasure.php'; // The erased-link condition.

// ============================================================================
// 🔤 Custom short-code (alias) constraints — shared in one place (FG-001)
// ============================================================================
// The shortCode column is VARCHAR(50). A user-chosen alias is restricted to
// letters, digits, hyphen, and underscore, with a minimum of 3 characters so
// it cannot collide with single/double-character reserved handler segments and
// reads as a deliberate choice. The regex is anchored and length-bounded so it
// can never exceed the column width.
//
// 📖 Reference: web/_sql/schema/020_shorturls_categories_tags.sql (shortCode VARCHAR(50))
// 📖 Reference: https://www.php.net/manual/en/function.preg-match.php
// ============================================================================
if (!defined('G2ML_CUSTOM_CODE_PATTERN'))
{
    define('G2ML_CUSTOM_CODE_PATTERN', '/^[A-Za-z0-9_-]{3,50}$/');
}

// ============================================================================
// 🚫 g2ml_isReservedShortCode — block codes that would shadow Component B routes
// ============================================================================
// Component B (g2my.link) serves a small set of handler/reserved paths directly
// (robots.txt, favicon.ico, the validating/expired/404 interstitials, the API
// and admin trees, the installer, the /vendor/ folder that holds the pages'
// local copies of Bootstrap and Font Awesome (#285), and the www host label).
// A custom alias that matches one of these would shadow the real handler when
// resolved, so we reject it at creation time. Comparison is case-insensitive.
//
// To extend the block list, add an entry to $reserved below — it is the single
// source of truth. Entries are stored lowercase; the incoming code is
// lowercased before comparison.
//
// 📖 Reference: web/G2My.Link/public_html/robots.php, favicon.php, 404.php,
//               expired.php, validating.php (handler routes)
//
// 'bulk' is reserved as of #39: the public API's parameterised route matcher
// (g2ml_apiMatchParamRoute() in api_response.php) treats any two-segment
// "urls/<code>" path as a short-code lookup for GET/PUT/DELETE, while
// "POST urls/bulk" is a literal, separate endpoint (bulk create). Reserving
// the word prevents a code named "bulk" from ever existing, so there is no
// ambiguity about what a client requesting /api/v1/urls/bulk means.
//
// @param  string $code  The candidate custom short code.
// @return bool           True when the code is reserved (must be rejected).
// ============================================================================
/**
 * Say whether a candidate custom short code is on the reserved list. The code is compared in lower case after blank characters are removed from both ends.
 *
 * @param  string $code  The candidate custom short code.
 * @return bool          True when the code is reserved and must be refused.
 */
function g2ml_isReservedShortCode(string $code): bool
{
    // Single source of truth — keep lowercase, extend as new routes are added.
    $reserved = [
        'robots',
        'robots.txt',
        'favicon',
        'favicon.ico',
        'index',
        'sitemap',
        'sitemap.xml',
        'validating',
        'expired',
        '404',
        'api',
        'admin',
        'install',
        'vendor',
        'www',
        'bulk',
    ];

    // Compare in lower case, ignoring blank characters at either end.
    $normalised = strtolower(trim($code));

    return in_array($normalised, $reserved, true);
}

// ============================================================================
// 🏷️ Tag constants — shared bounds for the link-tagging feature (FG-002)
// ============================================================================
// tblTags.tagName and tblTags.tagSlug are both VARCHAR(100); we never emit a
// value that could exceed that column width. A per-link cap keeps a single
// create from fanning out into an unbounded number of tag rows/junction rows.
//
// 📖 Reference: web/_sql/schema/020_shorturls_categories_tags.sql (tblTags)
// ============================================================================
if (!defined('G2ML_TAG_MAX_LENGTH'))
{
    define('G2ML_TAG_MAX_LENGTH', 100);
}

// How many times to try linking one tag (an erasure may remove it meanwhile, #447).
if (!defined('G2ML_TAG_ATTACH_ATTEMPTS')) // Not set already.
{
    define('G2ML_TAG_ATTACH_ATTEMPTS', 3); // Three tries.
}

// Define the per-link tag cap unless it is already set.
if (!defined('G2ML_MAX_TAGS_PER_LINK'))
{
    define('G2ML_MAX_TAGS_PER_LINK', 10);
}

// ============================================================================
// 🏷️ g2ml_slugifyTag — derive a URL-safe slug for a tag (FG-002)
// ============================================================================
// Slug rules: lowercase; every run of characters that is not an ASCII letter
// or digit collapses to a single hyphen; leading/trailing hyphens are trimmed;
// the result is bounded to the tblTags.tagSlug VARCHAR(100) column. A tag with
// no alphanumeric content (e.g. "!!!") yields an empty slug and is skipped by
// the caller. Pure function — no database access.
//
// 📖 Reference: https://www.php.net/manual/en/function.preg-replace.php
//
// @param  string $tag  The raw tag text.
// @return string       The derived slug (may be '' when nothing usable remains).
// ============================================================================
/**
 * Turn a tag's text into a URL-safe slug: lower case, every run of characters that is not an ASCII letter or digit becomes one hyphen, hyphens are removed from both ends, and the result is cut to the column width.
 *
 * @param  string $tag  The raw tag text.
 * @return string       The slug, or '' when nothing usable remains.
 */
function g2ml_slugifyTag(string $tag): string
{
    $lower = mb_strtolower(trim($tag), 'UTF-8');
    $slug  = preg_replace('/[^a-z0-9]+/', '-', $lower);

    // A pattern replace that gave no result produces an empty slug.
    if ($slug === null)
    {
        return '';
    }

    // Remove hyphens from both ends.
    $slug = trim($slug, '-');

    // Cut a slug that is too long for the column, then remove any hyphen left at the end.
    if (strlen($slug) > G2ML_TAG_MAX_LENGTH)
    {
        $slug = substr($slug, 0, G2ML_TAG_MAX_LENGTH);
        $slug = trim($slug, '-');
    }

    return $slug;
}

// ============================================================================
// 🏷️ g2ml_normaliseTags — parse and normalise a tag input (FG-002)
// ============================================================================
// Accepts either a comma-separated string or an array of raw tag strings and
// returns an ordered list of ['name' => ..., 'slug' => ...] entries. Empty
// tags and tags that slugify to nothing are skipped; entries are de-duplicated
// by slug (so "Marketing" and "marketing" collapse to one); the list is capped
// at $maxTags. Display names are trimmed and bounded to VARCHAR(100). Pure
// function — no database access.
//
// @param  string|array $tags     Comma-separated string OR array of raw tags.
// @param  int          $maxTags  Maximum number of tags to keep (0 = no cap).
// @return array<int, array{name: string, slug: string}>
// ============================================================================
/**
 * Turn a comma-separated string or a list of tag texts into a list of name and slug pairs. Blank tags, tags with no plain letters or digits (a-z, 0-9) and repeated slugs are skipped, and the list stops at the cap.
 *
 * @param  string|array $tags     Comma-separated string or list of raw tags.
 * @param  int          $maxTags  The most tags to keep (0 for no cap).
 * @return array<int, array{name: string, slug: string}>
 */
function g2ml_normaliseTags(string|array $tags, int $maxTags = G2ML_MAX_TAGS_PER_LINK): array
{
    if (is_string($tags))
    {
        $rawList = explode(',', $tags);
    }
    else
    {
        $rawList = $tags;
    }

    // The tags kept so far, and the slugs already seen.
    $normalised = [];
    $seenSlugs  = [];

    // Go through each raw tag in order.
    foreach ($rawList as $rawTag)
    {
        if ($maxTags > 0 && count($normalised) >= $maxTags)
        {
            break;
        }

        // Skip anything that is not text.
        if (!is_string($rawTag))
        {
            continue;
        }

        // Remove blank characters from both ends of the name.
        $name = trim($rawTag);

        // Skip an empty name.
        if ($name === '')
        {
            continue;
        }

        // Work out the slug for this name.
        $slug = g2ml_slugifyTag($name);

        // Skip a name with no plain letters or digits (a-z, 0-9) in it.
        if ($slug === '')
        {
            continue;
        }

        // Skip a tag whose slug was already seen.
        if (isset($seenSlugs[$slug]))
        {
            continue;
        }

        // Cut a name that is longer than the column.
        if (mb_strlen($name, 'UTF-8') > G2ML_TAG_MAX_LENGTH)
        {
            $name = mb_substr($name, 0, G2ML_TAG_MAX_LENGTH, 'UTF-8');
        }

        // Remember the slug and keep the tag.
        $seenSlugs[$slug] = true;
        $normalised[]     = [
            'name' => $name,
            'slug' => $slug,
        ];
    }

    return $normalised;
}

// ============================================================================
// 🏷️ g2ml_findOrCreateTag — resolve a tag's UID within an org (FG-002)
// ============================================================================
// Find-or-create keyed on UQ_tag_org (tagSlug, orgHandle). The common reuse
// path is a single prepared SELECT that consumes no auto-increment id. When the
// tag is absent we INSERT; if a concurrent create wins the race and trips the
// unique key (MySQL errno 1062), we re-SELECT so we still return the winning
// row's tagUID. Every statement is prepared — no SQL is built from user input.
//
// 📖 Reference: web/_functions/db_query.php — dbSelectOne(), dbInsert(), dbLastErrno()
//
// @param  string $tagName    Display name (already trimmed/bounded).
// @param  string $tagSlug    URL-safe slug (already derived, non-empty).
// @param  string $orgHandle  Owning organisation handle.
// @return int                The tag's UID, or 0 when it could not be resolved.
// ============================================================================
/**
 * Find a tag by its slug within an organisation, or create it, and return its id.
 *
 * @param  string $tagName    The display name.
 * @param  string $tagSlug    The URL-safe slug.
 * @param  string $orgHandle  The owning organisation.
 * @return int                The tag's id, or 0 when it could not be found or created.
 */
function g2ml_findOrCreateTag(string $tagName, string $tagSlug, string $orgHandle): int
{
    $existing = dbSelectOne(
        "SELECT tagUID FROM tblTags WHERE tagSlug = ? AND orgHandle = ? LIMIT 1",
        'ss',
        [$tagSlug, $orgHandle]
    );

    // A tag row was found, so use its id.
    if ($existing !== null && $existing !== false && isset($existing['tagUID']))
    {
        return (int) $existing['tagUID'];
    }

    // No row was found (or the read failed): try to insert the tag.
    $inserted = dbInsert(
        "INSERT INTO tblTags (tagName, tagSlug, orgHandle, createdAt) VALUES (?, ?, ?, NOW())",
        'sss',
        [$tagName, $tagSlug, $orgHandle]
    );

    // The insert gave a new id, so use it.
    if (is_int($inserted) && $inserted > 0)
    {
        return $inserted;
    }

    // The insert yielded no id. If it failed on the unique key, another request
    // created the same tag concurrently — re-select to obtain its id.
    if ($inserted === false && dbLastErrno() === 1062)
    {
        $raced = dbSelectOne(
            "SELECT tagUID FROM tblTags WHERE tagSlug = ? AND orgHandle = ? LIMIT 1",
            'ss',
            [$tagSlug, $orgHandle]
        );

        // The row the other request made was found, so use its id.
        if ($raced !== null && $raced !== false && isset($raced['tagUID']))
        {
            return (int) $raced['tagUID'];
        }
    }

    return 0;
}

// ============================================================================
// 🏷️ g2ml_attachTagsToShortURL — link tags to a created short URL (FG-002)
// ============================================================================
// Normalises the supplied tags, finds-or-creates each within the org, and links
// it to the short URL via tblShortURLTags using INSERT IGNORE (so re-adding an
// already-linked tag is a harmless no-op rather than a duplicate-key error).
// When nothing is added and the pair is not there, the tag was removed
// meanwhile (an erasure, #447), so it is found or made again and retried.
//
// Robustness: tags are purely additive. This function is called AFTER the short
// URL row is committed and is fully defensive — every per-tag failure is logged
// and swallowed so it can never roll back or break the already-created short
// URL. Returns the number of tags successfully linked.
//
// 📖 Reference: web/_sql/schema/020_shorturls_categories_tags.sql (tblShortURLTags)
//
// @param  int          $urlUID     The created short URL's urlUID (insert_id).
// @param  string       $orgHandle  Owning organisation handle.
// @param  string|array $tags       Comma-separated string OR array of raw tags.
// @return int                      Count of tags successfully linked.
// ============================================================================
/**
 * Link tags to a short URL that has just been created. A failure on one tag is logged and does not stop the others or undo the short URL.
 *
 * @param  int          $urlUID     The new short URL's row number.
 * @param  string       $orgHandle  The owning organisation.
 * @param  string|array $tags       Comma-separated string or list of raw tags.
 * @return int                      How many tags were linked.
 */
function g2ml_attachTagsToShortURL(int $urlUID, string $orgHandle, string|array $tags): int
{
    if ($urlUID <= 0)
    {
        return 0;
    }

    // Clean up the tag input.
    $normalised = g2ml_normaliseTags($tags);

    // Nothing usable is left, so nothing is linked.
    if (count($normalised) === 0)
    {
        return 0;
    }

    // Count the tags linked.
    $linkedCount = 0;

    // Link each tag in turn; a failure on one is logged and does not stop the others.
    foreach ($normalised as $tag)
    {
        try
        {
            // An erasure removes a tag no other link uses (#447). If it does
            // so between our finding the tag and linking it, the insert adds
            // nothing, so the tag is found or made again and retried.
            $attached = false; // Whether the link between them is there.

            for ($attempt = 1; $attempt <= G2ML_TAG_ATTACH_ATTEMPTS; $attempt = $attempt + 1) // A few tries.
            {
                $tagUID = g2ml_findOrCreateTag($tag['name'], $tag['slug'], $orgHandle); // The tag's number.

                if ($tagUID <= 0) // Not found or made this time.
                {
                    continue; // Try again.
                }

                // INSERT IGNORE: no error when the pair exists or the tag has just gone.
                $added = dbUpdate(
                    "INSERT IGNORE INTO tblShortURLTags (urlUID, tagUID) VALUES (?, ?)",
                    'ii',
                    [$urlUID, $tagUID]
                );

                if ($added !== false && $added > 0) // Added now.
                {
                    $attached = true; // Done.
                    break; // No more tries.
                }

                // Nothing was added: was the pair there already?
                $there = dbSelectOne("SELECT urlUID FROM tblShortURLTags WHERE urlUID = ? AND tagUID = ? LIMIT 1", 'ii', [$urlUID, $tagUID]);

                if (is_array($there)) // It was.
                {
                    $attached = true; // Done.
                    break; // No more tries.
                }
            }

            // A tag that could not be linked is skipped.
            if (!$attached)
            {
                g2ml_serverLog('[Go2My.Link] WARNING: could not link tag slug "' . $tag['slug'] . '" to URL ' . $urlUID . ' for org: ' . $orgHandle . ' — skipping.');
                continue;
            }

            // Count this tag as linked.
            $linkedCount = $linkedCount + 1;
        }
        catch (Throwable $tagError)
        {
            g2ml_serverLog('[Go2My.Link] WARNING: tag attach threw for URL ' . $urlUID . ': ' . $tagError->getMessage());
            continue;
        }
    }

    return $linkedCount;
}

// ============================================================================
// 🛡️ g2ml_validateLinkDestination — the one shared destination check (#205)
// ============================================================================
// Before #205, createShortURL() ran three checks on a destination URL
// (well-formed http/https, not one of our own short domains, not an
// internal/metadata host) but the dashboard's edit-link page ran only the
// first of the three, and the API's PUT handler ran the first and third but
// not the second. That meant a signed-in user could create a link to an
// ordinary site, then EDIT it to point at 127.0.0.1, at a cloud-metadata
// address, or — through the dashboard or the API — at one of our own short
// domains, none of which CREATING a link would have allowed (#205). This
// function now holds all three checks; every place that writes a
// destinationURL calls it instead of running any of the checks itself.
//
// The three checks, in the same order createShortURL always ran them:
//   1. g2ml_sanitiseURL() — must be a well-formed http/https URL.
//   1b. g2ml_destinationProblem() — the stricter link check (#308): number-like
//      hosts, odd ports and broken `xn--` labels on every PHP version, plus the
//      browser-style parser when this PHP has one. Refused as 'invalid_url'.
//   2. Not one of our own short domains (the three built-in ones, or a
//      registered custom short domain), and not a SUBDOMAIN of one of the
//      three built-in domains (admin.go2my.link, for example) — a link back
//      to our own service is never a legitimate destination and could create
//      a redirect loop. This subdomain widening is deliberately scoped to
//      the built-in domains only: a registered custom short domain belongs
//      to a customer, and only the exact host they registered is ours to
//      refuse — a subdomain of THEIR domain is theirs to decide about, not
//      ours.
//   3. g2ml_destinationHostIsAllowed() — the anti-SSRF guard (#100): rejects
//      loopback, link-local/metadata, userinfo (user:pass@), and (by
//      default) private hosts.
//
// Test seam: unit tests run DB-free (see tests/run.php), so this
// function cannot query tblOrgShortDomains from there. Setting
// $GLOBALS['g2ml_link_destination_custom_domains_override'] to an array of
// extra short-domain hostnames makes this function use that array in place
// of the database read — unset (the normal runtime case) means "query
// tblOrgShortDomains as usual". This mirrors the existing
// $GLOBALS['g2ml_dns_txt_lookup_override'] idiom (web/_functions/org.php).
//
// 📖 Reference: web/_functions/security.php — g2ml_sanitiseURL(), g2ml_destinationHostIsAllowed()
// 📖 Reference: https://www.php.net/manual/en/function.parse-url.php
//
// @param  string $rawURL  The destination URL as submitted, untrimmed.
// @return array  ['ok' => bool, 'url' => ?string, 'errorCode' => string,
//                 'error' => string] — on success 'url' is the sanitised
//                 destination, 'errorCode' is '' and 'error' is ''; on
//                 failure 'url' is null and 'errorCode' is one of
//                 'invalid_url', 'own_domain', 'blocked_destination'.
// ============================================================================
/**
 * Check a destination address: it must be a well-formed http or https address, pass the stricter link check, not be one of our own short domains and pass the host guard.
 *
 * @param  string $rawURL  The destination as submitted.
 * @return array           Keys ok, url, errorCode and error, as described above.
 */
#[\NoDiscard('the result says whether the destination may be used and gives the cleaned address; ignoring it skips the check')]
function g2ml_validateLinkDestination(string $rawURL): array
{
    $rawURL = trim($rawURL);

    // Check 1: well-formed http/https URL.
    $sanitisedURL = g2ml_sanitiseURL($rawURL);

    // A malformed address is refused.
    if ($sanitisedURL === false)
    {
        return [
            'ok'        => false,
            'url'       => null,
            'errorCode' => 'invalid_url',
            'error'     => 'Invalid URL format. Please enter a valid HTTP or HTTPS URL.',
        ];
    }

    // Check 1b: the stricter link check (#308). It refuses a host that ends
    // in a number but is not a normal IPv4 address, an odd port, broken
    // `xn--` labels, and (when this PHP has the browser-style parser) anything the browser-style
    // parser cannot read or reads as a different host. Same message as check 1.
    if (g2ml_destinationProblem($sanitisedURL) !== null)
    {
        return [
            'ok'        => false,
            'url'       => null,
            'errorCode' => 'invalid_url',
            'error'     => 'Invalid URL format. Please enter a valid HTTP or HTTPS URL.',
        ];
    }

    // Check 2: not one of our own short domains, and not a subdomain of one
    // of the three built-in domains.
    $parsed  = parse_url($sanitisedURL);
    if (isset($parsed['host'])) // The address has a host.
    {
        $hostFromURL = $parsed['host']; // Use it.
    }
    else // No host (or the address could not be split).
    {
        $hostFromURL = ''; // Treat it as empty.
    }
    $urlHost = strtolower($hostFromURL); // Compare in lower case.

    // Strip a trailing dot — "g2my.link." resolves to the same address as
    // "g2my.link", but as a PHP string it equals neither 'g2my.link' nor
    // '.g2my.link', so without this a link could be typed with a trailing
    // dot to slip past the own-domain check below while still reaching us
    // (#205).
    $urlHost = rtrim($urlHost, '.');

    // Strip www. prefix for comparison — so www.lnks.page matches lnks.page.
    if (strpos($urlHost, 'www.') === 0)
    {
        $urlHost = substr($urlHost, 4);
    }

    // Our three own short domains; the blocked list starts with them.
    $builtInDomains = ['g2my.link', 'go2my.link', 'lnks.page'];
    $blockedDomains = $builtInDomains;

    if (isset($GLOBALS['g2ml_link_destination_custom_domains_override'])
        && is_array($GLOBALS['g2ml_link_destination_custom_domains_override']))
    {
        // Test seam — see the doc block above. No database read happens here.
        foreach ($GLOBALS['g2ml_link_destination_custom_domains_override'] as $overrideDomain)
        {
            $blockedDomains[] = strtolower((string) $overrideDomain);
        }
    }
    else
    {
        $customDomains = dbSelect(
            "SELECT shortDomain FROM tblOrgShortDomains WHERE isActive = 1",
            '',
            []
        );

        // dbSelect() only ever returns array|false, so once false is
        // eliminated the remaining value is guaranteed to be an array — no
        // separate is_array() check is needed. A read failure here carries on
        // with the built-in list only, rather than blocking every destination
        // check on the website and dashboard; it is logged so that it is not
        // silent. The API refuses instead: it sees that a read failed (#434).
        if ($customDomains === false)
        {
            g2ml_serverLog('[Go2My.Link] WARNING: g2ml_validateLinkDestination could not read tblOrgShortDomains; checking against the built-in short domains only.');
        }
        else
        {
            foreach ($customDomains as $row)
            {
                $blockedDomains[] = strtolower($row['shortDomain']);
            }
        }
    }

    // Is the host exactly on the blocked list?
    $isOwnDomain = in_array($urlHost, $blockedDomains, true);

    if ($isOwnDomain === false)
    {
        // Subdomain widening (#205) — built-in domains only; see the doc
        // block above for why a custom domain's subdomains are NOT covered.
        foreach ($builtInDomains as $builtInDomain)
        {
            if (str_ends_with($urlHost, '.' . $builtInDomain))
            {
                $isOwnDomain = true;
                break;
            }
        }
    }

    // Refuse an address on one of our own short domains.
    if ($isOwnDomain)
    {
        return [
            'ok'        => false,
            'url'       => null,
            'errorCode' => 'own_domain',
            'error'     => 'Cannot shorten URLs that point to this service.',
        ];
    }

    // Check 3: anti-SSRF host guard (#100).
    if (g2ml_destinationHostIsAllowed($sanitisedURL) === false)
    {
        return [
            'ok'        => false,
            'url'       => null,
            'errorCode' => 'blocked_destination',
            'error'     => 'That destination is not permitted. Please enter a public HTTP or HTTPS URL.',
        ];
    }

    return [
        'ok'        => true,
        'url'       => $sanitisedURL,
        'errorCode' => '',
        'error'     => '',
    ];
}

// ============================================================================
// ⏱️ A destination check made ahead of the create (#439)
// ============================================================================
/**
 * The answer of the destination check for one address, made before the create.
 *
 * Looking a host up can take seconds. The API's create handlers do it before
 * they take the key's lock, and hand the answer to createShortURL() as the
 * 'checkedDestination' option.
 *
 * Only check() can make one, so the answer in it always comes from really
 * running g2ml_validateLinkDestination() on the address it names. It cannot be
 * made up from text a client sent, and createShortURL() ignores it for any
 * other address. Use it within the same request only.
 */
final class G2mlCheckedDestination // One address and what the check said about it.
{
    /**
     * @param string $asGiven    The address that was checked, without blank ends.
     * @param array  $answer     What g2ml_validateLinkDestination() answered.
     * @param bool   $readFailed True when a database read failed during the check.
     */
    private function __construct( // Private: only check() makes one.
        public readonly string $asGiven, // The address asked about.
        public readonly array $answer, // The check's own answer.
        public readonly bool $readFailed // Some of our short domains could not be read (#434).
    )
    {
    }

    /**
     * Run the destination check on an address and keep what it said.
     *
     * @param  string $longURL  The destination as submitted.
     * @return self
     */
    public static function check(string $longURL): self // The only way to make one.
    {
        $asGiven     = trim($longURL); // As createShortURL() reads it.
        $failedReads = dbFailedReadCount(); // Before the check reads our own domains.
        $answer      = g2ml_validateLinkDestination($asGiven); // The one shared check (#205).

        return new self($asGiven, $answer, dbFailedReadCount() !== $failedReads); // All three, kept together.
    }
}

// ============================================================================
// ✨ createShortURL — Create a new short URL
// ============================================================================
// Creates a new short URL record in tblShortURLs. Generates a unique random
// short code via the sp_generateShortCode stored procedure, validates the
// destination URL, and returns the complete short URL.
//
// Anonymous users have restrictions: no custom suffix, no date ranges,
// no notes, no categories.
//
// 📖 Reference: web/_sql/procedures/sp_generateShortCode.sql
// 📖 Reference: https://www.php.net/manual/en/function.filter-var.php
//
// @param  string $longURL   The destination URL to shorten
// @param  array  $options   Optional overrides:
//   - orgHandle:   (string) Org handle (default: '[default]')
//   - codeLength:  (int) Short code length (default: from settings)
//   - userUID:     (int|null) Creating user's UID (null for anonymous)
//   - title:       (string|null) Link title
//   - categoryID:  (string|null) Category ID
//   - startDate:   (string|null) Start date (ISO 8601 format)
//   - endDate:     (string|null) End date (ISO 8601 format)
//   - notes:       (string|null) Internal notes
//   - customCode:  (string|null) Authenticated-only custom alias (FG-001). When
//                  non-empty it is validated (format + reserved word) and used
//                  verbatim as the short code; a duplicate alias fails with a
//                  clear error and is NEVER silently regenerated. When empty or
//                  absent, a random code is generated as before.
//   - tags:        (string|array|null) Authenticated-only optional tags (FG-002).
//                  A comma-separated string or an array of raw tag strings. Each
//                  is normalised, found-or-created per org, and linked to the new
//                  short URL AFTER it is committed. Tag handling is additive and
//                  fully defensive: a tag failure never rolls back or breaks the
//                  created short URL. Empty/absent = no tags (public path default).
//   - createdVia:  (string|null) Provenance of the create (#39 — public API).
//                  Must be one of the tblShortURLs.createdVia ENUM values
//                  ('web', 'api', 'import', 'admin', 'cuercode'); any other
//                  value (including absent/null) falls back to 'web', which is
//                  the column's own DEFAULT and preserves behaviour for every
//                  caller that predates this option (public create, dashboard
//                  create, existing tests).
//   - createdViaAPIKeyUID: (int|null) FK to tblAPIKeys.apiKeyUID — which API
//                  key minted this code (#39). Only meaningful alongside
//                  createdVia='api'/'cuercode'; null (the column's default)
//                  when absent, exactly like every pre-#39 caller.
//   - qrCodeExternalID:   (int|null) CueRCode's own numeric QR id (#145).
//                  Bound into the existing tblShortURLs.qrCodeExternalID
//                  column; null (the column's default) when absent, which is
//                  every caller before #145.
//   - qrCodeExternalUUID: (string|null) CueRCode's QR UUID (#145). Bound into
//                  the existing tblShortURLs.qrCodeExternalUUID column, which
//                  carries a UNIQUE constraint (UQ_url_qr_uuid). A duplicate
//                  value does NOT fall into the shortCode collision retry —
//                  see Steps 4/5 below — it fails the create outright with
//                  $result['qrUuidTaken'] === true so the API layer can map it
//                  to a distinct HTTP 409. An empty string is treated the same
//                  as absent (null). FORMAT validation (36-char UUID shape) is
//                  the API handler's job — that is the boundary that sees
//                  untrusted client input.
//   - checkedDestination: (G2mlCheckedDestination|null) The destination check,
//                  already made for this request (#439). Used only when it was
//                  made for exactly this address; otherwise, and for anything
//                  that is not one of these, the check is run here as usual.
//   - qrCodeLinkedAt:     (string|null) DATETIME string for the existing
//                  tblShortURLs.qrCodeLinkedAt column (#145); null (the
//                  column's default) when absent.
// @return array  ['success' => bool, 'shortCode' => ?string,
//                 'shortURL' => ?string, 'error' => ?string,
//                 'qrUuidTaken' => ?bool, 'errorCode' => ?string] —
//                 qrUuidTaken is only present and true when the failure was
//                 a qrCodeExternalUUID collision (#145); absent for every
//                 other outcome. errorCode is present only for the three
//                 destination-check failures from g2ml_validateLinkDestination()
//                 (#205) — 'invalid_url', 'own_domain', 'blocked_destination'
//                 — and for 'code_generation_failed' when sp_generateShortCode
//                 itself failed (#197); absent on every other failure and on
//                 success. outcomeUnknown is true when the database
//                 connection was lost while the row was being saved, so the
//                 link may or may not exist (#440); 'error' then says so
//                 (#467).
// ============================================================================
/**
 * Create a short URL record and return its address.
 *
 * @param  string $longURL  The destination address to shorten.
 * @param  array  $options  Optional settings, as described above.
 * @return array            The result keys are described above.
 */
function createShortURL(string $longURL, array $options = []): array
{
    // ========================================================================
    // 📋 Step 1: Require a non-empty URL
    // ========================================================================
    $longURL = trim($longURL);

    // An empty address is refused.
    if ($longURL === '')
    {
        return [
            'success'   => false,
            'shortCode' => null,
            'shortURL'  => null,
            'error'     => 'URL is required.',
        ];
    }

    // ========================================================================
    // 🛡️ Step 2: The shared destination check (#205)
    // ========================================================================
    // Sanitise, refuse our own short domains, refuse internal/metadata hosts
    // — see g2ml_validateLinkDestination() above in this file for the full
    // policy and why this now lives in one place shared with the dashboard
    // edit page and the API's PUT handler.
    // ========================================================================
    // A link made through the API is refused rather than made on a guess (#434).
    $isMadeByAPI = false; // The website and dashboard.

    if (isset($options['createdVia']) && ($options['createdVia'] === 'api' || $options['createdVia'] === 'cuercode')) // Either API route.
    {
        $isMadeByAPI = true;
    }

    // The answer for that refusal. The API's handlers see the failed read and say "try again".
    $notMade = [
        'success'   => false,
        'shortCode' => null,
        'shortURL'  => null,
        'error'     => 'Failed to create the short URL. Please try again.',
    ];

    $checked = null; // No earlier check.

    if (isset($options['checkedDestination'])) // The caller checked ahead (#439).
    {
        $checked = $options['checkedDestination']; // What they handed over.
    }

    if (!($checked instanceof G2mlCheckedDestination) || $checked->asGiven !== $longURL) // None, or not for this address.
    {
        $checked = G2mlCheckedDestination::check($longURL); // Check it now.
    }

    $destinationCheck = $checked->answer; // What the check said.

    // Pass on the refusal from the destination check.
    if ($destinationCheck['ok'] === false)
    {
        return [
            'success'   => false,
            'shortCode' => null,
            'shortURL'  => null,
            'error'     => $destinationCheck['error'],
            'errorCode' => $destinationCheck['errorCode'],
        ];
    }

    // Our own short domains could not all be read, so this address was only
    // checked against the built-in ones (#434).
    if ($isMadeByAPI === true && $checked->readFailed === true) // Checked against the built-in domains only.
    {
        return $notMade;
    }

    // Use the cleaned address from here on.
    $sanitisedURL = $destinationCheck['url'];

    // ========================================================================
    // 📋 Step 3: Extract options
    // ========================================================================
    if (isset($options['orgHandle'])) // The caller supplied this option.
    {
        $orgHandle = $options['orgHandle']; // Use what was supplied.
    }
    else // Not supplied, or supplied as null.
    {
        $orgHandle = '[default]'; // Fall back to the default.
    }
    if (isset($options['userUID'])) // The caller supplied this option.
    {
        $userUID = $options['userUID']; // Use what was supplied.
    }
    else // Not supplied, or supplied as null.
    {
        $userUID = null; // Fall back to the default.
    }
    if (isset($options['title'])) // The caller supplied this option.
    {
        $title = $options['title']; // Use what was supplied.
    }
    else // Not supplied, or supplied as null.
    {
        $title = null; // Fall back to the default.
    }
    if (isset($options['categoryID'])) // The caller supplied this option.
    {
        $categoryID = $options['categoryID']; // Use what was supplied.
    }
    else // Not supplied, or supplied as null.
    {
        $categoryID = null; // Fall back to the default.
    }
    if (isset($options['startDate'])) // The caller supplied this option.
    {
        $startDate = $options['startDate']; // Use what was supplied.
    }
    else // Not supplied, or supplied as null.
    {
        $startDate = null; // Fall back to the default.
    }
    if (isset($options['endDate'])) // The caller supplied this option.
    {
        $endDate = $options['endDate']; // Use what was supplied.
    }
    else // Not supplied, or supplied as null.
    {
        $endDate = null; // Fall back to the default.
    }
    if (isset($options['notes'])) // The caller supplied this option.
    {
        $notes = $options['notes']; // Use what was supplied.
    }
    else // Not supplied, or supplied as null.
    {
        $notes = null; // Fall back to the default.
    }

    // isActive (SEC-RECHECK-01 hardening): a caller may create a link inactive.
    // Default active to preserve behaviour for every existing caller. The value
    // is coerced to 0/1 and BOUND into the INSERT (never a post-insert UPDATE
    // scoped only by shortCode, which — since UQ_shortcode_org is per-org and
    // FG-001 lets a user mint an alias duplicating another org's code — would
    // deactivate a different tenant's live link).
    if (isset($options['isActive'])) // The caller supplied this option.
    {
        $isActiveOption = $options['isActive']; // Use what was supplied.
    }
    else // Not supplied, or supplied as null.
    {
        $isActiveOption = true; // Fall back to the default.
    }
    if ($isActiveOption)
    {
        $isActiveValue = 1;
    }
    else
    {
        $isActiveValue = 0;
    }

    // ========================================================================
    // 🔗 Step 3a: createdVia / createdViaAPIKeyUID (#39 — public API provenance)
    // ========================================================================
    // Validated against the tblShortURLs.createdVia ENUM here in PHP (rather
    // than letting an unrecognised value reach the INSERT) so a caller typo
    // never trips a MySQL data-truncation warning/error — it silently falls
    // back to 'web', the column's own default, which is exactly what every
    // caller before #39 got implicitly.
    //
    // 📖 Reference: web/_sql/schema/020_shorturls_categories_tags.sql (createdVia ENUM)
    // ========================================================================
    $createdViaAllowed = ['web', 'api', 'import', 'admin', 'cuercode'];
    if (isset($options['createdVia'])) // The caller supplied this option.
    {
        $createdViaOption = $options['createdVia']; // Use what was supplied.
    }
    else // Not supplied, or supplied as null.
    {
        $createdViaOption = 'web'; // Fall back to the default.
    }

    // Any value that is not one of the allowed ones becomes 'web'.
    if (!is_string($createdViaOption) || !in_array($createdViaOption, $createdViaAllowed, true))
    {
        $createdViaOption = 'web';
    }

    if (isset($options['createdViaAPIKeyUID'])) // The caller supplied this option.
    {
        $createdViaAPIKeyUIDOption = $options['createdViaAPIKeyUID']; // Use what was supplied.
    }
    else // Not supplied, or supplied as null.
    {
        $createdViaAPIKeyUIDOption = null; // Fall back to the default.
    }

    // A supplied key id is made a whole number.
    if ($createdViaAPIKeyUIDOption !== null)
    {
        $createdViaAPIKeyUIDOption = (int) $createdViaAPIKeyUIDOption;
    }

    // ========================================================================
    // 🔗 Step 3a-2: qrCodeExternalID / qrCodeExternalUUID / qrCodeLinkedAt
    //               (#145 — CueRCode dynamic-QR wiring)
    // ========================================================================
    // These three existing tblShortURLs columns are bound whenever the caller
    // supplies them (the API layer only does so for a verified qr:link-scoped
    // create); every other caller gets NULL, exactly the column defaults.
    // ========================================================================
    if (isset($options['qrCodeExternalID'])) // The caller supplied this option.
    {
        $qrCodeExternalIDOption = $options['qrCodeExternalID']; // Use what was supplied.
    }
    else // Not supplied, or supplied as null.
    {
        $qrCodeExternalIDOption = null; // Fall back to the default.
    }

    // A supplied QR id is made a whole number.
    if ($qrCodeExternalIDOption !== null)
    {
        $qrCodeExternalIDOption = (int) $qrCodeExternalIDOption;
    }

    if (isset($options['qrCodeExternalUUID'])) // The caller supplied this option.
    {
        $qrCodeExternalUUIDOption = $options['qrCodeExternalUUID']; // Use what was supplied.
    }
    else // Not supplied, or supplied as null.
    {
        $qrCodeExternalUUIDOption = null; // Fall back to the default.
    }

    // A supplied QR UUID is made text with blank characters removed.
    if ($qrCodeExternalUUIDOption !== null)
    {
        $qrCodeExternalUUIDOption = trim((string) $qrCodeExternalUUIDOption);

        // An empty UUID counts as not supplied.
        if ($qrCodeExternalUUIDOption === '')
        {
            $qrCodeExternalUUIDOption = null;
        }
    }

    if (isset($options['qrCodeLinkedAt'])) // The caller supplied this option.
    {
        $qrCodeLinkedAtOption = $options['qrCodeLinkedAt']; // Use what was supplied.
    }
    else // Not supplied, or supplied as null.
    {
        $qrCodeLinkedAtOption = null; // Fall back to the default.
    }

    // A supplied link time is made text.
    if ($qrCodeLinkedAtOption !== null)
    {
        $qrCodeLinkedAtOption = (string) $qrCodeLinkedAtOption;
    }

    // Custom alias (FG-001): empty/absent means "generate a random code".
    if (isset($options['customCode'])) // The caller supplied this option.
    {
        $customCodeRaw = $options['customCode']; // Use what was supplied.
    }
    else // Not supplied, or supplied as null.
    {
        $customCodeRaw = ''; // Fall back to the default.
    }
    $customCode = trim((string) $customCodeRaw); // Remove blank characters from both ends of the alias.

    // Any non-empty alias means the custom code is used.
    if ($customCode !== '')
    {
        $useCustomCode = true;
    }
    else
    {
        $useCustomCode = false;
    }

    // Determine code length from options or settings
    if (isset($options['codeLength'])) // The caller chose a code length.
    {
        $codeLength = $options['codeLength']; // Use it as given.
    }
    else // No length chosen, or null.
    {
        $codeLength = (int) getSetting('shortcode.anonymous_length',
            getSetting('shortcode.default_length', 7)); // Use the setting, which is read only now.
    }

    // ========================================================================
    // 🔤 Step 3b: Validate a supplied custom alias (FG-001)
    // ========================================================================
    // When the caller supplies a custom alias, it must pass server-side
    // validation BEFORE we touch the database: the format regex (which also
    // bounds it to the VARCHAR(50) column), then the reserved-word check that
    // stops it shadowing a Component B handler route. A failure here returns a
    // clear validation error and writes no row.
    //
    // 📖 Reference: g2ml_isReservedShortCode() above
    // 📖 Reference: G2ML_CUSTOM_CODE_PATTERN above
    // ========================================================================
    if ($useCustomCode === true)
    {
        if (preg_match(G2ML_CUSTOM_CODE_PATTERN, $customCode) !== 1)
        {
            return [
                'success'   => false,
                'shortCode' => null,
                'shortURL'  => null,
                'error'     => 'Custom alias must be 3 to 50 characters using only letters, numbers, hyphens, and underscores.',
                'field'     => 'custom_code',
                'apiCode'   => 'alias_invalid', // The API's stable name (#360).
            ];
        }

        if (g2ml_isReservedShortCode($customCode) === true)
        {
            return [
                'success'   => false,
                'shortCode' => null,
                'shortURL'  => null,
                'error'     => 'That alias is reserved and cannot be used. Please choose another.',
                'field'     => 'custom_code',
                'apiCode'   => 'alias_reserved', // The API's stable name (#360).
            ];
        }
    }

    // ========================================================================
    // 🔗 Step 3d: Which set of codes does this link use? (#289, D-003)
    // ========================================================================
    // The short domain the new link's address is printed with decides it,
    // so the address we hand back is always one that opens:
    //   • g2my.link (the default organisation, anybody with no organisation,
    //     and a member of an organisation with no verified default short
    //     domain of its own) — the shared codes, where each code is used
    //     once across everybody. The row stores its code in sharedShortCode
    //     as well, and the unique key on that column refuses a second link
    //     with the same code, whoever makes it.
    //   • the organisation's own verified default short domain — the
    //     organisation's own codes only; sharedShortCode stays NULL, so
    //     these codes never use up anybody's g2my.link codes.
    // Worked out once here, before the insert, and used again in Step 6 to
    // build the address, so the two can never disagree.
    //
    // 📖 Reference: g2ml_linkUsesSharedShortCodes() below
    // 📖 Reference: web/_sql/schema/020_shorturls_categories_tags.sql (sharedShortCode)
    // ========================================================================
    $failedReads          = dbFailedReadCount();
    $shortDomain          = getDefaultShortDomain($orgHandle);

    // The fallback g2my.link would put the link on the wrong set of codes and
    // give a wrong address, so stop before anything is saved (#434).
    if ($isMadeByAPI === true && dbFailedReadCount() !== $failedReads)
    {
        return $notMade;
    }

    // Which set of codes the link goes into (Step 3d).
    $usesSharedShortCodes = g2ml_linkUsesSharedShortCodes($orgHandle, $shortDomain);

    // ========================================================================
    // 🎲 + 💾 Steps 4 & 5: Obtain a short code and insert
    // ========================================================================
    // Two paths share one INSERT:
    //
    //   • Random (default): sp_generateShortCode checks for collisions, but
    //     between that check and the INSERT a concurrent create can claim the
    //     same code (a time-of-check to time-of-use race). The UQ_shortcode_org
    //     unique key is the real guard: on a collision the INSERT fails with
    //     MySQL errno 1062 (ER_DUP_ENTRY). We wrap generate → insert in a
    //     bounded retry loop; on a duplicate key we regenerate and retry; on any
    //     other failure, or after the cap, we fail gracefully.
    //
    //   • Custom alias (FG-001): the user picked the code, so we must NOT change
    //     it. We attempt a single insert with the validated alias; a duplicate
    //     key means the alias is already taken and we return a clear error with
    //     NO regeneration and NO random fallback.
    //
    // 📖 Reference: web/_sql/procedures/sp_generateShortCode.sql
    // 📖 Reference: web/_functions/db_query.php — dbInsert(), dbLastErrno()
    // 📖 Reference: https://dev.mysql.com/doc/mysql-errors/8.0/en/server-error-reference.html (1062 = ER_DUP_ENTRY)
    // ========================================================================
    $duplicateKeyErrno    = 1062;
    $shortCode            = null;
    $insertResult         = false;
    $generationFailed     = false;
    $databaseFault        = false; // True when the database itself failed, so trying again can work (#434).
    $outcomeUnknown       = false; // True when the connection was lost, so the row may or may not be saved (#440).
    $customCodeTaken      = false;
    $qrUuidTaken          = false;

    // A custom alias gets exactly one attempt (no regeneration); the random path
    // keeps its bounded retry budget.
    if ($useCustomCode === true)
    {
        $maxAttempts = 1;
    }
    else
    {
        $maxAttempts = 5;
    }

    // Insert SQL is static; only the bound short code changes between attempts.
    // Every identifier is in backticks (house rule for new and changed SQL).
    // 📖 Reference: web/_functions/db_query.php — dbInsert()
    $insertSQL = "INSERT INTO `tblShortURLs`
        (`orgHandle`, `shortCode`, `sharedShortCode`, `destinationURL`, `destinationType`,
         `createdByUserUID`, `title`, `categoryID`, `urlNotes`,
         `startDate`, `endDate`, `isActive`, `createdVia`, `createdViaAPIKeyUID`,
         `qrCodeExternalID`, `qrCodeExternalUUID`, `qrCodeLinkedAt`, `createdAt`, `updatedAt`)
        VALUES
        (?, ?, ?, ?, 'url',
         ?, ?, ?, ?,
         ?, ?, ?, ?, ?,
         ?, ?, ?, NOW(), NOW())";

    // ========================================================================
    // 💎 The limit on switched-on links (#146, #327 — link_limit.php)
    // ========================================================================
    // An organisation's plan limits its members' links together; a signed-in
    // person's links outside any organisation are limited to the Free plan's
    // number; a link with no owner is not limited here. A new link is refused
    // at the limit even if it is to be created switched off.
    //
    // The lock is held from the count until the row is written, so two creates
    // at the same moment cannot both take the last place. It is let go just
    // after the loop below. If the script stops with an error before then, the
    // database lets it go when the connection closes.
    //
    // 📖 Reference: web/Go2My.Link/_functions/link_limit.php
    // ========================================================================
    $limitOwnerUID = null;

    // A known user owns the link for the limit check.
    if ($userUID !== null)
    {
        $limitOwnerUID = (int) $userUID;
    }

    // Ask for a place under the limit; this may hold a database lock.
    $limitGate = g2ml_linkLimitOpen($orgHandle, $limitOwnerUID);

    if ($limitGate['allowed'] === false)
    {
        $refusal = [
            'success'   => false,
            'shortCode' => null,
            'shortURL'  => null,
            // #209: paid plans cannot be bought yet (D-020), so the message
            // must not tell anyone to upgrade.
            'error'     => g2ml_linkLimitMessage($limitGate, 'create'),
        ];

        // Say whether the refusal was because the lock was busy or because the limit was reached.
        if ($limitGate['reason'] === 'busy')
        {
            $refusal['limitBusy'] = true;
        }
        else
        {
            $refusal['limitReached'] = true;
        }

        // Stop here: no link is made.
        return $refusal;
    }

    for ($attempt = 1; $attempt <= $maxAttempts; $attempt++)
    {
        // Obtain a candidate short code: the validated alias verbatim, or a
        // freshly generated random code.
        if ($useCustomCode === true)
        {
            $shortCode = $customCode;
        }
        else
        {
            $spResult = dbCallProcedure(
                'sp_generateShortCode',
                [$orgHandle, $codeLength],
                'si',
                ['@outputCode']
            );

            // sp_generateShortCode used to turn a database error into the
            // same NULL it returns after running out of attempts (#197). The
            // error now reaches dbCallProcedure(), which returns false, so
            // the two cases are logged differently; the visitor's message is
            // unchanged.
            if ($spResult === false)
            {
                g2ml_serverLog('[Go2My.Link] ERROR: sp_generateShortCode — database error while generating a code for org ' . $orgHandle . ' (the MySQL message is in the dbCallProcedure line just before this one).');
                $generationFailed = true;
                $databaseFault    = true; // Not a shortage of codes.
                break;
            }

            // No code came back, so give up.
            if (empty($spResult['@outputCode']))
            {
                g2ml_serverLog('[Go2My.Link] WARNING: sp_generateShortCode — 20 random codes of length ' . $codeLength . ' were all already in use for org ' . $orgHandle . '; consider longer codes.');
                $generationFailed = true;
                break;
            }

            // Use the generated code.
            $shortCode = $spResult['@outputCode'];
        }

        // A link on g2my.link holds its code in sharedShortCode as well; a
        // link on its organisation's own domain leaves it NULL (Step 3d).
        if ($usesSharedShortCodes === true)
        {
            $sharedShortCodeValue = $shortCode;
        }
        else
        {
            $sharedShortCodeValue = null;
        }

        // Build the types string and params array for this candidate.
        // s = string, i = integer (nullable userUID handled as string for NULL)
        $types  = 'ssss';
        $params = [$orgHandle, $shortCode, $sharedShortCodeValue, $sanitisedURL];

        // createdByUserUID (nullable integer)
        if ($userUID !== null)
        {
            $types   .= 'i';
            $params[] = (int) $userUID;
        }
        else
        {
            $types   .= 's';
            $params[] = null;
        }

        // title (nullable string)
        $types   .= 's';
        $params[] = $title;

        // categoryID (nullable string)
        $types   .= 's';
        $params[] = $categoryID;

        // urlNotes (nullable string)
        $types   .= 's';
        $params[] = $notes;

        // startDate (nullable string)
        $types   .= 's';
        $params[] = $startDate;

        // endDate (nullable string)
        $types   .= 's';
        $params[] = $endDate;

        // isActive (bound integer, never interpolated — SEC-RECHECK-01)
        $types   .= 'i';
        $params[] = $isActiveValue;

        // createdVia (bound string; always one of the ENUM values, defaults 'web')
        $types   .= 's';
        $params[] = $createdViaOption;

        // createdViaAPIKeyUID (nullable integer)
        if ($createdViaAPIKeyUIDOption !== null)
        {
            $types   .= 'i';
            $params[] = $createdViaAPIKeyUIDOption;
        }
        else
        {
            $types   .= 's';
            $params[] = null;
        }

        // qrCodeExternalID (nullable integer — #145)
        if ($qrCodeExternalIDOption !== null)
        {
            $types   .= 'i';
            $params[] = $qrCodeExternalIDOption;
        }
        else
        {
            $types   .= 's';
            $params[] = null;
        }

        // qrCodeExternalUUID (nullable string; UNIQUE UQ_url_qr_uuid — #145)
        $types   .= 's';
        $params[] = $qrCodeExternalUUIDOption;

        // qrCodeLinkedAt (nullable DATETIME string — #145)
        $types   .= 's';
        $params[] = $qrCodeLinkedAtOption;

        // Try to write the row.
        $insertResult = dbInsert($insertSQL, $types, $params);

        if ($insertResult !== false)
        {
            // Inserted successfully — leave the loop with this short code.
            break;
        }

        // The insert failed on a duplicate key (1062). Three DIFFERENT unique
        // constraints can produce this SAME errno — UQ_shortcode_org (the
        // code inside this organisation), UQ_url_shared_code (the code on
        // g2my.link, already used by somebody else — #289) and, when
        // qrCodeExternalUUID was supplied, the QR-UUID uniqueness guard
        // (UQ_url_qr_uuid, #145). The first two both mean "this code is
        // taken" and are handled the same way; the QR one must be handled
        // completely differently: a QR-UUID collision means CueRCode's QR is
        // ALREADY linked to a (different) short URL, which regenerating a new
        // random short code would never fix, so it must fail outright rather
        // than fall into the shortCode retry/alias-taken paths below.
        //
        // Disambiguate with a direct, targeted lookup on the QR-UUID itself
        // (never by parsing the driver's error text, which is not a stable
        // contract) — only meaningful when qrCodeExternalUUID was actually
        // supplied, since MySQL never treats two NULLs as equal for a unique
        // key, so a NULL qrCodeExternalUUID can never be the cause of a 1062.
        //
        // 📖 Reference: web/_sql/migrations/009_cuercode_qr_integration.sql (UQ_url_qr_uuid)
        if (dbLastErrno() === $duplicateKeyErrno)
        {
            if ($qrCodeExternalUUIDOption !== null)
            {
                $qrUuidCollisionRow = dbSelectOne(
                    "SELECT urlUID FROM tblShortURLs WHERE qrCodeExternalUUID = ? LIMIT 1",
                    's',
                    [$qrCodeExternalUUIDOption]
                );

                // A row was found, so the duplicate came from the QR UUID: stop and report it. No row, or a failed read, goes on to the short code checks.
                if ($qrUuidCollisionRow !== null && $qrUuidCollisionRow !== false)
                {
                    g2ml_serverLog('[Go2My.Link] INFO: CueRCode qrCodeExternalUUID already linked (1062) — uuid: ' . $qrCodeExternalUUIDOption . ', org: ' . $orgHandle);
                    $qrUuidTaken = true;
                    break;
                }
            }

            // A duplicate-key collision on the short code is handled
            // differently for the two paths: a random code is regenerated
            // and retried; a user-chosen alias must NOT be changed, so we
            // record that it is taken and stop without any fallback.
            if ($useCustomCode === true)
            {
                g2ml_serverLog('[Go2My.Link] INFO: custom alias already taken (1062) — code: ' . $shortCode . ', org: ' . $orgHandle);
                $customCodeTaken = true;
                break;
            }

            // A random code collided: forget it and go round again for a new one.
            g2ml_serverLog('[Go2My.Link] WARNING: short code collision (1062) — code: ' . $shortCode . ', org: ' . $orgHandle . ', attempt ' . $attempt . ' of ' . $maxAttempts);
            $shortCode = null;
            continue;
        }

        // Error numbers that mean the database refused a value itself (empty,
        // out of range, cut short, wrong kind, too long). Those would fail
        // every time; any other failure is the database's own (#434).
        if (!in_array(dbLastErrno(), [1048, 1264, 1265, 1292, 1366, 1406], true))
        {
            $databaseFault = true;
        }

        // The connection was lost while saving: the answer never came, so the
        // row may be there (#440).
        if (in_array(dbLastErrno(), G2ML_DB_LOST_CONNECTION_ERRORS, true)) // A lost connection.
        {
            $outcomeUnknown = true; // The caller must not call it "nothing made".
        }

        // Any other insert failure ends the attempts.
        g2ml_serverLog('[Go2My.Link] ERROR: Failed to insert short URL (non-duplicate) — code: ' . $shortCode . ', org: ' . $orgHandle);
        break;
    }

    // The row is written (or was not): let the next request count.
    g2ml_linkLimitClose($limitGate);

    // A QR UUID that is already linked to another short URL gets its own
    // distinguishable error and NEVER falls back to a random-code retry
    // (#145) — checked first since the qrUuidTaken path always takes
    // precedence over a same-attempt customCodeTaken flag (see the collision
    // handling above: only one of the two flags can ever be set per create).
    if ($qrUuidTaken === true)
    {
        return [
            'success'     => false,
            'shortCode'   => null,
            'shortURL'    => null,
            'error'       => 'That QR code is already linked to a short URL.',
            'qrUuidTaken' => true,
        ];
    }

    // A taken custom alias gets its own clear error and never falls back to a
    // random code.
    if ($customCodeTaken === true)
    {
        return [
            'success'   => false,
            'shortCode' => null,
            'shortURL'  => null,
            'error'     => 'That alias is already taken. Please choose another.',
            'field'     => 'custom_code',
            'apiCode'   => 'alias_taken', // The API's stable name (#360).
        ];
    }

    if ($generationFailed === true)
    {
        // The visitor sees the same message whatever the cause. 'errorCode'
        // lets a caller recognise a code-generation failure without parsing
        // the error text; the log lines above say which cause it was (#197).
        // Existing callers ignore an array key they do not read, so this is
        // additive.
        return [
            'success'   => false,
            'shortCode' => null,
            'shortURL'  => null,
            'error'     => 'Failed to generate a unique short code. Please try again.',
            'errorCode' => 'code_generation_failed',
            'databaseFault' => $databaseFault, // The API answers 503 when true (#434).
        ];
    }

    // No attempt wrote a row: refuse.
    if ($insertResult === false)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: Failed to create short URL after ' . $maxAttempts . ' attempt(s) — org: ' . $orgHandle);

        // The words for whoever is waiting. After a lost connection the link may
        // be there, so "try again" alone could make a second one (#467). The
        // API has its own words and reads outcomeUnknown instead.
        if ($outcomeUnknown !== true) // Nothing was saved.
        {
            $failureWords = 'Failed to create the short URL. Please try again.'; // The usual words.
        }
        elseif ($userUID !== null) // Signed in: there is a list to look at.
        {
            $failureWords = g2ml_words('links.create_unknown', 'We could not confirm whether your link was saved. Check your list of links before you try again, so that you do not make a second one.');
        }
        else // A visitor has no list.
        {
            $failureWords = g2ml_words('links.create_unknown_visitor', 'We could not confirm whether your link was saved, so we have no short address to show you. You can try again. If the first one was saved, you will have made a second link.');
        }

        // Refuse with those words.
        return [
            'success'   => false,
            'shortCode' => null,
            'shortURL'  => null,
            'error'     => $failureWords,
            'databaseFault' => $databaseFault, // The API answers 503 when true (#434).
            'outcomeUnknown' => $outcomeUnknown, // The API says "check first" when true (#440).
        ];
    }

    // ========================================================================
    // 🔗 Step 6: Build the full short URL
    // ========================================================================
    // $shortDomain was worked out in Step 3d, and decided which set of codes
    // the link went into, so this address is always one that opens.
    $shortURL = 'https://' . $shortDomain . '/' . $shortCode;

    // ========================================================================
    // 🏷️ Step 6b: Attach optional tags (authenticated dashboard — FG-002)
    // ========================================================================
    // Tags are additive metadata supplied only by the authenticated dashboard.
    // They are found-or-created per organisation and linked via tblShortURLTags.
    // This runs AFTER the short URL row is committed (the insert_id is the
    // urlUID) and is fully defensive: any tag failure is logged and swallowed so
    // it can never roll back or break the created short URL. The anonymous /
    // public create path never sets 'tags', so this is a no-op there.
    //
    // 📖 Reference: g2ml_attachTagsToShortURL() above
    // ========================================================================
    if (isset($options['tags'])) // The caller supplied this option.
    {
        $tagsOption = $options['tags']; // Use what was supplied.
    }
    else // Not supplied, or supplied as null.
    {
        $tagsOption = null; // Fall back to the default.
    }

    // Attach tags only when some were given as text or a list and the row was written.
    if (($tagsOption !== null)
        && (is_string($tagsOption) || is_array($tagsOption))
        && is_int($insertResult)
        && $insertResult > 0)
    {
        try
        {
            g2ml_attachTagsToShortURL((int) $insertResult, $orgHandle, $tagsOption);
        }
        catch (Throwable $tagAttachError)
        {
            g2ml_serverLog('[Go2My.Link] WARNING: tag attach failed for URL ' . $insertResult . ': ' . $tagAttachError->getMessage());
        }
    }

    // ========================================================================
    // 📊 Step 7: Log the creation activity
    // ========================================================================
    logActivity('create_link', 'success', 201, [
        'orgHandle'      => $orgHandle,
        'shortCode'      => $shortCode,
        'destinationURL' => $sanitisedURL,
    ]);

    // ========================================================================
    // ✅ Step 8: Return success
    // ========================================================================
    return [
        'success'   => true,
        'shortCode' => $shortCode,
        'shortURL'  => $shortURL,
        'error'     => null,
    ];
}

// ============================================================================
// ⏱️ g2ml_anonymousLinkReserve — The home page link form's limit, per address
// ============================================================================
// Counts links made from this IP address in tblFormAttempts (as a keyed hash,
// see web/_functions/form_rate_limit.php) and takes a place before the link is
// made. It used to count 'create_link' rows in tblActivityLog, which is not
// written for a Do Not Track or Global Privacy Control visitor, or when
// analytics.log_activity is off, so the limit did not apply to them (#332).
//
// The caller hands the place back with g2ml_formRateLimitRelease() when no
// link was made. If the count cannot be taken the answer is 'unavailable' and
// the caller must refuse: this is the only limit on strangers making links
// when no CAPTCHA keys are set.
//
// A setting of 0 refuses every link, as it did before #332.
//
// @return array  ['outcome' => 'allowed'|'limited'|'unavailable',
//                 'attemptUID' => int|null,
//                 'hourlyCount' => int, 'dailyCount' => int]
// ============================================================================
/**
 * Take a place under the hourly and daily limits for links made from this address.
 *
 * @return array  Keys outcome, attemptUID, hourlyCount and dailyCount.
 */
#[\NoDiscard('the link must not be made unless this says allowed')]
function g2ml_anonymousLinkReserve(): array
{
    $reservation = [
        'outcome'    => 'unavailable',
        'attemptUID' => null,
        'counts'     => [],
    ];

    // Take a place when the limiter is loaded; without it the answer stays 'unavailable'.
    if (function_exists('g2ml_formRateLimitReserve'))
    {
        $reservation = g2ml_formRateLimitReserve('anonymous_link', [
            3600  => (int) getSetting('ratelimit.anonymous_per_hour', 10),
            86400 => (int) getSetting('ratelimit.anonymous_per_day', 50),
        ]);
    }

    // The count for the last hour, or 0 when the limiter gave none.
    if (isset($reservation['counts'][3600])) // A count for the hour was given.
    {
        $hourlyCountValue = $reservation['counts'][3600]; // Use it.
    }
    else // None given.
    {
        $hourlyCountValue = 0; // Count none.
    }

    // The count for the last day, or 0 when the limiter gave none.
    if (isset($reservation['counts'][86400])) // A count for the day was given.
    {
        $dailyCountValue = $reservation['counts'][86400]; // Use it.
    }
    else // None given.
    {
        $dailyCountValue = 0; // Count none.
    }

    return [
        'outcome'     => $reservation['outcome'],
        'attemptUID'  => $reservation['attemptUID'],
        'hourlyCount' => $hourlyCountValue,
        'dailyCount'  => $dailyCountValue,
    ];
}

// ============================================================================
// 🌐 getDefaultShortDomain — Get the default short domain for an org
// ============================================================================
// Queries tblOrgShortDomains for the default active AND VERIFIED short domain
// of the given organisation. Falls back to 'g2my.link'.
//
// #166: this MUST mirror the redirect resolver's acceptance condition exactly.
// The resolver (web/G2My.Link/_functions/domain_resolver.php) only serves a
// short domain when `verificationStatus = 'verified' AND isActive = 1`. If we
// minted short URLs on a merely-active-but-unverified default domain, the
// resolver would then refuse to serve them -> dead links. Requiring
// verificationStatus = 'verified' here can only PREVENT dead links: any domain
// that currently resolves already satisfies this (it could not resolve
// otherwise), so grandfathered/migrated domains — which migration 013 marks
// verified so they keep resolving — are unaffected. When no verified default
// domain exists we fall back to 'g2my.link', which is always routable.
//
// @param  string $orgHandle  The organisation handle
// @return string             The short domain (e.g., 'g2my.link', 'camsda.link')
// ============================================================================
/**
 * Give an organisation's default short domain, which must be verified and switched on, or g2my.link when it has none.
 *
 * @param  string $orgHandle  The organisation.
 * @return string             The short domain.
 */
function getDefaultShortDomain(string $orgHandle): string
{
    $row = dbSelectOne(
        "SELECT shortDomain
         FROM tblOrgShortDomains
         WHERE orgHandle = ?
           AND isDefault = 1
           AND isActive = 1
           AND verificationStatus = 'verified'
         LIMIT 1",
        's',
        [$orgHandle]
    );

    // Use the domain when one was found and it is not empty.
    if ($row !== null && $row !== false && !empty($row['shortDomain']))
    {
        return $row['shortDomain'];
    }

    // Fallback to the default domain
    return 'g2my.link';
}

// ============================================================================
// 🔗 g2ml_linkUsesSharedShortCodes — does a new link use the g2my.link codes?
// ============================================================================
// Owner decision D-003 (#289): a member of an organisation that has no short
// web address of its own gets g2my.link links that work like anybody
// else's, and each code on g2my.link is used only once across everybody. An
// organisation WITH its own verified default short domain keeps its own set
// of codes on that domain.
//
// The answer follows the domain the link's address is printed with (from
// getDefaultShortDomain() above), so the address handed back always opens:
// a link printed as g2my.link/CODE must be findable by the g2my.link lookup,
// which reads tblShortURLs.sharedShortCode. The default organisation always
// uses the shared codes, whatever its domain rows say, because g2my.link IS
// its domain.
//
// Pure function — no database access — so the unit suite can test it.
//
// @param  string $orgHandle    The organisation the link belongs to.
// @param  string $shortDomain  What getDefaultShortDomain($orgHandle) returned.
// @return bool                 True: store the code in sharedShortCode too.
// ============================================================================
/**
 * Say whether a new link's code is also stored as a shared g2my.link code.
 *
 * @param  string $orgHandle    The organisation the link belongs to.
 * @param  string $shortDomain  The domain the link's address is printed with.
 * @return bool                 True when the code goes in sharedShortCode too.
 */
function g2ml_linkUsesSharedShortCodes(string $orgHandle, string $shortDomain): bool
{
    if ($orgHandle === '[default]')
    {
        return true;
    }

    // A link printed on g2my.link uses the shared codes.
    if (strtolower($shortDomain) === 'g2my.link')
    {
        return true;
    }

    return false;
}

// ============================================================================
// 🔍 g2ml_findLinkForInfo — find the link the public info page describes
// ============================================================================
// The info page (/info/CODE, or a pasted short address) must show the same
// link that following the address would open, so this mirrors the redirect
// lookup in web/_sql/procedures/sp_lookupShortURL.sql (#289):
//   • no domain, or g2my.link — the shared g2my.link codes (sharedShortCode),
//     whichever organisation owns the link. Before #289 this looked only at
//     the default organisation's links, so an organisation member's link
//     was "not found" here.
//   • an organisation's own domain — only when that domain is verified and
//     active (the same rule the redirect uses, #91); then the code is looked
//     up among that organisation's own links. An unverified domain finds
//     nothing, exactly as following the address would.
//
// Every query is a prepared statement and every identifier is in backticks.
//
// @param  string $shortCode     A code already checked by
//                               g2ml_infoNormaliseShortCode().
// @param  string $lookupDomain  The pasted address's domain in lower case, or
//                               '' for g2my.link / a bare code.
// @return array|null            The link row plus 'shortDomain' (the domain to
//                               show it with), or null when there is none.
// ============================================================================
/**
 * Find the link the public info page describes, the same one that following the address would open.
 *
 * @param  string $shortCode     A code already checked by g2ml_infoNormaliseShortCode().
 * @param  string $lookupDomain  The pasted address's domain in lower case, or ''.
 * @return array|null            The link row plus 'shortDomain', or null when there is none.
 */
function g2ml_findLinkForInfo(string $shortCode, string $lookupDomain): ?array
{
    $selectColumns = "SELECT s.`shortCode`, s.`destinationURL`, s.`destinationType`,
                s.`isActive`, s.`title`, s.`createdAt`,
                s.`startDate`, s.`endDate`, s.`orgHandle`, s.`staffDisabledAt`,
                c.`categoryName`
         FROM `tblShortURLs` s
         LEFT JOIN `tblCategories` c ON s.`categoryID` = c.`categoryID` AND c.`orgHandle` = s.`orgHandle`";

    // By default look up the shared g2my.link codes.
    $useSharedCodes = true;
    $domainOrg      = '';
    $displayDomain  = 'g2my.link';

    // A domain was given: find which organisation owns it, if it is verified and switched on.
    if ($lookupDomain !== '')
    {
        $domainRow = dbSelectOne(
            "SELECT `orgHandle`
             FROM `tblOrgShortDomains`
             WHERE `shortDomain` = ?
               AND `verificationStatus` = 'verified'
               AND `isActive` = 1
             LIMIT 1",
            's',
            [$lookupDomain]
        );

        // No such verified, active domain (or a failed read): nothing is found.
        if ($domainRow === null || $domainRow === false)
        {
            return null;
        }

        // An organisation's own domain looks only among that organisation's own codes.
        if ((string) $domainRow['orgHandle'] !== '[default]')
        {
            $useSharedCodes = false;
            $domainOrg      = (string) $domainRow['orgHandle'];
            $displayDomain  = $lookupDomain;
        }
    }

    // Look the code up among the shared codes or the organisation's own codes.
    if ($useSharedCodes === true)
    {
        $linkRow = dbSelectOne(
            $selectColumns . " WHERE s.`sharedShortCode` = ? AND " . g2ml_linkNotErasedSQL('s') . " LIMIT 1", // Not an erased link (#447).
            's',
            [$shortCode]
        );
    }
    else
    {
        $linkRow = dbSelectOne(
            $selectColumns . " WHERE s.`shortCode` = ? AND s.`orgHandle` = ? AND " . g2ml_linkNotErasedSQL('s') . " LIMIT 1", // Not an erased link (#447).
            'ss',
            [$shortCode, $domainOrg]
        );
    }

    // No row, or a failed read: nothing found.
    if ($linkRow === null || $linkRow === false)
    {
        return null;
    }

    // Add the domain the link should be shown with.
    $linkRow['shortDomain'] = $displayDomain;

    return $linkRow;
}
