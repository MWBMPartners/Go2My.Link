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
 * 🍪 Go2My.Link — Cookie Consent Functions
 * ============================================================================
 *
 * Manages GDPR/CCPA cookie consent: recording, retrieving, revoking,
 * jurisdiction detection, and consent version validation.
 *
 * Consent categories: essential, analytics, functional, marketing
 * Consent is stored in tblConsentRecords with full audit trail.
 *
 * Dependencies: db_connect.php (getDB()), db_query.php, settings.php,
 *               security.php (g2ml_getClientIP())
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @version    0.7.0
 * @since      Phase 6
 *
 * 📖 References:
 *     - GDPR Art 7: https://gdpr-info.eu/art-7-gdpr/
 *     - ePrivacy:   https://eur-lex.europa.eu/eli/dir/2002/58/oj
 *     - CCPA:       https://oag.ca.gov/privacy/ccpa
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

// g2ml_serverLog(): the server's log, with e-mail addresses masked (#347)
require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php';

// Makes values fit their database columns, so a row is never refused (#331)
require_once __DIR__ . DIRECTORY_SEPARATOR . 'text_fit.php';

// The display choice moves between the cookie and the session with the answer (#354)
require_once __DIR__ . DIRECTORY_SEPARATOR . 'display.php';

// ============================================================================
// 📋 Get Consent Status for a Category
// ============================================================================

/**
 * The browser's own choice for one cookie category.
 *
 * The answer comes from the consent cookie (g2ml_readConsentCookie()), which
 * belongs to this browser. The database keeps the record of every choice, but
 * it is not used here: before #345 it was looked up by the session ID, which
 * changes every 30 minutes and when the browser closes, so the choice was
 * forgotten and the banner came back.
 *
 * @param  string    $type  Consent type: 'essential', 'analytics', 'functional', 'marketing'
 * @return bool|null        true = consented, false = refused, null = no choice yet
 */
function g2ml_getConsentStatus(string $type): ?bool
{
    // Only these four categories exist.
    $validTypes = ['essential', 'analytics', 'functional', 'marketing'];

    // An unknown category has no answer.
    if (!in_array($type, $validTypes, true))
    {
        return null;
    }

    // Essential cookies are always consented
    if ($type === 'essential')
    {
        return true;
    }

    // What this browser chose, if it has chosen.
    $choice = g2ml_readConsentCookie();

    // No usable consent cookie: no choice has been made.
    if ($choice === null)
    {
        return null; // No answer.
    }

    // The stored yes or no for this category.
    return $choice[$type];
}

// ============================================================================
// 🍪 The Consent Cookie (#345, D-061)
// ============================================================================
// One small, strictly necessary cookie remembers the choice itself. Its value
// looks like "1.0:f1:a0:m0": the policy version, then yes (1) or no (0) for
// functional, analytics and marketing. A visitor who edits it only changes
// their own choice, so it is not signed.

/**
 * The consent cookie's name. Test copies use their own name, as the session
 * cookie does, so the live site's cookie is never mistaken for theirs.
 *
 * @param  string $environment  From g2ml_getEnvironment().
 * @return string
 */
function g2ml_consentCookieName(string $environment): string
{
    // A test copy (alpha, beta, release candidate).
    if (function_exists('g2ml_isTestEnvironment') && g2ml_isTestEnvironment($environment))
    {
        // Its name ends with the copy's own name.
        return 'g2ml_consent_' . $environment;
    }

    // The live site and a local machine.
    return 'g2ml_consent';
}

/**
 * The consent cookie's name for the running request.
 *
 * @return string
 */
function g2ml_currentConsentCookieName(): string
{
    // Without environment detection (a unit test, say) use the plain name.
    $environment = 'production';

    // Ask which copy is running when that can be known.
    if (function_exists('g2ml_getEnvironment'))
    {
        $environment = g2ml_getEnvironment(); // The running copy's name.
    }

    // Work the name out from the copy.
    return g2ml_consentCookieName($environment);
}

/**
 * The policy version a choice must have been made under to still count.
 *
 * @return string
 */
function g2ml_currentConsentVersion(): string
{
    // The version used when there are no settings to read.
    $version = '1.0';

    // The administrator can raise the version to ask everybody again.
    if (function_exists('getSetting'))
    {
        $version = (string) getSetting('compliance.consent_version', '1.0'); // The administrator's version.
    }

    // Hand the version back as text.
    return $version;
}

/**
 * Turn a choice into the consent cookie's value.
 *
 * @param  string $version  Policy version.
 * @param  array  $choices  'functional', 'analytics', 'marketing' => bool.
 * @return string           For example "1.0:f1:a0:m0".
 */
function g2ml_encodeConsentCookie(string $version, array $choices): string
{
    // The value starts with the policy version.
    $value = $version;

    // Each category has a one-letter mark in a fixed order.
    foreach (['functional' => 'f', 'analytics' => 'a', 'marketing' => 'm'] as $category => $letter)
    {
        // A category counts as refused unless it is exactly true.
        $mark = '0';

        // An accepted category is marked with 1.
        if (isset($choices[$category]) && $choices[$category] === true)
        {
            $mark = '1'; // Accepted.
        }

        // Add this category to the value.
        $value .= ':' . $letter . $mark;
    }

    // The finished value.
    return $value;
}

/**
 * Read a consent cookie value.
 *
 * @param  string     $value    The cookie's value.
 * @param  string     $version  The policy version in force.
 * @return array|null           The three answers, or null when the value is not
 *                              well formed or was made under another version.
 */
function g2ml_parseConsentCookie(string $value, string $version): ?array
{
    // The only shape accepted; the part in the first brackets is the version.
    $matched = preg_match('/\A(.*):f([01]):a([01]):m([01])\z/', $value, $parts);

    // Anything else counts as no choice.
    if ($matched !== 1)
    {
        return null; // No usable choice.
    }

    // A choice made under an older policy no longer counts.
    if ($parts[1] !== $version)
    {
        return null; // The choice is out of date.
    }

    // Turn the marks back into yes or no.
    return [
        'functional' => ($parts[2] === '1'), // Remembering language and theme.
        'analytics'  => ($parts[3] === '1'), // Usage statistics.
        'marketing'  => ($parts[4] === '1'), // Advertising.
    ];
}

/**
 * The choice this browser sent with the request, or made during it.
 *
 * @return array|null  The three answers, or null when there is no choice.
 */
function g2ml_readConsentCookie(): ?array
{
    // The cookie's name on this copy.
    $name = g2ml_currentConsentCookieName();

    // No cookie, or a list sent where text is expected: no choice.
    if (!isset($_COOKIE[$name]) || !is_string($_COOKIE[$name]))
    {
        return null;
    }

    // Check the value against the current policy version.
    return g2ml_parseConsentCookie($_COOKIE[$name], g2ml_currentConsentVersion());
}

/**
 * Whether this file's cookies are marked "Secure" (sent over HTTPS only). The
 * same rule as the sign-in cookie, so a plain-HTTP local copy keeps the choice.
 *
 * @return bool
 */
function g2ml_consentCookieSecure(): bool
{
    // Without environment detection, take the safe answer.
    if (!function_exists('g2ml_sessionCookieSecure') || !function_exists('g2ml_getEnvironment'))
    {
        return true; // HTTPS only.
    }

    // Ask the sign-in cookie's rule.
    return g2ml_sessionCookieSecure(g2ml_getEnvironment(), $_SERVER);
}

/**
 * Put a choice into effect in this browser: remember it in the consent cookie,
 * then set or remove the optional cookies to match.
 *
 * Saving the audit record is a separate job (g2ml_recordConsent()). The choice
 * takes effect here even if that record cannot be saved.
 *
 * @param  array $choices  'functional', 'analytics', 'marketing' => bool.
 * @return void
 */
function g2ml_applyConsentChoice(array $choices): void
{
    // The cookie's name on this copy.
    $name = g2ml_currentConsentCookieName();

    // The value that records this choice.
    $value = g2ml_encodeConsentCookie(g2ml_currentConsentVersion(), $choices);

    // The rest of this request must see the new choice.
    $_COOKIE[$name] = $value;

    // How long the choice is remembered: one year unless the setting says otherwise.
    $expiryDays = 365;

    // Read the administrator's figure when there are settings.
    if (function_exists('getSetting'))
    {
        $expiryDays = (int) getSetting('compliance.consent_expiry_days', 365); // The administrator's figure.
    }

    // The cookie belongs to this host only, unless shared below.
    $domain = '';

    // On the live site go2my.link and its dashboard share the choice, as they share the sign-in.
    if (function_exists('g2ml_sessionCookieDomain') && function_exists('g2ml_getEnvironment') && defined('G2ML_COMPONENT_DOMAIN'))
    {
        $domain = g2ml_sessionCookieDomain(g2ml_getEnvironment(), G2ML_COMPONENT_DOMAIN); // The shared domain, or none.
    }

    // A cookie can only be sent before the page itself has gone out.
    if (!headers_sent())
    {
        // Not HttpOnly: it holds only the yes and no answers.
        setcookie($name, $value, [
            'expires'  => time() + (86400 * $expiryDays), // When the browser forgets it.
            'path'     => '/',                            // Every page of the site.
            'domain'   => $domain,                        // Shared with the dashboard on the live site.
            'secure'   => g2ml_consentCookieSecure(),     // HTTPS only, except on a local copy.
            'httponly' => false,                          // Readable by scripts.
            'samesite' => 'Lax',                          // Not sent with other sites' background requests.
        ]);
    }

    // When remembering preferences is now allowed...
    if (function_exists('g2ml_isCookieAllowed') && g2ml_isCookieAllowed('functional'))
    {
        // ...keep a display choice made for this visit in its cookie (#354)...
        g2ml_displayConsentAccepted();

        // ...and remember the language being shown straight away.
        if (function_exists('getLocale') && function_exists('g2ml_sendLocaleCookie'))
        {
            g2ml_sendLocaleCookie(getLocale()); // Send the language cookie.
        }

        // Nothing has to be removed.
        return;
    }

    // Refused (or the browser asks not to be tracked): remove what was stored.
    g2ml_removeOptionalCookies(false);
}

/**
 * Delete the optional cookies, unless they are allowed. A display choice held
 * in its cookie moves into the session first (#354, D-077).
 *
 * The theme item older releases kept in the browser's local storage cannot be
 * reached from the server; theme.js removes that one.
 *
 * @param  bool $onlyIfSent  true = delete only the cookies this request carried.
 * @return void
 */
function g2ml_removeOptionalCookies(bool $onlyIfSent = true): void
{
    // Allowed cookies stay.
    if (function_exists('g2ml_isCookieAllowed') && g2ml_isCookieAllowed('functional'))
    {
        return; // Keep them.
    }

    // The display cookie: keep its choice for the visit, then delete it (#354).
    g2ml_displayConsentRefused($onlyIfSent);

    // The language cookie is the other optional one. Add later extras here.
    foreach (['g2ml_locale'] as $name)
    {
        // Do not send a deletion for a cookie the browser does not have.
        if ($onlyIfSent && !isset($_COOKIE[$name]))
        {
            continue; // Skip this one.
        }

        // A date in the past tells the browser to delete the cookie.
        if (!headers_sent())
        {
            setcookie($name, '', [ // An empty value with a past date.
                'expires'  => time() - 86400, // Yesterday.
                'path'     => '/',            // The path it was set with.
                'secure'   => g2ml_consentCookieSecure(), // Matches how this copy sets cookies.
                'samesite' => 'Lax',          // As it was set.
            ]);
        }
    }
}

/**
 * Take the "show me the cookie choices" request off a return address, so that
 * the banner does not open again after the visitor has chosen.
 *
 * @param  string $path  A same-host path, perhaps with a query string.
 * @return string
 */
function g2ml_withoutCookiePreferencesRequest(string $path): string
{
    // Remove the parameter and keep the separator in front of it.
    $cleaned = (string) preg_replace('/([?&])cookie_preferences=1(&|$)/', '$1', $path);

    // Drop a separator left at the end.
    return rtrim($cleaned, '?&');
}

// ============================================================================
// 📝 Record Consent
// ============================================================================

/**
 * Record a consent decision for a specific cookie category.
 *
 * Creates an audit-ready record in tblConsentRecords with IP, user agent,
 * jurisdiction, and consent version.
 *
 * @param  string $type    Consent type: 'essential', 'analytics', 'functional', 'marketing'
 * @param  bool   $given   true = consent given, false = consent refused
 * @param  string $method  How consent was obtained: 'banner', 'settings', 'registration'
 * @return bool            true if recorded successfully
 */
function g2ml_recordConsent(string $type, bool $given, string $method = 'banner'): bool
{
    $validTypes = ['essential', 'analytics', 'functional', 'marketing'];

    // Refuse a consent type that is not one of the four known ones.
    if (!in_array($type, $validTypes, true))
    {
        return false;
    }

    // Get the database connection.
    $db = getDB();

    // Without a database connection the decision cannot be recorded.
    if ($db === null)
    {
        return false;
    }

    // The signed-in account, when there is one.
    if (isset($_SESSION['user_uid']) && (int) $_SESSION['user_uid'] > 0) {
        $userUID = (int) $_SESSION['user_uid'];
    } else {
        $userUID = null;
    }

    // The session number, or none when the visitor has no session (#369): the
    // column allows a missing value, and nothing ever looks a record up by it.
    $sessionID = null;

    // A session is active, so it has a number.
    if (session_status() === PHP_SESSION_ACTIVE)
    {
        $sessionID = g2ml_fitCharacters((string) session_id(), 255);
    }

    if ($given) {
        $consentGiven = 1;
    } else {
        $consentGiven = 0;
    }
    if (isset($_SERVER['REMOTE_ADDR'])) // The web server reported the visitor's address.
    {
        $reportedAddress = $_SERVER['REMOTE_ADDR']; // Only used if g2ml_getClientIP() is not loaded.
    }
    else // Not reported.
    {
        $reportedAddress = null; // Passed on as null on purpose; if g2ml_getClientIP() is not loaded, null is then stored.
    }
    $ipAddress      = g2ml_clientIpOrDefault($reportedAddress);
    if (isset($_SERVER['HTTP_USER_AGENT'])) // The browser sent its name.
    {
        $userAgent = $_SERVER['HTTP_USER_AGENT']; // Use it.
    }
    else // No browser name sent.
    {
        $userAgent = null; // Nothing to record.
    }
    if (function_exists('g2ml_detectJurisdiction')) {
        $jurisdiction = g2ml_detectJurisdiction();
    } else {
        $jurisdiction = null;
    }
    if (function_exists('getSetting')) {
        $consentVersion = getSetting('compliance.consent_version', '1.0');
    } else {
        $consentVersion = '1.0';
    }
    if (function_exists('getSetting')) {
        $expiryDays = (int) getSetting('compliance.consent_expiry_days', 365);
    } else {
        $expiryDays = 365;
    }

    // Make each text value valid UTF-8 and cut it to its column's size (#331),
    // or a browser name holding stray bytes would lose the consent record.
    // Sizes: tblConsentRecords in web/_sql/schema/034_legal_compliance.sql
    $consentMethod  = (string) g2ml_fitCharacters($method, 50);
    $ipAddress      = g2ml_fitCharacters($ipAddress, 45);
    $userAgent      = g2ml_fitCharacters($userAgent, 500);
    $jurisdiction   = g2ml_fitCharacters($jurisdiction, 50);
    $consentVersion = g2ml_fitCharacters((string) $consentVersion, 20);

    // Calculate expiry date
    $expiresAt = date('Y-m-d H:i:s', strtotime("+{$expiryDays} days"));

    // Write the record; any failure is logged and reported as false.
    try
    {
        $sql = "INSERT INTO tblConsentRecords
                (userUID, sessionID, consentType, consentGiven, consentMethod,
                 ipAddress, userAgent, jurisdiction, consentVersion, expiresAt)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";

        // Prepare the insert, bind the values, run it and close the statement.
        $stmt = $db->prepare($sql);
        $stmt->bind_param(
            'ississssss',
            $userUID, $sessionID, $type, $consentGiven, $consentMethod,
            $ipAddress, $userAgent, $jurisdiction, $consentVersion, $expiresAt
        );
        $stmt->execute();
        $stmt->close();

        // Log the consent action
        if (function_exists('logActivity'))
        {
            logActivity('consent_recorded', 'success', null, [
                'logData' => [
                    'consentType' => $type,
                    'consentGiven' => $given,
                    'method' => $method,
                ],
            ]);
        }

        // The record was written.
        return true;
    }
    catch (\Throwable $e)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_recordConsent failed: ' . $e->getMessage());
        return false;
    }
}

// ============================================================================
// ❌ Revoke Consent
// ============================================================================

/**
 * Revoke consent for a specific cookie category.
 *
 * Records a new consent entry with consentGiven=0 (maintains full audit trail).
 *
 * @param  string $type  Consent type to revoke
 * @return bool          true if revocation was recorded
 */
function g2ml_revokeConsent(string $type): bool
{
    return g2ml_recordConsent($type, false, 'settings');
}

// ============================================================================
// 📊 Get Consent Summary
// ============================================================================

/**
 * Get the current consent status for all 4 cookie categories.
 *
 * @return array  Associative array: ['essential' => true, 'analytics' => null, ...]
 */
function g2ml_getConsentSummary(): array
{
    return [
        'essential'  => true, // Always consented
        'analytics'  => g2ml_getConsentStatus('analytics'),
        'functional' => g2ml_getConsentStatus('functional'),
        'marketing'  => g2ml_getConsentStatus('marketing'),
    ];
}

// ============================================================================
// ✅ Has Valid Consent
// ============================================================================

/**
 * Has this browser made a choice under the current policy version?
 *
 * Used to determine whether to show the cookie consent banner.
 *
 * @return bool  true if a choice is remembered
 */
function g2ml_hasValidConsent(): bool
{
    // The consent cookie is only returned when it is well formed and current.
    return g2ml_readConsentCookie() !== null;
}

// ============================================================================
// 🌍 Detect Jurisdiction
// ============================================================================

/**
 * Detect the user's likely legal jurisdiction from Accept-Language header.
 *
 * This is a best-effort heuristic — not authoritative. Used to determine
 * whether opt-in or opt-out consent model applies.
 *
 * @return string  Jurisdiction code: 'EU', 'UK', 'US', 'BR', 'KR', 'AU', 'CA', etc.
 */
function g2ml_detectJurisdiction(): string
{
    if (function_exists('getSetting')) {
        $default = getSetting('compliance.default_jurisdiction', 'EU');
    } else {
        $default = 'EU';
    }

    if (isset($_SERVER['HTTP_ACCEPT_LANGUAGE'])) // The browser sent a language list.
    {
        $acceptLang = $_SERVER['HTTP_ACCEPT_LANGUAGE']; // Use it.
    }
    else // No language list.
    {
        $acceptLang = ''; // Treated as empty, so the default jurisdiction is used.
    }

    // With no language information at all, use the default jurisdiction.
    if ($acceptLang === '')
    {
        return $default;
    }

    // Extract primary language tag (e.g., "en-GB" from "en-GB,en;q=0.9")
    $primary = strtolower(substr($acceptLang, 0, 5));

    // Map language tags to jurisdictions
    $jurisdictionMap = [
        'en-gb' => 'UK',
        'en-us' => 'US',
        'en-au' => 'AU',
        'en-ca' => 'CA',
        'pt-br' => 'BR',
        'ko'    => 'KR',
        'ko-kr' => 'KR',
        'ja'    => 'JP',
        'ja-jp' => 'JP',
        'zh-cn' => 'CN',
        'zh-tw' => 'TW',
    ];

    // Check full tag first, then 2-char prefix
    if (isset($jurisdictionMap[$primary]))
    {
        return $jurisdictionMap[$primary];
    }

    // The first two letters of the language tag.
    $prefix = substr($primary, 0, 2);

    // EU language prefixes
    $euLanguages = ['de', 'fr', 'it', 'es', 'nl', 'pl', 'pt', 'sv', 'da',
                    'fi', 'el', 'cs', 'sk', 'hu', 'ro', 'bg', 'hr', 'sl',
                    'et', 'lv', 'lt', 'mt', 'ga', 'lb'];

    // A language from an EU country means the EU rules.
    if (in_array($prefix, $euLanguages, true))
    {
        return 'EU';
    }

    // A two-letter language that is in the table.
    if (isset($jurisdictionMap[$prefix]))
    {
        return $jurisdictionMap[$prefix];
    }

    return $default;
}

// ============================================================================
// ⚖️ Is Opt-In Jurisdiction
// ============================================================================

/**
 * Determine whether a jurisdiction requires opt-in consent (vs opt-out).
 *
 * Opt-in: non-essential cookies blocked until explicit consent (GDPR, ePrivacy, LGPD, PIPA).
 * Opt-out: non-essential cookies allowed by default, user can opt out (CCPA, PIPEDA).
 *
 * @param  string $jurisdiction  Jurisdiction code from g2ml_detectJurisdiction()
 * @return bool                  true = opt-in required; false = opt-out model
 */
function g2ml_isOptInJurisdiction(string $jurisdiction): bool
{
    $optInJurisdictions = ['EU', 'UK', 'BR', 'KR', 'JP'];

    return in_array($jurisdiction, $optInJurisdictions, true);
}
