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
 * 🔑 Go2My.Link — Public API: Key Authentication (#38)
 * ============================================================================
 *
 * Generates, verifies, scopes, lists and revokes tblAPIKeys rows for the
 * versioned public API (/api/v1/*). This file defines ONLY the auth
 * primitives — rate limiting and request logging live in api_ratelimit.php,
 * and the HTTP front controller lives in
 * web/Go2My.Link/public_html/api/v1/index.php.
 *
 * Key format:  g2ml_<8-char base64url prefix>_<43-char base64url secret>
 *   - The prefix is stored in plaintext (`apiKeyPrefix`) for an O(1) indexed
 *     lookup at verification time. It carries no secrecy value.
 *   - `apiKey` stores hash('sha256', $fullPresentedKey) — the WHOLE presented
 *     string (including the "g2ml_<prefix>_" wrapper), never the raw key.
 *     The secret has 256 bits of entropy, so a fast hash is appropriate here
 *     (this is a bearer credential compared via hash_equals(), not a
 *     user-chosen password needing Argon2id-style stretching).
 *   - The plaintext key is returned to the caller exactly ONCE, at creation.
 *     It is never stored, logged, or reconstructable from the database.
 *
 * Verification rejects (returns null, revealing nothing about WHICH check
 * failed) when: the key is malformed, the prefix is unknown, the secret does
 * not match, the key is inactive, the key has expired, the owning user is
 * inactive/suspended, the owner is no longer an administrator of the key's
 * organisation (global administrators excepted, #328, owner decision D-033),
 * or the owning organisation is inactive.
 *
 * One refusal does carry a reason (#344, owner decision D-060): a key that
 * passes every check above, but whose owner must set a new password, is
 * "paused". It is refused until the new password is set. Nothing on the key is
 * changed. The reason is only given to a caller who presented the whole key.
 * Two more reasons pause a key in the same way: an owner whose e-mail address
 * is not confirmed (#350, D-063), and an owner who has not yet accepted the
 * Terms (#365, D-095), until they tick both boxes at their next sign-in.
 *
 * Whether the plan allows API access at all (#328) is also decided here, by
 * g2ml_apiPlanAccess(). It is separate from verification on purpose: a good key
 * on a plan without API access gets a plain explanation, not "invalid key".
 *
 * Dependencies: db_query.php (dbSelect/dbSelectOne/dbUpdate/dbInsert), and, at
 *               call time only, entitlements.php and pricing.php (for
 *               g2ml_apiPlanAccess()). settings.php is NOT required by this
 *               file directly.
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @version    1.0.0
 * @since      v1.1.0 — Phase 7 (#38)
 *
 * 📖 References:
 *     - tblAPIKeys schema:        web/_sql/schema/031_api.sql
 *     - hash_equals (timing-safe): https://www.php.net/manual/en/function.hash-equals.php
 *     - random_bytes:              https://www.php.net/manual/en/function.random-bytes.php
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

// g2ml_serverLog(): the server's log, with e-mail addresses masked (#347)
require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'test_copy.php'; // A test copy's stricter limits (D-086).

// Who may use a test copy, which also decides whose keys work there (#357).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'test_gate.php';

// ============================================================================
// 🔢 Key-format invariants — shared between generation and verification
// ============================================================================
// The prefix is drawn from exactly G2ML_API_KEY_PREFIX_BYTES random bytes,
// which base64url-encodes to EXACTLY G2ML_API_KEY_PREFIX_LENGTH characters
// with no padding (6 bytes -> 48 bits -> 48/6 = 8 base64 characters exactly).
// g2ml_apiVerifyKey() relies on this fixed length to extract the prefix — see
// the bug-fix note there for why a variable-length/delimiter-search approach
// is unsafe for this alphabet.
// ============================================================================
if (!defined('G2ML_API_KEY_PREFIX_BYTES'))
{
    define('G2ML_API_KEY_PREFIX_BYTES', 6);
}

// Define the prefix length once, unless another file already did.
if (!defined('G2ML_API_KEY_PREFIX_LENGTH'))
{
    define('G2ML_API_KEY_PREFIX_LENGTH', 8);
}

// ============================================================================
// 🎲 Internal — base64url random token generator
// ============================================================================

/**
 * Generate a cryptographically secure, URL-safe (base64url, unpadded) random
 * token of the given input byte length.
 *
 * @param  int    $bytes  Number of random bytes to draw (before encoding).
 * @return string         The base64url-encoded token (no '+', '/' or '=').
 *
 * 📖 Reference: https://www.php.net/manual/en/function.random-bytes.php
 */
function _g2ml_apiBase64UrlToken(int $bytes): string
{
    $rawBytes     = random_bytes($bytes);
    $base64       = base64_encode($rawBytes);
    $urlSafe      = strtr($base64, '+/', '-_');
    $unpadded     = rtrim($urlSafe, '=');

    return $unpadded;
}

/**
 * Draw a fresh apiKeyPrefix candidate.
 *
 * Testability seam (mirrors $GLOBALS['g2ml_geoip_reader_override'] in
 * geolocation.php): when $GLOBALS['g2ml_api_prefix_override'] is set to a
 * callable, its return value is used instead of a real random draw, so an
 * integration test can force a deterministic sequence of prefixes (e.g. a
 * pre-seeded colliding value, then a real random one) to exercise the
 * duplicate-key retry loop in g2ml_apiGenerateKey() without waiting on a
 * genuinely random 48-bit collision (#149.4).
 *
 * @return string  G2ML_API_KEY_PREFIX_LENGTH base64url characters.
 */
function _g2ml_apiGeneratePrefix(): string
{
    if (isset($GLOBALS['g2ml_api_prefix_override']) && is_callable($GLOBALS['g2ml_api_prefix_override']))
    {
        $override = $GLOBALS['g2ml_api_prefix_override'];

        // Use the test's stand-in value instead of a real random one.
        return $override();
    }

    return _g2ml_apiBase64UrlToken(G2ML_API_KEY_PREFIX_BYTES);
}

// ============================================================================
// 💷 Does the plan include API access? (#328, owner decision D-025)
// ============================================================================
// Asked in two places: when a key is made (g2ml_apiGenerateKey() below) and on
// every call that presents a key (the /api/v1 front controller).
//
// Why this does not simply call g2ml_canUseFeature($orgHandle, 'hasAPIAccess'):
// that function was built never to block anybody. It answers "yes" when the
// plan cannot be read, "yes" for the shared "[default]" organisation, and "yes"
// whenever the browser making the request is signed in as a global
// administrator. For API access all three are wrong:
//   - a plan that cannot be read must refuse (fail closed);
//   - people with no organisation count as Free (decision 25 on #243);
//   - what counts is who OWNS the key, not who is signed in to the browser
//     that happens to send it.
// The plan data it reads is the same: the plan's hasAPIAccess value, or, when
// the pricing engine is switched on, the engine's answer for the same flag.
// ============================================================================

/**
 * May this user's API key, belonging to this organisation, be made or used?
 *
 * Answers one of:
 *   'allowed'       The organisation's plan includes API access, or the key's
 *                   owner is a global administrator (who is never limited).
 *   'not_included'  The plan does not include API access.
 *   'check_failed'  The owner or the plan could not be read. Callers refuse.
 *
 * Which plan: the one on the organisation's own row, including the shared
 * "[default]" organisation that people with no organisation belong to. As
 * everywhere else, an organisation with no plan, or a plan that has been
 * switched off, gets the first active plan (lowest sortOrder). No plan is
 * named here.
 *
 * Pricing engine switched off (as at launch): the plan row's hasAPIAccess.
 * Switched on: the engine's answer, which also applies any per-organisation
 * grant or refusal. If the engine is on but cannot answer, the result is
 * 'check_failed'; the older columns are not used instead, because they cannot
 * see a per-organisation refusal.
 *
 * Nothing is cached, so a change of plan or role counts from the next call.
 *
 * @param  int    $userUID    The key's owner (or, when making a key, its maker).
 * @param  string $orgHandle  The organisation the key belongs to.
 * @return string             'allowed', 'not_included' or 'check_failed'.
 */
#[\NoDiscard('the answer says whether API access may be used; ignoring it skips the check')]
function g2ml_apiPlanAccess(int $userUID, string $orgHandle): string
{
    if (g2ml_testCopyLimitsDiffer()) // A test copy with changed limits (D-086).
    {
        $read = function () use ($userUID, $orgHandle): string // The same check.
        {
            return g2ml_apiPlanAccess($userUID, $orgHandle); // Inside one view.
        };
        $own  = g2ml_testCopyInView('own', $read); // This copy's answer.
        $live = g2ml_testCopyInView('live', $read); // Live's answer.

        if ($own !== 'allowed') // This copy refuses already.
        {
            return $own; // Its reason.
        }

        if ($live !== 'allowed') // Only live refuses.
        {
            g2ml_testCopyNoteLiveRefusal('api_access'); // Say so.
        }

        return $live; // Allowed only when both allow.
    }

    try
    {
        $ownerRow = dbSelectOne(
            // The role that counts now (#382).
            'SELECT ' . g2ml_effectiveRoleSQL('u') . ' AS `role` FROM `tblUsers` AS `u` WHERE `u`.`userUID` = ?',
            'i',
            [$userUID]
        );

        // No row for this user: the plan cannot be judged, so log it and refuse.
        if ($ownerRow === false || $ownerRow === null)
        {
            g2ml_serverLog('[Go2My.Link] ERROR: API plan check - could not read user ' . $userUID . ' for org "' . $orgHandle . '" - refusing.');

            // Refuse, because the check could not be completed.
            return 'check_failed';
        }

        // A global administrator may always use the API.
        if ((string) $ownerRow['role'] === 'GlobalAdmin')
        {
            return 'allowed';
        }

        // When the pricing engine is on, its tier for this organisation decides.
        if (function_exists('g2ml_pricingEngineEnabled') && g2ml_pricingEngineEnabled() === true)
        {
            $engineTier = g2ml_pricingResolveOrgTier($orgHandle);

            // The engine gave no usable answer, so log it and refuse.
            if (!is_array($engineTier))
            {
                g2ml_serverLog('[Go2My.Link] ERROR: API plan check - the pricing engine could not resolve org "' . $orgHandle . '" - refusing.');

                // Refuse, because the check could not be completed.
                return 'check_failed';
            }

            if (isset($engineTier['hasAPIAccess'])) // The pricing tier states whether the API is included.
            {
                $engineHasApiAccess = $engineTier['hasAPIAccess']; // Use that answer.
            }
            else // The tier does not say.
            {
                $engineHasApiAccess = false; // Treat the API as not included.
            }

            // The tier includes the API, so allow it.
            if ($engineHasApiAccess === true)
            {
                return 'allowed';
            }

            // The tier does not include the API.
            return 'not_included';
        }

        // Engine off: read the organisation's own plan row.
        $planRow = _g2ml_fetchOrgTierRow($orgHandle);

        if (isset($planRow['isActive'])) // The plan row says whether it is active.
        {
            $planRowIsActive = $planRow['isActive']; // Use that value.
        }
        else // No such value (or no row).
        {
            $planRowIsActive = 0; // Treat the plan as inactive.
        }

        // An inactive or missing plan falls back to the default plan.
        if ($planRow !== false && ($planRow === null || (int) $planRowIsActive !== 1))
        {
            $planRow = _g2ml_fetchFallbackTierRow();
        }

        // Still no plan to read, so log it and refuse.
        if ($planRow === false || $planRow === null)
        {
            g2ml_serverLog('[Go2My.Link] ERROR: API plan check - no plan could be read for org "' . $orgHandle . '" - refusing.');

            // Refuse, because the check could not be completed.
            return 'check_failed';
        }

        if (isset($planRow['hasAPIAccess'])) // The plan row says whether the API is included.
        {
            $planHasApiAccess = $planRow['hasAPIAccess']; // Use that value.
        }
        else // No such value.
        {
            $planHasApiAccess = 0; // Treat the API as not included.
        }

        // The plan includes the API, so allow it.
        if ((int) $planHasApiAccess === 1)
        {
            return 'allowed';
        }

        // The plan does not include the API.
        return 'not_included';
    }
    catch (Throwable $unexpectedError)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: API plan check - unexpected exception for org "' . $orgHandle . '": ' . $unexpectedError->getMessage() . ' - refusing.');

        // Any unexpected error refuses, because the check could not be completed.
        return 'check_failed';
    }
}

/**
 * The plain sentence shown when API access is refused.
 *
 * Neither sentence offers an upgrade: there is no way to buy one yet. If the
 * translation is missing (seed 083 not applied), the English below is used
 * rather than the key name, because an API caller sees this text as it is.
 *
 * @param  string $access  'not_included' or 'check_failed', as returned by
 *                         g2ml_apiPlanAccess(). Anything else is treated as
 *                         'check_failed'.
 * @return string          Plain text, not escaped.
 */
function g2ml_apiPlanMessage(string $access): string
{
    if ($access === 'not_included')
    {
        $translationKey = 'api.error_plan_not_included';
        $english        = 'The current plan does not include API access, so API keys cannot be created or used.';
    }
    else
    {
        $translationKey = 'api.error_plan_check_failed';
        $english        = 'We could not check whether the plan includes API access. Please try again shortly.';
    }

    // Use the translated sentence when the translation exists.
    if (function_exists('__'))
    {
        $translated = __($translationKey);

        if ($translated !== $translationKey)
        {
            return $translated . g2ml_testCopyLiveNote('api_access'); // A test copy says when live refused (D-086).
        }
    }

    return $english . g2ml_testCopyLiveNote('api_access'); // A test copy says when live refused (D-086).
}

// ============================================================================
// 👤 May the owner still hold this key? (#328, owner decision D-033)
// ============================================================================

/**
 * Whether a key's owner may still hold a key of this organisation: they must be
 * an administrator of it now. A global administrator may act in any
 * organisation. Nothing is stored on the key, so the key works again as soon as
 * the person is an administrator of the organisation again.
 *
 * Handles are compared without regard to capitals, as the database compares
 * them. Pure and database-free.
 *
 * @param  array  $ownerRow   The owner's `orgHandle` and `role` from tblUsers.
 * @param  string $orgHandle  The key's organisation.
 * @return bool
 */
function g2ml_apiOwnerMayHoldKey(array $ownerRow, string $orgHandle): bool
{
    if (isset($ownerRow['role'])) // The owner row has a role.
    {
        $ownerRole = $ownerRow['role']; // Use it.
    }
    else // No role in the row.
    {
        $ownerRole = ''; // Empty text.
    }
    $role = (string) $ownerRole; // Always text for the comparisons below.
    if (isset($ownerRow['orgHandle'])) // The owner row has an organisation handle.
    {
        $ownerOrgHandle = $ownerRow['orgHandle']; // Use it.
    }
    else // No handle in the row.
    {
        $ownerOrgHandle = ''; // Empty text.
    }

    // A global administrator may hold a key for any organisation.
    if ($role === 'GlobalAdmin')
    {
        return true;
    }

    // An organisation administrator may hold a key only for their own organisation.
    if ($role === 'Admin' && strcasecmp((string) $ownerOrgHandle, $orgHandle) === 0)
    {
        return true;
    }

    return false;
}

// ============================================================================
// 🆕 Key generation
// ============================================================================

/**
 * Mint a new API key for a user within an organisation.
 *
 * Returns the plaintext key exactly once — the caller MUST surface it to the
 * user immediately (e.g. a one-time "copy your key now" dashboard panel) and
 * must never log it. Only the SHA-256 hash of the full key is persisted.
 *
 * @param  int         $userUID     The owning user (FK tblUsers.userUID).
 * @param  string      $orgHandle   The owning organisation (FK tblOrganisations.orgHandle).
 * @param  string      $keyName     A human-friendly label for the key (UI display).
 * @param  array       $scopes      Array of scope strings, e.g. ['urls:read', 'account:read'].
 * @param  string|null $expiresAt   Optional 'Y-m-d H:i:s' expiry; null = never expires.
 * @return array                    ['success'=>bool, 'apiKeyUID'=>int, 'apiKeyPrefix'=>string,
 *                                   'plaintextKey'=>string] on success, or
 *                                   ['success'=>false, 'error'=>string] on failure.
 *
 * No key is made unless g2ml_apiPlanAccess() answers 'allowed' and the owner
 * passes g2ml_apiOwnerMayHoldKey() (#328). The role is read from the database,
 * because a signed-in person's session can still carry a role they have lost.
 *
 * Usage example:
 *   $created = g2ml_apiGenerateKey(42, 'myorg', 'CI pipeline', ['urls:write'], null);
 *   if ($created['success']) {
 *       // Show $created['plaintextKey'] to the user ONCE, then discard it.
 *   }
 *
 * Collision handling (#149.4): apiKeyPrefix is only a 48-bit random value
 * (G2ML_API_KEY_PREFIX_BYTES = 6), guarded by the UNIQUE key
 * UQ_apikey_prefix (web/_sql/migrations/017_apikey_prefix_unique.sql). A
 * collision is astronomically unlikely but, unhandled, would surface as an
 * unhandled dbInsert() failure. Since BOTH the prefix and the secret are
 * freshly drawn together on every attempt, any duplicate-key (1062) failure
 * — on either UQ_apikey_prefix or UQ_api_key — is retried with an entirely
 * new key inside a small bounded loop, mirroring the shortCode TOCTOU retry
 * pattern in web/Go2My.Link/_functions/shorturl_create.php.
 */
function g2ml_apiGenerateKey(int $userUID, string $orgHandle, string $keyName, array $scopes, ?string $expiresAt = null): array
{
    $planAccess = g2ml_apiPlanAccess($userUID, $orgHandle);

    // Refuse to make a key when the plan does not allow the API.
    if ($planAccess !== 'allowed')
    {
        return [
            'success' => false,
            'error'   => g2ml_apiPlanMessage($planAccess),
        ];
    }

    $ownerRow = dbSelectOne(
        // The role that counts now: an expired grant makes no key (#382).
        'SELECT `u`.`orgHandle`, ' . g2ml_effectiveRoleSQL('u') . ' AS `role` FROM `tblUsers` AS `u` WHERE `u`.`userUID` = ?',
        'i',
        [$userUID]
    );

    // Only an administrator of the organisation may create keys.
    if (!is_array($ownerRow) || !g2ml_apiOwnerMayHoldKey($ownerRow, $orgHandle))
    {
        $notAdminMessage = 'Only an administrator of the organisation can create API keys.';

        // Use the translated message when one exists.
        if (function_exists('__') && __('apikeys.error_not_admin') !== 'apikeys.error_not_admin')
        {
            $notAdminMessage = __('apikeys.error_not_admin');
        }

        // Refuse with the message.
        return [
            'success' => false,
            'error'   => $notAdminMessage,
        ];
    }

    // Store the scopes as JSON text.
    $encodedScopes = json_encode(array_values($scopes));

    // If the scopes could not be turned into text, store an empty list.
    if ($encodedScopes === false)
    {
        $encodedScopes = '[]';
    }

    // Settings for the retry loop that handles the rare duplicate key.
    $duplicateKeyErrno = 1062;
    $maxAttempts       = 5;
    $insertResult      = false;
    $prefix            = null;
    $plaintextKey      = null;

    for ($attempt = 1; $attempt <= $maxAttempts; $attempt++)
    {
        $prefix       = _g2ml_apiGeneratePrefix(); // -> G2ML_API_KEY_PREFIX_LENGTH base64url chars
        $secret       = _g2ml_apiBase64UrlToken(32); // 32 bytes -> 43 base64url chars
        $plaintextKey = 'g2ml_' . $prefix . '_' . $secret;
        $hashedKey    = hash('sha256', $plaintextKey);

        // Store only the hash of the key; the real key is never saved.
        $insertResult = dbInsert(
            'INSERT INTO tblAPIKeys (userUID, orgHandle, apiKey, apiKeyPrefix, keyName, permissions, expiresAt) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?)',
            'issssss',
            [$userUID, $orgHandle, $hashedKey, $prefix, $keyName, $encodedScopes, $expiresAt]
        );

        // Saved, so stop trying.
        if ($insertResult !== false)
        {
            break;
        }

        // A duplicate key: log it and try again with a new key.
        if (dbLastErrno() === $duplicateKeyErrno)
        {
            g2ml_serverLog('[Go2My.Link] WARNING: API key generation collision (1062) — user: ' . $userUID . ', org: ' . $orgHandle . ', attempt ' . $attempt . ' of ' . $maxAttempts);
            continue;
        }

        // Any other failure is logged and ends the attempts.
        g2ml_serverLog('[Go2My.Link] ERROR: Failed to insert API key (non-duplicate) — user: ' . $userUID . ', org: ' . $orgHandle);
        break;
    }

    // Every attempt failed, so tell the caller no key was made.
    if ($insertResult === false)
    {
        return [
            'success' => false,
            'error'   => g2ml_words('errors.api_key_create', 'The API key was not created. Please try again. If it keeps happening, contact us.'),
        ];
    }

    return [
        'success'      => true,
        'apiKeyUID'    => (int) $insertResult,
        'apiKeyPrefix' => $prefix,
        'plaintextKey' => $plaintextKey,
    ];
}

// ============================================================================
// ✅ Key verification
// ============================================================================

/**
 * Extract the presented API key from the Authorization/X-API-Key headers.
 *
 * Pure and DB-free so it is directly unit-testable. "Authorization: Bearer
 * <key>" is canonical; "X-API-Key: <key>" is accepted as a documented alias
 * and is only consulted when no Bearer token was present.
 *
 * @param  string|null $authorizationHeader  Raw value of the Authorization header, or null.
 * @param  string|null $apiKeyHeader         Raw value of the X-API-Key header, or null.
 * @return string|null                       The presented key string, or null if neither header carried one.
 */
function g2ml_apiExtractBearerToken(?string $authorizationHeader, ?string $apiKeyHeader): ?string
{
    if ($authorizationHeader !== null)
    {
        $trimmedHeader = trim($authorizationHeader);

        // An Authorization header counts only when it starts with Bearer.
        if (stripos($trimmedHeader, 'Bearer ') === 0)
        {
            $candidate = trim(substr($trimmedHeader, 7));

            // An empty token after Bearer is ignored.
            if ($candidate !== '')
            {
                return $candidate;
            }
        }
    }

    // The X-API-Key header is used only when no Bearer token was found.
    if ($apiKeyHeader !== null)
    {
        $trimmedKey = trim($apiKeyHeader);

        // An empty key in the header is ignored.
        if ($trimmedKey !== '')
        {
            return $trimmedKey;
        }
    }

    return null;
}

/**
 * Decide whether a stored API key expiry must be treated as expired.
 *
 * A NULL or empty expiry means the key never expires. A value strtotime()
 * cannot parse is treated as expired, not as never-expiring, because a
 * security check must refuse when it is unsure (#206) — the same choice
 * g2ml_isExportRequestDownloadable() in data_rights.php makes for export
 * downloads.
 *
 * Pure and DB-free: no I/O, so it is safe to unit test directly.
 *
 * @param  string|null $expiresAt     The stored expiresAt value, or null
 *                                     when the key has no expiry.
 * @param  int         $nowTimestamp  The current time as a Unix timestamp,
 *                                     passed in so this function stays pure
 *                                     and testable without mocking time().
 * @return bool                       True when the key must be treated as
 *                                     expired.
 */
function g2ml_apiKeyIsExpired(?string $expiresAt, int $nowTimestamp): bool
{
    if ($expiresAt === null || trim($expiresAt) === '')
    {
        return false;
    }

    // Read the stored time as a Unix timestamp.
    $expiryTimestamp = strtotime($expiresAt);

    // A time that cannot be read counts as expired, to be safe.
    if ($expiryTimestamp === false)
    {
        return true;
    }

    // A time already passed means the key has expired.
    if ($expiryTimestamp < $nowTimestamp)
    {
        return true;
    }

    return false;
}

/**
 * The plain sentence shown when a key is paused (#344, owner decision D-060).
 *
 * It says what has to happen for the key to work again, and nothing about why
 * the password has to change. If the translation is missing (seed 095 not
 * applied), the English below is used rather than the key name, because an API
 * caller sees this text as it is.
 *
 * @return string  Plain text, not escaped.
 */
function g2ml_apiKeyPausedMessage(): string
{
    // The English used when no translation can be had.
    $english = 'This API key is paused until the account that owns it sets a new password.';

    // The translation function is not loaded in every script.
    if (function_exists('__'))
    {
        // Look the sentence up.
        $translated = __('api.error_key_paused');

        // A missing translation comes back as the key name itself.
        if ($translated !== 'api.error_key_paused')
        {
            // Use the translated sentence.
            return $translated;
        }
    }

    // Fall back to the English sentence.
    return $english;
}

/**
 * The plain sentence shown when a key is paused because its owner has not
 * confirmed their e-mail address (#350, owner decision D-063).
 *
 * If the translation is missing (seed 097 not applied), the English below is
 * used rather than the key name.
 *
 * @return string  Plain text, not escaped.
 */
function g2ml_apiKeyUnconfirmedMessage(): string
{
    // The English used when no translation can be had.
    $english = 'This API key is paused until the account that owns it confirms its email address.';

    // The translation function is not loaded in every script.
    if (function_exists('__'))
    {
        // Look the sentence up.
        $translated = __('api.error_key_unconfirmed');

        // A missing translation comes back as the key name itself.
        if ($translated !== 'api.error_key_unconfirmed')
        {
            // Use the translated sentence.
            return $translated;
        }
    }

    // Fall back to the English sentence.
    return $english;
}

/**
 * The plain sentence shown when a key is paused because its owner has not yet
 * accepted the Terms (#365, owner decision D-095). Short links keep working;
 * the API does not, because using it is using the service under the Terms.
 *
 * If the translation is missing (seed 120 not applied), the English below is
 * used rather than the key name, because an API caller sees this text as it is.
 *
 * @return string  Plain text, not escaped.
 */
function g2ml_apiKeyTermsMessage(): string
{
    // The English used when no translation can be had.
    $english = 'This API key is paused until the account that owns it accepts the Terms. The owner can do this by signing in at go2my.link.';

    // The translation function is not loaded in every script.
    if (function_exists('__'))
    {
        // Look the sentence up.
        $translated = __('api.error_key_terms');

        // A missing translation comes back as the key name itself.
        if ($translated !== 'api.error_key_terms')
        {
            // Use the translated sentence.
            return $translated;
        }
    }

    // Fall back to the English sentence.
    return $english;
}

/**
 * Verify a presented API key and return its tblAPIKeys row (with `permissions`
 * decoded to an array) on success, or null on ANY failure.
 *
 * Every rejection path returns the same generic null — the caller must not be
 * able to distinguish "unknown prefix" from "wrong secret" from "expired" from
 * timing or response shape, so a caller cannot enumerate valid prefixes. The
 * one exception is $refusalReason, which is set only after the whole key has
 * matched and every other check has passed. ('check_failed', meaning the
 * database could not be read, is set as soon as a read fails, #434.)
 *
 * On success, `lastUsedAt` is refreshed but throttled: it is only written when
 * the stored value is more than 60 seconds stale, so a burst of requests from
 * the same key does not turn every request into a write.
 *
 * @param  string $presented  The raw key string as presented by the client
 *                             (already extracted from its header — see
 *                             g2ml_apiExtractBearerToken()).
 * @param  string|null $refusalReason  Set when the key is otherwise good but
 *                             paused: 'email_unconfirmed' until its owner
 *                             confirms their e-mail address (#350, D-063),
 *                             'password_reset' until its owner sets a new
 *                             password (#344, D-060), 'terms_pending' until
 *                             its owner accepts the Terms (#365, D-095),
 *                             'test_copy' when the owner may not use this test
 *                             copy (#357). Also 'check_failed' when the key
 *                             could not be checked because the database could
 *                             not be read (#434); otherwise null.
 * @param  int|null $refusedKeyUID  Set with $refusalReason to the paused key's
 *                             number (never the key), for the request log (#351).
 * @return array|null          The key row (permissions decoded to an array),
 *                             or null if the key is invalid or paused.
 */
function g2ml_apiVerifyKey(string $presented, ?string &$refusalReason = null, ?int &$refusedKeyUID = null): ?array
{
    // Forget any reason left over from an earlier call with the same variable.
    $refusalReason = null;
    // And any key number left over.
    $refusedKeyUID = null;

    // Remove surrounding spaces before checking the shape.
    $presented = trim($presented);

    // Refuse an empty or oversized value without touching the database.
    if ($presented === '' || strlen($presented) > 128)
    {
        return null;
    }

    // Every real key starts with g2ml_.
    if (!str_starts_with($presented, 'g2ml_'))
    {
        return null;
    }

    // ------------------------------------------------------------------------
    // 🐛 Fixed-length prefix extraction (bug fix, was delimiter-search)
    // ------------------------------------------------------------------------
    // The prefix must be extracted as EXACTLY the next G2ML_API_KEY_PREFIX_LENGTH
    // characters after "g2ml_" — NOT by searching for the first '_' as a
    // prefix/secret delimiter. The base64url alphabet used for the prefix
    // itself includes '_' (from the '/' -> '_' substitution in
    // _g2ml_apiBase64UrlToken()), so roughly 1 in 9 freshly generated keys
    // have an underscore SOMEWHERE WITHIN their own prefix. A delimiter search
    // would find that internal underscore first, truncate the extracted
    // prefix, miss the tblAPIKeys row on lookup, and reject an entirely
    // valid, non-expired, non-revoked key — a real, previously-undetected
    // defect (see tests/unit/api_auth_test.php for the regression case).
    // ------------------------------------------------------------------------
    $afterPrefix = substr($presented, 5);

    // Too short to hold a prefix and a secret.
    if (strlen($afterPrefix) <= G2ML_API_KEY_PREFIX_LENGTH)
    {
        return null;
    }

    // Read the prefix and the character after it.
    $prefix    = substr($afterPrefix, 0, G2ML_API_KEY_PREFIX_LENGTH);
    $delimiter = substr($afterPrefix, G2ML_API_KEY_PREFIX_LENGTH, 1);

    // A single underscore must separate the prefix from the secret.
    if ($delimiter !== '_')
    {
        return null;
    }

    // The prefix may use only the key alphabet.
    if (preg_match('/^[A-Za-z0-9_-]{' . G2ML_API_KEY_PREFIX_LENGTH . '}$/', $prefix) !== 1)
    {
        return null;
    }

    // Find the key row by its prefix (the prefix is unique).
    $row = dbSelectOne(
        'SELECT apiKeyUID, userUID, orgHandle, apiKey, apiKeyPrefix, keyName, permissions, '
        . 'rateLimitOverride, lastUsedAt, expiresAt, isActive, createdAt, updatedAt, '
        // Only the database knows every spelling it treats as the same (#453).
        . "(orgHandle = '[default]') AS isSharedOrg "
        . 'FROM tblAPIKeys WHERE apiKeyPrefix = ?',
        's',
        [$prefix]
    );

    // Hash the presented key so it can be compared with the stored hash.
    $presentedHash = hash('sha256', $presented);

    // The database could not be asked, so the key is neither good nor bad (#434).
    if ($row === false)
    {
        $refusalReason = 'check_failed'; // The API answers 503, not 401.

        // Refuse, without having judged the key.
        return null;
    }

    if ($row === null)
    {
        // No matching prefix. Still perform a dummy constant-time compare so
        // the CPU cost of "unknown prefix" and "known prefix, wrong secret"
        // stays similar, denying an attacker an easy timing oracle. The
        // result is deliberately discarded — only the constant-time work
        // itself matters here, never its outcome.
        $g2mlDummyTimingCompare = hash_equals(hash('sha256', 'g2ml_no_such_prefix'), $presentedHash);

        // Throw the dummy result away.
        unset($g2mlDummyTimingCompare);

        // Refuse, as there is no such key.
        return null;
    }

    // The hash must match, compared in constant time.
    if (!hash_equals((string) $row['apiKey'], $presentedHash))
    {
        return null;
    }

    // A revoked or paused key is refused.
    if ((int) $row['isActive'] !== 1)
    {
        return null;
    }

    // No expiry stored means the key never expires.
    $expiresAtValue = null;

    // Read the stored expiry as text.
    if ($row['expiresAt'] !== null)
    {
        $expiresAtValue = (string) $row['expiresAt'];
    }

    // An expired key is refused.
    if (g2ml_apiKeyIsExpired($expiresAtValue, time()))
    {
        return null;
    }

    $ownerRow = dbSelectOne(
        // The role is the one that counts now: a key stops with the grant (#382).
        'SELECT `u`.`isActive`, `u`.`isSuspended`, `u`.`orgHandle`, ' . g2ml_effectiveRoleSQL('u') . ' AS `role`, `u`.`forcePasswordReset`, `u`.`emailVerified` FROM `tblUsers` AS `u` WHERE `u`.`userUID` = ?',
        'i',
        [(int) $row['userUID']]
    );

    // The owner could not be read (#434).
    if ($ownerRow === false)
    {
        $refusalReason = 'check_failed'; // The API answers 503, not 401.

        // Refuse, without having judged the key.
        return null;
    }

    // The key's owner cannot be found, so refuse.
    if ($ownerRow === null)
    {
        return null;
    }

    // An inactive or suspended owner makes the key unusable.
    if ((int) $ownerRow['isActive'] !== 1 || (int) $ownerRow['isSuspended'] !== 0)
    {
        return null;
    }

    // A key works only while its owner is an administrator of the key's
    // organisation (#328, D-033). Removing or demoting a member, or a member
    // moving to another organisation, leaves the key row in place, so without
    // this the person could go on reading and changing the organisation's
    // links.
    if (!g2ml_apiOwnerMayHoldKey($ownerRow, (string) $row['orgHandle']))
    {
        return null;
    }

    // Read the organisation the key belongs to.
    $orgRow = dbSelectOne(
        'SELECT isActive FROM tblOrganisations WHERE orgHandle = ?',
        's',
        [(string) $row['orgHandle']]
    );

    // The organisation could not be read (#434).
    if ($orgRow === false)
    {
        $refusalReason = 'check_failed'; // The API answers 503, not 401.

        // Refuse, without having judged the key.
        return null;
    }

    // The organisation cannot be found, so refuse.
    if ($orgRow === null)
    {
        return null;
    }

    // A deactivated organisation makes the key unusable.
    if ((int) $orgRow['isActive'] !== 1)
    {
        return null;
    }

    // The key is paused until its owner confirms their e-mail address: an
    // unconfirmed account gets no access at all (#350, D-063). Nothing is
    // written, so the key works as soon as the address is confirmed.
    if ((int) $ownerRow['emailVerified'] !== 1)
    {
        // Tell the caller why this key was refused.
        $refusalReason = 'email_unconfirmed';
        // Name the key in the request log, by its number only.
        $refusedKeyUID = (int) $row['apiKeyUID'];

        // Refuse the key.
        return null;
    }

    // The key is paused while its owner must set a new password, for example
    // after the breach response (#344, D-060). This is checked last, so the
    // reason is only given for a key that would otherwise work. Nothing is
    // written, so the key works again as soon as the password is set.
    if ((int) $ownerRow['forcePasswordReset'] !== 0)
    {
        // Tell the caller why this key was refused.
        $refusalReason = 'password_reset';
        // Name the key in the request log, by its number only.
        $refusedKeyUID = (int) $row['apiKeyUID'];

        // Refuse the key.
        return null;
    }

    // The key is paused while its owner has not accepted the Terms (#365,
    // D-095): accounts moved from the old service, made before the sign-up
    // boxes, or made by the installer, until they tick both boxes at their
    // next sign-in. Nothing is written, so the key works again as soon as the
    // Terms are accepted. When the acceptance cannot be read (before migration
    // 056, or a database fault) the answer is not 'pending', so no key is
    // paused for that reason (fail-safe).
    if (function_exists('g2ml_termsAcceptanceState') && g2ml_termsAcceptanceState((int) $row['userUID']) === 'pending')
    {
        // Tell the caller why this key was refused.
        $refusalReason = 'terms_pending';
        // Name the key in the request log, by its number only.
        $refusedKeyUID = (int) $row['apiKeyUID'];

        // Refuse the key.
        return null;
    }

    // On a test copy a key works only when its owner may use that copy: a
    // global administrator, or someone named for it (#357, D-087). Checked
    // last, so the reason is only given for a key that would otherwise work.
    // Nothing changes on the live copy.
    if (!g2ml_testGateApiKeyAllowed((int) $row['userUID']))
    {
        // The check could not be made: 503, not a bad key counted by the sign-in guard (#434).
        if (g2ml_testGateApiKeyUnchecked())
        {
            $refusalReason = 'check_failed';

            // Refuse, without having judged the key.
            return null;
        }

        // Tell the caller why this key was refused.
        $refusalReason = 'test_copy';
        // Name the key in the request log, by its number only (#351).
        $refusedKeyUID = (int) $row['apiKeyUID'];

        // Refuse the key.
        return null;
    }

    // Turn the stored permissions text into a list.
    $decodedPermissions = json_decode((string) $row['permissions'], true);

    // If it is not a list, treat the key as having no permissions.
    if (!is_array($decodedPermissions))
    {
        $decodedPermissions = [];
    }

    // Give the caller the decoded list.
    $row['permissions'] = $decodedPermissions;

    // Throttled lastUsedAt refresh — only write when stale by more than 60s.
    $shouldRefresh = true;

    // A key used less than a minute ago is not stamped again.
    if ($row['lastUsedAt'] !== null)
    {
        $lastUsedTimestamp = strtotime((string) $row['lastUsedAt']);

        // Skip the refresh when the key was used less than a minute ago.
        if ($lastUsedTimestamp !== false && (time() - $lastUsedTimestamp) < 60)
        {
            $shouldRefresh = false;
        }
    }

    // Record the time of use when it is stale.
    if ($shouldRefresh)
    {
        dbUpdate(
            'UPDATE tblAPIKeys SET lastUsedAt = NOW() WHERE apiKeyUID = ?',
            'i',
            [(int) $row['apiKeyUID']]
        );
    }

    // The database ignores capitals, accents and trailing spaces in a handle,
    // and PHP does not, so the database answered this in the lookup above. Hand
    // on the shared organisation under its usual spelling, so that every later
    // check of the handle gives it the shared-organisation rules (#453): link
    // limits, the plan's statistics window and the short address.
    if ((int) $row['isSharedOrg'] === 1) // The shared organisation.
    {
        $row['orgHandle'] = '[default]'; // Its usual spelling.
    }

    unset($row['isSharedOrg']); // Only needed for the rewrite above.

    return $row;
}

// ============================================================================
// 🏷️ Scope enforcement
// ============================================================================

/**
 * Check whether a verified key row carries a given scope.
 *
 * @param  array  $keyRow  A key row as returned by g2ml_apiVerifyKey() (with
 *                          `permissions` already decoded to an array).
 * @param  string $scope   The scope to check for, e.g. 'urls:write'.
 * @return bool             True if the key carries the scope.
 */
function g2ml_apiKeyHasScope(array $keyRow, string $scope): bool
{
    if (!isset($keyRow['permissions']) || !is_array($keyRow['permissions']))
    {
        return false;
    }

    return in_array($scope, $keyRow['permissions'], true);
}

// ============================================================================
// 🔐 Scope whitelist & dashboard input validation (#40)
// ============================================================================

/**
 * The canonical, whitelisted set of API scopes a key may be granted.
 *
 * Single source of truth consulted by g2ml_apiValidateScopesInput() below
 * and by the API Key Management dashboard (#40,
 * web/Go2My.Link/_admin/public_html/pages/api-keys/index.php) when rendering
 * the scope checkboxes. A new scope should be added here first, then wired
 * into the handler under public_html/api/v1/handlers/ that actually enforces
 * it — tests/unit/api_scopes_used_test.php fails the build if a scope is
 * added here without a route or handler checking for it.
 *
 * domains:read and domains:write were removed (#208): they were offered on
 * the keys page and accepted into a key's stored permissions, but no route
 * or handler checked for either one, so ticking them did nothing. Add them
 * back together with the domain endpoints themselves (the #91 follow-up),
 * not before.
 *
 * @return array<int, string>
 */
function g2ml_apiValidScopesList(): array
{
    return [
        'urls:read',
        'urls:write',
        'urls:delete',
        'analytics:read',
        'org:read',
        'account:read',
        'qr:link',
        'urls:erase', // Erase a link for good (#447). urls:delete does not include it.
    ];
}

/**
 * Filter caller-supplied scope strings down to the whitelist in
 * g2ml_apiValidScopesList(), dropping anything unrecognised and
 * de-duplicating. Pure and DB-free, so it is directly unit-testable.
 *
 * Used by the API Key Management dashboard (#40) to sanitise the "create
 * key" form's scope checkboxes before calling g2ml_apiGenerateKey() — a
 * forged or stray POST value (e.g. an attacker adding an unlisted scope
 * name to the request body) must never be able to grant a key a permission
 * outside the documented set.
 *
 * @param  array $requestedScopes  Raw scope strings from user input (any
 *                                  non-string entries are silently skipped).
 * @return array                   Valid scopes only, de-duplicated, reindexed from 0.
 */
function g2ml_apiValidateScopesInput(array $requestedScopes): array
{
    $allowedScopes = g2ml_apiValidScopesList();
    $validScopes   = [];

    // Go through every requested scope.
    foreach ($requestedScopes as $requestedScope)
    {
        if (!is_string($requestedScope))
        {
            continue;
        }

        // Keep a scope once, and only when it is in the allowed set.
        if (in_array($requestedScope, $allowedScopes, true) && !in_array($requestedScope, $validScopes, true))
        {
            $validScopes[] = $requestedScope;
        }
    }

    return $validScopes;
}

// ============================================================================
// 🗑️ Revocation & listing (org-scoped — never cross-org)
// ============================================================================

/**
 * Withdraw an API key, if it belongs to the organisation and has not been
 * withdrawn already, noting when and by whom (#438). A second withdrawal
 * changes nothing, so the first date stands.
 *
 * The orgHandle is part of the WHERE clause, so a caller can never withdraw
 * another organisation's key, even by guessing its number.
 *
 * Withdrawing must always work: if the dated statement fails, for example
 * before migration 066 has added its columns, the key is switched off without
 * the date.
 *
 * @param  int      $apiKeyUID        The key.
 * @param  string   $orgHandle        Its organisation.
 * @param  int|null $revokedByUserUID Who withdrew it; null when not known.
 * @return bool                       True when this call withdrew it.
 */
function g2ml_apiRevokeKey(int $apiKeyUID, string $orgHandle, ?int $revokedByUserUID = null): bool
{
    // Switched off, with when and who.
    $affectedRows = dbUpdate(
        'UPDATE `tblAPIKeys` SET `isActive` = 0, `revokedAt` = NOW(), `revokedByUserUID` = ? WHERE `apiKeyUID` = ? AND `orgHandle` = ? AND `isActive` = 1',
        'iis',
        [$revokedByUserUID, $apiKeyUID, $orgHandle]
    );

    // The statement failed, so switch it off without the date.
    if ($affectedRows === false) // Columns missing, or another fault.
    {
        $affectedRows = dbUpdate(
            'UPDATE `tblAPIKeys` SET `isActive` = 0 WHERE `apiKeyUID` = ? AND `orgHandle` = ? AND `isActive` = 1',
            'is',
            [$apiKeyUID, $orgHandle]
        );
    }

    // The query failed, so report that no key was revoked.
    if ($affectedRows === false)
    {
        return false;
    }

    return $affectedRows > 0;
}

/**
 * List API keys for an organisation — metadata ONLY, never the hash or any
 * value from which the plaintext key could be reconstructed.
 *
 * @param  string $orgHandle  The organisation to list keys for.
 * @return array               Rows with `permissions` decoded to an array;
 *                             `apiKey` (the hash) is never selected.
 *                             `ownerBelongs` is 0 when the owner has left the
 *                             organisation, and `ownerIsAdmin` is 0 when the
 *                             owner is not an administrator (#328); both are 1
 *                             for a global administrator. g2ml_apiVerifyKey()
 *                             refuses a key if either is 0. It also refuses a
 *                             key while `ownerPasswordPending` is 1: the owner
 *                             must set a new password first (#344), and while
 *                             `ownerEmailPending` is 1: the owner must confirm
 *                             their e-mail address first (#350), and while
 *                             `ownerTermsPending` is 1: the owner must accept
 *                             the Terms first (#365, D-095).
 */
function g2ml_apiListKeys(string $orgHandle): array
{
    $rows = dbSelect(
        'SELECT `k`.`apiKeyUID`, `k`.`userUID`, `k`.`orgHandle`, `k`.`apiKeyPrefix`, `k`.`keyName`, `k`.`permissions`, '
        . '`k`.`rateLimitOverride`, `k`.`lastUsedAt`, `k`.`expiresAt`, `k`.`isActive`, `k`.`createdAt`, `k`.`updatedAt`, '
        . 'EXISTS (SELECT 1 FROM `tblUsers` AS `u` WHERE `u`.`userUID` = `k`.`userUID` '
        . 'AND (`u`.`orgHandle` = `k`.`orgHandle` OR ' . g2ml_effectiveRoleSQL('u') . ' = \'GlobalAdmin\')) AS `ownerBelongs`, ' // The role that counts now (#382).
        . 'EXISTS (SELECT 1 FROM `tblUsers` AS `a` WHERE `a`.`userUID` = `k`.`userUID` '
        . 'AND ' . g2ml_effectiveRoleSQL('a') . ' IN (\'Admin\', \'GlobalAdmin\')) AS `ownerIsAdmin`, ' // The same (#382).
        // 1 while the owner must set a new password, so the key is paused (#344).
        . 'EXISTS (SELECT 1 FROM `tblUsers` AS `p` WHERE `p`.`userUID` = `k`.`userUID` '
        . 'AND `p`.`forcePasswordReset` <> 0) AS `ownerPasswordPending`, '
        // 1 while the owner's address is not confirmed, so the key is paused (#350).
        . 'EXISTS (SELECT 1 FROM `tblUsers` AS `c` WHERE `c`.`userUID` = `k`.`userUID` '
        . 'AND `c`.`emailVerified` <> 1) AS `ownerEmailPending` '
        . 'FROM `tblAPIKeys` AS `k` WHERE `k`.`orgHandle` = ? ORDER BY `k`.`createdAt` DESC',
        's',
        [$orgHandle]
    );

    // The query failed, so there are no keys to show.
    if ($rows === false)
    {
        return [];
    }

    // Each owner's acceptance of the Terms, asked once per owner (#365).
    $ownerTermsStates = [];

    // Decode the permissions of every key row.
    foreach ($rows as $index => $row)
    {
        $decodedPermissions = json_decode((string) $row['permissions'], true);

        // If it is not a list, treat the key as having no permissions.
        if (!is_array($decodedPermissions))
        {
            $decodedPermissions = [];
        }

        // Give the caller the decoded list.
        $rows[$index]['permissions'] = $decodedPermissions;

        // 1 while the owner has not accepted the Terms, so the key is paused
        // (#365, D-095). Read through terms.php rather than in the statement
        // above, so the list still works on a database without migration 056.
        $rows[$index]['ownerTermsPending'] = 0;

        // Asked once per owner, however many keys they hold.
        if (function_exists('g2ml_termsAcceptanceState'))
        {
            // This owner's number.
            $ownerUID = (int) $row['userUID'];

            // Not asked yet on this call.
            if (!isset($ownerTermsStates[$ownerUID]))
            {
                // 'accepted', 'pending' or 'unknown'.
                $ownerTermsStates[$ownerUID] = g2ml_termsAcceptanceState($ownerUID);
            }

            // Paused only when the answer is certain.
            if ($ownerTermsStates[$ownerUID] === 'pending')
            {
                // Paused.
                $rows[$index]['ownerTermsPending'] = 1;
            }
        }
    }

    return $rows;
}
