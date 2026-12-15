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
 * 🕵️ Go2My.Link — Do Not Track (DNT) & Global Privacy Control (GPC)
 * ============================================================================
 *
 * Provides functions to detect and respect user privacy preferences via the
 * DNT header (Do Not Track) and Sec-GPC header (Global Privacy Control).
 *
 * Dependencies: settings.php (getSetting()), cookie_consent.php (optional)
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @version    0.7.0
 * @since      Phase 6
 *
 * 📖 References:
 *     - DNT:     https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/DNT
 *     - Sec-GPC: https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Sec-GPC
 *     - GPC spec: https://globalprivacycontrol.github.io/gpc-spec/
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
// 🕵️ Detect DNT / GPC Headers
// ============================================================================

/**
 * Check whether the user has sent a Do Not Track (DNT) or Global Privacy
 * Control (Sec-GPC) header.
 *
 * @return bool  True if DNT=1 or Sec-GPC=1 is present
 *
 * 📖 Reference: https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/DNT
 */
function g2ml_detectDNT(): bool
{
    // HTTP_DNT: "1" = do not track, "0" = allow tracking
    if (isset($_SERVER['HTTP_DNT'])) // The browser sent a DNT header.
    {
        $dnt = $_SERVER['HTTP_DNT']; // Keep its value.
    }
    else // No DNT header.
    {
        $dnt = null; // Nothing to test.
    }

    // The browser asked not to be tracked.
    if ($dnt === '1')
    {
        return true;
    }

    // Sec-GPC: "1" = user opts out of data sharing/selling (GPC spec)
    if (isset($_SERVER['HTTP_SEC_GPC'])) // The browser sent a Sec-GPC header.
    {
        $gpc = $_SERVER['HTTP_SEC_GPC']; // Keep its value.
    }
    else // No Sec-GPC header.
    {
        $gpc = null; // Nothing to test.
    }

    // The browser sent the Global Privacy Control signal.
    if ($gpc === '1')
    {
        return true;
    }

    return false;
}

// ============================================================================
// 🔍 Should Track Decision
// ============================================================================

/**
 * Determine whether tracking (activity logging, analytics cookies) is allowed
 * for the current request.
 *
 * Logic:
 *   1. If `compliance.always_assume_dnt` = true → never track
 *   2. If `analytics.respect_dnt` = true AND DNT/GPC detected → don't track
 *   3. Otherwise → allow tracking
 *
 * @return bool  True if tracking IS allowed; false if it should be suppressed
 */
function g2ml_shouldTrack(): bool
{
    // Setting: always assume DNT (maximum privacy mode)
    if (function_exists('getSetting'))
    {
        $alwaysAssumeDNT = getSetting('compliance.always_assume_dnt', false);

        // Maximum privacy mode: never track.
        if ($alwaysAssumeDNT)
        {
            return false;
        }

        // Setting: respect DNT header
        $respectDNT = getSetting('analytics.respect_dnt', true);

        // Otherwise follow the visitor's header when the setting says to respect it.
        if ($respectDNT && g2ml_detectDNT())
        {
            return false;
        }
    }

    return true;
}

/**
 * Should the short-link redirect write a detailed record of this visit (a
 * row in tblActivityLog, with the IP address, browser and so on)?
 *
 * No when activity logging (analytics.log_activity) is off, or when
 * g2ml_shouldTrack() says this visitor is not to be tracked: Do Not Track or
 * Global Privacy Control with analytics.respect_dnt on, or
 * compliance.always_assume_dnt on.
 *
 * This is the same test logActivity() applies, so the redirect and the
 * logger always agree. Before #256 the redirect looked only at the DNT
 * header, so a visitor sending Global Privacy Control still had their IP
 * address looked up for a location, although nothing was then logged.
 *
 * When this says no, the redirect still counts the click, in that day's
 * total only (web/_functions/analytics.php,
 * g2ml_analyticsCountUnloggedClick(); #243 decision 30, D-044), and looks
 * nothing up about the visitor.
 *
 * @return bool  True when a detailed record may be written.
 */
function g2ml_redirectShouldLog(): bool
{
    if (function_exists('getSetting'))
    {
        $loggingEnabled = getSetting('analytics.log_activity', true);

        // Logging is switched off in the settings: write no detailed record.
        if ($loggingEnabled === false)
        {
            return false;
        }
    }

    return g2ml_shouldTrack();
}

// ============================================================================
// 🍪 Cookie Category Permission Check
// ============================================================================

/**
 * Check whether a specific cookie category is allowed for the current visitor.
 *
 * - Essential cookies are ALWAYS allowed (required for site operation).
 * - Non-essential cookies are refused if:
 *   a) DNT/GPC is active (see g2ml_shouldTrack()), OR
 *   b) the visitor refused that category, OR
 *   c) the visitor has not chosen yet and the cookie banner is switched on
 *      (privacy by default, #345, D-061; every country is treated alike).
 * With the banner switched off by an administrator and no choice made,
 * non-essential cookies are allowed.
 *
 * @param  string $category  Cookie category: 'essential', 'analytics', 'functional', 'marketing'
 * @return bool              True if cookies in this category are permitted
 */
function g2ml_isCookieAllowed(string $category): bool
{
    // Essential cookies are always permitted
    if ($category === 'essential')
    {
        return true;
    }

    // If tracking is suppressed (DNT/GPC active), block non-essential cookies
    if (!g2ml_shouldTrack())
    {
        return false;
    }

    // Without the consent functions no choice can be known, so nothing optional is set.
    if (!function_exists('g2ml_getConsentStatus'))
    {
        return false; // Refused.
    }

    // What the visitor chose for this category, if anything.
    $consent = g2ml_getConsentStatus($category);

    // A choice has been made: follow it.
    if ($consent !== null)
    {
        return $consent; // The visitor's answer.
    }

    // No choice yet. Without settings the banner counts as switched on.
    if (!function_exists('getSetting'))
    {
        return false; // Refused.
    }

    // Allowed only when the administrator has switched the banner off.
    return !getSetting('compliance.cookie_consent_enabled', true);
}
