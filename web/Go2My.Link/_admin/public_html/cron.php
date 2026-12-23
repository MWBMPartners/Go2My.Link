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
 * ⏰ Go2My.Link — Scheduled Jobs Dispatch Endpoint (Admin Dashboard) (#163, #167)
 * ============================================================================
 *
 * A token-guarded standalone endpoint any external scheduler can hit —
 * Dreamhost Panel cron `curl`, cron-job.org, GitHub Actions `schedule:` (see
 * .github/HANDOFF.md and issue #178 for the scheduler decision). Reachable at
 * https://admin.go2my.link/cron.php. It answers 404 unless this copy is known to
 * be the live one and the address is not a test address (D-029, #158).
 *
 * ----------------------------------------------------------------------------
 * Why this is a standalone script, not a pages/* route
 * ----------------------------------------------------------------------------
 * The router (index.php) wraps every page in the site's HTML header,
 * navigation and footer and requires a signed-in user; a scheduler's request
 * needs neither, and gets a short plain-text or JSON answer with its own
 * status code. This
 * file is therefore a second, independent entry point in public_html/, served directly
 * by the existing `.htaccess` clean-URL rule (RewriteCond
 * %{REQUEST_FILENAME} !-f) — because cron.php IS a real file, that rule never
 * routes it through index.php at all.
 *
 * ----------------------------------------------------------------------------
 * Safety model — every refusal is a byte-identical generic 404
 * ----------------------------------------------------------------------------
 * (A fault is not a refusal: with the database unreachable the answer is a
 * plain-text 503 with Retry-After, and a request that breaks is a plain-text
 * 500. page_init.php sends these, as it does for every address, #292.)
 *
 * cron.enabled defaults OFF and cron.dispatch_token defaults to NULL (see
 * web/_sql/seeds/020_cron_gdpr_settings.sql) — a fresh install's endpoint
 * answers 404 to every request, indistinguishable from a file that does not
 * exist. Feature-off is NOT logged (not an attack); a wrong/missing token
 * WITH the feature on IS logged (cron_dispatch_denied) before the same 404.
 * No rate limiting is added deliberately — a 256-bit token is not
 * brute-forceable, and a failure sleep() would tie up an Apache/FastCGI
 * worker (a self-inflicted DoS lever on shared hosting).
 *
 * The #163 deletion executor only ever runs from THIS endpoint — never from
 * the probabilistic page_init.php fallback (retention-only) — because
 * irreversible work must never ride an anonymous visitor's request.
 * G2ML_CRON_DISPATCH is defined BEFORE page_init.php runs specifically so
 * that fallback hook can detect an endpoint run already in progress and skip
 * itself (no self-race for the advisory lock).
 *
 * ----------------------------------------------------------------------------
 * Answers once let in
 * ----------------------------------------------------------------------------
 *   200  The run finished (perhaps stopping early for time), or was skipped
 *        because another run was still going.
 *   409  The run happened, but a job reported a problem (#342). "problemJobs"
 *        names the jobs. Global administrators are e-mailed at most once a day.
 *   400  Unknown job name.
 *
 * ----------------------------------------------------------------------------
 * Parameters
 * ----------------------------------------------------------------------------
 *   Header X-G2ML-Cron-Token   Preferred token transport.
 *   POST field token           For a timer that can send a body but not a
 *                              header (#178). Not written to access logs.
 *   ?token=                    Fallback transport for header-less schedulers.
 *                              NOTE: this form lands in Apache access logs —
 *                              the header is strongly recommended instead.
 *   ?job=                      Optional. One of 'deletion' | 'retention' |
 *                              'all' (default). Anything else is a 400 —
 *                              evaluated ONLY after authentication succeeds,
 *                              so an invalid job name can never be used to
 *                              probe for the endpoint's existence.
 *   ?via=                      Optional label for the run's record: one of
 *                              'dreamhost' | 'github' | 'webcron' (#178);
 *                              anything else is recorded as 'unspecified'.
 *                              It never changes whether a call is let in.
 *
 * The token is the one made on the staff screen
 * (https://admin.go2my.link/staff/timed-jobs), stored only as a hash in
 * cron.dispatch_token_hash, or else one set by hand the older way in
 * cron.dispatch_token (see web/_functions/timed_jobs.php). Every run, and every
 * call turned away because another run was still going, is recorded in
 * tblScheduledJobRuns for that screen.
 *
 * @package    Go2My.Link
 * @subpackage ComponentA_Admin
 * @version    1.0.0
 * @since      v1.7.0 — GDPR Scheduled Jobs (#163, #167)
 *
 * 📖 References:
 *     - Job library:                web/_functions/cron.php
 *     - Existing #163 executor:     web/_functions/data_rights.php
 *     - Standalone-entry precedent: web/Go2My.Link/_admin/public_html/analytics-export.php
 *     - Settings seed (all OFF):    web/_sql/seeds/020_cron_gdpr_settings.sql
 * ============================================================================
 */

// Show no PHP errors on screen, even if this file stops before the application
// has started. A signed-in global administrator gets them back later (#319).
if (function_exists('ini_set'))
{
    ini_set('display_errors', '0');
    ini_set('display_startup_errors', '0');
}

// Do not name the PHP version in the response headers either.
if (function_exists('header_remove'))
{
    header_remove('X-Powered-By');
}

// ============================================================================
// 🚩 Step 0: Mark this request as the dispatch entry point BEFORE
// page_init.php runs, so the probabilistic retention hook there skips itself
// and cannot race this request for the advisory lock.
// ============================================================================

// Mark this request as the dispatch entry point.
define('G2ML_CRON_DISPATCH', true);

// A 500 or 503 from here is a line of plain text, not a web page (#292).
define('G2ML_ERROR_FORMAT', 'text');

// ============================================================================
// 📦 Step 1: Load Component Auth Credentials (mirrors analytics-export.php)
// ============================================================================

// Work out where this component's credentials file is (two folders up, in .auth).
$componentAuthPath = dirname(__DIR__, 2)
    . DIRECTORY_SEPARATOR . '.auth'
    . DIRECTORY_SEPARATOR . 'auth_creds.php';

if (file_exists($componentAuthPath))
{
    require_once $componentAuthPath;
}
else
{
    // Plain error_log(): the application is not loaded yet, and the line holds no personal data (#347).
    error_log('[Go2My.Link] CRITICAL: Component A auth_creds.php not found at: ' . $componentAuthPath);
}

// ============================================================================
// 🏷️ Step 2: Define Component Constants (mirrors analytics-export.php)
// ============================================================================

// Say which part of the site this is, for the shared code that follows.
define('G2ML_COMPONENT',        'Admin');
define('G2ML_COMPONENT_NAME',   'Admin Dashboard');
define('G2ML_COMPONENT_DOMAIN', 'admin.go2my.link');

// This entry point stays usable for someone who has not yet accepted the Terms
// (#365, D-095). The Terms check (terms.php) reads this rather than the web
// server's SCRIPT_NAME, which differs between hosts.
define('G2ML_TERMS_GATE_OPEN', true);
define('G2ML_ROOT', dirname(__DIR__, 3));

// 🩹 If the update button's swap of the site's folders was cut off part-way,
// it is put right before anything from the shared folders is loaded (#384, U7).
if (is_file(G2ML_ROOT . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'switch.json') && is_file(G2ML_ROOT . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'escape' . DIRECTORY_SEPARATOR . 'guard.php')) // Rare: a swap's journal is there.
{
    require_once G2ML_ROOT . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'escape' . DIRECTORY_SEPARATOR . 'guard.php'; // Kept outside the release folders by the switch; stops this request if the shared folders are not in place.
}

// ============================================================================
// 🚀 Step 3: Bootstrap the Application (loads _functions/*.php incl.
// cron.php, and the settings cache).
// ============================================================================

require_once G2ML_ROOT
    . DIRECTORY_SEPARATOR . '_includes'
    . DIRECTORY_SEPARATOR . 'page_init.php';

// ============================================================================
// 🧪 Step 3b: Only the live copy runs jobs.
//
// Test copies share the live database, and so the live cron switch and token
// (D-029, #158). A copy that is not known to be live is refused too. Refuse
// before any setting is read, with the same generic 404 as every other refusal.
// ============================================================================

// Refuse the request unless this copy is the live one and the address is not a test address.
if (!g2ml_cleanupAllowed())
{
    if (g2ml_currentCopyChannel() === 'unknown')
    {
        g2ml_serverLog('[Go2My.Link] WARNING: timed jobs refused because this copy is not marked as live. See .g2ml-channel in docs/DEPLOYMENT.md.');
    }

    // Answer with the generic 404 and stop.
    g2ml_cronEmitNotFound();
}

// ============================================================================
// 🔐 Step 4: Method Guard — GET and POST only.
// ============================================================================

// Read the request method (only GET and POST are let through, below).
$requestMethod = ''; // Empty when the web server gave no method.
if (isset($_SERVER['REQUEST_METHOD']))
{
    $requestMethod = $_SERVER['REQUEST_METHOD']; // The method the web server gave.
}

// Refuse any method but GET and POST with a 405 and stop.
if ($requestMethod !== 'GET' && $requestMethod !== 'POST')
{
    http_response_code(405);
    header('Content-Type: text/plain; charset=utf-8');
    header('Allow: GET, POST');
    echo 'Method Not Allowed';
    exit;
}

// ============================================================================
// 🔒 Step 5: Authorisation.
//
// EVERY failure path below converges on g2ml_cronEmitNotFound() — a
// byte-identical generic 404 (no distinction between "feature off", "no
// token configured", "no token presented", and "wrong token"). The endpoint
// is deliberately indistinguishable from a file that does not exist.
// ============================================================================

// Read the cron switch; it is off unless set to true.
$cronEnabled = getSetting('cron.enabled', false);

if ($cronEnabled !== true)
{
    // Feature off is not an attack signal — no logging, straight to the 404.
    g2ml_cronEmitNotFound();
}

// The token check and the record of runs (#178). Without the file, nobody is
// let in: the same 404.
$timedJobsLibrary = G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'timed_jobs.php';

// Refuse (as a 404) when the timed jobs library file is missing.
if (!file_exists($timedJobsLibrary))
{
    g2ml_serverLog('[Go2My.Link] ERROR: timed jobs refused because _functions/timed_jobs.php is missing. Upload web/_functions in full.');
    g2ml_cronEmitNotFound();
}

require_once $timedJobsLibrary;

// A token made on the staff screen is stored only as a hash; one set by hand
// the older way is still accepted until then (see timed_jobs.php).
$providedToken = g2ml_cronReadPresentedToken($_SERVER, $_GET, $_POST);
$storedHash    = getSetting('cron.dispatch_token_hash', null);
$storedToken   = getSetting('cron.dispatch_token', null);

if (g2ml_timedJobsTokenMatches($providedToken, $storedHash, $storedToken) !== true)
{
    // The feature IS on but auth failed — log the denial (no token material
    // is ever logged), then the SAME 404.
    // A stranger can repeat this for ever, so it is capped per address (#348).
    $logDetails = g2ml_securityLogPlace('log_cron_denied'); // Under the hourly cap?

    if ($logDetails !== null) // Yes.
    {
        $logDetails['reason'] = 'auth'; // Why it was refused.

        logActivity('cron_dispatch_denied', 'denied', 404, [
            'logData' => $logDetails, // The details.
        ]);
    }

    // Answer with the generic 404 and stop.
    g2ml_cronEmitNotFound();
}

// ============================================================================
// 🧭 Step 6: Job selection — evaluated ONLY post-auth, so an invalid job name
// can never be used as an existence oracle for the endpoint.
// ============================================================================

// Read the job name from the address; it is checked after the sign-in test.
$rawJob = null; // No job named in the address.
if (isset($_GET['job']))
{
    $rawJob = $_GET['job']; // The job named in the address, checked below.
}

// A list ("?job[]=x") was emptied by page_init.php, and empty means "run every
// job". Refuse it instead (#292).
if (g2ml_queryValueWasList('job'))
{
    $rawJob = [];
}

// Turn the job name into a known job name, or null when it is not one.
$jobName = g2ml_cronNormaliseJobName($rawJob);

// Refuse an unknown job name with a 400 and stop.
if ($jobName === null)
{
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['status' => 'error', 'error' => 'invalid_job']);
    exit;
}

// ============================================================================
// 🔒 Step 7: Advisory lock — timeout 0, never queues. A concurrent run
// (another scheduler firing early, or an overlapping fallback hook — though
// G2ML_CRON_DISPATCH already prevents that specific race) short-circuits to
// a deliberate 200 'skipped' so schedulers do not retry-storm.
// ============================================================================

// What started this run, for its record only (?via=, set by the instructions
// on the staff screen for each method; #178).
// Read the label for this run from the address.
$viaParameter = null; // No ?via= given.
if (isset($_GET['via']))
{
    $viaParameter = $_GET['via']; // The label given in the address.
}
$triggerSource = g2ml_timedJobsNormaliseSource($viaParameter);

// Maintenance mode: this run is skipped, and the next one does the work (#383 W5).
if (g2ml_maintenanceSkipsBackgroundWork())
{
    g2ml_timedJobsRecordRun(gmdate('Y-m-d H:i:s'), $jobName, $triggerSource, 'skipped', ['reason' => 'maintenance'], 0);

    // Say the run was skipped because of maintenance, then stop.
    http_response_code(200);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['status' => 'skipped', 'reason' => 'maintenance']);
    exit;
}

// If the lock cannot be taken (normally because another run holds it; a database failure does the same),
// record that this call was skipped, answer 200 and stop.
if (g2ml_cronAcquireLock() !== true)
{
    g2ml_timedJobsRecordRun(gmdate('Y-m-d H:i:s'), $jobName, $triggerSource, 'skipped', ['reason' => 'already_running'], 0);

    // Answer that the run was skipped.
    http_response_code(200);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['status' => 'skipped', 'reason' => 'already_running']);
    exit;
}

// ============================================================================
// 🏃 Step 8: Run the requested job(s) and report. The lock is released in a
// finally block regardless of outcome; connection close is the backstop.
// ============================================================================

// Run the jobs, and always release the lock afterwards.
try
{
    $maxRuntimeSeconds = g2ml_cronClampInt(getSetting('cron.max_runtime_seconds', 50), 1, 300, 50);
    $report            = g2ml_cronRunJobs($jobName, $maxRuntimeSeconds);
}
finally
{
    g2ml_cronReleaseLock();
}

// The record the staff screen shows, and the answer to the caller, hold counts
// only, never the request numbers a report-only erasure run lists (#178). The
// result is worked out from the full report first. A record that cannot be
// written is in the server error log; the run itself has happened, so the
// answer is not changed by that.
//
// A run that reported a problem is answered with
// G2ML_TIMED_JOBS_PROBLEM_STATUS (409), not 200, so that every kind of timer
// shows it as a failure (#342). The other jobs still ran: the answer names the
// ones with a problem and gives every job's counts.
$runResult   = g2ml_timedJobsRunResult($report);
$problemJobs = g2ml_timedJobsProblemJobs($report); // Names of the jobs that had a problem.
// Whether erasure stopped for want of a usable recorded account.
$actorProblem = (isset($report['jobs']['deletion']['error']) && $report['jobs']['deletion']['error'] === 'actor_not_configured');
$report['jobs'] = g2ml_timedJobsRunSummary($report['jobs']);

// Record the run for the staff screen, with the short summary only (lists become counts, text is cut short).
g2ml_timedJobsRecordRun(
    (string) $report['startedAt'],
    $jobName,
    $triggerSource,
    $runResult,
    $report['jobs'],
    (int) $report['elapsedMs']
);

// Success, unless a job reported a problem.
$httpStatus = 200;

if ($runResult === 'error') // A job reported a problem.
{
    $httpStatus            = G2ML_TIMED_JOBS_PROBLEM_STATUS; // A failure to a timer.
    $report['status']      = 'error';                        // And in the answer.
    $report['problemJobs'] = $problemJobs;                   // Job names only.

    // Tell the global administrators, at most once a day. A fault in sending
    // must not replace the answer above.
    try
    {
        g2ml_timedJobsEmailProblem($problemJobs, $actorProblem); // Sends nothing if one went today.
    }
    catch (\Throwable $emailError) // Any fault from the e-mail code.
    {
        g2ml_serverLog('[Go2My.Link] ERROR: timed jobs could not e-mail the administrators: ' . get_class($emailError)); // The fault's kind only.
    }
}

http_response_code($httpStatus); // The status chosen above.
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
// nosemgrep: g2ml-request-echoed-unescaped -- JSON answer for a token holder, sent as application/json with nosniff
echo json_encode($report, JSON_PRETTY_PRINT);
exit;
