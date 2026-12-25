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
 * ⏰ Go2My.Link — Scheduled Jobs (GDPR Deletion + Retention) (#163, #167)
 * ============================================================================
 *
 * Provider-agnostic scheduled-jobs library. Holds ALL job logic — pure helpers
 * plus the DB sweeps themselves — for two callers:
 *
 *   (a) the token-guarded standalone endpoint
 *       web/Go2My.Link/_admin/public_html/cron.php, hit by any external
 *       scheduler (Dreamhost Panel cron, cron-job.org, GitHub Actions
 *       `schedule:`);
 *   (b) a probabilistic fallback hook called once per request from
 *       _includes/page_init.php (mirrors the existing 1-in-100 session/API
 *       log idioms — see session.php::cleanExpiredSessions() and
 *       api_ratelimit.php's own probabilistic prune) that runs RETENTION ONLY,
 *       and never the activity-log purge (#256), which is endpoint-only.
 *
 * The #163 deletion executor is deliberately endpoint-only — irreversible
 * work must never ride an anonymous visitor's request. Every entry function
 * re-checks its own gate setting and returns a no-op report when its feature
 * is off (the one exception: the retention job always clears form attempt
 * records, #212). Requiring this file does nothing by itself; what runs
 * depends on the settings (web/_sql/seeds/020_cron_gdpr_settings.sql). The
 * timer, account erasure and the clean-up of old records are all seeded off;
 * migration 052 switches the clean-up on at launch (#253, D-064).
 *
 * Concurrency across both callers is a single MySQL advisory lock
 * (GET_LOCK/RELEASE_LOCK, timeout 0 — never blocks, always short-circuits to
 * "skipped"), which is crash-safe (MySQL releases it automatically if the
 * holding connection dies) and works unmodified on Dreamhost shared hosting.
 *
 * Dependencies: db_query.php (dbSelect/dbSelectOne/dbUpdate/dbDelete),
 *               settings.php (getSetting), activity_logger.php (logActivity),
 *               data_rights.php (g2ml_processDataDeletion — #163's existing,
 *               untouched executor), session.php (cleanExpiredSessions).
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @version    1.0.0
 * @since      v1.7.0 — GDPR Scheduled Jobs (#163, #167)
 *
 * 📖 References:
 *     - GDPR Art 17 (erasure SLA):  https://gdpr-info.eu/art-17-gdpr/
 *     - GDPR Recital 26 (anon.):    https://gdpr-info.eu/recitals/no-26/
 *     - MySQL GET_LOCK:             https://dev.mysql.com/doc/refman/8.0/en/locking-functions.html
 *     - Existing executor:          web/_functions/data_rights.php
 *                                   (g2ml_processDataDeletion, g2ml_anonymiseUserData)
 *     - Standalone-endpoint model:  web/Go2My.Link/_admin/public_html/analytics-export.php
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

// The role that counts now, not just the stored one (#382)
require_once __DIR__ . DIRECTORY_SEPARATOR . 'effective_role.php';
// g2ml_linkErasureFinishPending(): erased links' histories (#447).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'link_erasure.php'; // Defines the follow-up.

// g2ml_serverLog(): the server's log, with e-mail addresses masked (#347)
require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php';

require_once __DIR__ . DIRECTORY_SEPARATOR . 'environment.php';
// How retention settings are limited, shared with the Privacy Policy (#253).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'retention_numbers.php';
// Upgrade backups are deleted after seven days (#383 W6, D-126).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'setup' . DIRECTORY_SEPARATOR . 'backup.php';

// How old a half-written export file, or one no request row points at, must be
// before the clean-up removes it (#366). Far longer than any export takes.
const G2ML_RETENTION_STRAY_EXPORT_HOURS = 3; // Hours.

// ============================================================================
// 🔑 Auth / Parsing Helpers (PURE unless noted)
// ============================================================================

/**
 * Constant-time comparison of the presented cron token against the stored
 * token.
 *
 * PURE — no DB, no settings lookups; every input is a parameter so this is
 * fully unit-testable without a database.
 *
 * Refuses (returns false) on: a null/empty provided token; a null/empty
 * stored token (the fail-safe that keeps the endpoint unreachable while
 * cron.dispatch_token is unset — its seeded default); and a stored token
 * shorter than 32 characters (a weak owner-set token must fail closed rather
 * than "work").
 *
 * Both sides are hashed (SHA-256, raw binary) BEFORE hash_equals() so the
 * comparison is constant-time end to end and never leaks the stored token's
 * true length via timing.
 *
 * @param  string|null $providedToken  The token presented by the caller.
 * @param  string|null $storedToken    The token from getSetting('cron.dispatch_token').
 * @return bool                        True only on an exact, well-formed match.
 *
 * 📖 Reference: https://www.php.net/manual/en/function.hash-equals.php
 */
function g2ml_cronVerifyToken(?string $providedToken, ?string $storedToken): bool
{
    if (!is_string($providedToken) || $providedToken === '')
    {
        return false;
    }

    // A stored token that is missing or empty must refuse everyone.
    if (!is_string($storedToken) || $storedToken === '')
    {
        return false;
    }

    // A stored token shorter than 32 characters is too weak, so it refuses everyone.
    if (strlen($storedToken) < 32)
    {
        return false;
    }

    // Hash both tokens first, so the comparison takes the same time whatever their lengths.
    $providedDigest = hash('sha256', $providedToken, true);
    $storedDigest   = hash('sha256', $storedToken, true);

    return hash_equals($storedDigest, $providedDigest);
}

/**
 * PURE — read the presented cron token from the request, in this order: the
 * X-G2ML-Cron-Token header (preferred); a "token" field in a POST body, for a
 * timer that can send a body but not a header (#178); ?token= in the address,
 * for a timer that can send neither, which leaves the token in the web
 * server's access log; else null.
 *
 * @param  array $server  The $_SERVER superglobal (or an equivalent test array).
 * @param  array $get     The $_GET superglobal (or an equivalent test array).
 * @param  array $post    The $_POST superglobal (or an equivalent test array).
 * @return string|null    The presented token, or null when none is set.
 */
function g2ml_cronReadPresentedToken(array $server, array $get, array $post = []): ?string
{
    if (isset($server['HTTP_X_G2ML_CRON_TOKEN'])
        && is_string($server['HTTP_X_G2ML_CRON_TOKEN'])
        && $server['HTTP_X_G2ML_CRON_TOKEN'] !== '')
    {
        return $server['HTTP_X_G2ML_CRON_TOKEN'];
    }

    // A non-empty token field in the POST body.
    if (isset($post['token']) && is_string($post['token']) && $post['token'] !== '')
    {
        return $post['token'];
    }

    // A non-empty token in the address.
    if (isset($get['token']) && is_string($get['token']) && $get['token'] !== '')
    {
        return $get['token'];
    }

    return null;
}

/**
 * PURE — normalise the caller-supplied ?job= value to one of 'deletion',
 * 'retention', or 'all'.
 *
 * An absent value (null) or an empty string both mean "run everything" and
 * normalise to 'all'. Any value that is not a string, or a string that is not
 * exactly one of the three accepted (lower-case only — 'ALL' is rejected, not
 * silently folded) is invalid and returns null so the caller can 400.
 *
 * @param  mixed $rawJob  The raw $_GET['job'] value (or an equivalent test value).
 * @return string|null    'deletion'|'retention'|'all', or null when invalid.
 */
function g2ml_cronNormaliseJobName(mixed $rawJob): ?string
{
    if ($rawJob === null)
    {
        return 'all';
    }

    // Anything that is not text is invalid.
    if (!is_string($rawJob))
    {
        return null;
    }

    // An empty text means run everything.
    if ($rawJob === '')
    {
        return 'all';
    }

    // The only job names that are accepted.
    $validJobNames = ['deletion', 'retention', 'all'];

    // Accept the name only when it is exactly one of them.
    if (in_array($rawJob, $validJobNames, true))
    {
        return $rawJob;
    }

    return null;
}

/**
 * Emit a byte-identical generic 404 and exit.
 *
 * NOT pure — sends headers and terminates the request. Used for EVERY
 * authorisation failure path (feature off, no token configured, no token
 * presented, wrong token) so the endpoint's response can never be used as an
 * oracle for which of those is true — it is indistinguishable from a file
 * that does not exist.
 *
 * @return void  Always exits — never returns.
 */
function g2ml_cronEmitNotFound(): void
{
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not Found';
    exit;
}

// ============================================================================
// 🔒 Concurrency — MySQL Advisory Lock
// ============================================================================

/**
 * Acquire the shared cron advisory lock with a zero-second timeout.
 *
 * Uses GET_LOCK(CONCAT(DATABASE(), ':g2ml_cron'), 0). The DATABASE() prefix
 * namespaces the lock name on a shared MySQL server (Dreamhost hosts many
 * schemas per server); a zero timeout means this call NEVER blocks — it
 * either acquires immediately or fails immediately, so a caller that loses
 * the race short-circuits to a 'skipped' report rather than queuing. The lock
 * is automatically released by MySQL if the holding connection dies, so a
 * killed FastCGI worker can never leave the job permanently locked.
 *
 * @return bool  True only when GET_LOCK() returned integer 1.
 *
 * 📖 Reference: https://dev.mysql.com/doc/refman/8.0/en/locking-functions.html#function_get-lock
 */
function g2ml_cronAcquireLock(): bool
{
    $row = dbSelectOne("SELECT GET_LOCK(CONCAT(DATABASE(), ':g2ml_cron'), 0) AS lockResult", '', []);

    // No row or a database failure: the lock was not acquired.
    if (!is_array($row))
    {
        return false;
    }

    return ((int) $row['lockResult']) === 1;
}

/**
 * Release the shared cron advisory lock. Best-effort — the lock self-releases
 * on connection close regardless, so a failure here is not fatal to anything.
 *
 * @return void
 *
 * 📖 Reference: https://dev.mysql.com/doc/refman/8.0/en/locking-functions.html#function_release-lock
 */
function g2ml_cronReleaseLock(): void
{
    dbSelectOne("SELECT RELEASE_LOCK(CONCAT(DATABASE(), ':g2ml_cron')) AS releaseResult", '', []);
}

// ============================================================================
// 🧮 Setting Clamps (PURE — unit-testable fail-safes)
// ============================================================================

/**
 * PURE — resolve the effective grace-period (in days) a deletion request must
 * sit for before it becomes eligible for execution.
 *
 * Any non-numeric value, or a value outside the sane [1, 365] window, falls
 * back to the published default of 30 — this NEVER lets a misconfigured
 * setting shrink the grace window to 0 (which would let a request be
 * executed the instant it is created, defeating the cancellation window the
 * confirmation email promises) or silently balloon it to something absurd.
 *
 * @param  mixed $settingValue  The raw compliance.data_deletion_grace_days value.
 * @return int                  A grace period in days, always within [1, 365].
 */
function g2ml_cronEffectiveGraceDays(mixed $settingValue): int
{
    // The limits are written once, in retention_numbers.php (#253).
    return g2ml_retentionGraceDays($settingValue);
}

/**
 * PURE — resolve the deletion executor's operating mode from its two gate
 * settings.
 *
 * Fail-safe by construction: the enabled flag must be the exact boolean
 * `true` to leave 'disabled', and the dry-run flag must be the exact boolean
 * `false` to unlock 'live' — anything else (missing, null, the string '0', an
 * integer, an object) is treated as "still dry-run", never as "live". This
 * means a setting read that returns an unexpected type (e.g. a settings-cache
 * miss returning the caller's own default) can never accidentally authorise
 * an irreversible run.
 *
 * @param  mixed $enabledSetting  getSetting('gdpr.deletion_job_enabled', false).
 * @param  mixed $dryRunSetting   getSetting('gdpr.deletion_job_dry_run', true).
 * @return string                 'disabled' | 'dry-run' | 'live'.
 */
function g2ml_cronDeletionMode(mixed $enabledSetting, mixed $dryRunSetting): string
{
    if ($enabledSetting !== true)
    {
        return 'disabled';
    }

    // Only the exact value false unlocks live erasure; anything else stays in dry-run.
    if ($dryRunSetting !== false)
    {
        return 'dry-run';
    }

    return 'live';
}

/**
 * PURE — clamp a raw setting value to an integer within [$min, $max],
 * falling back to $fallback when the raw value is not numeric.
 *
 * Used for every bounded integer setting in this file: the deletion batch
 * size (1–100), the retention batch size (50–2000), time budgets, AND the
 * probabilistic divisor (called with $min = 0 so a configured value of 0 or
 * below clamps to exactly 0 — the divisor's own "disabled" sentinel — while a
 * non-numeric value still falls back to a sane default rather than to 0).
 *
 * @param  mixed $value     The raw setting value.
 * @param  int   $min       The minimum accepted value (inclusive).
 * @param  int   $max       The maximum accepted value (inclusive).
 * @param  int   $fallback  Returned when $value is not numeric.
 * @return int              A value within [$min, $max], or $fallback.
 */
function g2ml_cronClampInt(mixed $value, int $min, int $max, int $fallback): int
{
    if (!is_numeric($value))
    {
        return $fallback;
    }

    // The value as a whole number.
    $intValue = (int) $value;

    // Below the minimum: use the minimum.
    if ($intValue < $min)
    {
        return $min;
    }

    // Above the maximum: use the maximum.
    if ($intValue > $max)
    {
        return $max;
    }

    return $intValue;
}

// ============================================================================
// 🚦 Dispatch
// ============================================================================

/**
 * Run the requested job(s) and assemble the run report.
 *
 * Under job='all', deletion runs BEFORE retention — the erasure SLA outranks
 * housekeeping. Each sub-job re-checks its OWN enable gate internally;
 * dispatch never overrides or bypasses them. Retention receives whatever
 * time budget remains after deletion returns (floored at 1 second) so a slow
 * deletion pass cannot starve retention of its own accounting entirely.
 *
 * @param  string $jobName            'deletion' | 'retention' | 'all'.
 * @param  int    $timeBudgetSeconds  The overall soft time budget for this run.
 * @return array                      {status, environment, jobName, startedAt,
 *                                     elapsedMs, partial, jobs: {...}}
 */
function g2ml_cronRunJobs(string $jobName, int $timeBudgetSeconds): array
{
    $startedAt = gmdate('Y-m-d H:i:s');
    $startTime = microtime(true);
    $deadline  = $startTime + $timeBudgetSeconds;

    // The environment is unknown unless the helper below can say.
    $environment = 'unknown';

    // Ask the environment helper when it is loaded.
    if (function_exists('g2ml_getEnvironment'))
    {
        $environment = g2ml_getEnvironment();
    }

    // The reports of the jobs that ran, and whether any of them stopped early.
    $jobs    = [];
    $partial = false;

    // Run the deletion job when it was asked for.
    if ($jobName === 'all' || $jobName === 'deletion')
    {
        $jobs['deletion'] = g2ml_cronRunDeletionJob($timeBudgetSeconds);

        // Note that the run stopped early when the deletion job says so.
        if (isset($jobs['deletion']['partial']) && $jobs['deletion']['partial'] === true)
        {
            $partial = true;
        }
    }

    // Run the retention job when it was asked for.
    if ($jobName === 'all' || $jobName === 'retention')
    {
        $remainingSeconds = (int) round($deadline - microtime(true));

        // Always give retention at least one second.
        if ($remainingSeconds < 1)
        {
            $remainingSeconds = 1;
        }

        // How many records each retention step may handle at a time, within 50 and 2000.
        $batchSize = g2ml_cronClampInt(getSetting('retention.batch_size', 500), 50, 2000, 500);

        // Run the retention job with the time that is left.
        $jobs['retention'] = g2ml_cronRunRetentionJob($remainingSeconds, $batchSize);

        // Note that the run stopped early when the retention job says so.
        if (isset($jobs['retention']['partial']) && $jobs['retention']['partial'] === true)
        {
            $partial = true;
        }
    }

    // How long the whole run took, in milliseconds.
    $elapsedMs = (int) round((microtime(true) - $startTime) * 1000);

    return [
        'status'      => 'ok',
        'environment' => $environment,
        'jobName'     => $jobName,
        'startedAt'   => $startedAt,
        'elapsedMs'   => $elapsedMs,
        'partial'     => $partial,
        'jobs'        => $jobs,
    ];
}

// ============================================================================
// 🗑️ #163 Deletion Executor
// ============================================================================

/**
 * Run the GDPR deletion executor, subject to ALL of interlocks I3–I11 (I1/I2
 * — the endpoint master switch and token auth — are enforced by the endpoint
 * BEFORE this is ever called; see cron.php's own docblock for the full list).
 *
 * Control flow:
 *   1. Resolve the mode (disabled/dry-run/live) — disabled returns immediately,
 *      touching nothing.
 *   2. Resolve the grace period and select due rows (requestType='deletion',
 *      status='pending', older than the grace window) — I6.
 *   3. Dry-run: log what WOULD be processed per row (data_deletion_due_dryrun)
 *      and return — NO writes to any subject data, NO status change.
 *   4. Live: resolve and validate the configured actor UID — refuses to start
 *      (I5) unless it references a real tblUsers row. Then, per row, bounded
 *      by the batch cap (I10) and the time budget, calls the EXISTING
 *      g2ml_processDataDeletion() (data_rights.php) — no reimplementation.
 *      That function re-checks status='pending' itself (I8) and
 *      g2ml_anonymiseUserData() is already transactional (I9). One failed row
 *      is logged and does not stop the batch.
 *   5. Full logging throughout (I11): per-row activity rows plus a run
 *      summary.
 *   6. After each request the recorded account is checked again; if it is no
 *      longer active (for example the request was its own), the batch stops and
 *      the report carries 'actor_not_configured' (#342).
 *
 * A request is marked completed in the same transaction as its erasure, so a
 * failure leaves both undone and the next run tries again (#465). A request the
 * person cancels while the batch is running is counted as 'cancelled', not as
 * failed.
 *
 * The tblDataDeletionRequests.requestType enum also allows 'anonymisation',
 * but no code path in this application ever inserts that value — this
 * function deliberately only ever selects requestType='deletion'.
 *
 * @param  int $timeBudgetSeconds  Soft time budget for the live-mode loop.
 * @return array                   A job report (shape varies by mode/outcome).
 */
function g2ml_cronRunDeletionJob(int $timeBudgetSeconds): array
{
    $enabledSetting = getSetting('gdpr.deletion_job_enabled', false);
    $dryRunSetting  = getSetting('gdpr.deletion_job_dry_run', true);

    // Work out what the job may do from its two settings.
    $mode = g2ml_cronDeletionMode($enabledSetting, $dryRunSetting);

    // Switched off: touch nothing.
    if ($mode === 'disabled')
    {
        return ['enabled' => false];
    }

    // How long a request waits before it is due, and how many may be carried out in one run.
    $graceDays  = g2ml_cronEffectiveGraceDays(getSetting('compliance.data_deletion_grace_days', 30));
    $batchLimit = g2ml_cronClampInt(getSetting('gdpr.deletion_job_batch', 10), 1, 100, 10);

    // Find the requests whose waiting time is over.
    $dueRequests = g2ml_cronFindDueDeletionRequests($graceDays, $batchLimit);

    // The query failed: log it and report the error.
    if ($dueRequests === false)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_cronRunDeletionJob — failed to query due deletion requests.');

        // Report that the query failed.
        return [
            'enabled' => true,
            'mode'    => $mode,
            'error'   => 'query_failed',
        ];
    }

    // Dry run: only record which requests would be carried out.
    if ($mode === 'dry-run')
    {
        $wouldProcess = [];
        // The requests that would wait: the only global administrator (#461, D-173).
        $wouldHold = [];
        // The requests whose role cannot be read, so a live run would leave them too.
        $unchecked = [];
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'global_admin_rules.php'; // The rule.

        // Log each due request without changing anything.
        foreach ($dueRequests as $dueRequest)
        {
            $requestUID = (int) $dueRequest['requestUID'];
            // Looking only, so no lock: nothing depends on the answer.
            $adminState = g2ml_globalAdminErasureState((int) $dueRequest['userUID']);

            if ($adminState === null) // Not known, and a live run erases nothing it cannot check.
            {
                $unchecked[] = $requestUID; // Listed apart.
                continue; // Nothing would happen to it.
            }

            if ($adminState['held']) // It would not be erased.
            {
                $wouldHold[] = $requestUID; // Listed apart.
                continue; // Nothing is due to happen to it.
            }

            // Write a log entry saying this request is due.
            logActivity('data_deletion_due_dryrun', 'success', null, [
                'userUID' => (int) $dueRequest['userUID'],
                'logData' => [
                    'requestUID'        => $requestUID,
                    'requestedAt'       => $dueRequest['createdAt'],
                    'eligibleSinceDays' => $graceDays,
                ],
            ]);

            // Remember its number in the list.
            $wouldProcess[] = $requestUID;
        }

        // Report how many are due and which would be carried out.
        return [
            'enabled'      => true,
            'mode'         => $mode,
            'due'          => count($dueRequests),
            'wouldProcess' => $wouldProcess,
            'held'         => $wouldHold, // Waiting for another global administrator.
            'unchecked'    => $unchecked, // The role could not be read.
        ];
    }

    // ------------------------------------------------------------------------
    // Live mode only from here — I5: refuse to start unless the configured
    // actor UID references an active tblUsers row.
    // ------------------------------------------------------------------------
    $actorUIDSetting = getSetting('gdpr.deletion_job_actor_uid', null);

    // No account is recorded unless the setting holds a number.
    $actorUID = 0;

    // Use the number in the setting.
    if (is_numeric($actorUIDSetting))
    {
        $actorUID = (int) $actorUIDSetting;
    }

    // Only an active account counts: a switched-off one stops the run (#178).
    if (!g2ml_cronDeletionActorActive($actorUID))
    {
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_cronRunDeletionJob — gdpr.deletion_job_actor_uid is unset or does not name an active account; refusing to run live.');

        // Log the refusal.
        logActivity('cron_deletion_job_run', 'error', null, [
            'logData' => ['error' => 'actor_not_configured'],
        ]);

        // Report that no active account is recorded.
        return [
            'enabled' => true,
            'mode'    => $mode,
            'error'   => 'actor_not_configured',
        ];
    }

    // ------------------------------------------------------------------------
    // I10 — batch cap already applied to the SELECT (LIMIT $batchLimit);
    // I7 is the caller's advisory lock; I6 is already baked into the WHERE
    // clause of g2ml_cronFindDueDeletionRequests(). Bound the LOOP itself by
    // the time budget so a slow batch stops cleanly rather than overrunning
    // the FastCGI request limit.
    // ------------------------------------------------------------------------
    $deadline  = microtime(true) + $timeBudgetSeconds;
    $processed = 0;
    $failed    = 0;
    // Requests of the only global administrator, which wait (#461, D-173).
    $held      = 0;
    // Requests the person cancelled after this run listed them (#465).
    $cancelled = 0;
    $partial   = false;
    // Set when the recorded account stops being usable during this batch (#342).
    $actorLost = false;

    // Carry out each due request, until time runs out or the account is lost.
    foreach ($dueRequests as $dueRequest)
    {
        if (microtime(true) >= $deadline)
        {
            $partial = true;
            break;
        }

        // The request's number, and the number of the account it is for.
        $requestUID = (int) $dueRequest['requestUID'];
        $userUID    = (int) $dueRequest['userUID'];

        // I8/I9 — g2ml_processDataDeletion() re-reads and requires
        // status='pending' itself, and its anonymisation call is already
        // transactional. No reimplementation here.
        $outcome = null; // Set by the call.
        $success = g2ml_processDataDeletion($requestUID, $actorUID, $outcome);

        // Held: not carried out and not failed. It is only counted, so that the
        // log does not gain a line for it on every run.
        if ($outcome === 'held')
        {
            $held = $held + 1; // Counted for the run's record.
            continue; // Next request.
        }

        // Cancelled while the batch ran (#465): only counted, like a held one.
        if ($outcome === 'cancelled')
        {
            $cancelled = $cancelled + 1; // Counted for the run's record.
            continue; // Next request.
        }

        // Count the request as carried out or as failed.
        if ($success === true)
        {
            $status    = 'success';
            $processed = $processed + 1;
        }
        else
        {
            $status = 'failed';
            $failed = $failed + 1;
            g2ml_serverLog('[Go2My.Link] ERROR: g2ml_cronRunDeletionJob — g2ml_processDataDeletion failed for requestUID ' . $requestUID);
        }

        // Log what happened to this request.
        logActivity('data_deletion_executed', $status, null, [
            'userUID' => $userUID,
            'logData' => ['requestUID' => $requestUID],
        ]);

        // The request just carried out may have been the recorded account's own
        // (or somebody switched that account off meanwhile). Nothing more may be
        // recorded against it, so the batch stops here (#342).
        if (!g2ml_cronDeletionActorActive($actorUID))
        {
            // Remember why the loop ended.
            $actorLost = true;
            // Say so where the server's errors go.
            g2ml_serverLog('[Go2My.Link] ERROR: g2ml_cronRunDeletionJob — the account recorded as carrying out erasures is no longer active; the rest of the batch was not started.');
            // Carry out no more requests.
            break;
        }
    }

    // What this run did, in counts only.
    $counts = [
        'mode'      => $mode,
        'due'       => count($dueRequests),
        'processed' => $processed,
        'failed'    => $failed,
        'held'      => $held,
        'cancelled' => $cancelled,
        'partial'   => $partial,
    ];

    // The activity record's one-word status.
    $runStatus = 'success';

    // A lost account is reported as the same problem later runs will report.
    if ($actorLost)
    {
        // The record says there was a problem.
        $runStatus = 'error';
        // The same code as a run that cannot start at all.
        $counts['error'] = 'actor_not_configured';
    }

    logActivity('cron_deletion_job_run', $runStatus, null, [ // The run summary for the activity log.
        'logData' => $counts, // Counts, and the error when there is one.
    ]);

    // The report is the counts, marked as an enabled job.
    return ['enabled' => true] + $counts;
}

/**
 * Whether the account recorded as carrying out erasures may be used now: it
 * must exist and be active. A failed query counts as "no", so a doubt never
 * erases anything.
 *
 * It reads the database, so asking again later can give a different answer
 * (the analyser is told so, or it would assume the same answer each time).
 *
 * @phpstan-impure
 * @param  int  $actorUID  gdpr.deletion_job_actor_uid, or 0 when unset.
 * @return bool
 */
function g2ml_cronDeletionActorActive(int $actorUID): bool
{
    // No account is recorded.
    if ($actorUID <= 0)
    {
        return false; // Nothing to look up.
    }

    // Only an active account is found.
    $row = dbSelectOne('SELECT `userUID` FROM `tblUsers` WHERE `userUID` = ? AND `isActive` = 1', 'i', [$actorUID]);

    // A row means the account is usable.
    return is_array($row);
}

/**
 * Select pending deletion requests that have already cleared their grace
 * period: those never tried yet first (oldest first), then those that failed
 * before, the longest since their last try first (#247). So a request that
 * keeps failing goes to the back each time and can never fill the batch and
 * starve the others.
 *
 * Only requestType='deletion' rows are ever selected — 'export' rows and the
 * (never-inserted) 'anonymisation' enum value are excluded by the WHERE
 * clause itself, not by post-filtering.
 *
 * @param  int         $graceDays   The grace period in days (already clamped
 *                                  by g2ml_cronEffectiveGraceDays()).
 * @param  int         $batchLimit  Maximum rows to return (already clamped by
 *                                  g2ml_cronClampInt()).
 * @return array|false              Rows of {requestUID, userUID, createdAt},
 *                                  or false on a query error.
 */
function g2ml_cronFindDueDeletionRequests(int $graceDays, int $batchLimit): array|false
{
    return dbSelect(
        "SELECT requestUID, userUID, createdAt
           FROM tblDataDeletionRequests
          WHERE requestType = 'deletion'
            AND status = 'pending'
            AND createdAt <= DATE_SUB(NOW(), INTERVAL ? DAY)
          ORDER BY (lastAttemptAt IS NOT NULL) ASC, lastAttemptAt ASC, createdAt ASC
          LIMIT ?",
        'ii',
        [$graceDays, $batchLimit]
    );
}

// ============================================================================
// 🧹 #167 Retention Sweeps
// ============================================================================

/**
 * Run every retention sweep. Form attempt records are always cleared, and the
 * erasure follow-ups always run (g2ml_retentionErasureFollowUps()); the
 * other sweeps are gated behind the single master switch
 * retention.enforcement_enabled. Under that switch, old error records, dead
 * invitations, old consent choice records and old contact-form messages are
 * also deleted, each after its own period (#346, D-062; #352, D-073). All sweeps are idempotent — re-running
 * converges (their WHERE clauses exclude already-treated rows) — so there is
 * no harm in this being called from BOTH the endpoint and the probabilistic
 * page_init.php hook.
 *
 * The activity-log PURGE runs only when $includePurge is true, which only the
 * scheduled endpoint passes. The page-load fallback passes false (#256): the
 * purge works a whole day at a time inside one transaction, and one day can
 * take far longer than the fallback's two seconds, which would hold up a
 * visitor's page or redirect.
 *
 * @param  int  $timeBudgetSeconds  Overall soft time budget for this call.
 * @param  int  $batchSize          LIMIT per UPDATE/DELETE chunk (already
 *                                  clamped by the caller).
 * @param  bool $includePurge       False skips the purge (page-load fallback).
 * @return array                   {enabled, partial, anonymise, purge, exports, sessions, forms, erasure,
 *                                  errorRecords, invitations, consentRecords, expiredRoles; failed (sweeps that
 *                                   could not do their work) only when above 0}
 */
function g2ml_cronRunRetentionJob(int $timeBudgetSeconds, int $batchSize, bool $includePurge = true): array
{
    $deadline = microtime(true) + $timeBudgetSeconds;

    // Form attempt records (#212) are cleared whatever the switch says: the
    // Privacy Policy promises they last about a day.
    $formsReport = g2ml_retentionPurgeFormAttempts($batchSize, $deadline);

    // Erasure follow-ups (#247) also run whatever the switch says: they finish
    // erasures that were promised, rather than cleaning up old data.
    $erasureReport = g2ml_retentionErasureFollowUps($deadline);

    // The test sites' hand-overs (#357) are cleared whatever the switch says:
    // the data inventory states how long they are kept.
    $handOversReport = g2ml_retentionPurgeTestHandOvers($batchSize, $deadline); // A day after expiry.

    // Stored roles whose grant has run out are written back whatever the switch
    // says: it is not a clean-up of old data (#382).
    $rolesReport = g2ml_retentionSyncExpiredRoles(); // Only lowers roles.

    // Upgrade backups past their seven days go whatever the switch says (D-126).
    $backupsReport = g2ml_retentionPurgeUpgradeBackups(); // This copy's own folder.

    // Stored API replies over a day old are emptied whatever the switch says
    // (#440): the data inventory states how long they are kept. No row goes.
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'api_idempotency.php'; // Not every caller has loaded it.
    $repliesReport = g2ml_apiIdempotencyEmptyExpired($batchSize, $deadline); // Addresses in old replies.

    // The master switch for the sweeps that are not always run.
    $enforcementEnabled = getSetting('retention.enforcement_enabled', false);

    if ($enforcementEnabled !== true)
    {
        // Stray export files (#366) go whatever the switch says too: nobody can
        // download them. With the switch on, the exports sweep below does this.
        $strayReport = g2ml_retentionSweepStrayExportFiles($deadline);

        // Only the sweeps that always run.
        $report = [
            'enabled' => false,
            'partial' => ($formsReport['partial'] || $erasureReport['partial'] || !empty($handOversReport['partial']) || $strayReport['partial'] || $repliesReport['partial']),
            'forms'   => $formsReport,
            'erasure' => $erasureReport,
            'testHandOvers' => $handOversReport, // The test sites' hand-overs (#357).
            'expiredRoles'  => $rolesReport, // Stored roles written back (#382).
            'strayExports'  => $strayReport, // Stray export files (#366).
            'upgradeBackups' => $backupsReport, // Old upgrade backups (#383 W6).
            'idempotency'    => $repliesReport, // Old stored API replies emptied (#440).
        ];

        // A failed delete is counted here too (#342).
        return g2ml_retentionAddFailureCount($report, [$formsReport, $handOversReport, $strayReport, $rolesReport, $backupsReport, $repliesReport, $erasureReport['linkHistory']]); // A failed one is counted.
    }

    // 0 means never, which is the default: nothing is removed by age (D-065).
    $anonymiseDays = g2ml_cronClampInt(getSetting('retention.activity_log_anonymise_days', 0), 0, 3650, 0);
    $purgeDays     = g2ml_cronClampInt(getSetting('retention.activity_log_purge_days', 0), 0, 3650, 0);

    // Anonymise old activity-log rows, as far as the settings say.
    $anonymiseReport = g2ml_retentionAnonymiseActivityLog($anonymiseDays, $batchSize, $deadline);

    // The purge report; one of the cases below fills it in.
    $purgeReport = [];

    if ($purgeDays <= 0)
    {
        $purgeReport = ['skipped' => 'disabled'];
    }
    elseif ($includePurge !== true)
    {
        // Left for the scheduled job (see above).
        $purgeReport = ['skipped' => 'scheduled_job_only'];
    }
    elseif ($purgeDays < $anonymiseDays)
    {
        // Misconfiguration guard: purging rows the anonymise sweep has not
        // yet reached would destroy detailed data the policy still promises
        // to keep (anonymised) up to the anonymise window.
        g2ml_serverLog(
            '[Go2My.Link] WARNING: g2ml_cronRunRetentionJob — retention.activity_log_purge_days ('
            . $purgeDays . ') is less than retention.activity_log_anonymise_days ('
            . $anonymiseDays . '); skipping the purge sweep this run.'
        );

        // Report that the purge was skipped because of the settings.
        $purgeReport = ['skipped' => 'misconfigured'];
    }
    else
    {
        $purgeReport = g2ml_retentionPurgeActivityLog($purgeDays, $batchSize, $deadline);
    }

    // Remove expired export files and run the session sweep.
    $exportReport   = g2ml_retentionPurgeExpiredExports($deadline);
    $sessionsReport = g2ml_retentionCleanSessions();

    // Old error records (#346, D-062), after the number of days set.
    $errorRecordsReport = g2ml_retentionPurgeErrorLog(g2ml_retentionPeriod(getSetting('retention.error_log_days', 0), G2ML_RETENTION_MAX_DAYS), $batchSize, $deadline);

    // Invitations never accepted, the set number of days after they expired.
    $invitationsReport = g2ml_retentionPurgeDeadInvitations(g2ml_retentionPeriod(getSetting('retention.dead_invitation_days', 0), G2ML_RETENTION_MAX_DAYS), $batchSize, $deadline);

    // Consent choice records, after the number of years set.
    $consentReport = g2ml_retentionPurgeConsentRecords(g2ml_retentionPeriod(getSetting('retention.consent_record_years', 0), G2ML_RETENTION_MAX_YEARS), $batchSize, $deadline);

    // Saved contact-form messages, after the number of months set (#352, D-073).
    $messagesReport = g2ml_retentionPurgeContactMessages(g2ml_retentionPeriod(getSetting('retention.contact_message_months', 0), G2ML_RETENTION_MAX_MONTHS), $batchSize, $deadline); // Delete what is too old.

    // Assume the run finished in time.
    $partial = false;

    $partialCandidates = [$messagesReport, $anonymiseReport, $purgeReport, $exportReport, $formsReport, $erasureReport, $errorRecordsReport, $invitationsReport, $consentReport, $handOversReport, $repliesReport]; // Any of these may have run out of time.

    // Note that the run stopped early when any sweep did.
    foreach ($partialCandidates as $subReport)
    {
        if (isset($subReport['partial']) && $subReport['partial'] === true)
        {
            $partial = true;
        }
    }

    // Everything this run did.
    $report = [
        'enabled'   => true,
        'partial'   => $partial,
        'anonymise' => $anonymiseReport,
        'purge'     => $purgeReport,
        'exports'   => $exportReport,
        'sessions'  => $sessionsReport,
        'forms'     => $formsReport,
        'erasure'   => $erasureReport,
        // The three clean-ups of #346.
        'errorRecords'   => $errorRecordsReport,
        'invitations'    => $invitationsReport,
        'consentRecords' => $consentReport,
        // The contact-form messages (#352).
        'contactMessages' => $messagesReport, // What was deleted.
        // The test sites' hand-overs (#357).
        'testHandOvers' => $handOversReport, // What was deleted.
        // Stored roles whose grant had run out (#382).
        'expiredRoles'    => $rolesReport, // How many were written back.
        // Upgrade backups past their seven days (#383 W6).
        'upgradeBackups'  => $backupsReport, // How many were removed.
        // Stored API replies over a day old (#440).
        'idempotency'     => $repliesReport, // How many were emptied.
    ];

    // Count every sweep that could not do its work, so that the run's record
    // and the address's answer say so (#342).
    return g2ml_retentionAddFailureCount($report, [$formsReport, $anonymiseReport, $purgeReport, $exportReport, $errorRecordsReport, $invitationsReport, $consentReport, $messagesReport, $handOversReport, $rolesReport, $backupsReport, $repliesReport, $erasureReport['linkHistory']]); // A failed delete or write is counted.
}

/**
 * Delete this copy's upgrade backups that are past their seven days (#383 W6,
 * D-126). 'error' is set only when one could not be removed.
 *
 * @return array  {removed, error?}
 */
function g2ml_retentionPurgeUpgradeBackups(): array
{
    // The copy's top folder is the one above _functions/.
    $outcome = g2ml_backupDeleteExpired(dirname(__DIR__)); // Old backups only.
    $report  = ['removed' => $outcome['removed']]; // How many went.

    if ($outcome['failed'] > 0) // One would not go.
    {
        $report['error'] = 'could not remove ' . $outcome['failed'] . ' old backup folder(s)'; // Counted as a failure.
    }

    return $report;
}

/**
 * PURE — add 'failed', the number of sweeps whose report holds an 'error', to
 * a retention report. A count above 0 makes the run's result "error"
 * (g2ml_timedJobsRunResult()).
 *
 * @param  array             $report        The retention job's report.
 * @param  array<int, array> $sweepReports  The reports of the sweeps that ran.
 * @return array                            The report; 'failed' added only when above 0.
 */
function g2ml_retentionAddFailureCount(array $report, array $sweepReports): array
{
    // How many sweeps failed.
    $failed = 0;

    // Look at each sweep's report.
    foreach ($sweepReports as $sweepReport)
    {
        // isset() is true only when the sweep says something went wrong.
        if (isset($sweepReport['error']))
        {
            // Count it.
            $failed = $failed + 1;
        }
    }

    // Added only when something failed.
    if ($failed > 0)
    {
        $report['failed'] = $failed; // The count.
    }

    // The finished report.
    return $report;
}

/**
 * Delete error records (tblErrorLog) older than $olderThanDays (#346, D-062).
 * Uses the IDX_error_created index.
 *
 * @param  int   $olderThanDays  Age threshold in days. 0 means never.
 * @param  int   $batchSize      LIMIT per DELETE chunk.
 * @param  float $deadline       microtime(true) value to stop looping by.
 * @return array                 {swept, batches, partial; error when a delete failed} or {skipped: 'disabled'}
 */
function g2ml_retentionPurgeErrorLog(int $olderThanDays, int $batchSize, float $deadline): array
{
    // The age is counted from when the record was written.
    return g2ml_retentionDeleteInBatches(
        'DELETE FROM `tblErrorLog` WHERE `createdAt` < DATE_SUB(NOW(), INTERVAL ? DAY) LIMIT ?',
        $olderThanDays,
        $batchSize,
        $deadline,
        'error records'
    );
}

/**
 * Delete invitations that were never accepted, $daysAfterExpiry days after
 * their expiry date (#346, D-062): lapsed 'pending' ones, 'expired' ones and
 * 'cancelled' ones. When an invitation was cancelled is not recorded, so a
 * cancelled one is measured from its expiry date too. Accepted invitations are
 * never deleted here. Nothing reads a dead invitation: the members page and
 * the acceptance link both ask for 'pending' and not yet expired (org.php).
 * Uses the IDX_invitation_status index.
 *
 * @param  int   $daysAfterExpiry  Days after expiry. 0 means never.
 * @param  int   $batchSize        LIMIT per DELETE chunk.
 * @param  float $deadline         microtime(true) value to stop looping by.
 * @return array                   As g2ml_retentionPurgeErrorLog().
 */
function g2ml_retentionPurgeDeadInvitations(int $daysAfterExpiry, int $batchSize, float $deadline): array
{
    // The statuses are named, so an accepted invitation can never match.
    return g2ml_retentionDeleteInBatches(
        "DELETE FROM `tblOrgInvitations` WHERE `status` IN ('pending', 'expired', 'cancelled') AND `expiresAt` < DATE_SUB(NOW(), INTERVAL ? DAY) LIMIT ?",
        $daysAfterExpiry,
        $batchSize,
        $deadline,
        'dead invitations'
    );
}

/**
 * Delete consent choice records (tblConsentRecords) older than $olderThanYears
 * (#346, D-062). Age alone decides: a person's most recent choice is deleted
 * too when it is that old and no newer one replaced it. The site then has no
 * record of a choice from them (g2ml_getConsentStatus() answers null) and can
 * ask again. Uses the IDX_consent_created index.
 *
 * @param  int   $olderThanYears  Age threshold in years. 0 means never.
 * @param  int   $batchSize       LIMIT per DELETE chunk.
 * @param  float $deadline        microtime(true) value to stop looping by.
 * @return array                  As g2ml_retentionPurgeErrorLog().
 */
function g2ml_retentionPurgeConsentRecords(int $olderThanYears, int $batchSize, float $deadline): array
{
    // The age is counted from when the choice was made.
    return g2ml_retentionDeleteInBatches(
        'DELETE FROM `tblConsentRecords` WHERE `createdAt` < DATE_SUB(NOW(), INTERVAL ? YEAR) LIMIT ?',
        $olderThanYears,
        $batchSize,
        $deadline,
        'consent choice records'
    );
}

/**
 * Delete saved contact-form messages (tblContactMessages) older than
 * $olderThanMonths (#352, D-073), handled or not. Uses the
 * IDX_contact_received index.
 *
 * @param  int   $olderThanMonths  Age threshold in months. 0 means never.
 * @param  int   $batchSize        LIMIT per DELETE chunk.
 * @param  float $deadline         microtime(true) value to stop looping by.
 * @return array                   As g2ml_retentionPurgeErrorLog().
 */
function g2ml_retentionPurgeContactMessages(int $olderThanMonths, int $batchSize, float $deadline): array // Declare the clean-up.
{
    // The age is counted from when the message was saved.
    return g2ml_retentionDeleteInBatches( // The shared batch delete.
        'DELETE FROM `tblContactMessages` WHERE `receivedAt` < DATE_SUB(NOW(), INTERVAL ? MONTH) LIMIT ?', // Age in months, then the batch size.
        $olderThanMonths, // The age.
        $batchSize, // Rows per batch.
        $deadline, // When to stop.
        'contact messages' // Words for the error log.
    );
}

/**
 * Run one age-based DELETE in batches until nothing old is left or the time
 * runs out.
 *
 * @param  string $sql        A DELETE with two ? places: the age, then the LIMIT.
 * @param  int    $age        The age, in the statement's unit. 0 or less deletes nothing.
 * @param  int    $batchSize  Rows per statement.
 * @param  float  $deadline   microtime(true) value to stop looping by.
 * @param  string $what       Words for the error log.
 * @return array              {swept, batches, partial; error when a delete failed} or {skipped: 'disabled'}
 */
function g2ml_retentionDeleteInBatches(string $sql, int $age, int $batchSize, float $deadline, string $what): array
{
    // 0 means never.
    if ($age <= 0)
    {
        // Say it is switched off.
        return ['skipped' => 'disabled'];
    }

    // What has been done so far.
    $report = ['swept' => 0, 'batches' => 0, 'partial' => false];

    // One batch per turn.
    while (true)
    {
        // Stop when the time for this run is used up.
        if (microtime(true) >= $deadline)
        {
            // There may be more to delete next time.
            $report['partial'] = true;
            // Leave the loop.
            break;
        }

        // Delete one batch; both values are sent as whole numbers.
        $affected = dbDelete($sql, 'ii', [$age, $batchSize]);

        // false, or a number below 0, means the statement failed.
        if ($affected === false || $affected < 0)
        {
            // Say so where the server's errors go.
            g2ml_serverLog('[Go2My.Link] ERROR: g2ml_retentionDeleteInBatches — could not delete old ' . $what . '.');
            // And in the report.
            $report['error'] = 'delete_failed';
            // Do not try again in this run.
            break;
        }

        // Add the rows removed.
        $report['swept'] = $report['swept'] + $affected;
        // Count the batch.
        $report['batches'] = $report['batches'] + 1;

        // A batch that was not full means nothing old is left.
        if ($affected < $batchSize)
        {
            // Finished.
            break;
        }
    }

    // What happened.
    return $report;
}

/**
 * Finish what account erasure promised but could not do at the time (#247):
 *
 *   - an organisation question e-mailed to an erased person (D-040) whose
 *     deadline has passed is settled as 'remove'
 *     (g2ml_orgChoiceApplyExpired(), data_rights.php);
 *   - a removed organisation's custom short web addresses, kept while one of
 *     its links still worked, are blocked once none does (D-039,
 *     g2ml_blockFreedDomains());
 *   - the history of a short link erased at an app's request is cleared, when
 *     that could not be finished at the time (#447,
 *     g2ml_linkErasureFinishPending()).
 *
 * All are safe to run at the same time from the endpoint and the page-load
 * hook: each row is settled once inside its own transaction.
 *
 * @param  float $deadline  microtime(true) value to stop by.
 * @return array{orgChoices: array, domains: array, linkHistory: array, partial: bool}
 */
function g2ml_retentionErasureFollowUps(float $deadline): array
{
    $orgChoices = ['settled' => 0, 'partial' => false]; // Unless the functions are there.
    $domains    = ['blocked' => 0, 'partial' => false]; // The same.

    // Settle expired organisation questions, and block the web addresses an erased organisation freed.
    if (function_exists('g2ml_orgChoiceApplyExpired') && function_exists('g2ml_blockFreedDomains')) // Account erasure's.
    {
        $orgChoices = g2ml_orgChoiceApplyExpired(50, $deadline); // Organisation questions.
        $domains    = g2ml_blockFreedDomains(50, $deadline); // Freed addresses.
    }

    $linkHistory = ['skipped' => 'not_loaded', 'partial' => false]; // Unless the functions are there.

    // Erased links (#447) go last, and have at most half of the time that is
    // left, so that a long history cannot take the whole run from the others.
    if (function_exists('g2ml_linkErasureFinishPending')) // Carry on where it stopped.
    {
        $now         = microtime(true); // Time now.
        $linkHistory = g2ml_linkErasureFinishPending($now + max(0.0, ($deadline - $now) / 2)); // Its share.
    }

    return [ // What each did.
        'orgChoices' => $orgChoices,
        'domains'    => $domains,
        'linkHistory' => $linkHistory, // Erased links' histories (#447).
        'partial'    => ($orgChoices['partial'] || $domains['partial'] || $linkHistory['partial']), // Any of them left work.
    ];
}

/**
 * Delete the test sites' sign-in hand-overs (#357) a day after they expired,
 * the period docs/privacy/data-inventory.md states. A database without the
 * table (migration 057 not applied) has none, and that is not a fault.
 *
 * @param  int   $batchSize  LIMIT per DELETE chunk.
 * @param  float $deadline   microtime(true) value to stop looping by.
 * @return array             As g2ml_retentionDeleteInBatches(), or {skipped} without the table.
 */
function g2ml_retentionPurgeTestHandOvers(int $batchSize, float $deadline): array
{
    $found = dbSelect("SELECT 1 AS `found` FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblTestCopyHandOvers' LIMIT 1"); // Is the table there?

    if (is_array($found) && count($found) === 0) // Certainly not there.
    {
        return ['skipped' => 'no_table']; // Nothing to delete.
    }

    return g2ml_retentionDeleteInBatches('DELETE FROM `tblTestCopyHandOvers` WHERE `expiresAt` < DATE_SUB(NOW(), INTERVAL ? DAY) LIMIT ?', 1, $batchSize, $deadline, 'test-site hand-overs'); // A day after expiry.
}

/**
 * Write back every stored role whose account type grant has run out or been
 * removed (#382, effective_role.php). Only lowers roles; a database fault
 * changes nothing. Access never waits for this: every check works the role out
 * itself.
 *
 * @return array  ['updated' => int], or ['error' => string] when the database refused.
 */
function g2ml_retentionSyncExpiredRoles(): array
{
    // Every account at once.
    $changed = g2ml_roleSyncStored();

    // Refused.
    if ($changed === false)
    {
        return ['error' => 'query_failed']; // Counted as a failed sweep.
    }

    // How many were written.
    return ['updated' => $changed];
}

/**
 * Delete form attempt records (#212) older than one day. The period is fixed:
 * no form limit looks back further than an hour, and the Privacy Policy says
 * about one day.
 *
 * @param  int   $batchSize  LIMIT per DELETE chunk.
 * @param  float $deadline   microtime(true) value to stop looping by.
 * @return array             {swept, batches, partial}
 */
function g2ml_retentionPurgeFormAttempts(int $batchSize, float $deadline): array
{
    $totalSwept = 0;
    $batches    = 0;
    $partial    = false;
    // Set when a delete fails (#342).
    $deleteFailed = false;

    // Delete in batches until a batch comes up short, time runs out or a delete fails.
    while (true)
    {
        if (microtime(true) >= $deadline)
        {
            $partial = true;
            break;
        }

        // Delete one batch of old form attempt records.
        $affected = dbDelete(
            "DELETE FROM `tblFormAttempts`
              WHERE `createdAt` < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)
              LIMIT ?",
            'i',
            [$batchSize]
        );

        // false, or a number below 0, means the statement failed.
        if ($affected === false || $affected < 0)
        {
            g2ml_serverLog('[Go2My.Link] ERROR: g2ml_retentionPurgeFormAttempts — DELETE failed.');
            $deleteFailed = true; // Say so in the report.
            break;
        }

        // Add this batch to the counts.
        $totalSwept = $totalSwept + $affected;
        $batches    = $batches + 1;

        // A batch smaller than the limit means nothing is left.
        if ($affected < $batchSize)
        {
            break;
        }
    }

    // What was done.
    $report = ['swept' => $totalSwept, 'batches' => $batches, 'partial' => $partial];

    // A failed delete is added to it.
    if ($deleteFailed)
    {
        $report['error'] = 'delete_failed'; // Counted by the retention job.
    }

    return $report; // The finished report.
}

/**
 * Anonymise (NOT delete) tblActivityLog rows older than $olderThanDays:
 * ipAddress → '0.0.0.0' (the same sentinel g2ml_anonymiseUserData() already
 * uses) and requestUserAgent → NULL. Rows themselves are kept so the
 * other columns (countryCode, deviceType, browserName, …) survive for
 * analytics. The Privacy Policy says so (legal_facts.php, #253).
 *
 * A row is treated when it still has EITHER an IP address OR a browser
 * string. Checking the IP address alone (as this sweep used to, #247) skipped
 * every row that already carried '0.0.0.0' but still held a browser string:
 * rows erased by older code, and rows logged with no usable address. Those
 * browser strings were then kept for ever.
 *
 * OFF by default (D-065): activity records are not anonymised by age unless an
 * administrator sets retention.activity_log_anonymise_days above 0.
 *
 * Idempotent by construction: once both are cleared the row no longer
 * matches, so re-running converges to zero affected rows. Uses the existing
 * IDX_log_created index — no new index or migration required.
 *
 * @param  int   $olderThanDays  Age threshold in days. 0 disables this sweep.
 * @param  int   $batchSize      LIMIT per UPDATE chunk.
 * @param  float $deadline       microtime(true) value to stop looping by.
 * @return array                 {swept, batches, partial} or {skipped: 'disabled'}
 */
function g2ml_retentionAnonymiseActivityLog(int $olderThanDays, int $batchSize, float $deadline): array
{
    if ($olderThanDays <= 0)
    {
        return ['skipped' => 'disabled'];
    }

    $totalSwept = 0;
    $batches    = 0;
    $partial    = false;
    // Set when an update fails (#342).
    $updateFailed = false;

    // Update in batches until a batch comes up short, time runs out or an update fails.
    while (true)
    {
        if (microtime(true) >= $deadline)
        {
            $partial = true;
            break;
        }

        // Anonymise one batch of old activity rows.
        $affected = dbUpdate(
            "UPDATE `tblActivityLog`
                SET `ipAddress` = '0.0.0.0', `requestUserAgent` = NULL
              WHERE `createdAt` < DATE_SUB(NOW(), INTERVAL ? DAY)
                AND (`ipAddress` <> '0.0.0.0' OR `requestUserAgent` IS NOT NULL)
              LIMIT ?",
            'ii',
            [$olderThanDays, $batchSize]
        );

        // false, or a number below 0, means the statement failed.
        if ($affected === false || $affected < 0)
        {
            g2ml_serverLog('[Go2My.Link] ERROR: g2ml_retentionAnonymiseActivityLog — UPDATE failed.');
            $updateFailed = true; // Say so in the report.
            break;
        }

        // Add this batch to the counts.
        $totalSwept = $totalSwept + $affected;
        $batches    = $batches + 1;

        // A batch smaller than the limit means nothing is left.
        if ($affected < $batchSize)
        {
            break;
        }
    }

    // What was done.
    $report = ['swept' => $totalSwept, 'batches' => $batches, 'partial' => $partial];

    // A failed update is added to it.
    if ($updateFailed)
    {
        $report['error'] = 'update_failed'; // Counted by the retention job.
    }

    return $report; // The finished report.
}

/**
 * Permanently DELETE tblActivityLog rows older than $olderThanDays, one whole
 * UTC day at a time, keeping that day's click counts first (#256).
 *
 * Defaults to OFF (retention.activity_log_purge_days = '0'; #243 decision 31
 * keeps it off at launch). The caller (g2ml_cronRunRetentionJob()) already
 * refuses to invoke this unless the purge window is >= the anonymise window,
 * so a row reaching this DELETE has already been anonymised for at least that
 * many days.
 *
 * COUNTS ARE NEVER LOST (#243 decision 7, D-044). For each day, oldest first,
 * inside ONE transaction:
 *   1. the day's clicks (rows with logAction 'redirect' and logStatus
 *      'success') are counted per link and ADDED to purgedClicks in
 *      tblDailyClickCounts;
 *   2. the day's rows are deleted.
 * Either both happen or neither does. If step 1 fails (for example the table
 * is missing because migration 050 has not been run), nothing is deleted and
 * the sweep stops. Step 1 starts with a locking read (SELECT ... FOR UPDATE)
 * of the day's rows, so until the transaction ends nobody can add a row to
 * that day or change one; the count and the deletion therefore cover exactly
 * the same rows. Only those rows (up to the highest log number the locking
 * read saw) are deleted. The Analytics page and every other count add
 * purgedClicks back in (web/_functions/analytics.php); they read the log and
 * the daily table in one statement, so they see the day either before or
 * after this transaction, never half way.
 *
 * Two purges never run at once: the scheduled endpoint holds the job's
 * advisory lock (g2ml_cronAcquireLock()) while it runs, and the page-load
 * fallback never purges.
 *
 * WHOLE DAYS. A day is purged once all of it is more than $olderThanDays days
 * old, so a row may live up to one day longer than before #256. A day is the
 * unit because the kept counts are per day.
 *
 * $batchSize is no longer used to split a day: a day is deleted in one
 * statement, so that its count and its deletion stay in one transaction. The
 * time budget is checked before each day.
 *
 * @param  int   $olderThanDays  Age threshold in days. 0 disables this sweep.
 * @param  int   $batchSize      Kept for the callers; see above.
 * @param  float $deadline       microtime(true) value to stop looping by.
 * @return array                 {swept, batches, partial, days, countsKept; error
 *                               when a step failed} or {skipped: 'disabled'}.
 *                               batches = days done.
 */
function g2ml_retentionPurgeActivityLog(int $olderThanDays, int $batchSize, float $deadline): array
{
    if ($olderThanDays <= 0)
    {
        return ['skipped' => 'disabled'];
    }

    $totalSwept = 0;
    $days       = 0;
    $countsKept = 0;
    $partial    = false;
    // Set when a day cannot be found or purged (#342).
    $purgeFailed = false;

    // Purge one day at a time, oldest first, until none is left, time runs out or a step fails.
    while (true)
    {
        if (microtime(true) >= $deadline)
        {
            $partial = true;
            break;
        }

        // The oldest day that is now wholly past the purge age.
        $oldest = dbSelectOne(
            'SELECT DATE(MIN(`createdAt`)) AS `purgeDay` FROM `tblActivityLog` '
            . 'WHERE `createdAt` < DATE_SUB(UTC_DATE(), INTERVAL ? DAY)',
            'i',
            [$olderThanDays]
        );

        if ($oldest === false)
        {
            g2ml_serverLog('[Go2My.Link] ERROR: g2ml_retentionPurgeActivityLog — could not find the oldest day.');
            $purgeFailed = true; // Say so in the report.
            break;
        }

        // No day is old enough: finished.
        if ($oldest === null || $oldest['purgeDay'] === null)
        {
            break;
        }

        // Purge that day; null means a step failed or the day had no rows, and nothing was deleted.
        $dayReport = g2ml_retentionPurgeActivityLogDay((string) $oldest['purgeDay']);

        if ($dayReport === null)
        {
            $purgeFailed = true; // Say so in the report.
            break;
        }

        // Add the day to the totals.
        $totalSwept = $totalSwept + $dayReport['deleted'];
        $countsKept = $countsKept + $dayReport['clicks'];
        $days       = $days + 1;

        // A day that deleted nothing would be found again: stop instead of
        // going round until the time budget runs out.
        if ($dayReport['deleted'] <= 0)
        {
            break;
        }
    }

    // What was done.
    $report = [
        'swept'      => $totalSwept,
        'batches'    => $days,
        'partial'    => $partial,
        'days'       => $days,
        'countsKept' => $countsKept,
    ];

    // A failure is added to it.
    if ($purgeFailed)
    {
        $report['error'] = 'delete_failed'; // Counted by the retention job.
    }

    return $report; // The finished report.
}

/**
 * Purge ONE UTC day of tblActivityLog rows, keeping its click counts first,
 * in one transaction. See g2ml_retentionPurgeActivityLog().
 *
 * @param  string $day  'Y-m-d'
 * @return array{deleted: int, clicks: int}|null  Null when nothing was
 *                                                deleted because a step failed.
 */
function g2ml_retentionPurgeActivityLogDay(string $day): ?array
{
    $parsedDay = DateTimeImmutable::createFromFormat('!Y-m-d', $day, new DateTimeZone('UTC'));

    // Refuse text that is not a real day in this format.
    if ($parsedDay === false || $parsedDay->format('Y-m-d') !== $day)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_retentionPurgeActivityLogDay — not a day: ' . $day);

        // Nothing was deleted.
        return null;
    }

    // The start of the day, and the start of the next day.
    $dayStart = $parsedDay->format('Y-m-d 00:00:00');
    $dayEnd   = $parsedDay->modify('+1 day')->format('Y-m-d 00:00:00');

    // Everything below happens in one transaction; without one, stop.
    if (dbBeginTransaction() !== true)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_retentionPurgeActivityLogDay — could not start a transaction, so nothing was deleted.');

        // Nothing was deleted.
        return null;
    }

    try
    {
        // Lock the day's rows (and the gap the day covers in the createdAt
        // index) until the transaction ends, and find the highest row number
        // this pass will deal with.
        $lockedRows = dbSelect(
            // MAX() takes the same locks and sends one row back, however busy the day was.
            'SELECT MAX(`logUID`) AS `maxLogUID` FROM `tblActivityLog` WHERE `createdAt` >= ? AND `createdAt` < ? FOR UPDATE',
            'ss',
            [$dayStart, $dayEnd]
        );

        // An empty day still returns one row, holding NULL.
        if (!is_array($lockedRows) || count($lockedRows) === 0 || $lockedRows[0]['maxLogUID'] === null)
        {
            dbRollback();

            // Log only a database failure; a day with no rows is not an error.
            if ($lockedRows === false)
            {
                g2ml_serverLog('[Go2My.Link] ERROR: g2ml_retentionPurgeActivityLogDay — could not read the day ' . $day . '.');
            }

            // Nothing was deleted.
            return null;
        }

        // The highest row number locked above.
        $maxLogUID = (int) $lockedRows[0]['maxLogUID'];

        // Count the day's successful redirects for each link.
        $groups = dbSelect(
            'SELECT `orgHandle`, `shortCode`, COUNT(*) AS `clicks` FROM `tblActivityLog` '
            . "WHERE `logAction` = 'redirect' AND `logStatus` = 'success' "
            . 'AND `orgHandle` IS NOT NULL AND `shortCode` IS NOT NULL '
            . 'AND `createdAt` >= ? AND `createdAt` < ? AND `logUID` <= ? '
            . 'GROUP BY `orgHandle`, `shortCode`',
            'ssi',
            [$dayStart, $dayEnd, $maxLogUID]
        );

        // The count failed: undo and stop.
        if ($groups === false)
        {
            dbRollback();
            g2ml_serverLog('[Go2My.Link] ERROR: g2ml_retentionPurgeActivityLogDay — could not count the clicks of ' . $day . ', so nothing was deleted.');

            // Nothing was deleted.
            return null;
        }

        // The running total of clicks kept.
        $clicksKept = 0;

        // Add each link's clicks to its purged-clicks count.
        foreach ($groups as $group)
        {
            $clicks = (int) $group['clicks'];

            // Add this link's clicks to the stored count, creating the row if needed.
            $kept = dbUpdate(
                'INSERT INTO `tblDailyClickCounts` (`orgHandle`, `shortCode`, `statDate`, `purgedClicks`) '
                . 'VALUES (?, ?, ?, ?) '
                . 'ON DUPLICATE KEY UPDATE `purgedClicks` = `purgedClicks` + ?',
                'sssii',
                [(string) $group['orgHandle'], (string) $group['shortCode'], $day, $clicks, $clicks]
            );

            // -1 is what a failed statement reports when errors are not thrown.
            if ($kept === false || $kept < 0)
            {
                dbRollback();
                g2ml_serverLog('[Go2My.Link] ERROR: g2ml_retentionPurgeActivityLogDay — could not keep the click counts of ' . $day . ' (has migration 050 been run?), so nothing was deleted.');

                // Nothing was deleted.
                return null;
            }

            // Add to the running total.
            $clicksKept = $clicksKept + $clicks;
        }

        // Delete the day's rows, up to the highest row number locked above.
        $deleted = dbDelete(
            'DELETE FROM `tblActivityLog` WHERE `createdAt` >= ? AND `createdAt` < ? AND `logUID` <= ?',
            'ssi',
            [$dayStart, $dayEnd, $maxLogUID]
        );

        // The delete failed: undo, so the counts are not kept either.
        if ($deleted === false || $deleted < 0)
        {
            dbRollback();
            g2ml_serverLog('[Go2My.Link] ERROR: g2ml_retentionPurgeActivityLogDay — DELETE failed for ' . $day . '; its counts were not kept either.');

            // Nothing was deleted.
            return null;
        }

        // Make the changes permanent; if that fails, undo them.
        if (dbCommit() !== true)
        {
            dbRollback();
            g2ml_serverLog('[Go2My.Link] ERROR: g2ml_retentionPurgeActivityLogDay — could not commit ' . $day . '.');

            // Nothing was deleted.
            return null;
        }

        // Done: how many rows were deleted and how many clicks were kept.
        return ['deleted' => $deleted, 'clicks' => $clicksKept];
    }
    catch (\Throwable $purgeError)
    {
        dbRollback();
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_retentionPurgeActivityLogDay — ' . get_class($purgeError) . ' for ' . $day . '; nothing was deleted.');

        // Nothing was deleted.
        return null;
    }
}

/**
 * Sweep expired data-export bundles: for every tblDataDeletionRequests row
 * with requestType='export' whose exportExpiresAt has passed, delete the file
 * and then NULL exportFilePath on the row (the row itself is kept as an audit
 * trail).
 *
 * The path is cleared only once the file is gone (#371). A file is deleted only
 * when it is inside this copy's exports folder (g2ml_retentionPathIsConfined(),
 * the same check g2ml_streamExportDownload() makes). A file that is elsewhere,
 * or that cannot be deleted, keeps its stored path and has lastAttemptAt set.
 * Once somebody removes it by hand, a later run clears the path.
 *
 * Rows never tried come first, 50 at a time until none is left or time runs
 * out. Rows that failed before come after them, at most 50 a run, the longest
 * waiting first. So rows that can never be finished do not stop the others,
 * and 'notDeleted' counts only those tried in this run. One line is logged per
 * run, however many files are left.
 *
 * Then removes stray export files (g2ml_retentionSweepStrayExportFiles()).
 *
 * @param  float $deadline  microtime(true) value to stop looping by.
 * @return array            {swept, orphansSwept, partial}; 'notDeleted' when a
 *                          file is left behind, and 'error' on a failure.
 */
function g2ml_retentionPurgeExpiredExports(float $deadline): array
{
    $exportsDir     = G2ML_UPLOADS . DIRECTORY_SEPARATOR . 'exports'; // This copy's own exports folder.
    $realExportsDir = realpath($exportsDir); // Where it really is; false without one.

    // What happens to the rows.
    $tally = [
        'swept'       => 0,     // Rows finished.
        'outside'     => 0,     // Files outside this copy's folder.
        'failed'      => 0,     // Files that could not be deleted.
        'example'     => 0,     // One row left behind, for the log line.
        'partial'     => false, // Set when time runs out.
        'queryFailed' => false, // Set when the database cannot be read or written (#342).
    ];

    // Read before anything is tried, so a row that fails now is not tried twice.
    $retryRows = g2ml_retentionExpiredExportRows(true);

    // false means the database could not be read.
    if ($retryRows === false)
    {
        $tally['queryFailed'] = true; // Say so in the report.
        $retryRows            = []; // Nothing to try again.
    }

    // Rows never tried: every one, a batch at a time.
    do // Read a batch, then deal with it.
    {
        $newRows = g2ml_retentionExpiredExportRows(false); // Each finished or marked row leaves this list.

        if ($newRows === false) // The database could not be read.
        {
            $tally['queryFailed'] = true; // Say so in the report.
            break; // Stop.
        }

        // false means time ran out or the database would not be written.
        if (!g2ml_retentionFinishExpiredExports($newRows, $realExportsDir, $deadline, $tally))
        {
            break; // Stop, rather than read the same rows again.
        }
    }
    while (count($newRows) === 50); // A full batch may have more after it.

    // Then the ones that failed before.
    g2ml_retentionFinishExpiredExports($retryRows, $realExportsDir, $deadline, $tally);

    // Expired files that are still on disk.
    $notDeleted = $tally['outside'] + $tally['failed'];

    // One line for the whole run.
    if ($notDeleted > 0)
    {
        g2ml_serverLog(
            '[Go2My.Link] ERROR: g2ml_retentionPurgeExpiredExports — expired export files left in place this run: '
            . $tally['outside'] . ' outside this copy\'s exports folder (remove by hand), ' . $tally['failed']
            . ' that could not be deleted; for example requestUID ' . $tally['example'] . '. Their stored paths are kept.'
        );
    }

    // The database failed somewhere.
    if ($tally['queryFailed'])
    {
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_retentionPurgeExpiredExports — failed to read or update expired export rows.'); // Say so once.
    }

    // Files on disk that no request row points at, and half-written ones.
    $strayReport = g2ml_retentionSweepStrayExportFiles($deadline);

    // Either part may have run out of time.
    $partial = ($tally['partial'] || $strayReport['partial']);

    // What was done.
    $report = ['swept' => $tally['swept'], 'orphansSwept' => $strayReport['orphansSwept'], 'partial' => $partial];

    // Files left behind by either part.
    $leftBehind = $notDeleted;

    // The stray part says how many it could not delete.
    if (isset($strayReport['notDeleted']))
    {
        $leftBehind = $leftBehind + $strayReport['notDeleted']; // Add them.
    }

    // Only said when there are some.
    if ($leftBehind > 0)
    {
        $report['notDeleted'] = $leftBehind; // How many.
    }

    // One failure is named, and counted by the retention job.
    if ($tally['queryFailed'])
    {
        $report['error'] = 'query_failed'; // The database.
    }
    elseif (isset($strayReport['error']))
    {
        $report['error'] = $strayReport['error']; // What the stray part met, by its own name.
    }
    elseif ($notDeleted > 0)
    {
        $report['error'] = 'delete_failed'; // An expired file is still there.
    }

    return $report; // The finished report.
}

/**
 * Up to 50 expired export rows that still store a file path (#371).
 *
 * @param  bool $triedBefore  True for rows whose file could not be removed
 *                            before (longest waiting first); false for the rest.
 * @return array|false        The rows, or false when the database cannot be read.
 */
function g2ml_retentionExpiredExportRows(bool $triedBefore): array|false
{
    // Rows never tried, oldest request first.
    $choice = "`lastAttemptAt` IS NULL ORDER BY `requestUID`";

    // Rows that failed before, longest waiting first.
    if ($triedBefore)
    {
        $choice = "`lastAttemptAt` IS NOT NULL ORDER BY `lastAttemptAt`, `requestUID`"; // The other list.
    }

    // $choice is one of the two fixed texts above, never anything typed in.
    return dbSelect(
        "SELECT `requestUID`, `exportFilePath`
           FROM `tblDataDeletionRequests`
          WHERE `requestType` = 'export'
            AND `exportFilePath` IS NOT NULL
            AND `exportExpiresAt` IS NOT NULL
            AND `exportExpiresAt` < NOW()
            AND " . $choice . "
          LIMIT 50",
        '', // No values.
        [] // None to bind.
    );
}

/**
 * Remove the file of each row given, then clear its stored path, or mark the row
 * as tried when the file is still there (#371).
 *
 * @param  array        $rows            From g2ml_retentionExpiredExportRows().
 * @param  string|false $realExportsDir  This copy's exports folder.
 * @param  float        $deadline        microtime(true) value to stop by.
 * @param  array        $tally           Counted into.
 * @return bool                          False to stop: out of time, or a row
 *                                       could not be updated.
 */
function g2ml_retentionFinishExpiredExports(array $rows, string|false $realExportsDir, float $deadline, array &$tally): bool
{
    // One row at a time.
    foreach ($rows as $row)
    {
        // Out of time for this run.
        if (microtime(true) >= $deadline)
        {
            $tally['partial'] = true; // More may be left.

            return false; // Stop.
        }

        $requestUID = (int) $row['requestUID']; // The row's number.
        // Remove the file first; the path is the only record of where it is.
        $outcome = g2ml_retentionRemoveExpiredExportFile($realExportsDir, (string) $row['exportFilePath']);

        // The file is gone.
        if ($outcome === 'gone')
        {
            // Forget the path of the removed file.
            $sql = "UPDATE `tblDataDeletionRequests` SET `exportFilePath` = NULL WHERE `requestUID` = ?";
        }
        else // It is still there.
        {
            // Keep the path, and send the row to the back of the queue.
            $sql = "UPDATE `tblDataDeletionRequests` SET `lastAttemptAt` = UTC_TIMESTAMP() WHERE `requestUID` = ?";

            $tally[$outcome]  = $tally[$outcome] + 1; // 'outside' or 'failed'.
            $tally['example'] = $requestUID; // For the log line.
        }

        // false means the row could not be changed.
        if (dbUpdate($sql, 'i', [$requestUID]) === false)
        {
            $tally['queryFailed'] = true; // Say so in the report.

            return false; // Stop.
        }

        // Finished.
        if ($outcome === 'gone')
        {
            $tally['swept'] = $tally['swept'] + 1; // One more.
        }
    }

    return true; // All of them were dealt with.
}

/**
 * Delete one expired export file, and say what became of it (#371).
 *
 * A file PHP cannot see at all (for example behind a folder it may not enter)
 * counts as gone: it cannot be told apart from one that was removed.
 *
 * @param  string|false $realExportsDir  This copy's exports folder (already
 *                                       realpath()'d); false when there is none.
 * @param  string       $filePath        The path stored on the request row.
 * @return string                        'gone' when no file is seen at the path;
 *                                       'outside' when it is not in this copy's
 *                                       folder; 'failed' when it could not be
 *                                       deleted.
 */
function g2ml_retentionRemoveExpiredExportFile(string|false $realExportsDir, string $filePath): string
{
    // Ask the file system again, not PHP's memory of it.
    clearstatcache(true, $filePath);

    // Nothing there: removed earlier.
    if (!file_exists($filePath))
    {
        return 'gone'; // Nothing to do.
    }

    // Where the file really is.
    $realFilePath = realpath($filePath);

    // Only a file inside this copy's own exports folder is ever deleted.
    if ($realExportsDir === false || $realFilePath === false || !g2ml_retentionPathIsConfined($realExportsDir, $realFilePath))
    {
        return 'outside'; // Left alone.
    }

    // @ keeps PHP's own warning (which names the full path) off the page.
    if (is_file($realFilePath) && @unlink($realFilePath))
    {
        return 'gone'; // Deleted.
    }

    return 'failed'; // Still there.
}

/**
 * Remove stray data-export files (#366): half-written ones (export_*.json.part,
 * left when a request was killed) and finished ones that no request row points
 * at, once they are G2ML_RETENTION_STRAY_EXPORT_HOURS old. Nobody can download
 * either, and both hold personal data.
 *
 * A finished file is matched to its row by file name, so a row that stored the
 * same folder by another path still protects its file. When the database cannot
 * be read, the file is kept.
 *
 * @param  float $deadline  microtime(true) value to stop looping by.
 * @return array            {orphansSwept, partial}; 'notDeleted' when a stray
 *                          file could not be deleted, and 'error' on a failure.
 */
function g2ml_retentionSweepStrayExportFiles(float $deadline): array
{
    // Nothing done yet.
    $report = ['orphansSwept' => 0, 'partial' => false];

    // A script without the page start-up has no uploads folder to look in.
    if (!defined('G2ML_UPLOADS'))
    {
        return $report; // Nothing to do.
    }

    // The folder export files are saved in.
    $exportsDir = G2ML_UPLOADS . DIRECTORY_SEPARATOR . 'exports';

    // No folder means no files.
    if (!is_dir($exportsDir))
    {
        return $report; // Nothing to do.
    }

    // Every name in it: https://www.php.net/manual/en/function.scandir.php
    // @ because the failure is logged just below, without the full path.
    $entries = @scandir($exportsDir);

    // false means it could not be listed.
    if ($entries === false)
    {
        $report['error'] = 'folder_unreadable'; // Counted by the retention job.
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_retentionSweepStrayExportFiles — the exports folder could not be read.'); // Say so.

        return $report; // Stop.
    }

    // A file changed after this moment is too new to touch.
    $oldest = time() - (G2ML_RETENTION_STRAY_EXPORT_HOURS * 3600);

    // The name of one file that could not be deleted, for the log line.
    $lastLeft = '';

    // One name at a time.
    foreach ($entries as $entry)
    {
        // Out of time for this run.
        if (microtime(true) >= $deadline)
        {
            $report['partial'] = true; // More may be left.
            break; // Stop.
        }

        // Only export files, finished or part written.
        if (preg_match('/^export_.*\.json(\.part)?$/', $entry) !== 1)
        {
            continue; // Something else.
        }

        // Its full path.
        $entryPath = $exportsDir . DIRECTORY_SEPARATOR . $entry;

        // Only an ordinary file, or a link.
        if (!is_file($entryPath) && !is_link($entryPath))
        {
            continue; // A folder.
        }

        // When it was last written to; a link's own time, not its target's.
        $details = @lstat($entryPath);

        // Gone meanwhile, or still new.
        if ($details === false || $details['mtime'] >= $oldest)
        {
            continue; // Leave it.
        }

        // A finished file may belong to a request; a part file never does.
        if (!str_ends_with($entry, '.part'))
        {
            // Is any row pointing at a file of this name?
            $existingRow = dbSelectOne(
                "SELECT `requestUID` FROM `tblDataDeletionRequests` WHERE SUBSTRING_INDEX(`exportFilePath`, '/', -1) = ? LIMIT 1",
                's',
                [$entry]
            );

            // false means the question could not be asked.
            if ($existingRow === false)
            {
                $report['error'] = 'query_failed'; // Say so.
                continue; // Keep the file.
            }

            // It belongs to a request.
            if ($existingRow !== null)
            {
                continue; // The expiry sweep looks after it.
            }
        }

        // Remove it, and count it only if it went.
        if (@unlink($entryPath))
        {
            $report['orphansSwept'] = $report['orphansSwept'] + 1; // One more.
            continue; // Done.
        }

        // Ask the file system again, not PHP's memory of it.
        clearstatcache(true, $entryPath);

        // Another run may have removed it a moment ago; that is not a failure.
        if (!file_exists($entryPath) && !is_link($entryPath))
        {
            continue; // Gone anyway.
        }

        // The first one starts the count.
        if (!isset($report['notDeleted']))
        {
            $report['notDeleted'] = 0; // None so far.
        }

        $report['notDeleted'] = $report['notDeleted'] + 1; // One more left behind.
        $lastLeft             = $entry; // For the log line.

        // An earlier failure keeps its name.
        if (!isset($report['error']))
        {
            $report['error'] = 'delete_failed'; // Counted by the retention job.
        }
    }

    // One line for the whole run, with a file name only, never the full path.
    if (isset($report['notDeleted']))
    {
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_retentionSweepStrayExportFiles — stray export files that could not be deleted: ' . $report['notDeleted'] . '; for example ' . $lastLeft); // Say so.
    }

    return $report; // What happened.
}

/**
 * Thin wrapper over the existing cleanExpiredSessions() (session.php),
 * exposed here so g2ml_cronRunRetentionJob() reports a session-sweep count
 * alongside the other retention sweeps. The existing 1-in-100 probabilistic
 * call already inside page_init.php is left completely untouched (belt and
 * braces — this is deliberately a duplicate safety net, not a replacement).
 *
 * @return array  {swept}
 */
function g2ml_retentionCleanSessions(): array
{
    $swept = 0;

    // Run the existing session sweep when it is loaded, and report its count.
    if (function_exists('cleanExpiredSessions'))
    {
        $swept = cleanExpiredSessions();
    }

    return ['swept' => $swept];
}

/**
 * PURE — confinement check: is $realFilePath located inside $realBaseDir?
 *
 * Mirrors g2ml_streamExportDownload()'s own strncmp() guard
 * (data_rights.php) exactly, including appending the trailing directory
 * separator to the base directory before comparing — WITHOUT that trailing
 * separator, a sibling directory that merely shares the same string prefix
 * (e.g. "/exports" matching against "/exports_evil/file") would incorrectly
 * pass as "confined". Both arguments are expected to already be realpath()-
 * resolved by the caller; this function does no I/O itself, so it is fully
 * unit-testable without touching disk.
 *
 * @param  string $realBaseDir   The confining directory (already realpath()'d).
 * @param  string $realFilePath  The candidate file path (already realpath()'d).
 * @return bool                  True only when $realFilePath is inside $realBaseDir.
 */
function g2ml_retentionPathIsConfined(string $realBaseDir, string $realFilePath): bool
{
    if ($realBaseDir === '' || $realFilePath === '')
    {
        return false;
    }

    // The base folder with one separator at its end, so a sibling folder that shares the same start does not count as inside.
    $confinedPrefix = rtrim($realBaseDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

    return (strncmp($realFilePath, $confinedPrefix, strlen($confinedPrefix)) === 0);
}

// ============================================================================
// 📣 Say so when the live site is not marked as live (#158)
// ============================================================================

/**
 * On a live address whose copy nothing identifies, timed jobs and clean-ups
 * (including account erasure and data retention) are all refused. Record that
 * in tblErrorLog, about once a day, so that it does not go unnoticed.
 *
 * Called once per request from _includes/page_init.php.
 *
 * @param  string $environment  The value of g2ml_getEnvironment().
 * @param  string $channel      The value of g2ml_currentCopyChannel().
 * @return void
 */
function g2ml_cronReportUnknownCopy(string $environment, string $channel): void
{
    if ($environment !== 'production' || $channel !== 'unknown')
    {
        return;
    }

    // Without the database and error-log helpers nothing can be recorded.
    if (!function_exists('dbSelectOne') || !function_exists('g2ml_logError'))
    {
        return;
    }

    // The title the entry is recorded under, also used to see whether it was already recorded today.
    $title = 'This copy is not marked as live: account erasure, data retention and other clean-ups are not running';

    // Look for an entry with this title from the last day.
    $recent = dbSelectOne(
        'SELECT `errorUID` FROM `tblErrorLog` '
        . 'WHERE `createdAt` > DATE_SUB(NOW(), INTERVAL 1 DAY) AND `errorTitle` = ? LIMIT 1',
        's',
        [$title]
    );

    // A row means it was said today; false means the log could not be read.
    if ($recent !== null)
    {
        return;
    }

    // Record the problem as a critical error, with the instructions for fixing it.
    g2ml_logError(
        'critical',
        null,
        $title,
        'Create the file .g2ml-channel at the top of this copy (beside _functions/) containing the single word live. '
        . 'See docs/DEPLOYMENT.md, "How the software knows which copy it is".'
    );
}

// ============================================================================
// 🎲 Probabilistic Fallback (page_init.php hook)
// ============================================================================

/**
 * Called once per request from _includes/page_init.php, AFTER
 * loadSettingsCache() has run (unlike the pre-settings 1% session hook this
 * mirrors — retention needs its settings available first). Runs RETENTION
 * ONLY — this NEVER touches the #163 deletion job; that executor is
 * endpoint-only by design (see this file's own top docblock).
 *
 * Early-out order (cheapest checks first, mirroring api_ratelimit.php's own
 * probabilistic prune):
 *   0. Return at once unless this copy is known to be live: test copies share
 *      its database (D-029, #158), and an unrecognised copy does nothing.
 *   1. The dispatch endpoint marks itself with G2ML_CRON_DISPATCH before
 *      page_init.php runs — if set, this request already IS the endpoint
 *      run, so return immediately (no self-race for the advisory lock).
 *   2. Clamp retention.probabilistic_divisor; <= 0 means the fallback path is
 *      disabled entirely.
 *   3. Roll mt_rand(1, divisor) — only a 1-in-divisor chance continues.
 *   4. Check retention.enforcement_enabled — the master gate. When off,
 *      clear only old form attempt records (#212), run the erasure
 *      follow-ups (#247, g2ml_retentionErasureFollowUps()) and return.
 *   5. Try to acquire the advisory lock — if another run already holds it,
 *      skip quietly rather than compete or queue.
 *   6. Run the retention job with the fallback time budget, WITHOUT the
 *      activity-log purge (#256: one day of it can take far longer than the
 *      budget; only the scheduled endpoint purges), then release the lock in
 *      a finally block.
 *
 * @param  string|null $environment  Normally left out, to use the current one.
 * @param  string|null $channel      Normally left out, to use the running
 *                                   copy's. Tests pass both.
 * @return void
 */
function g2ml_cronMaybeRunProbabilisticRetention(?string $environment = null, ?string $channel = null): void
{
    if ($environment === null)
    {
        $environment = 'production';

        // Use the environment helper when it is loaded.
        if (function_exists('g2ml_getEnvironment'))
        {
            $environment = g2ml_getEnvironment();
        }
    }

    // Work out which copy of the site this is when the caller did not say.
    if ($channel === null)
    {
        $channel = g2ml_currentCopyChannel();
    }

    // This copy may not run the jobs: do nothing.
    if (!g2ml_jobsAllowed($channel, $environment))
    {
        return;
    }

    // The dispatch endpoint is already running the jobs in this request: do nothing.
    if (defined('G2ML_CRON_DISPATCH'))
    {
        return;
    }

    // No clean-up while the site is paused for maintenance (#383 W5).
    if (function_exists('g2ml_maintenanceSkipsBackgroundWork') && g2ml_maintenanceSkipsBackgroundWork())
    {
        return;
    }

    // The chance setting: one request in this many may run the sweeps; 0 or below means never.
    $divisor = g2ml_cronClampInt(getSetting('retention.probabilistic_divisor', 500), 0, PHP_INT_MAX, 500);

    // The page-load fallback is switched off.
    if ($divisor <= 0)
    {
        return;
    }

    // Only one request in the divisor goes on.
    if (mt_rand(1, $divisor) !== 1)
    {
        return;
    }

    // The master switch for the sweeps that are not always run.
    $enforcementEnabled = getSetting('retention.enforcement_enabled', false);

    if ($enforcementEnabled !== true)
    {
        // Only the form attempt records (#212), which are cleared whatever
        // the switch says. Deleting old rows twice is harmless, so no lock.
        $offTimeBudget = g2ml_cronClampInt(getSetting('retention.fallback_time_budget_seconds', 2), 1, 30, 2);
        $offBatchSize  = g2ml_cronClampInt(getSetting('retention.batch_size', 500), 50, 2000, 500);

        // Stop by this time.
        $offDeadline = microtime(true) + $offTimeBudget;

        g2ml_retentionPurgeFormAttempts($offBatchSize, $offDeadline);
        g2ml_retentionPurgeTestHandOvers($offBatchSize, $offDeadline); // The test sites' hand-overs (#357).
        g2ml_retentionSyncExpiredRoles(); // Stored roles whose grant has run out (#382).
        g2ml_retentionErasureFollowUps($offDeadline);
        g2ml_retentionSweepStrayExportFiles($offDeadline); // Half-written or unrecorded export files (#366).
        g2ml_retentionPurgeUpgradeBackups(); // Upgrade backups past seven days (D-126).
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'api_idempotency.php'; // Not every caller has loaded it.
        g2ml_apiIdempotencyEmptyExpired($offBatchSize, $offDeadline); // Stored API replies over a day old (#440).

        // Nothing more is run in this request.
        return;
    }

    // Another run holds the lock: skip quietly.
    if (g2ml_cronAcquireLock() !== true)
    {
        return;
    }

    // Run the retention job, and always let go of the lock afterwards.
    try
    {
        $timeBudget = g2ml_cronClampInt(getSetting('retention.fallback_time_budget_seconds', 2), 1, 30, 2);
        $batchSize  = g2ml_cronClampInt(getSetting('retention.batch_size', 500), 50, 2000, 500);

        // Never the purge from here: it is left to the scheduled job (#256).
        g2ml_cronRunRetentionJob($timeBudget, $batchSize, false);
    }
    finally
    {
        g2ml_cronReleaseLock();
    }
}
