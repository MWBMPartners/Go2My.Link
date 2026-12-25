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
 * 🚀 Go2My.Link — Page Initialisation (Master Bootstrap)
 * ============================================================================
 *
 * This file is included by every entry point (index.php) AFTER the component's
 * auth_creds.php has been loaded. It bootstraps the entire application:
 *
 *   1. Direct access guard
 *   1.5. Force the PHP default time zone to UTC (#214)
 *   2. Define path constants
 *   3. Environment detection (alpha/beta/rc/local/production)
 *   4. Switch on-screen errors off (debug mode is decided after step 7)
 *   5. Load all _functions/*.php in dependency order
 *   6. Register error/exception/shutdown handlers (done as soon as the error
 *      handler is loaded), then answer 503 if the database cannot be reached
 *   7. Start session (secure config), load the settings cache (Default +
 *      System; step 8, moved before the session check by #368), check the
 *      sign-in, then 7.2: sign in again from the "Keep me signed in" cookie
 *   9. Detect and set locale
 *  10. Record start time/memory for debug panel
 *  9.5 (run last). Only named people may use a test copy (#357)
 *  9.55 Maintenance mode (#383 W5)
 *
 * Dependencies: auth_creds.php constants must be defined before including this file.
 *               Component constants (G2ML_COMPONENT, etc.) must be defined before including.
 *
 * @package    Go2My.Link
 * @subpackage Includes
 * @author     MWBM Partners Ltd (MWservices)
 * @version    0.7.0
 * @since      Phase 2 (updated Phase 4, Phase 6)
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

/**
 * Return the current component's short code ('A'/'B'/'C'/'Admin').
 *
 * Thin typed wrapper around the G2ML_COMPONENT constant, which each
 * component's own entry point (web/Go2My.Link/public_html/index.php,
 * web/G2My.Link/public_html/index.php, web/Lnks.page/public_html/index.php,
 * web/Go2My.Link/_admin/public_html/index.php) defines with a DIFFERENT
 * literal value BEFORE this file is required. A shared include (like
 * _includes/nav.php) that reads G2ML_COMPONENT directly instead gets
 * PHPStan's cross-file constant-type inference, which only sees ONE
 * entry point's literal rather than the real 'A'|'B'|'C'|'Admin' union —
 * this function's declared `string` return type avoids that false
 * narrowing without changing the runtime value at all.
 *
 * @return string
 */
function g2ml_getComponent(): string
{
    if (defined('G2ML_COMPONENT'))
    {
        return G2ML_COMPONENT;
    }

    return 'A';
}

/**
 * Build a link to a page that exists only on the main site (go2my.link).
 *
 * The shared layout (nav.php, footer.php) and the main-site error pages use
 * this for links such as /about, /login and /contact. On the main site the
 * path is returned unchanged. On the dashboard (admin.go2my.link) it gets
 * the full https://go2my.link address, because the dashboard does not have
 * those pages and a plain "/about" there would give "page not found".
 *
 * The decision itself is made by g2ml_mainSiteURLForComponent()
 * (web/_functions/main_site_url.php), which has unit tests. This wrapper
 * only supplies the current component.
 *
 * @param  string $path  Where the page lives on the main site, starting with
 *                       a slash, for example '/about'.
 * @return string
 */
function g2ml_mainSiteURL(string $path): string
{
    return g2ml_mainSiteURLForComponent($path, g2ml_getComponent(), g2ml_getEnvironment());
}

// ============================================================================
// 🕐 Step 1.5: Force UTC Timezone
// ============================================================================
// The database session already runs in UTC (db_connect.php sends "SET
// time_zone" right after connecting), but PHP's own clock-reading calls
// default to whatever the server's php.ini says, which on shared hosting is
// usually the host's own local zone, not UTC. A value written under one
// zone and read back, or compared, under the other could then disagree by
// however far the server clock sat from UTC, which is what made this a
// security bug rather than a display quirk (#214).
//
// This line must run before anything else in this file reads the clock. A
// static test (tests/unit/timezone_default_test.php) checks that ordering
// by scanning this file's own source text — which is why the examples
// below, naming actual clock functions, sit AFTER the call rather than
// above it.
//
// The setup wizard (Go2My.Link/_admin/public_html/setup/index.php) sets the
// same thing on its own, since it never loads this file.
// 📖 Reference: https://www.php.net/manual/en/function.date-default-timezone-set.php
// ============================================================================

// Make every date and time in the code use UTC.
date_default_timezone_set('UTC');

// Two examples of what this fixed: the breach-response cooldown (written
// with gmdate(), read back with strtotime()) and session expiry (written
// with date(), checked against NOW() in SQL).
//
// A value read back out of the database and re-formatted with
// date(strtotime($dbValue)) still shows the same wall-clock digits as
// before, because date() and strtotime() use the same PHP zone as each
// other on both sides of that round trip, whatever the zone is set to —
// this line does not change that.
// What DOES change: anything formatted straight from PHP's own clock — the
// debug panel's query times, the footer's copyright year, and the "at"
// times in the security emails — now prints in UTC instead of the server's
// previous local zone, until per-user time zone display is built (a
// separate follow-up, not this one).

// ============================================================================
// 🙈 Keep Function Argument Values Out of Stack Traces (#312)
// ============================================================================
// By default PHP can write the values passed to each function (passwords and
// tokens included) into stack traces, and into its own error log. Switch that
// off before any application code runs. A host that does not allow ini_set()
// is still covered for our own error log by g2ml_stripTraceArguments() in
// error_handler.php. "error_include_args" is a newer, similar setting for
// PHP's warning messages; it only exists on some PHP versions.
//
// 📖 Reference: https://www.php.net/manual/en/ini.core.php#ini.zend.exception-ignore-args
// ============================================================================

// Keep function arguments (which can hold passwords) out of error traces.
if (function_exists('ini_set'))
{
    ini_set('zend.exception_ignore_args', '1');

    // Also keep them out of the messages PHP writes itself, where that setting exists.
    if (ini_get('error_include_args') !== false)
    {
        ini_set('error_include_args', '0');
    }
}

// ============================================================================
// 🧹 Step 1.6: Incoming Values of the Wrong Shape (#292)
// ============================================================================
// "?route[]=x" arrives as a list where text is expected, which would stop the
// request with a 500. This must run before anything reads the request.
// ============================================================================

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . '_functions'
    . DIRECTORY_SEPARATOR . 'request_input.php';

// Loaded early: everything written to the server's log goes through its
// g2ml_serverLog(), which masks e-mail addresses (#347).
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . '_functions'
    . DIRECTORY_SEPARATOR . 'log_redaction.php';

// Clean the incoming request values before anything reads them.
g2ml_normaliseRequestInput();

// ============================================================================
// ⏱️ Step 10 (early): Record start time and memory for debug panel
// ============================================================================
// We record these at the very top so the debug panel shows accurate totals.
// ============================================================================
define('G2ML_START_TIME', microtime(true));
define('G2ML_START_MEMORY', memory_get_usage());

// ============================================================================
// 📁 Step 2: Define Path Constants
// ============================================================================
// All paths are derived from the web/ directory structure.
// These constants are used throughout the application for includes and file access.
//
// 📖 Reference: https://www.php.net/manual/en/function.dirname.php
// ============================================================================

// G2ML_ROOT is the web/ directory (parent of _functions, _includes, _auth_keys, etc.)
// The entry points are at web/{Component}/public_html/index.php
// So web/ is 3 levels up from public_html: public_html → Component → web
if (!defined('G2ML_ROOT'))
{
    // Component index.php should define this, but calculate as fallback
    define('G2ML_ROOT', dirname(__DIR__));
}

// ============================================================================
// 🩹 Step 2.1: An Update Switch Left Part-Way (#384, U7)
// ============================================================================
// If the update button's swap of the site's folders was cut off part-way (the
// host stopped PHP, the server restarted), the first request afterwards puts
// the old folders back (or finishes the tidying, when the new ones had already
// passed their check) before anything else is loaded, then asks the visitor
// to try again in a moment. Almost always this is one look for one file.
// This step runs only when the shared folders are in place. When the stop came
// while _functions or _includes was moved out, this file cannot even be
// loaded: every page entry point first loads _upgrade/escape/guard.php (kept
// outside the release folders by the switch), which puts it right with the
// kept copy of the switching code and stops the request.
// ============================================================================

$g2mlSwitchCore = G2ML_ROOT . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'update_switch_core.php'; // The swap's own code.

if (is_file(G2ML_ROOT . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'switch.json') && is_file($g2mlSwitchCore)) // A swap's journal is there (rare).
{
    require_once $g2mlSwitchCore; // Loaded only then.
    g2ml_switchRecoverForRequest(G2ML_ROOT); // Finished or reversed; this request stops if anything was done.
}

unset($g2mlSwitchCore); // Tidy up.

// Shared directories
define('G2ML_FUNCTIONS', G2ML_ROOT . DIRECTORY_SEPARATOR . '_functions');
define('G2ML_INCLUDES',  G2ML_ROOT . DIRECTORY_SEPARATOR . '_includes');
define('G2ML_LIBRARIES', G2ML_ROOT . DIRECTORY_SEPARATOR . '_libraries');
define('G2ML_AUTH_KEYS', G2ML_ROOT . DIRECTORY_SEPARATOR . '_auth_keys');
define('G2ML_UPLOADS',   G2ML_ROOT . DIRECTORY_SEPARATOR . '_uploads');
define('G2ML_SQL',       G2ML_ROOT . DIRECTORY_SEPARATOR . '_sql');

// ============================================================================
// 🌍 Step 3: Environment Detection
// ============================================================================
// Determines the running environment from the hostname.
// This affects debug mode, error display, and feature availability.
//
// 📖 Reference: https://www.php.net/manual/en/reserved.variables.server.php
// ============================================================================

require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'environment.php';

// The host name the visitor used, or "localhost" when the server reported none.
if (isset($_SERVER['HTTP_HOST'])) // The server reported the host name.
{
    $hostname = $_SERVER['HTTP_HOST']; // Use it.
}
else // Not reported, or null.
{
    $hostname = 'localhost'; // The fallback host name.
}

// Which copy is running is decided by where the code is (#158); a test copy is a
// test copy whatever address reaches it. Only a copy known to be live runs timed
// jobs and clean-ups. See _functions/environment.php.
if (!defined('G2ML_COPY_CHANNEL'))
{
    define('G2ML_COPY_CHANNEL', g2ml_copyChannel(G2ML_ROOT));
}

// Fix the environment name for the rest of the request.
define('G2ML_ENVIRONMENT', g2ml_resolveEnvironment(G2ML_COPY_CHANNEL, $hostname));

/**
 * Return the current runtime environment
 * ('alpha'/'beta'/'rc'/'local'/'production').
 *
 * Thin typed wrapper around the G2ML_ENVIRONMENT constant defined just
 * above. Callers in other files use it so that static analysis sees a plain
 * string rather than guessing at the constant's possible values.
 *
 * @return string
 */
function g2ml_getEnvironment(): string
{
    return G2ML_ENVIRONMENT;
}

// ============================================================================
// 🐛 Step 4: Show No Errors on Screen Until We Know Who Is Asking (#319)
// ============================================================================
// Error details and the debug panel are only for a signed-in global
// administrator (docs/decisions/D-011-debug-panel-global-admin.md), on every
// web address. Nobody is known yet, so everything is switched off here.
// Debug mode is decided in Step 7.5, after the session has been checked. An
// error before then shows no details to anyone.
//
// The X-Powered-By header, which names the PHP version, is removed too.
//
// 📖 Reference: https://www.php.net/manual/en/function.header-remove.php
// ============================================================================

// Never print errors into the page.
if (function_exists('ini_set'))
{
    ini_set('display_errors', '0');
    ini_set('display_startup_errors', '0');
}

// Do not tell visitors which PHP version runs the site.
if (function_exists('header_remove') && !headers_sent())
{
    header_remove('X-Powered-By');
}

// What gets LOGGED (not shown): everything on test and local addresses, and
// everything except notices and deprecations on the live site.
if (G2ML_ENVIRONMENT === 'production')
{
    error_reporting(E_ALL & ~E_NOTICE & ~E_DEPRECATED);
}
else
{
    error_reporting(E_ALL);
}

// ============================================================================
// 📦 Step 5: Load Function Files (Dependency Order)
// ============================================================================
// Layer 1 (zero dependencies) → Layer 2 (depends on Layer 1) → Layer 3
// (depends on Layers 1+2)
//
// 📖 Reference: https://www.php.net/manual/en/function.require-once.php
// ============================================================================

// Layer 1 — Zero dependencies (depend only on auth_creds.php constants)
require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'security.php';
require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'html_sanitiser.php';
require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'db_connect.php';
require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'db_query.php';
require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'main_site_url.php';

// Public form rate limiting (#212). Only needs g2ml_getClientIP() (just
// loaded above, from security.php) and the db_query.php wrappers, so it
// sits here rather than in Layer 2. Guarded the same way as the pricing.php
// block further down: on a partly-deployed tree missing this file the page
// still loads, and register/index.php, forgot-password/index.php and
// contact/index.php refuse the submission.
if (file_exists(G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'form_rate_limit.php'))
{
    require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'form_rate_limit.php';
}

// Layer 2 — Core services (depend on Layer 1)
require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'error_handler.php';

// ============================================================================
// ⚠️ Step 6: Register Error/Exception/Shutdown Handlers
// ============================================================================
// Registered as soon as the handlers exist, so that a fault while loading the
// rest also gets the 500 page. The output guard holds back everything the
// request prints, so a half-built page can be thrown away (#292).
//
// 📖 Reference: https://www.php.net/manual/en/function.set-error-handler.php
// ============================================================================

// Set aside for reporting a request that runs out of memory.
$GLOBALS['_g2ml_reserved_memory'] = str_repeat('x', 262144);

// Start the output guard and install the error, exception and shutdown handlers.
g2ml_startOutputGuard();
set_error_handler('g2ml_errorHandler');
set_exception_handler('g2ml_exceptionHandler');
register_shutdown_function('g2ml_shutdownHandler');

require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'settings.php';

// Maintenance mode (#383 W5). Not guarded: a copy without this file must fail
// rather than let changes through while the site is meant to be paused.
require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'maintenance.php';

// The CAPTCHA check (#334). Guarded: on a partly-deployed tree missing this
// file the page still loads, and every form that uses it refuses.
if (file_exists(G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'captcha.php'))
{
    require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'captcha.php';
}

// Dates and times in the person's own time zone (#353).
require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'user_time.php';

require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'api_response.php';
require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'api_auth.php';
require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'api_ratelimit.php';
require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'api_idempotency.php'; // Safe retries of creates (#440).
require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'dnt.php';
require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'adult_content.php';
require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'geolocation.php';
require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'activity_logger.php';
require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'analytics.php';
require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'i18n.php';
require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'router.php';

// Layer 3 — Authentication & Email (depend on Layers 1+2)
require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'email.php';
require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'session.php';
require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'auth.php';

// Only named people may use the test copies (#357, D-087). Not guarded: a test
// copy without this file must fail rather than open, so a missing file stops
// the request with the 500 page.
require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'test_gate.php';

// Who may see debug output (#319). Guarded: on a partly-deployed tree missing
// this file the page still loads, and debug output stays off for everyone.
if (file_exists(G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'debug_access.php'))
{
    require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'debug_access.php';
}
require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'org.php';
require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'account_types.php';

// Which pages must not be stored by the browser (#213). Guarded: on a
// partly-deployed tree missing this file the page still loads, with only PHP's
// own session cache headers.
if (file_exists(G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'cache_headers.php'))
{
    require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'cache_headers.php';
}

// Optional pricing-engine resolver (#TBD — scaffold). Only DEFINES functions;
// nothing runs merely by loading it. Two places in entitlements.php call it:
//
//   1. The guarded hook inside _g2ml_resolveOrgTier(). It only runs when the
//      master switch 'billing.pricing_engine_enabled' is on, as read by
//      g2ml_pricingEngineEnabled() through _g2ml_pricingSettingIsOn(). The
//      switch ships off, so for the older has* / max* features this file is
//      normally never used.
//   2. The gate for NEW features that have no has* / max* column,
//      g2ml_featureAllowed() / g2ml_featureLimit() (LP-01, #216). With the
//      switch OFF, they call g2ml_pricingResolveOrgTier() directly to read
//      the feature registry, so this second route is used on every install.
//
// This comment used to say the hook was the ONLY caller and that it ran
// only when getSetting() returned exactly the text '1'. Neither is true any
// more. The '1' test was also a bug: getSetting() returns a real PHP true
// for a 'boolean' setting, so the switch could never be turned on. LP-01
// fixed that as well.
//
// Loaded immediately before entitlements.php, so both callers can see
// g2ml_pricingResolveOrgTier(). If this file is missing, the older features
// behave as they always have. Every new-feature yes/no check answers "no"
// (and logs why). Every new-feature limit is treated as unlimited.
if (file_exists(G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'pricing.php'))
{
    require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'pricing.php';
}

require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'entitlements.php';

// Layer 4 — Compliance, Privacy & Security Response (depend on Layers 1+2+3)
require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'cookie_consent.php';

// The visitor's display choice: colour scheme, contrast, colours, motion (#354)
require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'display.php';
require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'data_rights.php';

// Erasing a short link at an app's request (#447). Before cron.php, which finishes it.
require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'link_erasure.php'; // Loaded for every page.

// Scheduled jobs (#163 GDPR deletion executor + #167 retention sweeps).
// Guarded require_once so a partially-deployed tree (file missing) degrades
// to a no-op rather than a fatal error — the probabilistic hook below is
// itself function_exists()-guarded for the same reason.
if (file_exists(G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'cron.php'))
{
    require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'cron.php';
}

require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'breach_response.php';
require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'linkspage_manage.php';

// ============================================================================
// 🗄️ Step 6.5: No Database, No Page (#292)
// ============================================================================
// Without the database almost nothing here can be shown truthfully, and the
// words themselves come from it. Answer 503 with Retry-After, before a session
// is started.
//
// An entry point that can do its job without the database defines
// G2ML_ALLOW_NO_DATABASE first: the short-link site (which words its own 503,
// #290), its robots.txt and favicon, and the offline pages.
// ============================================================================

// Without a database show the failure page, unless this page may run without one.
if (!defined('G2ML_ALLOW_NO_DATABASE') && getDB() === null)
{
    g2ml_sendFailureResponse(503, false);
    exit;
}

// ============================================================================
// 🔒 Step 7: Start Session
// ============================================================================
// Secure session configuration for all components.
//
// 📖 Reference: https://www.php.net/manual/en/session.configuration.php
// ============================================================================

// The programming interface (api/v1, G2ML_NO_LONG_SESSION) starts no session
// at all (#368 review). Nothing there uses one, and starting one was harmful:
// it kept its files in the host's folder, not the copy's _sessions folder, so
// a signed-in browser calling the API sent a session number that folder did
// not know, strict mode gave it a new one, and the browser's sign-in cookie was
// replaced, signing the person out. Now the API neither reads nor sets the
// session or sign-in cookies, and leaves no files. $_SESSION is an empty list
// that is never saved, so code that looks at it finds nobody signed in.
if (defined('G2ML_NO_LONG_SESSION'))
{
    $_SESSION = []; // Nobody, and nothing kept.
}
elseif (session_status() === PHP_SESSION_NONE)
{
    // Session name unique to the application (prevents conflicts on shared hosts)
    // Test copies use their own name, so the live go2my.link cookie, which a
    // browser also sends to them, is never mistaken for theirs (#158).
    session_name(g2ml_sessionCookieName(g2ml_getEnvironment()));

    // Configure session security
    // Domain is '.go2my.link' in production ONLY for components that are
    // actually under go2my.link (the main site and admin.go2my.link), so
    // that pair can keep sharing the login cookie. Every other component,
    // and every non-production environment, gets a host-only cookie
    // (empty Domain).
    //
    // WHAT THIS USED TO DO, AND WHY IT WAS WRONG (#217): this used to be
    // '.go2my.link' for EVERY component in production, with no regard for
    // which one was actually running. g2my.link (Component B) and
    // lnks.page (Component C) are separate registrable domains, not
    // subdomains of go2my.link, so a browser visiting either of them
    // refuses a cookie scoped to '.go2my.link' outright. With no cookie,
    // there was never a session on those two hosts, so every
    // session-backed check — including the LinksPage age-gate's CSRF
    // token — always failed, sending the visitor straight back to the
    // interstitial every single time. It was found by reading the cookie
    // rules against the code, not by browser-testing production.
    //
    // g2ml_sessionCookieDomain() (web/_functions/session.php, loaded above
    // at line 234, before this step) is the single source of truth for
    // this decision, and is unit-tested directly
    // (tests/unit/session_cookie_domain_test.php) rather than only via
    // this include. The two guards below fail safe, but NOT to the same
    // thing, so read them separately rather than as one "falls back to
    // today's behaviour" case (a round-2 review of #217 caught an earlier
    // version of this comment claiming that, which was wrong):
    //
    //   - function_exists() missing means session.php itself is an old
    //     copy that pre-dates this fix. That really does keep the exact
    //     pre-#217 behaviour: '.go2my.link' in production, host-only
    //     everywhere else, decided by the elseif/else below.
    //
    //   - defined() missing means session.php is current but THIS entry
    //     point has not set G2ML_COMPONENT_DOMAIN before including this
    //     file. $sessionComponentDomain then stays '', and
    //     g2ml_sessionCookieDomain() reads an unset component the same as
    //     an unrecognised one: host-only. A browser always accepts a
    //     host-only cookie, so nothing fails outright — but on go2my.link
    //     or admin.go2my.link that is the WRONG host-only, because it
    //     stops the login cookie being shared between those two, which is
    //     the one pair that still needs it shared. There is no code fix
    //     for that here; the fix is that every entry point which includes
    //     page_init.php must define G2ML_COMPONENT_DOMAIN first. All 11
    //     real entry points already do, so this branch is a safety net
    //     for a future one that forgets, not a supported permanent state.
    // 📖 Reference: https://www.php.net/manual/en/function.session-set-cookie-params.php
    $sessionComponentDomain = '';

    // Use the component's domain when it is defined.
    if (defined('G2ML_COMPONENT_DOMAIN'))
    {
        $sessionComponentDomain = (string) G2ML_COMPONENT_DOMAIN;
    }

    if (function_exists('g2ml_sessionCookieDomain'))
    {
        $sessionDomain = g2ml_sessionCookieDomain((string) G2ML_ENVIRONMENT, $sessionComponentDomain);
    }
    elseif (G2ML_ENVIRONMENT === 'production')
    {
        // Fallback matching the pre-#217 behaviour, only reachable if
        // session.php has somehow not been loaded by this point.
        $sessionDomain = '.go2my.link';
    }
    else
    {
        $sessionDomain = '';
    }

    // Enforce strict session mode regardless of SAPI (mod_php, FPM, CGI)
    ini_set('session.use_strict_mode', '1');

    // On the main site and the dashboard only: this copy's own session
    // folder, and idle data kept as long as a form token lasts plus an hour,
    // 25 hours by default (D-093, #337). g2my.link and lnks.page keep the
    // host's short lifetime. See session.php → g2ml_sessionStorageWanted()
    // and g2ml_sessionStorageSetUp() for why, and what happens when the host
    // does not allow it. The programming interface (api/v1,
    // G2ML_NO_LONG_SESSION) never reaches this point: it starts no session
    // at all (see just above); the check below is kept as a second guard.
    if (function_exists('g2ml_sessionStorageSetUp') && defined('G2ML_COMPONENT') && g2ml_sessionStorageWanted((string) G2ML_COMPONENT) && !defined('G2ML_NO_LONG_SESSION'))
    {
        // The folder sits beside _uploads, outside every web folder.
        g2ml_sessionStorageSetUp(G2ML_ROOT . DIRECTORY_SEPARATOR . '_sessions', g2ml_sessionIdleSeconds());
    }

    session_set_cookie_params([
        'lifetime' => 0,                                   // Session cookie (expires when browser closes)
        'path'     => '/',
        'domain'   => $sessionDomain,                      // '.go2my.link' in production for go2my.link and
                                                            // admin.go2my.link only; host-only everywhere else
                                                            // (see g2ml_sessionCookieDomain())
        'secure'   => g2ml_sessionCookieSecure(g2ml_getEnvironment(), $_SERVER), // see environment.php
        'httponly'  => true,                                // Not accessible via JavaScript
        'samesite' => 'Lax',                               // CSRF protection
    ]);

    // The facts that decide whether the session starts now or only when something
    // needs it (#369, D-159). The rule itself is g2ml_sessionStartDecision().
    $g2mlSessionFacts = [
        'apiOnly'             => false,                       // The interface took the branch above.
        'component'           => '',                          // Filled in just below.
        'adminArea'           => false,                       // A dashboard page run from a main-site file.
        'sessionCookieUsable' => false,                       // The browser sent a session that may exist.
        'signInCookie'        => false,                       // The browser sent the "keep me signed in" cookie.
    ];

    // Which site this is.
    if (defined('G2ML_COMPONENT'))
    {
        $g2mlSessionFacts['component'] = (string) G2ML_COMPONENT; // As the entry point said.
    }

    // A dashboard page run from a main-site file (for example the dashboard's /api/consent).
    if (isset($GLOBALS['g2mlAdminArea']) && $GLOBALS['g2mlAdminArea'] === true)
    {
        $g2mlSessionFacts['adminArea'] = true; // Treated as the dashboard.
    }

    // The NAME of the session cookie this copy would have been sent.
    $g2mlSessionCookieSent = session_name();

    // A well-formed number whose stored file may exist, found after the storage
    // folder was set up above, so the right folder is looked in.
    if (isset($_COOKIE[$g2mlSessionCookieSent]) && is_string($_COOKIE[$g2mlSessionCookieSent]) && preg_match('/\A[A-Za-z0-9,-]{1,128}\z/', $_COOKIE[$g2mlSessionCookieSent]) === 1)
    {
        // Ask the shared rule; the answer is true whenever it cannot be told.
        $g2mlSessionFacts['sessionCookieUsable'] = g2ml_sessionFileMayExist((string) ini_get('session.save_handler'), (string) session_save_path(), $_COOKIE[$g2mlSessionCookieSent]);
    }

    // The "keep me signed in" cookie, if the browser sent one.
    if (function_exists('g2ml_signInCookieValue') && g2ml_signInCookieValue() !== '')
    {
        $g2mlSessionFacts['signInCookie'] = true; // The sign-in is rebuilt at once.
    }

    // The decision: 'now' or 'later' here (the interface never reaches this point).
    $g2mlSessionDecision = g2ml_sessionStartDecision($g2mlSessionFacts);

    if ($g2mlSessionDecision === 'later')
    {
        // No session yet, and nothing is saved unless one is started later.
        $_SESSION = [];

        // Remember that the start was put off, for g2ml_sessionStartNow().
        g2ml_sessionDeferred(true);

        // Log, once an hour, any value that is put in the session and lost.
        register_shutdown_function('g2ml_sessionLostWritesCheck');

        // The cache headers session_start() would send for the host's own setting,
        // so caching is unchanged (the usual setting is "nocache").
        if (!headers_sent())
        {
            // The time the running script last changed, as PHP uses for Last-Modified.
            $g2mlScriptModified = getlastmod();

            // Not known: leave it out.
            if ($g2mlScriptModified === false)
            {
                $g2mlScriptModified = null;
            }

            // Send each header the setting calls for.
            foreach (g2ml_sessionCacheHeaders(session_cache_limiter(), (int) session_cache_expire(), time(), $g2mlScriptModified) as $g2mlCacheName => $g2mlCacheValue)
            {
                header($g2mlCacheName . ': ' . $g2mlCacheValue); // One header.
            }
        }
    }
    else
    {
        // Start the session with the cookie settings given above.
        session_start();

        // Regenerate session ID periodically to prevent session fixation
        // 📖 Reference: https://www.php.net/manual/en/function.session-regenerate-id.php
        g2ml_sessionRegenerateIfOld();
    }
}

// Stop private pages being stored by the browser (#213). This must come after
// session_start(), which sends cache headers of its own, and before the session
// is checked below, so a visitor whose sign-in has just run out is still
// covered.
if (function_exists('g2ml_sendPrivatePageCacheHeaders'))
{
    g2ml_sendPrivatePageCacheHeaders();
}

// ============================================================================
// ⚙️ Step 8 (moved up): Load Settings Cache
// ============================================================================
// Loads Default and System scope settings into memory. Org/User settings are
// loaded lazily on first getSetting() call.
//
// This used to run after the session check below. Since #368 that check needs
// the sign-in lengths (security.session_lifetime,
// security.signin_lifetime_days and security.signin_lifetime_admin_hours), so
// the settings are loaded first. Before this move the check would have read
// only the defaults written in the code.
// ============================================================================

// Load the site settings once for this request.
loadSettingsCache();

// Validate and refresh authenticated sessions against the database. With no
// database nothing can be checked, so nobody is signed out for that reason.
// 📖 Reference: session.php → validateUserSession(), refreshUserSession()
if (isset($_SESSION['user_uid']) && (int) $_SESSION['user_uid'] > 0 && getDB() !== null)
{
    // Read before the check below removes it.
    $signedInBeforeCheck = (int) $_SESSION['user_uid'];

    if (function_exists('validateUserSession') && !validateUserSession())
    {
        // The account whose sign-in ran out, kept in this session until the
        // next sign-in, so a dashboard form sent later can still be kept for
        // that account only (requireAuth() and form_refill.php, D-094).
        $_SESSION['_g2ml_signin_ended_uid'] = $signedInBeforeCheck;

        // DB session is invalid/expired — clear PHP session user data
        unset($_SESSION['user_uid'], $_SESSION['user_email'], $_SESSION['user_display_name']);
        unset($_SESSION['user_first_name'], $_SESSION['user_last_name'], $_SESSION['user_role']);
        unset($_SESSION['user_org_handle'], $_SESSION['user_avatar'], $_SESSION['user_timezone']);
        unset($_SESSION['email_verified'], $_SESSION['session_token']);

        // The account's display choice stays for this visit only (#354).
        g2ml_displayAccountForget();

        // And any form result remembered for that person (#291).
        if (function_exists('g2ml_csrfForgetResults'))
        {
            g2ml_csrfForgetResults();
        }
    }
    elseif (function_exists('refreshUserSession'))
    {
        refreshUserSession();
    }
}

// ============================================================================
// 🍪 Step 7.2: "Keep me signed in" (#368, D-099, D-100)
// ============================================================================
// PHP throws session data away when the browser is closed (its cookie ends)
// or when the data has not been used for a while. A sign-in made with "Keep
// me signed in" ticked also left a sign-in cookie holding its token. When
// nobody is signed in now, that cookie is checked against the database and,
// if the sign-in and the account are still good, the person is signed in
// again. Anything wrong deletes the cookie. Only on the main site and the
// dashboard; the rules are in session.php → g2ml_signInRebuild().
// ============================================================================

if (function_exists('g2ml_signInRebuild') && getDB() !== null && (!isset($_SESSION['user_uid']) || (int) $_SESSION['user_uid'] <= 0))
{
    // Signed in again: note the use, as for any signed-in request.
    if (g2ml_signInRebuild() && function_exists('refreshUserSession'))
    {
        refreshUserSession(); // lastActivityAt is now.
    }
}

// Typed values kept after a sign-in ran out are removed once their hour is
// up (form_refill.php, D-094).
if (function_exists('g2ml_formStashTidy'))
{
    g2ml_formStashTidy();
}

// The signed-in person's time zone, read from their account on every page, so a
// change made on another device applies here too (#353).
if (isset($_SESSION['user_uid']) && getDB() !== null)
{
    // user_time.php → g2ml_userZoneRefresh()
    g2ml_userZoneRefresh();
}

// Probabilistic session cleanup (1% of requests). Only the live copy: test
// copies share its database (D-029).
// 📖 Reference: session.php → cleanExpiredSessions()
if (
    function_exists('cleanExpiredSessions')
    && !g2ml_maintenanceSkipsBackgroundWork() // Skipped during maintenance (#383 W5).
    && g2ml_cleanupAllowed()
    && mt_rand(1, 100) === 1
)
{
    cleanExpiredSessions();
}

// ============================================================================
// 🔏 Step 7.5: Decide Debug Mode (#319)
// ============================================================================
// Only now is the session checked, so only now can we tell whether this is a
// global administrator. Database queries are recorded for the debug panel from
// this point on, and only for them.
// ============================================================================

// The debug request value, or null when none was sent.
if (isset($_GET['debug'])) // A debug value was sent.
{
    $g2mlDebugRequest = $_GET['debug']; // Use it.
}
else // Not sent, or null.
{
    $g2mlDebugRequest = null; // No debug request.
}

// Apply debug mode where the helper is loaded.
if (function_exists('g2ml_applyDebugMode'))
{
    g2ml_applyDebugMode(g2ml_getEnvironment(), $g2mlDebugRequest);
}
else
{
    define('G2ML_DEBUG', false);
}

// ============================================================================
// ⚙️ Step 8: Load Settings Cache — now done before the session check (#368)
// ============================================================================
// See "Step 8 (moved up)" above Step 7's session check.
// ============================================================================

// ============================================================================
// 🧹 Step 8.5: Probabilistic Retention Fallback (#167 / #178)
// Does nothing unless this copy is known to be live: see environment.php.
// ============================================================================
// Mirrors the existing 1% session-cleanup idiom above, but MUST run AFTER
// loadSettingsCache() (unlike that hook, which needs no settings at all) —
// this hook's very first checks read retention.* settings. It acts on 1
// request in 500 by default. Unless retention.enforcement_enabled is on (seeded
// off; migration 052 switches it on, #253), only old form attempt records are
// cleared (#212) and promised erasure follow-ups finished (#247); see cron.php for
// the full gate chain. NEVER runs the #163 deletion job — that executor is
// endpoint-only by design (web/Go2My.Link/_admin/public_html/cron.php).
// ============================================================================

// Now and then run the clean-up of old records, where that helper is loaded.
if (function_exists('g2ml_cronMaybeRunProbabilisticRetention'))
{
    g2ml_cronMaybeRunProbabilisticRetention();
}

// A live site that nothing marks as live runs no clean-up at all, so say so in
// the error log, about once a day (#158).
if (function_exists('g2ml_cronReportUnknownCopy'))
{
    g2ml_cronReportUnknownCopy(g2ml_getEnvironment(), g2ml_currentCopyChannel());
}

// Database upgrade steps waiting after an upload: one error-log row a day
// (#383 W9). Main site and dashboard only, never for the programming interface,
// and not while maintenance is running an upgrade. Guarded: on a partly
// deployed tree missing the file the page still loads, with no notice.
if (file_exists(G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'upgrade_notice.php')) // Present.
{
    require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'upgrade_notice.php'; // The notice (also the dashboard banner).

    if (in_array(g2ml_getComponent(), array('A', 'Admin'), true) && !defined('G2ML_NO_LONG_SESSION') && !g2ml_maintenanceSkipsBackgroundWork() // An ordinary page.
        && g2ml_upgradeCheckIsDue(G2ML_ROOT, time())) // Files only, so most requests stop here.
    {
        g2ml_upgradeReportWaiting(getDB(), G2ML_ROOT, g2ml_getEnvironment(), time()); // Once a day, or after an upload.
    }
}

// The daily check for a newer release (#384 U5). Component A (the main site)
// only: never a shortlink (B), LinksPage (C), the dashboard or the programming
// interface, so those requests do not even load the code. It runs after the page
// has been sent, and only on a server that can send a page early (PHP-FPM or
// LiteSpeed); elsewhere it is not run on a visitor's request at all.
if (g2ml_getComponent() === 'A' && !defined('G2ML_NO_LONG_SESSION') && file_exists(G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'update_sources.php')) // The main site, with the file present.
{
    require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'update_sources.php'; // The sources and the daily check.

    if (!g2ml_maintenanceSkipsBackgroundWork() && g2ml_updateCheckIsDue(G2ML_ROOT, time())) // Not during an upgrade, and one small file says it is due.
    {
        g2ml_updateScheduleDailyCheck(G2ML_ROOT); // Kept until the page has been sent, or not run at all.
    }
}

// ============================================================================
// 🌍 Step 9: Detect and Set Locale
// ============================================================================
// Resolves the user's preferred locale from URL, session, cookie,
// Accept-Language header, or default setting.
// ============================================================================

// Work out which language this visit uses.
detectLocale();

// Delete optional cookies the visitor has not allowed (or has since refused),
// on every site that starts here, redirects included (#345, D-061).
if (function_exists('g2ml_removeOptionalCookies'))
{
    g2ml_removeOptionalCookies(); // Only the ones this request carried.
}

// An old display cookie for this host only is deleted once the shared one exists (#354).
if (function_exists('g2ml_displayTidyCookies'))
{
    g2ml_displayTidyCookies(); // Does nothing for most requests.
}

// ============================================================================
// 🚧 Step 9.5: Only Named People May Use a Test Copy (#357, D-087)
// ============================================================================
// Runs last, so the session, the settings and the words are all ready. On the
// live copy, an organisation's own domain and local development it does
// nothing. On a test copy it lets through a global administrator or someone
// named for that copy, and answers everyone else with the gate: a sign-in page
// for a web page, JSON for the API, a line of text for a timed-job call. It
// fails closed: with the database down nobody is let in. The rules are in
// _functions/test_gate.php.
// ============================================================================

g2ml_testGateEnforce(); // Returns only when the request may carry on.

// ============================================================================
// 🚧 Step 9.55: Maintenance Mode (#383 W5)
// ============================================================================
// After the settings, the words and the test site gate are ready. Short links
// and lnks.page are never paused; the main site still shows its pages; the
// dashboard shows a maintenance page; changes get 503 with Retry-After. The
// setup wizard does not load this file, so it stays open. The rules are in
// _functions/maintenance.php.
// ============================================================================

g2ml_maintenanceEnforce(G2ML_ROOT, g2ml_getComponent()); // Returns only when the request may carry on.

// ============================================================================
// 📜 Step 9.6: Accounts That Never Accepted the Terms (#365, D-095)
// ============================================================================
// Runs after the sign-in check, the "Keep me signed in" rebuild and the test
// site gate, so it sees whoever is signed in by any of those routes. An account
// with no acceptance recorded reaches only the acceptance page and the places
// listed in terms.php → g2ml_termsGatePlaceAllowed(); everything else is sent
// to that page (or refused, for JSON). It reads the account on every request,
// so sign-ins already running are covered too. It does nothing on the
// short-link site and LinksPages, and lets everyone through when the
// acceptance cannot be read (before migration 056, or a database fault).
// ============================================================================

if (function_exists('g2ml_termsGateEnforce'))
{
    g2ml_termsGateEnforce(); // Returns only when the request may carry on.
}

// ============================================================================
// 📋 Step 10 (continued): Debug Info Collection
// ============================================================================
// Provide a function that the debug panel (in footer.php) can call to get
// debug information gathered during the request.
// ============================================================================

/**
 * Get debug information for the current request.
 *
 * @return array  Debug data including timing, memory, queries, settings, etc.
 */
function g2ml_getDebugInfo(): array
{
    if (defined('G2ML_COMPONENT')) {
        $debugComponent = G2ML_COMPONENT;
    } else {
        $debugComponent = 'unknown';
    }
    if (defined('G2ML_COMPONENT_NAME')) {
        $debugComponentName = G2ML_COMPONENT_NAME;
    } else {
        $debugComponentName = 'unknown';
    }

    // The recorded database queries, or none.
    if (isset($GLOBALS['_g2ml_query_log'])) // A log exists.
    {
        $debugQueries = $GLOBALS['_g2ml_query_log']; // Use it.
    }
    else // No log, or null.
    {
        $debugQueries = []; // No queries.
    }

    // The address asked for, or empty.
    if (isset($_SERVER['REQUEST_URI'])) // The server reported it.
    {
        $debugRequestURI = $_SERVER['REQUEST_URI']; // Use it.
    }
    else // Not reported, or null.
    {
        $debugRequestURI = ''; // Empty.
    }

    // The HTTP method, or empty.
    if (isset($_SERVER['REQUEST_METHOD'])) // The server reported it.
    {
        $debugRequestMethod = $_SERVER['REQUEST_METHOD']; // Use it.
    }
    else // Not reported, or null.
    {
        $debugRequestMethod = ''; // Empty.
    }

    // The panel's figures.
    return [
        'environment'    => G2ML_ENVIRONMENT,
        'component'      => $debugComponent,
        'componentName'  => $debugComponentName,
        'locale'         => getLocale(),
        'textDirection'  => getTextDirection(),
        'phpVersion'     => PHP_VERSION,
        'executionTime'  => round((microtime(true) - G2ML_START_TIME) * 1000, 2) . ' ms',
        'peakMemory'     => round(memory_get_peak_usage() / 1024 / 1024, 2) . ' MB',
        'queryCount'     => count($debugQueries),
        'queries'        => $debugQueries,
        'sessionActive'  => (session_status() === PHP_SESSION_ACTIVE),
        'requestURI'     => $debugRequestURI,
        'requestMethod'  => $debugRequestMethod,
    ];
}
