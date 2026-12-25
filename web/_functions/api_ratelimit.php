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
 * ⏱️ Go2My.Link — Public API: DB-backed Rate Limiting + Request Log (#38)
 * ============================================================================
 *
 * No background daemon is available on Dreamhost shared hosting, so the rate
 * limiter counts recent rows in tblAPIRequestLog directly. Every API request
 * writes exactly one tblAPIRequestLog row, whatever the visitor's tracking
 * preference or the activity logging setting, and that row doubles as the
 * rate-limit source and the audit trail.
 *
 * NEVER stored here: the Authorization header, the presented API key, or any
 * password/token-shaped field in a request body — g2ml_apiRedactRequestBody()
 * strips them before the row is written.
 *
 * Dependencies: db_query.php, settings.php (getSetting()).
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @version    1.0.0
 * @since      v1.1.0 — Phase 7 (#38)
 *
 * 📖 References:
 *     - tblAPIRequestLog schema: web/_sql/schema/031_api.sql
 *     - Composite index:         web/_sql/migrations/011_api_request_log_index.sql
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

// How retention settings are limited, shared with the Privacy Policy (#253).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'retention_numbers.php';

// Removes secrets in web addresses from everything logged here (#323)
require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'test_copy.php'; // A test copy's stricter limits (D-086).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'environment.php';

// Makes values fit their database columns, so a row is never refused (#331)
require_once __DIR__ . DIRECTORY_SEPARATOR . 'text_fit.php';

// ============================================================================
// 🚦 Rate limit check
// ============================================================================

/**
 * The daily limit for a key with no limit of its own: the plan's, or the
 * default setting when the plan has none.
 *
 * @param  string $orgHandle  The key's organisation.
 * @return int
 */
function _g2ml_apiDailyLimitForOrg(string $orgHandle): int
{
    if (function_exists('g2ml_getOrgTier')) // Plans are loaded.
    {
        $tier = g2ml_getOrgTier($orgHandle); // The plan.

        if (isset($tier['maxAPIRequestsPerDay'])) // It has a daily limit.
        {
            return (int) $tier['maxAPIRequestsPerDay']; // Use it.
        }
    }

    return (int) getSetting('api.default_daily_limit', 5000); // The default.
}

/**
 * The requests each minute one key has been given of its own (#359), or null
 * when it has none or the database has no column for it yet (migration 062 not
 * run). The whole row is read so that a missing column is not an error.
 *
 * @param  int $apiKeyUID
 * @return int|null
 */
function g2ml_apiKeyMinuteLimit(int $apiKeyUID): ?int
{
    $row = dbSelectOne('SELECT * FROM `tblAPIKeys` WHERE `apiKeyUID` = ? LIMIT 1', 'i', [$apiKeyUID]); // The key's row.

    if (!is_array($row)) // Unreadable or gone.
    {
        return null; // The shared limit.
    }

    if (!isset($row['perMinuteLimitOverride'])) // No column, or no number.
    {
        return null; // The shared limit.
    }

    $limit = (int) $row['perMinuteLimitOverride']; // The number.

    if ($limit < 1) // Nothing usable (zero would stop the key altogether).
    {
        return null; // The shared limit.
    }

    return $limit; // The key's own.
}

/**
 * The rate-limit answer when the request log cannot be read (#434).
 *
 * @return array  The same keys as g2ml_apiCheckRateLimit(), plus 'unreadable'.
 */
function _g2ml_apiRateLimitUnreadable(): array
{
    return [
        'allowed'    => false, // Not let through.
        'unreadable' => true,  // The front controller answers 503, not 429.
        'limit'      => 0,
        'remaining'  => 0,
        'resetAt'    => gmdate('Y-m-d\TH:i:s\Z', time() + 60),
        'retryAfter' => 60,
    ];
}

/**
 * The seconds until an allowance has room again (#435, #451).
 *
 * Used for the daily allowance and for the per-minute one.
 * Room appears when enough counted calls are older than the window (24 hours for the daily one) to bring the count
 * below the limit. Usually the count equals the limit, so that is the oldest
 * call, already read with the count. Only when more are counted than the limit
 * (a limit that was lowered, or calls that arrived together) is one more query
 * needed.
 *
 * @param  array  $dailyRow    The counting query's row: `cnt` and `freesIn`.
 * @param  int    $dailyLimit  The limit that refused.
 * @param  string $dailyFrom   The FROM and WHERE of the counting query.
 * @param  string $types       Its parameter types.
 * @param  array  $params      Its parameters.
 * @param  int    $windowSeconds  How long a call is counted for.
 * @return int|null            Between 1 and the window, or null when the log
 *                             could not be read (#434).
 */
function _g2ml_apiDailyRetryAfter(array $dailyRow, int $dailyLimit, string $dailyFrom, string $types, array $params, int $windowSeconds = 86400): ?int // Seconds, or null.
{
    $excess  = (int) $dailyRow['cnt'] - $dailyLimit; // How many beyond the limit.
    $freesIn = null; // Not known yet.

    if ($dailyLimit > 0 && $excess === 0) // The oldest counted call is the one to wait for.
    {
        $freesIn = $dailyRow['freesIn'];
    }
    elseif ($dailyLimit > 0) // A later one: skip past the extra calls.
    {
        $row = dbSelectOne(
            'SELECT TIMESTAMPDIFF(SECOND, NOW(), DATE_ADD(rl.createdAt, INTERVAL ' . $windowSeconds . ' SECOND)) AS freesIn ' . $dailyFrom . ' ORDER BY rl.createdAt ASC LIMIT 1 OFFSET ' . $excess, // When that call leaves the window.
            $types,
            $params
        );

        if ($row === false) // The read failed: any wait given now would be a guess.
        {
            return null; // The caller answers 503.
        }

        if ($row === null) // The extra calls have aged out since they were counted.
        {
            return 1; // Ask again in a second, when the wait can be worked out afresh.
        }

        $freesIn = $row['freesIn']; // When that call ages out.
    }

    if ($freesIn === null) // A limit of zero, or no such call is left: the longest wait.
    {
        return $windowSeconds; // The whole window.
    }

    return max(1, min($windowSeconds, (int) $freesIn + 1)); // The window includes its first second, hence the one more.
}

/**
 * Check a verified key against its daily and per-minute (burst) rate limits.
 *
 * The daily limit is resolved in this priority order (#146):
 *
 *   1. The key's own `rateLimitOverride`, when set (a per-key override always
 *      wins — an operator who set one explicitly wants it honoured verbatim).
 *   2. The owning org's tier `maxAPIRequestsPerDay` (via g2ml_getOrgTier() —
 *      NULL on an unlimited/GlobalAdmin/'[default]' tier means no cap here).
 *   3. The `api.default_daily_limit` setting, when the tier ALSO has no cap
 *      (NULL) — preserves pre-#146 behaviour for every key on an unlimited tier.
 *
 * COUNTING SCOPE (#149.1): a daily limit sourced from the tier or the global
 * default (cases 2 and 3) is a budget for the ORGANISATION, not the
 * individual key — otherwise an org could multiply its daily allowance
 * without limit simply by minting more keys (each starting a fresh
 * per-key counter). Those cases count every tblAPIRequestLog row logged by
 * ANY key belonging to this key's orgHandle (a JOIN against tblAPIKeys) —
 * EXCEPT rows from a sibling key that carries its own `rateLimitOverride`,
 * which is excluded from the shared pool entirely. A `rateLimitOverride`
 * (case 1) is a deliberate, explicit exception an operator set on ONE
 * specific key: that key's usage stays scoped to itself alone in both
 * directions — counting it org-wide would silently widen an intentionally
 * narrow per-key grant, AND letting it draw from/count against the shared
 * org pool would mean one heavily-used override key could exhaust every
 * OTHER regular key's shared budget.
 *
 * Calls answered 401 or 429 use up neither allowance (#351, #435). Calls
 * answered 503, which are our own "try again" refusals, count towards the
 * per-minute limit and not the daily one. All of them are still logged.
 *
 * The burst limit is `api.default_per_minute`, or the key's own
 * `perMinuteLimitOverride` when staff set one (#359), counted PER-KEY
 * (unaffected by #146/#149.1 — tiers do not model a burst rate, and the
 * burst window exists specifically to stop one key from hogging the
 * connection in a short window, which a per-org count would defeat).
 *
 * @param  array $keyRow  A verified key row (see g2ml_apiVerifyKey()); reads
 *                         `apiKeyUID`, `rateLimitOverride`, and `orgHandle`.
 * @return array           ['allowed'=>bool, 'limit'=>int, 'remaining'=>int,
 *                          'resetAt'=>string (ISO8601 UTC), 'retryAfter'=>int (seconds, 0 when allowed)]
 *
 * Usage example:
 *   $rateLimit = g2ml_apiCheckRateLimit($keyRow);
 *   if (!$rateLimit['allowed']) {
 *       header('Retry-After: ' . $rateLimit['retryAfter']);
 *       // ... 429 ...
 *   }
 */
function g2ml_apiCheckRateLimit(array $keyRow): array
{
    $apiKeyUID = (int) $keyRow['apiKeyUID'];

    // Without a usable organisation on the key, use the default organisation.
    $keyOrgHandle = '[default]';

    // Use the key's own organisation when it holds a non-empty text value.
    if (isset($keyRow['orgHandle']) && is_string($keyRow['orgHandle']) && $keyRow['orgHandle'] !== '')
    {
        $keyOrgHandle = $keyRow['orgHandle'];
    }

    // Remember how many reads had failed before any limit is looked up (#434).
    $failedReads = dbFailedReadCount();

    // Assume the daily limit is shared across the organisation until the key proves it has its own.
    $dailyLimitIsPerKeyOverride = false;

    // isset() already excludes null, so a separate !== null check is redundant.
    if (isset($keyRow['rateLimitOverride']))
    {
        $dailyLimit                 = (int) $keyRow['rateLimitOverride'];
        $dailyLimitIsPerKeyOverride = true;
    }
    else
    {
        // No per-key override — defer to the owning org's tier (#146). A
        // missing/blank orgHandle on the key row falls back to '[default]',
        // which g2ml_getOrgTier() always resolves as unlimited, exactly
        // preserving the pre-#146 "use the setting" behaviour for such rows.
        if (g2ml_testCopyLimitsDiffer()) // A test copy with changed limits (D-086).
        {
            $read = function () use ($keyOrgHandle): int // The whole daily limit, plan or setting.
            {
                return _g2ml_apiDailyLimitForOrg($keyOrgHandle); // Inside one view.
            };
            $ownDailyLimit = g2ml_testCopyInView('own', $read); // This copy's.
            $dailyLimit    = min($ownDailyLimit, g2ml_testCopyInView('live', $read)); // The tighter of the two.
        }
        else // Live, unmarked, or nothing changed.
        {
            $dailyLimit = _g2ml_apiDailyLimitForOrg($keyOrgHandle); // Once.
        }
    }

    $burstLimit    = (int) getSetting('api.default_per_minute', 60); // The limit every key shares.
    $ownBurstLimit = g2ml_apiKeyMinuteLimit($apiKeyUID); // This key's own number, if staff set one (#359).

    if ($ownBurstLimit !== null) // It has one.
    {
        $burstLimit = $ownBurstLimit; // It replaces the shared limit, for this key only.
    }

    // A plan or a limit that could not be read would be a guess, often a far
    // looser one, so refuse with 503 instead (#434).
    if (dbFailedReadCount() !== $failedReads)
    {
        return _g2ml_apiRateLimitUnreadable(); // Try again shortly.
    }

    // The per-minute count comes first (#435). When it refuses, the 24-hour count
    // is not run. That only helps a caller refused by the per-minute limit: once
    // the daily allowance is used up, every retry still runs the 24-hour count.
    $burstFrom = 'FROM tblAPIRequestLog rl WHERE rl.apiKeyUID = ? ' // This key's counted calls.
        . 'AND rl.`responseCode` NOT IN (401, 429) AND rl.createdAt >= DATE_SUB(NOW(), INTERVAL 60 SECOND)'; // Refused keys (#351) and refused calls (#435) use no allowance.
    $burstRow = dbSelectOne(
        'SELECT COUNT(*) AS cnt, TIMESTAMPDIFF(SECOND, NOW(), DATE_ADD(MIN(rl.createdAt), INTERVAL 60 SECOND)) AS freesIn ' . $burstFrom, // With the wait, were it refused (#451).
        'i',
        [$apiKeyUID]
    );

    // The log could not be read, so the allowance cannot be checked (#434).
    if (!is_array($burstRow))
    {
        return _g2ml_apiRateLimitUnreadable(); // Refuse with 503, never let through uncounted.
    }

    $burstCount = (int) $burstRow['cnt']; // Requests let through in the last 60 seconds.

    if ($burstCount >= $burstLimit) // Over the per-minute limit.
    {
        if ($ownBurstLimit === null) // The shared setting refused, not the key's own number.
        {
            g2ml_testCopyNoteSettingRefusal('api.default_per_minute', $burstCount); // A test copy says when live refused (D-086).
        }

        $retryAfter = _g2ml_apiDailyRetryAfter($burstRow, $burstLimit, $burstFrom, 'i', [$apiKeyUID], 60); // The time really left (#451).

        if ($retryAfter === null) // The wait could not be worked out.
        {
            return _g2ml_apiRateLimitUnreadable(); // 503, never a made-up minute.
        }

        return [
            'allowed'    => false,
            'limit'      => $burstLimit,
            'remaining'  => 0,
            'resetAt'    => gmdate('Y-m-d\TH:i:s\Z', time() + $retryAfter), // When there is room.
            'retryAfter' => $retryAfter, // The same, in seconds.
            'window'     => 'minute', // Which limit refused (#360).
        ];
    }

    if ($dailyLimitIsPerKeyOverride)
    {
        // Case 1 — explicit per-key override: count only THIS key's own
        // requests, via IDX_apireq_key_created (apiKeyUID, createdAt).
        $dailyFrom   = 'FROM tblAPIRequestLog rl WHERE rl.apiKeyUID = ? ';
        $dailyTypes  = 'i';
        $dailyParams = [$apiKeyUID];
    }
    else
    {
        // Cases 2/3 — tier or global-default daily budget: count across
        // EVERY key belonging to this org (#149.1), so minting additional
        // keys can never multiply the org's daily allowance. A sibling key
        // that carries its OWN rateLimitOverride is excluded from this
        // shared pool entirely (k.rateLimitOverride IS NULL) — an override
        // deliberately carves that one key out onto its own isolated
        // allowance (case 1 above), so its usage must neither draw from nor
        // count against the org's shared tier budget. Indexed via
        // IDX_api_key_org (tblAPIKeys.orgHandle) to find the org's keys,
        // then IDX_apireq_key_created (tblAPIRequestLog.apiKeyUID, createdAt)
        // for each key's own range scan.
        $dailyFrom   = 'FROM tblAPIRequestLog rl INNER JOIN tblAPIKeys k ON k.apiKeyUID = rl.apiKeyUID '
            . 'WHERE k.orgHandle = ? AND k.rateLimitOverride IS NULL ';
        $dailyTypes  = 's';
        $dailyParams = [$keyOrgHandle];
    }

    // Which rows use up the daily allowance: the last 24 hours, without refused keys (#351), refused calls (#435), or calls we could not serve (503): a fault of ours must not cost the caller their day.
    $dailyFrom .= 'AND rl.`responseCode` NOT IN (401, 429, 503) AND rl.createdAt >= DATE_SUB(NOW(), INTERVAL 1 DAY)';

    // The count, and how long until the oldest of those rows is 24 hours old.
    $dailyRow = dbSelectOne(
        'SELECT COUNT(*) AS cnt, TIMESTAMPDIFF(SECOND, NOW(), DATE_ADD(MIN(rl.createdAt), INTERVAL 1 DAY)) AS freesIn ' . $dailyFrom,
        $dailyTypes,
        $dailyParams
    );

    // The log could not be read (#434).
    if (!is_array($dailyRow))
    {
        return _g2ml_apiRateLimitUnreadable(); // Refuse with 503.
    }

    $dailyCount = (int) $dailyRow['cnt']; // Requests in the last day.

    if ($dailyCount >= $dailyLimit) // Over the daily limit.
    {
        if (isset($ownDailyLimit) && $dailyCount < $ownDailyLimit) // Only live's limit refused.
        {
            g2ml_testCopyNoteLiveRefusal('api_daily'); // Say so (D-086).
        }

        $retryAfter = _g2ml_apiDailyRetryAfter($dailyRow, $dailyLimit, $dailyFrom, $dailyTypes, $dailyParams); // The time really left.

        if ($retryAfter === null) // The wait could not be worked out (#434).
        {
            return _g2ml_apiRateLimitUnreadable(); // 503, never a made-up 24 hours.
        }

        return [
            'allowed'    => false,
            'limit'      => $dailyLimit,
            'remaining'  => 0,
            'resetAt'    => gmdate('Y-m-d\TH:i:s\Z', time() + $retryAfter),
            'retryAfter' => $retryAfter,
            'window'     => 'daily', // Which limit refused (#360).
        ];
    }

    // How many requests are left under the tighter of the two limits.
    $remaining = min($dailyLimit - $dailyCount, $burstLimit - $burstCount);

    // Never report a negative number.
    if ($remaining < 0)
    {
        $remaining = 0;
    }

    return [
        'allowed'    => true,
        'limit'      => $dailyLimit,
        'remaining'  => $remaining,
        'resetAt'    => gmdate('Y-m-d\TH:i:s\Z', time() + 60),
        'retryAfter' => 0,
    ];
}

// ============================================================================
// 🔗 How many links one key may make (D-174)
// ============================================================================

/**
 * The most links one API key may make in an hour, or 0 for no limit.
 *
 * The setting is api.link_creates_per_hour. Any other number below 100 counts
 * as 100, so that a full bulk call always fits.
 *
 * @return int
 */
function g2ml_apiCreateLimit(): int // 0 means off.
{
    $limit = (int) getSetting('api.link_creates_per_hour', 1000); // As set, or 1,000.

    if ($limit === 0) // Switched off.
    {
        return 0; // No limit.
    }

    return max(100, $limit); // Never below one full bulk call.
}

/**
 * May this key make this many more links now? (D-174)
 *
 * Reads one link: the one that, if it is less than an hour old, shows the key
 * has no room for $wanted more. The index on createdViaAPIKeyUID serves it.
 *
 * This only reads. A caller that goes on to make links must hold the key's
 * lock (g2ml_apiCreateLimitOpen()), or calls made at the same moment could all
 * pass the check together.
 *
 * @param  int $apiKeyUID  The key.
 * @param  int $wanted     How many links the call asks to make.
 * @return int|null        0 when allowed; otherwise the seconds to wait;
 *                         null when it could not be checked.
 */
function g2ml_apiCreateLimitWait(int $apiKeyUID, int $wanted): ?int // 0, seconds, or null.
{
    $limit = g2ml_apiCreateLimit(); // The number, or 0.

    if ($limit === 0) // Switched off.
    {
        return 0; // Allowed.
    }

    $offset = max(0, $limit - $wanted); // How many newer links may stand before it.
    $row    = dbSelectOne( // At most one row.
        'SELECT TIMESTAMPDIFF(SECOND, `createdAt`, NOW()) AS `age` FROM `tblShortURLs` ' // Its age in seconds.
        . 'WHERE `createdViaAPIKeyUID` = ? ORDER BY `urlUID` DESC LIMIT 1 OFFSET ' . $offset, // Counting back from the newest.
        'i', // The key is a number.
        [$apiKeyUID] // This key only.
    );

    if ($row === false) // The read failed.
    {
        return null; // The caller answers 503.
    }

    if ($row === null || !isset($row['age']) || (int) $row['age'] >= 3600) // Fewer links than that, or it is an hour old.
    {
        return 0; // There is room.
    }

    g2ml_testCopyNoteSettingRefusal('api.link_creates_per_hour', $limit); // A test copy says when live refused (D-086).

    return max(1, 3600 - (int) $row['age'] + 1); // When that link turns an hour old.
}

/**
 * How long a create call waits for another call with the same key, in seconds.
 */
const G2ML_API_CREATE_LOCK_WAIT_SECONDS = 5; // The same wait as the link limit's lock.

/**
 * The database lock's name, worked out in SQL from the key's number. It
 * includes the database's name because lock names are shared by the whole
 * database server, and it is hashed to stay within the 64-character limit.
 */
const G2ML_API_CREATE_LOCK_NAME_SQL = "CONCAT('g2ml_keymake_', LEFT(SHA2(CONCAT(DATABASE(), '|', ?), 256), 40))"; // 53 characters.

/**
 * Check the hourly limit and hold the key's place while the links are made.
 *
 * The lock makes calls with one key take turns, so they cannot all pass the
 * check before any of them has made a link. It is always taken BEFORE the
 * link limit's lock (link_limit.php, inside createShortURL()) and nothing
 * takes them the other way round, so the two cannot block each other for good.
 *
 * When 'state' is 'open', make the links and then ALWAYS call
 * g2ml_apiCreateLimitClose() with the same answer.
 *
 * @param  int $apiKeyUID  The key.
 * @param  int $wanted     How many links the call asks to make.
 * @return array{state: string, wait: int, locked: int}
 *         state is 'open', 'full' (wait holds the seconds), 'busy' (another
 *         call held the lock too long) or 'unreadable'. locked is the key
 *         whose lock is held, or 0 for none.
 */
#[\NoDiscard('links may be made only when state is open')]
function g2ml_apiCreateLimitOpen(int $apiKeyUID, int $wanted): array // The answer, with any lock held.
{
    $gate = ['state' => 'open', 'wait' => 0, 'locked' => 0]; // Nothing held yet.

    if (g2ml_apiCreateLimit() === 0) // Switched off.
    {
        return $gate; // No lock is needed.
    }

    $lockRow = dbSelectOne( // Take the key's turn.
        'SELECT GET_LOCK(' . G2ML_API_CREATE_LOCK_NAME_SQL . ', ?) AS `gotLock`', // Waits for the one ahead.
        'ii', // Both numbers.
        [$apiKeyUID, G2ML_API_CREATE_LOCK_WAIT_SECONDS] // Which key, how long.
    );

    if (!is_array($lockRow) || $lockRow['gotLock'] === null) // The lock could not be asked for.
    {
        $gate['state'] = 'unreadable'; // Never let through unchecked.

        return $gate; // Nothing held.
    }

    if ((int) $lockRow['gotLock'] !== 1) // Still busy after the wait.
    {
        $gate['state'] = 'busy'; // Try again.

        return $gate; // Nothing held.
    }

    $gate['locked'] = $apiKeyUID; // Held from here.
    $wait           = g2ml_apiCreateLimitWait($apiKeyUID, $wanted); // Checked while holding it.

    if ($wait === 0) // There is room.
    {
        return $gate; // The caller makes the links, then closes.
    }

    g2ml_apiCreateLimitClose($gate); // Nothing will be made.
    $gate['locked'] = 0; // Let go.

    if ($wait === null) // It could not be checked.
    {
        $gate['state'] = 'unreadable'; // Say so.

        return $gate; // Refused.
    }

    $gate['state'] = 'full'; // No room.
    $gate['wait']  = $wait; // Seconds until there is.

    return $gate; // Refused.
}

/**
 * Let go of the lock held by g2ml_apiCreateLimitOpen(). Safe when none is held.
 *
 * @param  array{state: string, wait: int, locked: int} $gate  That function's answer.
 * @return void
 */
function g2ml_apiCreateLimitClose(array $gate): void // Releases.
{
    if ($gate['locked'] === 0) // Nothing held.
    {
        return; // Nothing to do.
    }

    dbSelectOne( // Let the next call in.
        'SELECT RELEASE_LOCK(' . G2ML_API_CREATE_LOCK_NAME_SQL . ') AS `released`', // The same name.
        'i', // The key's number.
        [$gate['locked']] // Which key.
    );
}

// ============================================================================
// 🧯 Pre-authentication IP failed-auth backoff (#39 — residual #1 from #38 review)
// ============================================================================

/**
 * Check a client IP against the failed-authentication backoff BEFORE the
 * front controller ever calls g2ml_apiVerifyKey().
 *
 * Counts tblAPIRequestLog rows for the given IP with responseCode = 401 in
 * the last 60 seconds (via IDX_apireq_ip_created — see
 * web/_sql/migrations/012_api_request_log_ip_index.sql / the folded-in index
 * in 031_api.sql). If at or above api.preauth_fail_per_minute, the caller
 * must short-circuit with 429 (+ Retry-After) BEFORE attempting verification,
 * so a flood of missing/invalid keys cannot cheaply grow the audit log or
 * repeatedly pay the cost of the prefix lookup + hash compare + owner/org
 * lookups inside g2ml_apiVerifyKey(). This check itself is a single indexed
 * COUNT(*) — far cheaper than the verification path it is gating.
 *
 * Self-limiting by construction: once the backoff trips, subsequent requests
 * from that IP receive 429 (responseCode 429, not 401), so they stop adding
 * to the very count that trips the gate — the window simply has to elapse.
 *
 * A non-positive `api.preauth_fail_per_minute` setting disables the guard
 * entirely (an operator who sets it to 0 wants it OFF, not "block everything").
 *
 * @param  string $ipAddress  The client IP (g2ml_getClientIP()).
 * @return array               ['allowed'=>bool, 'retryAfter'=>int (seconds, 0 when allowed)]
 *
 * Usage example:
 *   $backoff = g2ml_apiCheckPreAuthBackoff(g2ml_getClientIP());
 *   if (!$backoff['allowed']) {
 *       header('Retry-After: ' . $backoff['retryAfter']);
 *       // ... 429, WITHOUT ever calling g2ml_apiVerifyKey() ...
 *   }
 */
function g2ml_apiCheckPreAuthBackoff(string $ipAddress): array
{
    $failLimit = (int) getSetting('api.preauth_fail_per_minute', 20);

    // A limit of zero or less switches the check off, so the request is allowed.
    if ($failLimit <= 0)
    {
        return [
            'allowed'    => true,
            'retryAfter' => 0,
        ];
    }

    // Count this address's failed sign-ins (401 answers) in the last 60 seconds.
    $failRow = dbSelectOne(
        'SELECT COUNT(*) AS cnt FROM tblAPIRequestLog '
        . 'WHERE ipAddress = ? AND responseCode = 401 AND createdAt >= DATE_SUB(NOW(), INTERVAL 60 SECOND)',
        's',
        [$ipAddress]
    );

    // The log could not be read, so failed sign-ins cannot be counted (#434).
    if (!is_array($failRow))
    {
        return [
            'allowed'    => false, // Not let through unchecked.
            'unreadable' => true,  // The front controller answers 503, not 429.
            'retryAfter' => 60,
        ];
    }

    $failCount = (int) $failRow['cnt']; // Failed sign-ins in the last 60 seconds.

    if ($failCount >= $failLimit)
    {
        g2ml_testCopyNoteSettingRefusal('api.preauth_fail_per_minute', $failCount); // A test copy says when live refused (D-086).

        // Refuse for the next 60 seconds.
        return [
            'allowed'    => false,
            'retryAfter' => 60,
        ];
    }

    return [
        'allowed'    => true,
        'retryAfter' => 0,
    ];
}

// ============================================================================
// 🙈 Request body redaction
// ============================================================================

/**
 * Recursively redact any key whose name looks credential-shaped.
 *
 * Applied to every request body before it is written to tblAPIRequestLog.
 * Matching is substring/case-insensitive on the KEY name (not the value), so
 * "password", "new_password", "apiKey", "x-api-key" etc. are all caught.
 *
 * @param  array $body  The decoded request body.
 * @return array         The same structure with sensitive values replaced.
 */
function g2ml_apiRedactRequestBody(array $body): array
{
    $sensitiveNeedles = [
        'authorization', 'apikey', 'api_key', 'api-key', 'password',
        'passwordhash', 'secret', 'token', 'plaintextkey', 'bearer',
        'csrf', 'sessiontoken', 'session_token',
    ];

    // The copy of the body that will be returned.
    $redacted = [];

    // Go through every field of the body.
    foreach ($body as $key => $value)
    {
        $lowerKey = '';

        // Only text keys can be matched against the list; any other key is not sensitive.
        if (is_string($key))
        {
            $lowerKey = strtolower($key);
        }

        // Assume the field is harmless until its name matches a credential-shaped word.
        $isSensitive = false;

        // Check the field name against each word in turn.
        foreach ($sensitiveNeedles as $needle)
        {
            if ($lowerKey !== '' && str_contains($lowerKey, $needle))
            {
                $isSensitive = true;
                break;
            }
        }

        if ($isSensitive)
        {
            $redacted[$key] = '[REDACTED]';
        }
        elseif (is_array($value))
        {
            $redacted[$key] = g2ml_apiRedactRequestBody($value);
        }
        elseif (is_string($value))
        {
            // An address sent in the body can carry a token (#323)
            $redacted[$key] = g2ml_redactLogSecrets($value); // The API request log (not part of #347).
        }
        else
        {
            $redacted[$key] = $value;
        }
    }

    return $redacted;
}

// ============================================================================
// ✂️ Audit-column bounding (security — an oversized field must NEVER be able to
// fail the audit-log INSERT)
// ============================================================================

/**
 * Bound an untrusted string to a destination column's width, stripping any
 * control characters (including CR/LF) first. Bytes that are not valid UTF-8
 * are replaced, and the cut never splits a multi-byte character (#331).
 *
 * Pure and DB-free so it is directly unit-testable.
 *
 * SECURITY: tblAPIRequestLog.endpoint (VARCHAR 255), httpMethod (VARCHAR 10)
 * and ipAddress (VARCHAR 45) are written from request-derived values — and the
 * endpoint in particular embeds the RAW, unsanitised `_apiroute` so malformed
 * attempts stay auditable. Under MySQL strict mode an over-length value makes
 * the whole INSERT throw, which g2ml_apiLogRequest() swallows — silently
 * dropping the audit row. Because the DB-backed rate limiter AND the pre-auth
 * IP failed-auth backoff both COUNT rows in this same table, a dropped row is
 * also an uncounted request: an attacker could otherwise send a flood of
 * invalid-key requests (each still paying the full g2ml_apiVerifyKey() cost)
 * carrying a >255-character route, none of which would ever be logged or count
 * toward the backoff — defeating the very control that exists to stop that
 * flood. Bounding every such field here makes the audit write robust against
 * that sabotage. Stripping control characters additionally prevents a raw
 * newline in a percent-decoded route from injecting a forged line into the
 * server error log at any caller that also error_log()s the value.
 *
 * @param  string|null $value      The untrusted value, or null.
 * @param  int         $maxLength  The destination column width (characters).
 * @return string|null             The stripped, length-capped value, or null.
 */
function g2ml_apiBoundLogValue(?string $value, int $maxLength): ?string
{
    if ($value === null)
    {
        return null;
    }

    // Remove control characters, including line breaks.
    $stripped = preg_replace('/[\x00-\x1F\x7F]/', '', $value);

    // If the removal itself failed (preg_replace gave null), use an empty string.
    if ($stripped === null)
    {
        $stripped = '';
    }

    return g2ml_fitCharacters($stripped, $maxLength);
}

// ============================================================================
// 📝 Request logging
// ============================================================================

/**
 * Write one audit-trail row to tblAPIRequestLog. Called on EVERY request the
 * front controller handles — authenticated or not, successful or not — so
 * the log doubles as both the rate-limit source and the security audit
 * trail (failed-auth attempts, scope denials, 5xx, etc. are all captured).
 *
 * @param  int|null   $apiKeyUID      The authenticated key, or null (auth failed / not yet known).
 * @param  string     $endpoint       The requested endpoint path, e.g. '/api/v1/account'.
 * @param  string     $httpMethod     The HTTP method, e.g. 'GET'.
 * @param  int        $responseCode   The HTTP status code returned.
 * @param  int|null   $responseTimeMs Wall-clock time spent handling the request, in milliseconds.
 * @param  string     $ipAddress      The client IP (tblAPIRequestLog.ipAddress is NOT NULL —
 *                                     always pass g2ml_getClientIP()).
 * @param  string|null $userAgent     The raw User-Agent header, truncated to fit the column.
 * @param  array|null  $requestBody   The decoded request body, or null for bodiless requests.
 *                                     Redacted before storage — see g2ml_apiRedactRequestBody().
 * @param  string|null $requestId     The call's id (#437), also in the reply. Ours, never the caller's.
 * @return void
 */
function g2ml_apiLogRequest(?int $apiKeyUID, string $endpoint, string $httpMethod, int $responseCode, ?int $responseTimeMs, string $ipAddress, ?string $userAgent, ?array $requestBody, ?string $requestId = null): void // One row for one call.
{
    $encodedBody = null;

    // Only a request that has a body has anything to redact and encode.
    if ($requestBody !== null)
    {
        $redactedBody = g2ml_apiRedactRequestBody($requestBody);

        // A caller can send any body at all. One nested too deeply for the
        // JSON column (#330), or too large, is replaced by a short note, and
        // the row is still written. A refused INSERT would drop the audit row,
        // and with it the count the rate limiter and the failed-sign-in
        // backoff rely on.
        $encodedBody = g2ml_encodeJSONColumn($redactedBody, 'request body', 'audit log');
    }

    // The User-Agent comes straight from the request: it can be long, and it
    // can hold bytes that are not valid UTF-8 (#331)
    $truncatedUserAgent = g2ml_fitCharacters($userAgent, 500);

    // Bound every request-derived string to its column width (stripping control
    // characters) so an oversized/hostile value can never fail the INSERT and
    // silently drop the audit row — see g2ml_apiBoundLogValue() for why that
    // would also let a failed-auth flood evade the pre-auth backoff.
    $boundedEndpoint   = g2ml_apiBoundLogValue(g2ml_redactLogURL($endpoint), 255);
    $boundedHttpMethod = g2ml_apiBoundLogValue($httpMethod, 10);
    $boundedIpAddress  = g2ml_apiBoundLogValue($ipAddress, 45);

    // The row's values, without the request id.
    $types  = 'issiisss'; // One letter for each value.
    $values = [$apiKeyUID, $boundedEndpoint, $boundedHttpMethod, $responseCode, $responseTimeMs, $boundedIpAddress, $truncatedUserAgent, $encodedBody]; // In the order of the columns.
    $stored = false; // Not written yet.
    $retry  = true;  // Write without the id.

    if ($requestId !== null) // There is an id to keep (#437).
    {
        $stored = dbInsert( // With the id.
            'INSERT INTO `tblAPIRequestLog` ' // The audit row.
            . '(`apiKeyUID`, `endpoint`, `httpMethod`, `responseCode`, `responseTimeMs`, `ipAddress`, `userAgent`, `requestBody`, `requestId`) ' // Its columns.
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', // Placeholders only.
            $types . 's', // The id is text.
            array_merge($values, [$requestId]) // The id last.
        );

        // Error 1054 is "unknown column": migration 065 has not run. The row
        // must still be written, because the limits count these rows.
        $retry = ($stored === false && dbLastErrno() === 1054); // Only for a missing column.
    }

    if ($retry) // Write the audit row as before.
    {
        dbInsert( // Without the id.
            'INSERT INTO `tblAPIRequestLog` ' // The audit row.
            . '(`apiKeyUID`, `endpoint`, `httpMethod`, `responseCode`, `responseTimeMs`, `ipAddress`, `userAgent`, `requestBody`) ' // Its columns.
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?)', // Placeholders only.
            $types, // As above.
            $values // As above.
        );
    }

    // Probabilistic prune — Dreamhost cron is limited, so old rows are swept
    // opportunistically (mirrors the same 1-in-100 pattern used for session
    // cleanup in _includes/page_init.php) rather than via a scheduled job.
    // Only the live copy prunes: test copies share its database (#158).
    if (g2ml_cleanupAllowed() && mt_rand(1, 100) === 1)
    {
        // The same limits as the Privacy Policy (#253).
        $retentionDays = g2ml_retentionApiLogDays(getSetting('api.request_log_retention_days', 30));

        // Only delete anything when the retention period is a positive number of days.
        if ($retentionDays > 0)
        {
            dbDelete(
                'DELETE FROM tblAPIRequestLog WHERE createdAt < DATE_SUB(NOW(), INTERVAL ? DAY)',
                'i',
                [$retentionDays]
            );
        }
    }
}
