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
 * 🌐 Go2My.Link — Domain Resolver (Component B)
 * ============================================================================
 *
 * Resolves incoming request domains to organisation handles and provides
 * fallback URL logic for the redirect engine.
 *
 * Functions:
 *   - getOrgByDomain()        — Map a request domain to an org handle
 *   - getDomainFallbackURL()  — Get the fallback URL cascade for an org
 *   - getOrgFavicon()         — Get the org-specific favicon path
 *
 * Dependencies: db_query.php, settings.php (loaded via page_init.php)
 *
 * @package    Go2My.Link
 * @subpackage ComponentB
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
else // Not reported.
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

// ============================================================================
// 🌐 getOrgByDomain — Map a request domain to an organisation handle
// ============================================================================
// Looks up tblOrgShortDomains to find which organisation owns the requesting
// domain. Falls back to '[default]' only when NO domain row exists at all
// (i.e. this is the system's own default host, g2my.link, or a stray/unknown
// host) — mirrors the same three-way outcome as sp_lookupShortURL (#91):
//
//   1. No row for this host at all  → '[default]'.
//   2. A row exists, verified+active → that org's handle.
//   3. A row exists but NOT verified+active → null. SECURITY: an org that has
//      merely claimed a host (by adding it in the dashboard) but has not yet
//      proven DNS control must NEVER be treated as '[default]', nor as any
//      other org — callers must check for null and skip org-specific
//      behaviour rather than assuming a string org handle.
//
// 📖 Reference: https://www.php.net/manual/en/mysqli-stmt.bind-param.php
//
// @param  string $domain  The request domain (e.g., 'g2my.link', 'camsda.link')
// @return string|null     The org handle (e.g., '[default]', 'camsda'), or
//                         null when the host is claimed but not yet verified
// ============================================================================
/**
 * Map a request domain to the organisation handle that owns it.
 *
 * @param  string $domain  The request domain (for example 'g2my.link').
 * @return string|null     The org handle, '[default]' when no row claims the
 *                         host or the database failed, or null when the host is
 *                         claimed but not yet verified and active.
 */
function getOrgByDomain(string $domain): ?string
{
    // Normalise domain — lowercase, strip www. prefix
    // 📖 Reference: https://www.php.net/manual/en/function.strtolower.php
    $domain = strtolower(trim($domain));

    // A leading "www." is removed so www and non-www hosts match the same row.
    if (strpos($domain, 'www.') === 0)
    {
        $domain = substr($domain, 4);
    }

    // Query tblOrgShortDomains for ANY row matching this host (not filtered
    // by isActive here — the verification-status check below needs to see an
    // unverified/inactive claim too, in order to distinguish it from "no row
    // at all").
    $row = dbSelectOne(
        "SELECT orgHandle, verificationStatus, isActive
         FROM tblOrgShortDomains
         WHERE shortDomain = ?
         LIMIT 1",
        's',
        [$domain]
    );

    // No row or a database failure: treat the host as the default organisation's.
    if ($row === null || $row === false)
    {
        // No custom short domain claims this host — default organisation.
        return '[default]';
    }

    // The claim is verified and switched on, so this organisation owns the host.
    if ($row['verificationStatus'] === 'verified' && (int) $row['isActive'] === 1)
    {
        return $row['orgHandle'];
    }

    // Claimed but not verified+active — never leak into '[default]' or any
    // org's namespace.
    return null;
}

// ============================================================================
// 🔗 getDomainFallbackURL — Get the fallback URL for an organisation
// ============================================================================
// Implements the fallback URL cascade:
//   1. Category fallback URL (if categoryID provided)
//   2. Organisation fallback URL (tblOrganisations.orgFallbackURL)
//   3. System setting (redirect.fallback_url)
//   4. Hardcoded default (https://go2my.link)
//
// @param  string      $orgHandle   The organisation handle
// @param  string|null $categoryID  Optional category ID for category-level fallback
// @return string                   The fallback URL
// ============================================================================
/**
 * Get the URL to send a visitor to when a short link cannot be used.
 *
 * Tries the category's own URL, then the organisation's, then the system
 * setting, then the fixed default, and returns the first one that has a value.
 *
 * @param  string      $orgHandle   The organisation handle.
 * @param  string|null $categoryID  Optional category ID for the category-level URL.
 * @return string                   The fallback URL.
 */
function getDomainFallbackURL(string $orgHandle, ?string $categoryID = null): string
{
    // 🏷️ Step 1: Try category-specific fallback URL
    if ($categoryID !== null && $categoryID !== '')
    {
        // Read the category's own fallback address, for this organisation only.
        $catRow = dbSelectOne(
            "SELECT categoryFallbackURL
             FROM tblCategories
             WHERE categoryID = ?
               AND orgHandle = ?
               AND isActive = 1
             LIMIT 1",
            'ss',
            [$categoryID, $orgHandle]
        );

        // The category has a non-empty fallback address, so use it.
        if ($catRow !== null
            && $catRow !== false
            && !empty($catRow['categoryFallbackURL']))
        {
            return $catRow['categoryFallbackURL'];
        }
    }

    // 🏢 Step 2: Try organisation-specific fallback URL
    $orgRow = dbSelectOne(
        "SELECT orgFallbackURL
         FROM tblOrganisations
         WHERE orgHandle = ?
           AND isActive = 1
         LIMIT 1",
        's',
        [$orgHandle]
    );

    // The organisation has a non-empty fallback address, so use it.
    if ($orgRow !== null
        && $orgRow !== false
        && !empty($orgRow['orgFallbackURL']))
    {
        return $orgRow['orgFallbackURL'];
    }

    // ⚙️ Step 3: System default from settings
    // 📖 Reference: settings.php — getSetting() with scope cascade
    $systemFallback = getSetting('redirect.fallback_url', 'https://go2my.link');

    // The system setting has a value (not empty and not null), so use it.
    if ($systemFallback !== '' && $systemFallback !== null)
    {
        return $systemFallback;
    }

    // 🔒 Step 4: Hardcoded absolute last resort
    return 'https://go2my.link';
}

// ============================================================================
// 🎨 getOrgFavicon — Get the organisation-specific favicon path
// ============================================================================
// Returns the relative path to the org's logo/favicon from the _uploads/
// directory, or null if no custom favicon is configured.
//
// @param  string      $orgHandle  The organisation handle
// @return string|null             Relative path within _uploads/, or null
// ============================================================================
/**
 * Get the organisation's own favicon path, if it has one.
 *
 * @param  string      $orgHandle  The organisation handle.
 * @return string|null             Path inside _uploads/, or null when there is none.
 */
function getOrgFavicon(string $orgHandle): ?string
{
    // The default organisation and an empty handle never have a custom favicon.
    if ($orgHandle === '' || $orgHandle === '[default]')
    {
        return null;
    }

    // Read the logo path of the active organisation with this handle.
    $orgRow = dbSelectOne(
        "SELECT orgLogoPath
         FROM tblOrganisations
         WHERE orgHandle = ?
           AND isActive = 1
         LIMIT 1",
        's',
        [$orgHandle]
    );

    // The organisation has a non-empty logo path, so use it.
    if ($orgRow !== null
        && $orgRow !== false
        && !empty($orgRow['orgLogoPath']))
    {
        return $orgRow['orgLogoPath'];
    }

    // No row, a database failure, or no logo path set: no custom favicon.
    return null;
}
