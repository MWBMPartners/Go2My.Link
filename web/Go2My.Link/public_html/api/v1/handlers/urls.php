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
 * 🔗 Go2My.Link — API v1 Handlers: /api/v1/urls CRUD + list (#39)
 * ============================================================================
 *
 * Implements:
 *   - POST   /api/v1/urls          g2ml_apiHandleUrlsCreate()  scope urls:write
 *   - GET    /api/v1/urls          g2ml_apiHandleUrlsList()    scope urls:read
 *   - GET    /api/v1/urls/{code}   g2ml_apiHandleUrlsGet()     scope urls:read
 *   - PUT    /api/v1/urls/{code}   g2ml_apiHandleUrlsUpdate()  scope urls:write
 *   - DELETE /api/v1/urls/{code}   g2ml_apiHandleUrlsDelete()  scope urls:delete
 *
 * (POST /api/v1/urls/bulk lives in urls_bulk.php — a distinct concern with
 * its own per-row partial-failure contract.)
 *
 * ----------------------------------------------------------------------------
 * BOLA / org-scoping (the #1 API risk — OWASP API1:2023 Broken Object Level
 * Authorization)
 * ----------------------------------------------------------------------------
 * EVERY query in this file is scoped by `orgHandle = ?` bound from the
 * VERIFIED key row (`$keyRow['orgHandle']`) — never from client input. A
 * short code that exists but belongs to a DIFFERENT org is indistinguishable
 * from a short code that does not exist at all: both paths throw the exact
 * same generic 404 (g2ml_apiHandleUrlsGet()/Update()/Delete()), so a caller
 * can never use response-shape/status differences to enumerate another
 * tenant's codes.
 *
 * The {code} route parameter is re-validated here (see
 * _g2ml_apiUrlsRequireRouteCode()) against the short-code charset even though
 * the front controller's g2ml_apiMatchParamRoute() already validated it —
 * defence in depth, and this handler must never trust an unvalidated value
 * even if it is ever invoked from a different call site in the future.
 *
 * @package    Go2My.Link
 * @subpackage API
 * @version    1.0.0
 * @since      v1.1.0 — Phase 7 (#39)
 *
 * 📖 References:
 *     - web/Go2My.Link/_functions/shorturl_create.php — createShortURL(), g2ml_attachTagsToShortURL(), g2ml_slugifyTag()
 *     - web/_sql/schema/020_shorturls_categories_tags.sql — tblShortURLs column names
 *     - web/Go2My.Link/_functions/shorturl_create.php — g2ml_validateLinkDestination() (#205)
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
$g2mlGuardScriptPath = ''; // Not reported: treat it as empty so the guard does nothing (it must stay the first code line, the test-site gate test looks for it).
if (isset($_SERVER['SCRIPT_FILENAME'])) // The web server told us which script is running.
{
    $g2mlGuardScriptPath = (string) $_SERVER['SCRIPT_FILENAME']; // Use the reported path, always as a string for the comparison below.
}
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__))
{
    header('Location: https://go2my.link');
    exit;
}
unset($g2mlGuardScriptPath);

// g2ml_serverLog(): the server's log, with e-mail addresses masked (#347).
require_once dirname(__DIR__, 5) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'log_redaction.php'; // Loaded here too.
// g2ml_linkNotErasedSQL(): every route treats an erased link as not there (#447).
require_once dirname(__DIR__, 5) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'link_erasure.php'; // The erased-link condition.

/**
 * What a create says when the database connection was lost while the link was
 * being saved (#440). Sent with the error name create_outcome_unknown, by both
 * create routes.
 */
const G2ML_API_OUTCOME_UNKNOWN_MESSAGE = 'The database connection was lost while this link was being saved, so it may or may not have been made. List your links before sending it again.'; // Never "try again".

// ============================================================================
// 🔧 Internal helpers (shared by every handler in this file)
// ============================================================================

/**
 * The extra condition that limits a shared-organisation key to its owner's
 * own links (#453).
 *
 * Everybody without an organisation sits in the shared "[default]" one, so
 * filtering by organisation alone would let such a key read and change other
 * people's links. The statistics routes apply the same limit (#165). A key of
 * any other organisation sees all of that organisation's links.
 *
 * @param  array  $keyRow  The API key's row.
 * @param  string $column  The owner column as the query names it.
 * @return array{0: string, 1: string, 2: array<int, int>}  SQL to add, its bind types, its values.
 */
function g2ml_apiUrlsOwnerLimit(array $keyRow, string $column = 'createdByUserUID'): array
{
    if (!g2ml_orgHandlesMatch((string) $keyRow['orgHandle'], '[default]')) // A real organisation's key (capitals ignored, as the database does).
    {
        return ['', '', []]; // Nothing to add.
    }

    $userUID = 0; // Owns no links, so nothing is shown if the key names no owner.

    if (isset($keyRow['userUID'])) // The key row names its owning user.
    {
        $userUID = (int) $keyRow['userUID']; // Use that user.
    }

    return [' AND ' . $column . ' = ?', 'i', [$userUID]]; // Only that user's links.
}

/**
 * Extract and RE-validate the {code} route parameter for a urls/{code} route.
 *
 * @param  array $context  The handler context passed by the front controller.
 * @return string           The validated short code.
 *
 * @throws RuntimeException  If no route code is present, or it fails
 *                            re-validation — should never happen in normal
 *                            operation (the front controller only invokes a
 *                            urls/{code} handler when g2ml_apiMatchParamRoute()
 *                            already matched one), so this maps to the
 *                            front controller's generic 500 path rather than
 *                            a client-facing G2mlApiHandlerException.
 */
function _g2ml_apiUrlsRequireRouteCode(array $context): string
{
    if (!isset($context['routeParams']) || !is_array($context['routeParams']) || !isset($context['routeParams']['code']))
    {
        throw new RuntimeException('Route code parameter missing.');
    }

    // Read the code from the route parameters as text.
    $code = (string) $context['routeParams']['code'];

    // Only letters, digits, underscore and hyphen, 1 to 50 long, are a valid code; anything else is a server fault (the route was already checked).
    if (preg_match('/^[A-Za-z0-9_-]{1,50}$/', $code) !== 1)
    {
        throw new RuntimeException('Route code parameter failed re-validation.');
    }

    return $code;
}

/**
 * Read the JSON request body out of the handler context, defaulting to an
 * empty array when absent (the front controller only populates 'body' for
 * POST/PUT, and an empty request body decodes to []).
 *
 * @param  array $context
 * @return array
 */
function _g2ml_apiUrlsRequestBody(array $context): array
{
    if (isset($context['body']) && is_array($context['body']))
    {
        return $context['body'];
    }

    return [];
}

/**
 * Replace each row's all-time click counter with the clicks inside the plan's
 * statistics window, when the plan has one (#259). Every row that leaves this
 * file with a click_count must pass through here.
 *
 * @param  array<int, array> $rows    Rows carrying urlUID and clickCount, already
 *                                    limited to the key's organisation.
 * @param  array             $keyRow  The verified API key row.
 * @return array<int, array>          The rows, each also carrying clickCountSince
 *                                    (null when the count is the all-time one).
 */
function _g2ml_apiUrlsApplyStatisticsWindow(array $rows, array $keyRow): array
{
    if (isset($keyRow['userUID'])) // The key row names its owning user.
    {
        $keyRowUserUID = $keyRow['userUID']; // Use that user.
    }
    else // The key row does not name one.
    {
        $keyRowUserUID = 0; // Fall back to 0.
    }

    // Look up how many days of statistics this key's plan allows.
    $failedReads = dbFailedReadCount();
    $windowDays  = g2ml_analyticsWindowDays((string) $keyRow['orgHandle'], (int) $keyRowUserUID);

    if (dbFailedReadCount() !== $failedReads) // The plan could not be read (#434).
    {
        throw g2ml_apiUnreadableError();
    }

    // Work out where the window starts; no counts yet.
    $since      = g2ml_analyticsEarliestAllowed($windowDays, time());
    $counts     = [];

    // A plan with a window: count the clicks inside it for all these links at once.
    if ($since !== null)
    {
        $unreadableBefore = g2ml_analyticsUnreadableCount(); // Before counting.
        $counts           = g2ml_analyticsLinkClicksSince(array_map('intval', array_column($rows, 'urlUID')), $since);

        // No counts, or counts without the daily totals: never pass them on (#434).
        if ($counts === null || g2ml_analyticsUnreadableCount() !== $unreadableBefore)
        {
            throw g2ml_apiUnreadableError();
        }
    }

    // Record the window start on every row and swap in the windowed count where there is one.
    foreach (array_keys($rows) as $index)
    {
        $rows[$index]['clickCountSince'] = $since;

        if ($since !== null)
        {
            $countKey = (int) $rows[$index]['urlUID']; // The link's id, used to look up its windowed count.

            if (isset($counts[$countKey])) // The window has a count for this link.
            {
                $rows[$index]['clickCount'] = $counts[$countKey]; // Use it.
            }
            else // No count (or a null one) for this link.
            {
                $rows[$index]['clickCount'] = 0; // No clicks inside the window.
            }
        }
    }

    return $rows;
}

/**
 * The short address a link was made with (#358), or null when none can be
 * stated truthfully. Pure.
 *
 * A link on the shared codes opens on g2my.link (or on the default
 * organisation's own default domain, which is what its create reply used). Any
 * other link opens only on its organisation's verified default short domain;
 * when that has since been removed there is no address to give.
 *
 * @param  string $shortCode  The link's code.
 * @param  bool   $isShared   True when the link uses the shared g2my.link codes.
 * @param  string $orgHandle  The link's organisation.
 * @param  string $orgDomain  What getDefaultShortDomain() answers for it now.
 * @return string|null
 */
function g2ml_apiShortAddress(string $shortCode, bool $isShared, string $orgHandle, string $orgDomain): ?string
{
    if ($isShared) // One of the shared codes.
    {
        if (g2ml_orgHandlesMatch($orgHandle, '[default]')) // Nobody's own organisation (capitals ignored).
        {
            return 'https://' . $orgDomain . '/' . $shortCode; // As the create reply said.
        }

        return 'https://g2my.link/' . $shortCode; // A member without an own domain at the time.
    }

    if (strtolower($orgDomain) === 'g2my.link') // Its own domain is gone, and g2my.link would not open it.
    {
        return null; // Say nothing rather than a dead address.
    }

    return 'https://' . $orgDomain . '/' . $shortCode; // The organisation's own domain.
}

/**
 * The organisation's default short domain, or 503 when it cannot be read
 * (#434). getDefaultShortDomain() answers g2my.link in that case, which would
 * give a caller a wrong address, or none.
 *
 * @param  string $orgHandle
 * @return string
 *
 * @throws G2mlApiHandlerException  503.
 */
function _g2ml_apiUrlsOrgDomain(string $orgHandle): string
{
    $failedReads = dbFailedReadCount(); // Before asking.
    $orgDomain   = getDefaultShortDomain($orgHandle); // The domain, or the fallback.

    if (dbFailedReadCount() !== $failedReads) // The read failed.
    {
        throw g2ml_apiUnreadableError();
    }

    return $orgDomain;
}

/**
 * Format a tblShortURLs row into the /api/v1 urls response shape.
 *
 * @param  array $row  A row carrying at least the columns selected by
 *                       g2ml_apiHandleUrlsGet()/Update()/List().
 * @param  string $orgHandle  The key's organisation.
 * @param  string $orgDomain  Its default short domain now.
 * @return array
 */
function _g2ml_apiUrlsFormatRow(array $row, string $orgHandle, string $orgDomain): array
{
    $formatted = [
        'short_code'      => $row['shortCode'],
        'destination_url' => $row['destinationURL'],
        'title'           => $row['title'],
        'is_active'       => ((int) $row['isActive'] === 1),
        'click_count'     => (int) $row['clickCount'],
        'click_count_since' => $row['clickCountSince'],
        'created_at'      => $row['createdAt'],
        'updated_at'      => $row['updatedAt'],
        // The short address and the QR code's id, so that CueRCode can prove a link is its own (#358).
        'short_url'             => g2ml_apiShortAddress((string) $row['shortCode'], $row['sharedShortCode'] !== null, $orgHandle, $orgDomain),
        'qr_code_external_uuid' => $row['qrCodeExternalUUID'], // Null for a link with no QR code.
    ];

    // Add the start date only when the row carries that column (single reads and updates select it, the list does not).
    if (array_key_exists('startDate', $row))
    {
        $formatted['start_date'] = $row['startDate'];
    }

    // Add the end date only when the row carries that column (single reads and updates select it, the list does not).
    if (array_key_exists('endDate', $row))
    {
        $formatted['end_date'] = $row['endDate'];
    }

    // Whether staff have switched the link off: yes or no, never why (#441).
    if (array_key_exists('staffDisabledAt', $row)) // The read selected it.
    {
        $formatted['blocked_by_staff'] = ($row['staffDisabledAt'] !== null); // Blocked while a time is set.
    }

    return $formatted;
}

/**
 * Validate an optional 'title' field from a request body.
 *
 * @param  array $body
 * @return string|null      The trimmed title, or null when absent/empty.
 *
 * @throws G2mlApiHandlerException  422 when present but not a string, or over
 *                                   the tblShortURLs.title VARCHAR(255) width.
 */
function _g2ml_apiUrlsValidateTitle(array $body): ?string
{
    if (!isset($body['title']))
    {
        return null;
    }

    // A title that is not text is refused with 422.
    if (!is_string($body['title']))
    {
        throw new G2mlApiHandlerException(422, 'title must be a string.', 'title');
    }

    // Remove leading and trailing blank characters from the title.
    $title = trim($body['title']);

    // The title column holds 255 characters, so refuse anything longer with 422.
    if (mb_strlen($title, 'UTF-8') > 255)
    {
        throw new G2mlApiHandlerException(422, 'title must be 255 characters or fewer.', 'title');
    }

    // A title that is empty after trimming counts as no title.
    if ($title === '')
    {
        return null;
    }

    return $title;
}

/**
 * Validate an optional 'tags' field from a request body (string or array).
 *
 * @param  array $body
 * @return string|array|null
 *
 * @throws G2mlApiHandlerException  422 when present but neither a string nor an array.
 */
function _g2ml_apiUrlsValidateTags(array $body): string|array|null
{
    if (!isset($body['tags']))
    {
        return null;
    }

    // Tags must be text or a list; anything else is refused with 422.
    if (!is_string($body['tags']) && !is_array($body['tags']))
    {
        throw new G2mlApiHandlerException(422, 'tags must be a string or an array of strings.', 'tags');
    }

    return $body['tags'];
}

/**
 * Read one of a link's two dates from a request: text for a date, or null for
 * none (#441).
 *
 * @param  mixed  $value      What was sent.
 * @param  string $fieldName  "start_date" or "end_date".
 * @return string|null        "YYYY-MM-DD HH:MM:SS" (UTC), or null to have no date.
 *
 * @throws G2mlApiHandlerException  422 when it is not a usable date.
 */
function _g2ml_apiUrlsLinkDate(mixed $value, string $fieldName): ?string // One date.
{
    if ($value === null) // No date.
    {
        return null; // None.
    }

    $date = null; // Until it is read.

    if (is_string($value)) // Text is the only other thing allowed.
    {
        $date = g2ml_apiParseDateTime($value, $fieldName, $fieldName === 'end_date'); // An end date alone means the end of that day.
    }

    if ($date === null) // Not text, or empty text.
    {
        throw new G2mlApiHandlerException(422, $fieldName . ' must be a date (YYYY-MM-DD) or datetime (YYYY-MM-DD HH:MM:SS), or null for none.', $fieldName); // Name the field.
    }

    if (substr($date, 0, 1) === '0') // Before the year 1000, which the database does not promise to keep.
    {
        throw new G2mlApiHandlerException(422, $fieldName . ' must be in the year 1000 or later.', $fieldName); // Name the field.
    }

    return $date; // As it will be stored.
}

/**
 * Refuse a link whose end is not after its start (#441).
 *
 * @param  string|null $start  "YYYY-MM-DD HH:MM:SS", or null.
 * @param  string|null $end    "YYYY-MM-DD HH:MM:SS", or null.
 * @return void
 *
 * @throws G2mlApiHandlerException  422.
 */
function _g2ml_apiUrlsRequireDateOrder(?string $start, ?string $end): void // Start first.
{
    if ($start !== null && $end !== null && $end <= $start) // Written the same way, so text order is time order.
    {
        throw new G2mlApiHandlerException(422, 'end_date must be after start_date.', 'end_date'); // Name the field.
    }
}

/**
 * The stable name of a failed create or destination check (#360). Pure.
 *
 * @param  array $result  What createShortURL() or g2ml_validateLinkDestination() answered.
 * @return string
 */
function g2ml_apiCreateErrorCode(array $result): string
{
    if (isset($result['apiCode'])) // The custom code was refused.
    {
        return (string) $result['apiCode']; // createShortURL() named it.
    }

    $names = [
        'invalid_url'            => 'destination_invalid',    // Not a usable web address.
        'own_domain'             => 'destination_own_domain', // It points at this service.
        'blocked_destination'    => 'destination_blocked',    // Not a public address.
        'code_generation_failed' => 'code_generation_failed', // No short code could be made.
    ];

    $reason = ''; // None given.

    if (isset($result['errorCode'])) // The check gave a reason.
    {
        $reason = (string) $result['errorCode']; // Its reason.
    }

    if (isset($names[$reason])) // A reason with a name.
    {
        return $names[$reason]; // That name.
    }

    return 'create_failed'; // Anything else.
}

/**
 * What to throw when an UPDATE of a link failed (#451).
 *
 * The database's own trouble (a lock, a full disk, a lost connection) is "try
 * again". A value it refused (empty, out of range, cut short, wrong kind, too
 * long) would fail every time, so it stays a 500. The same numbers as
 * createShortURL() uses.
 *
 * @param  string $what  The words for the server log, for a refused value.
 * @return RuntimeException
 */
function _g2ml_apiUrlsWriteFault(string $what): RuntimeException // Chooses 503 or 500.
{
    if (in_array(dbLastErrno(), [1048, 1264, 1265, 1292, 1366, 1406], true)) // A refused value.
    {
        return new RuntimeException($what); // The front controller answers 500.
    }

    return new G2mlApiHandlerException(503, 'The change could not be saved just now. Please try again shortly.', null, 'service_unavailable'); // Never says why.
}

// ============================================================================
// 🔗 CueRCode dynamic-QR field validators (#145)
// ============================================================================

/**
 * Validate the REQUIRED 'qr_external_id' field of a CueRCode QR-link create.
 *
 * @param  array $body
 * @return int                       A positive integer.
 *
 * @throws G2mlApiHandlerException  422 when absent, non-numeric, or not positive.
 */
function _g2ml_apiUrlsValidateQrExternalId(array $body): int
{
    if (!isset($body['qr_external_id']))
    {
        throw new G2mlApiHandlerException(422, 'qr_external_id is required when linking a CueRCode QR code.', 'qr_external_id');
    }

    // The value as sent, which may be a number or text.
    $rawValue = $body['qr_external_id'];

    // A real integer, or a string made only of digits, is acceptable.
    $isPlainInteger        = is_int($rawValue);
    $isNumericStringLooking = (is_string($rawValue) && preg_match('/^[0-9]+$/', $rawValue) === 1);

    // Anything else is refused with 422.
    if (!$isPlainInteger && !$isNumericStringLooking)
    {
        throw new G2mlApiHandlerException(422, 'qr_external_id must be a positive integer.', 'qr_external_id');
    }

    // Turn it into a whole number.
    $qrExternalId = (int) $rawValue;

    // Zero is not a valid id, so refuse it with 422.
    if ($qrExternalId <= 0)
    {
        throw new G2mlApiHandlerException(422, 'qr_external_id must be a positive integer.', 'qr_external_id');
    }

    return $qrExternalId;
}

/**
 * Validate the REQUIRED 'qr_external_uuid' field of a CueRCode QR-link create.
 *
 * Enforces the canonical 36-character UUID shape (8-4-4-4-12 hyphenated hex)
 * to match the tblShortURLs.qrCodeExternalUUID CHAR(36) column — this is the
 * boundary that sees untrusted client input, so the format check lives here
 * rather than in createShortURL().
 *
 * @param  array $body
 * @return string                    The validated, trimmed UUID string.
 *
 * @throws G2mlApiHandlerException  422 when absent, not a string, or malformed.
 */
function _g2ml_apiUrlsValidateQrExternalUuid(array $body): string
{
    if (!isset($body['qr_external_uuid']) || !is_string($body['qr_external_uuid']))
    {
        throw new G2mlApiHandlerException(422, 'qr_external_uuid is required and must be a string.', 'qr_external_uuid');
    }

    // Remove leading and trailing blank characters from the UUID.
    $qrExternalUuid = trim($body['qr_external_uuid']);

    // The UUID must have the 8-4-4-4-12 hexadecimal shape; otherwise refuse with 422.
    if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $qrExternalUuid) !== 1)
    {
        throw new G2mlApiHandlerException(422, 'qr_external_uuid must be a well-formed 36-character UUID.', 'qr_external_uuid');
    }

    return $qrExternalUuid;
}

// ============================================================================
// 🚦 The limit on links one key makes (D-174)
// ============================================================================

/**
 * The refusal for a key that has no room left this hour.
 *
 * @param  int $wait  Seconds until there is room.
 * @return G2mlApiHandlerException  429 with Retry-After.
 */
function _g2ml_apiUrlsCreateLimitFull(int $wait): G2mlApiHandlerException // Built here, thrown by the caller.
{
    $message = 'This API key has made as many links as it may in an hour. Nothing was made by this call.' . g2ml_testCopyLiveNote('api.link_creates_per_hour'); // Why.

    return new G2mlApiHandlerException(429, $message, null, 'create_limit_hourly', [], $wait); // With Retry-After.
}

/**
 * Refuse a key that is already over its limit, before any destination is looked
 * up and without waiting for the lock. The check that counts is still the one
 * made while the lock is held.
 *
 * @param  array $keyRow  The verified API key row.
 * @param  int   $wanted  How many links the call asks to make.
 * @return void
 *
 * @throws G2mlApiHandlerException  429 when over the limit, 503 when it cannot be checked.
 */
function _g2ml_apiUrlsRefuseWhenFull(array $keyRow, int $wanted): void // Returns when there may be room.
{
    $wait = g2ml_apiCreateLimitWait((int) $keyRow['apiKeyUID'], $wanted); // A read, with no lock.

    if ($wait === null) // It could not be checked.
    {
        throw g2ml_apiUnreadableError(); // "Try again".
    }

    if ($wait > 0) // No room.
    {
        throw _g2ml_apiUrlsCreateLimitFull($wait); // Nothing more to do.
    }
}

/**
 * Hold the key's place under the hourly limit, or refuse before anything is
 * made. Used by both create routes, which must call
 * g2ml_apiCreateLimitClose() with the answer once the links are made.
 *
 * @param  array $keyRow  The verified API key row.
 * @param  int   $wanted  How many links the call asks to make.
 * @return array{state: string, wait: int, locked: int}  The open gate.
 *
 * @throws G2mlApiHandlerException  429 when over the limit, 503 when another
 *                                  call with this key is still making links, or
 *                                  the limit cannot be checked.
 */
function _g2ml_apiUrlsOpenCreateRoom(array $keyRow, int $wanted): array // Returns only when there is room.
{
    $gate = g2ml_apiCreateLimitOpen((int) $keyRow['apiKeyUID'], $wanted); // Takes the key's turn.

    if ($gate['state'] === 'unreadable') // It could not be checked.
    {
        throw g2ml_apiUnreadableError(); // "Try again": never let through unchecked.
    }

    if ($gate['state'] === 'busy') // Another call with this key is still running.
    {
        throw new G2mlApiHandlerException(503, 'Another call with this API key is still making links. Nothing was made by this call. Please try again shortly.', null, 'create_limit_busy', [], G2ML_API_CREATE_LOCK_WAIT_SECONDS); // Retry-After: as long as this call waited.
    }

    if ($gate['state'] === 'full') // No room.
    {
        throw _g2ml_apiUrlsCreateLimitFull($gate['wait']); // With Retry-After.
    }

    return $gate; // Held: close it after making the links.
}

// ============================================================================
// ✨ POST /api/v1/urls — create (scope urls:write)
// ============================================================================

/**
 * Handle POST /api/v1/urls.
 *
 * Reuses createShortURL() end to end (alias/TOCTOU handling, SSRF/scheme
 * guards, tag attach) — this handler only validates the request shape and
 * binds the verified key's own org/user/key identity into the create, NEVER
 * a client-supplied orgHandle/userUID.
 *
 * CueRCode dynamic-QR create (#145): the presence of EITHER 'qr_external_id'
 * or 'qr_external_uuid' in the body opts this request into the QR-link path,
 * gated — BEFORE any field-level validation runs — on the master kill-switch
 * (cuercode.integration_enabled) and the calling key's own 'qr:link' scope
 * (the front controller has already enforced the base 'urls:write' scope for
 * this route; 'qr:link' is an ADDITIONAL scope this handler enforces itself).
 * A normal (non-QR) create is entirely unaffected: createdVia stays 'api' and
 * the response shape stays {short_code, short_url, destination_url}.
 *
 * @param  array $keyRow   The verified API key row.
 * @param  array $context  Request context; 'body' carries the decoded JSON.
 * @return array            Non-QR: {short_code, short_url, destination_url}.
 *                           QR-link (#145): {short_code, short_url, qr_code_external_uuid}.
 *
 * @throws G2mlApiHandlerException  403 (QR kill-switch off / missing qr:link scope),
 *                                   409 (alias OR qr_external_uuid collision),
 *                                   429 (the hourly limit on links, D-174),
 *                                   422 on validation failure, 503 when the
 *                                   database cannot be read or cannot save, or
 *                                   another call with this key is still running,
 *                                   500 when the connection was lost while the
 *                                   link was saved (it may or may not exist).
 */
function g2ml_apiHandleUrlsCreate(array $keyRow, array $context): array
{
    $body = _g2ml_apiUrlsRequestBody($context);

    // The destination must be a non-empty string (not blank after trimming), otherwise refuse with 422.
    if (!isset($body['destination_url']) || !is_string($body['destination_url']) || trim($body['destination_url']) === '')
    {
        throw new G2mlApiHandlerException(422, 'destination_url is required and must be a non-empty string.', 'destination_url');
    }

    // Remove leading and trailing blank characters from the destination.
    $destinationURL = trim($body['destination_url']);

    // ========================================================================
    // 🔗 CueRCode dynamic-QR gate (#145) — checked BEFORE any QR field is
    // validated, so an unauthorised/disabled attempt gets a 403 rather than a
    // field-level 422 (never leaks which field would otherwise be wrong).
    // ========================================================================
    $isQrLinkRequest = (isset($body['qr_external_id']) || isset($body['qr_external_uuid']));

    // No QR details unless this turns out to be a QR-link request.
    $qrExternalId   = null;
    $qrExternalUuid = null;

    // QR-link requests have two extra checks, made before the QR fields themselves are checked.
    if ($isQrLinkRequest === true)
    {
        if (getSetting('cuercode.integration_enabled', false) !== true)
        {
            throw new G2mlApiHandlerException(403, 'The CueRCode integration is currently disabled.' . g2ml_testCopyLiveNote('cuercode.integration_enabled'), null, 'integration_disabled');
        }

        // The key also needs the separate qr:link scope; without it, refuse with 403.
        if (g2ml_apiKeyHasScope($keyRow, 'qr:link') !== true)
        {
            throw new G2mlApiHandlerException(403, 'This API key does not have the required qr:link scope.', null, 'scope_missing');
        }

        // Validate both QR fields; each refuses with 422 when wrong.
        $qrExternalId   = _g2ml_apiUrlsValidateQrExternalId($body);
        $qrExternalUuid = _g2ml_apiUrlsValidateQrExternalUuid($body);
    }

    // No custom code unless one was sent.
    $customCode = null;

    // A custom code was sent.
    if (isset($body['custom_code']))
    {
        if (!is_string($body['custom_code']))
        {
            throw new G2mlApiHandlerException(422, 'custom_code must be a string.', 'custom_code');
        }

        // Remove leading and trailing blank characters from the custom code.
        $customCode = trim($body['custom_code']);
    }

    // A QR-link create only honours a caller-supplied custom_code when the
    // operator has explicitly opted in via cuercode.allow_external_shortcode
    // — otherwise it is silently dropped (Go2My.Link generates the code, same
    // as any non-QR create would). This is the feature's own on/off switch,
    // not a security control — the field itself is still format-validated
    // above whenever it is present, regardless of this setting.
    if ($isQrLinkRequest === true && getSetting('cuercode.allow_external_shortcode', false) !== true)
    {
        $customCode = null;
    }

    // Validate the optional title and tags.
    $title = _g2ml_apiUrlsValidateTitle($body);
    $tags  = _g2ml_apiUrlsValidateTags($body);

    // The optional start and end dates (#441).
    $startDate = null; // None unless sent.
    $endDate   = null; // None unless sent.

    if (isset($body['start_date'])) // A start was sent.
    {
        $startDate = _g2ml_apiUrlsLinkDate($body['start_date'], 'start_date'); // Checked.
    }

    if (isset($body['end_date'])) // An end was sent.
    {
        $endDate = _g2ml_apiUrlsLinkDate($body['end_date'], 'end_date'); // Checked.
    }

    _g2ml_apiUrlsRequireDateOrder($startDate, $endDate); // The end comes after the start.

    // The key's own organisation, owning user and key id, all taken from the verified key row.
    $orgHandle = (string) $keyRow['orgHandle'];
    $userUID   = (int) $keyRow['userUID'];
    $apiKeyUID = (int) $keyRow['apiKeyUID'];

    // The settings handed to createShortURL(): always this key's own organisation and user, never anything the client sent.
    $createOptions = [
        'orgHandle'           => $orgHandle,
        'userUID'             => $userUID,
        'title'               => $title,
        'createdVia'          => 'api',
        'createdViaAPIKeyUID' => $apiKeyUID,
    ];

    // A QR-link create is recorded as made through CueRCode, with its QR details.
    if ($isQrLinkRequest === true)
    {
        $createOptions['createdVia']        = 'cuercode';
        $createOptions['qrCodeExternalID']   = $qrExternalId;
        $createOptions['qrCodeExternalUUID'] = $qrExternalUuid;
        $createOptions['qrCodeLinkedAt']     = gmdate('Y-m-d H:i:s');
    }

    if ($startDate !== null) // Only when there is one.
    {
        $createOptions['startDate'] = $startDate; // From when it works.
    }

    if ($endDate !== null) // Only when there is one.
    {
        $createOptions['endDate'] = $endDate; // Until when.
    }

    // Only send a custom code when one is set and not empty.
    if ($customCode !== null && $customCode !== '')
    {
        $createOptions['customCode'] = $customCode;
    }

    // Only send tags when some were given.
    if ($tags !== null)
    {
        $createOptions['tags'] = $tags;
    }

    // The destination is looked up BEFORE the key's lock is taken: it can take
    // seconds, and the key's other creates wait on that lock (#439).
    _g2ml_apiUrlsRefuseWhenFull($keyRow, 1); // No lookups for a key with no room.
    $checked                             = G2mlCheckedDestination::check($destinationURL); // Slow, so not under the lock.
    $createOptions['checkedDestination'] = $checked; // createShortURL() stores the address this checked.

    $room = _g2ml_apiUrlsOpenCreateRoom($keyRow, 1); // The hourly limit, held while the link is made (D-174).

    try // Let go on every path.
    {
        // Try to create the short URL.
        $failedReads = dbFailedReadCount();
        $created     = createShortURL($destinationURL, $createOptions);
    }
    finally // Made or not.
    {
        g2ml_apiCreateLimitClose($room); // The next call may go.
    }

    // The create failed: turn its answer into the right error reply.
    if ($created['success'] !== true)
    {
        // Nobody knows whether the link was saved (#440). Asked first: what
        // follows says "nothing was made". 500 keeps the Idempotency-Key taken.
        if (isset($created['outcomeUnknown']) && $created['outcomeUnknown'] === true) // The connection was lost.
        {
            throw new G2mlApiHandlerException(500, G2ML_API_OUTCOME_UNKNOWN_MESSAGE, null, 'create_outcome_unknown'); // Check first.
        }

        // Nothing was made and a read failed on the way: "try again" (#434).
        if ($checked->readFailed === true || dbFailedReadCount() !== $failedReads) // A read failed, during the early check or since.
        {
            throw g2ml_apiUnreadableError();
        }

        // The words to use when the create gave none.
        $errorMessage = 'Failed to create the short URL.';

        // Use the create function's own error text when it gave a string; the default message is set just above.
        if (isset($created['error']) && is_string($created['error']))
        {
            $errorMessage = $created['error'];
        }

        // The database could not save it: "try again", under the same stable
        // name as before (#434).
        if (isset($created['databaseFault']) && $created['databaseFault'] === true)
        {
            throw new G2mlApiHandlerException(503, $errorMessage, null, g2ml_apiCreateErrorCode($created));
        }

        // The limit on switched-on links was reached (#146, #327 —
        // link_limit.php). A tier/quota rejection is a 403 (the request is
        // well-formed; the caller's plan forbids it right now), never a 422.
        if (isset($created['limitReached']) && $created['limitReached'] === true)
        {
            throw new G2mlApiHandlerException(403, $errorMessage, 'destination_url', 'link_limit_reached');
        }

        // The limit could not be checked because other creates for the same
        // person or organisation held the lock too long (#327). Try again.
        if (isset($created['limitBusy']) && $created['limitBusy'] === true)
        {
            throw new G2mlApiHandlerException(503, $errorMessage, null, 'link_limit_busy');
        }

        // A qrCodeExternalUUID collision is distinguished by createShortURL()
        // via the qrUuidTaken flag — checked FIRST and NEVER folded into the
        // 'already taken' (custom-alias) branch below, per #145: the two
        // collisions are different fields and must map to different 409s.
        if (isset($created['qrUuidTaken']) && $created['qrUuidTaken'] === true)
        {
            // Say which link already has this QR code, but only when it is in
            // the key's own organisation: the id is unique across everybody,
            // so another organisation's link must never be named (#358).
            $details = []; // No extra fields unless the link may be named.

            [$ownerSQL, $ownerTypes, $ownerParams] = g2ml_apiUrlsOwnerLimit($keyRow); // A shared-organisation key is only told of its own link (#453).

            $existing = dbSelectOne(
                'SELECT `shortCode`, `sharedShortCode` FROM `tblShortURLs` WHERE `qrCodeExternalUUID` = ? AND `orgHandle` = ?' . $ownerSQL . ' LIMIT 1', // With the owner limit, when there is one.
                'ss' . $ownerTypes, // Bind types, the owner's included.
                array_merge([$qrExternalUuid, $orgHandle], $ownerParams) // Bind values, the owner's included.
            );

            if ($existing === false) // A failed read is not "nobody's link" (#451).
            {
                throw g2ml_apiUnreadableError(); // "Try again" (503).
            }

            if (is_array($existing)) // It is one of theirs.
            {
                $details['existing_short_code'] = $existing['shortCode']; // Its code.
                $details['existing_short_url']  = g2ml_apiShortAddress((string) $existing['shortCode'], $existing['sharedShortCode'] !== null, $orgHandle, _g2ml_apiUrlsOrgDomain($orgHandle)); // Its address; 503 if the domain cannot be read (#451).
            }

            // The QR code's id is already linked to a link: refuse with 409.
            throw new G2mlApiHandlerException(409, $errorMessage, 'qr_external_uuid', 'qr_uuid_already_linked', $details);
        }

        // The custom code is already used: refuse with 409.
        if (str_contains($errorMessage, 'already taken'))
        {
            throw new G2mlApiHandlerException(409, $errorMessage, 'custom_code', 'alias_taken');
        }

        // The field named stays 'destination_url', as it always has; the
        // stable name says what was really wrong (#360).
        throw new G2mlApiHandlerException(422, $errorMessage, 'destination_url', g2ml_apiCreateErrorCode($created));
    }

    // A QR-link create answers with the code, the address and the QR id.
    if ($isQrLinkRequest === true)
    {
        return [
            'short_code'            => $created['shortCode'],
            'short_url'             => $created['shortURL'],
            'qr_code_external_uuid' => $qrExternalUuid,
        ];
    }

    // Re-read the canonically-stored destination (createShortURL() sanitises
    // the URL before storing it — filter_var(FILTER_SANITIZE_URL) can alter
    // it — rather than assuming the client's raw input is what was persisted).
    $storedRow = dbSelectOne(
        'SELECT destinationURL FROM tblShortURLs WHERE shortCode = ? AND orgHandle = ? LIMIT 1',
        'ss',
        [$created['shortCode'], $orgHandle]
    );

    // Use the stored destination when it was found; otherwise (no row or a database failure) fall back to the destination as sent.
    if ($storedRow !== null && $storedRow !== false)
    {
        $storedDestination = $storedRow['destinationURL'];
    }
    else
    {
        $storedDestination = $destinationURL;
    }

    return [
        'short_code'      => $created['shortCode'],
        'short_url'       => $created['shortURL'],
        'destination_url' => $storedDestination,
    ];
}

// ============================================================================
// 📋 GET /api/v1/urls — list (scope urls:read), cursor-paginated on urlUID
// ============================================================================

/**
 * Handle GET /api/v1/urls.
 *
 * Org-scoped, cursor-paginated on urlUID (?limit=, capped at 100; ?after=,
 * the previous page's last urlUID). Optional ?active=0|1 and ?tag= filters.
 *
 * @param  array $keyRow   The verified API key row.
 * @param  array $context  Request context (unused — list reads $_GET directly,
 *                          mirroring the GET-only, body-free nature of a list
 *                          endpoint; every other handler in this file reads its
 *                          input from $context['body'] or $context['routeParams']).
 * @return array            {items: array, nextCursor: string|null}
 *
 * @throws G2mlApiHandlerException  422 on a malformed after/active/tag parameter.
 */
function g2ml_apiHandleUrlsList(array $keyRow, array $context): array
{
    $orgHandle = (string) $keyRow['orgHandle'];

    // The page size starts at 50.
    $limit = 50;

    // A limit was given as text.
    if (isset($_GET['limit']) && is_string($_GET['limit']) && $_GET['limit'] !== '')
    {
        if (preg_match('/^[0-9]+$/', $_GET['limit']) !== 1)
        {
            throw new G2mlApiHandlerException(422, 'limit must be a whole number, 0 or more.', 'limit'); // 0 is accepted (#454).
        }

        // Turn the digits into a number.
        $requestedLimit = (int) $_GET['limit'];

        // Zero means keep the default of 50.
        if ($requestedLimit > 0)
        {
            $limit = $requestedLimit;
        }
    }

    // Never return more than 100 links per page.
    if ($limit > 100)
    {
        $limit = 100;
    }

    // The cursor starts at 0, so the first page begins at the lowest link id.
    $afterCursor = 0;

    // A cursor (the last id of the previous page) was given as text.
    if (isset($_GET['after']) && is_string($_GET['after']) && $_GET['after'] !== '')
    {
        if (preg_match('/^[0-9]+$/', $_GET['after']) !== 1)
        {
            throw new G2mlApiHandlerException(422, 'after must be a whole number, 0 or more.', 'after'); // 0 is accepted (#454).
        }

        // Turn the digits into a number.
        $afterCursor = (int) $_GET['after'];
    }

    // Always filter by organisation and by ids after the cursor; filters are added below.
    $whereConditions = ['s.orgHandle = ?', 's.urlUID > ?', g2ml_linkNotErasedSQL('s')]; // Erased links are not listed (#447).
    $whereTypes      = 'si';
    $whereParams     = [$orgHandle, $afterCursor];

    // An active filter was given as text.
    if (isset($_GET['active']) && is_string($_GET['active']) && $_GET['active'] !== '')
    {
        if ($_GET['active'] !== '0' && $_GET['active'] !== '1')
        {
            throw new G2mlApiHandlerException(422, 'active must be 0 or 1.', 'active');
        }

        // Add the active filter to the query.
        $whereConditions[] = 's.isActive = ?';
        $whereTypes       .= 'i';
        $whereParams[]     = (int) $_GET['active'];
    }

    // A tag filter was given and is not blank.
    if (isset($_GET['tag']) && is_string($_GET['tag']) && trim($_GET['tag']) !== '')
    {
        $tagFilterSlug = g2ml_slugifyTag($_GET['tag']);

        if ($tagFilterSlug === '')
        {
            // No usable slug from the supplied tag — guaranteed-empty result.
            return [
                'items'      => [],
                'nextCursor' => null,
            ];
        }

        // Add the tag filter: only links carrying that tag in this organisation.
        $whereConditions[] = 's.urlUID IN ('
            . 'SELECT st.urlUID FROM tblShortURLTags st '
            . 'INNER JOIN tblTags t ON st.tagUID = t.tagUID '
            . 'WHERE t.tagSlug = ? AND t.orgHandle = ?)';
        $whereTypes       .= 'ss';
        $whereParams[]     = $tagFilterSlug;
        $whereParams[]     = $orgHandle;
    }

    // Only links changed at or after a time (#441). A click is not a change.
    if (isset($_GET['updated_since']) && is_string($_GET['updated_since']) && trim($_GET['updated_since']) !== '') // A time was given.
    {
        $whereConditions[] = 's.`updatedAt` >= ?'; // At or after it.
        $whereTypes       .= 's'; // Text.
        $whereParams[]     = g2ml_apiParseDateTime($_GET['updated_since'], 'updated_since', false); // 422 when it is not a date.
    }

    // The link of one QR code, by its id (#441).
    if (isset($_GET['qr_external_uuid']) && is_string($_GET['qr_external_uuid']) && $_GET['qr_external_uuid'] !== '') // An id was given.
    {
        $whereConditions[] = 's.`qrCodeExternalUUID` = ?'; // That one.
        $whereTypes       .= 's'; // Text.
        $whereParams[]     = _g2ml_apiUrlsValidateQrExternalUuid(['qr_external_uuid' => $_GET['qr_external_uuid']]); // The same shape as on a create.
    }

    // The link of one QR code, by CueRCode's number for it (#441).
    if (isset($_GET['qr_external_id']) && is_string($_GET['qr_external_id']) && $_GET['qr_external_id'] !== '') // A number was given.
    {
        $whereConditions[] = 's.`qrCodeExternalID` = ?'; // That one.
        $whereTypes       .= 'i'; // A number.
        $whereParams[]     = _g2ml_apiUrlsValidateQrExternalId(['qr_external_id' => $_GET['qr_external_id']]); // The same rule as on a create.
    }

    // Join the conditions into the WHERE clause.
    $whereSQL = implode(' AND ', $whereConditions);

    // A shared-organisation key lists only its owner's links (#453). It is added
    // last, so its value is bound after the filters' values.
    [$ownerSQL, $ownerTypes, $ownerParams] = g2ml_apiUrlsOwnerLimit($keyRow, 's.createdByUserUID'); // The owner limit, when there is one.

    $whereSQL   .= $ownerSQL; // Nothing for a real organisation.
    $whereTypes .= $ownerTypes; // Its bind type.
    $whereParams = array_merge($whereParams, $ownerParams); // Its value.

    // Fetch one extra row so we know whether a next page exists, without a
    // separate COUNT(*) query.
    $fetchLimit   = $limit + 1;
    $listParams   = $whereParams;
    $listTypes    = $whereTypes . 'i';
    $listParams[] = $fetchLimit;

    // The order is by id. With updated_since, "+ 0" stops the database walking
    // the whole table in id order looking for the few changed rows, so that it
    // uses the (orgHandle, updatedAt) index instead (#441, migration 068).
    $orderBy = 's.urlUID'; // The usual order.

    if (isset($_GET['updated_since']) && is_string($_GET['updated_since']) && trim($_GET['updated_since']) !== '') // Asked for changes.
    {
        $orderBy = 's.urlUID + 0'; // The same order, without the id index.
    }

    // Run the list query (page size plus one extra row).
    $rows = dbSelect(
        'SELECT s.urlUID, s.shortCode, s.destinationURL, s.title, s.isActive, '
        . 's.clickCount, s.createdAt, s.updatedAt, s.`sharedShortCode`, s.`qrCodeExternalUUID`, '
        . 's.`startDate`, s.`endDate`, s.`staffDisabledAt` ' // Dates and staff block (#441).
        . 'FROM tblShortURLs s '
        . 'WHERE ' . $whereSQL . ' '
        . 'ORDER BY ' . $orderBy . ' ASC ' // Fixed words only.
        . 'LIMIT ?',
        $listTypes,
        $listParams
    );

    // A failed query is not an empty list (#434).
    if ($rows === false)
    {
        throw g2ml_apiUnreadableError();
    }

    // No next page unless there is an extra row.
    $nextCursor = null;

    // The extra row exists: cut it off and use the last row kept as the cursor for the next page.
    if (count($rows) > $limit)
    {
        $rows       = array_slice($rows, 0, $limit);
        $lastRow    = $rows[count($rows) - 1];
        $nextCursor = (string) $lastRow['urlUID'];
    }

    $items     = [];
    $orgDomain = _g2ml_apiUrlsOrgDomain($orgHandle); // Asked once for the whole page.

    // Format each row for the reply, adding its id.
    foreach (_g2ml_apiUrlsApplyStatisticsWindow($rows, $keyRow) as $row)
    {
        $formatted              = _g2ml_apiUrlsFormatRow($row, $orgHandle, $orgDomain);
        $formatted['url_uid']   = (int) $row['urlUID'];
        $items[]                = $formatted;
    }

    return [
        'items'      => $items,
        'nextCursor' => $nextCursor,
    ];
}

// ============================================================================
// 🔍 GET /api/v1/urls/{code} — read one (scope urls:read)
// ============================================================================

/**
 * Handle GET /api/v1/urls/{code}.
 *
 * @param  array $keyRow
 * @param  array $context  Carries routeParams.code (the requested short code).
 * @return array
 *
 * @throws G2mlApiHandlerException  404 when the code does not exist IN THIS
 *                                   KEY'S OWN ORG — a code that belongs to a
 *                                   different org is indistinguishable from
 *                                   one that does not exist at all (BOLA guard).
 */
function g2ml_apiHandleUrlsGet(array $keyRow, array $context): array
{
    $code      = _g2ml_apiUrlsRequireRouteCode($context);
    $orgHandle = (string) $keyRow['orgHandle'];

    // A shared-organisation key can only read its owner's links (#453).
    [$ownerSQL, $ownerTypes, $ownerParams] = g2ml_apiUrlsOwnerLimit($keyRow, 's.createdByUserUID'); // The owner limit, when there is one (#453).

    // Load the link, but only if it belongs to this key's organisation.
    $row = dbSelectOne(
        'SELECT s.urlUID, s.shortCode, s.destinationURL, s.title, s.isActive, '
        . 's.clickCount, s.startDate, s.endDate, s.createdAt, s.updatedAt, s.`sharedShortCode`, s.`qrCodeExternalUUID`, s.`staffDisabledAt` '
        . 'FROM tblShortURLs s '
        . 'WHERE s.shortCode = ? AND s.orgHandle = ?' . $ownerSQL . ' ' // With the owner limit, when there is one.
        . 'AND ' . g2ml_linkNotErasedSQL('s') . ' ' // An erased link is not there (#447).
        . 'LIMIT 1',
        'ss' . $ownerTypes, // Bind types, the owner's included.
        array_merge([$code, $orgHandle], $ownerParams) // Bind values, the owner's included.
    );

    // A failed read is not "no such link" (#434).
    if ($row === false)
    {
        throw g2ml_apiUnreadableError();
    }

    // No row: answer 404, the same as for a code in another account.
    if ($row === null)
    {
        throw new G2mlApiHandlerException(404, 'No such short URL in this account.', null, 'link_not_found');
    }

    return _g2ml_apiUrlsFormatRow(_g2ml_apiUrlsApplyStatisticsWindow([$row], $keyRow)[0], $orgHandle, _g2ml_apiUrlsOrgDomain($orgHandle));
}

/**
 * The refusal for switching on a link staff have blocked (#441).
 *
 * @return G2mlApiHandlerException  409.
 */
function _g2ml_apiUrlsBlockedByStaff(): G2mlApiHandlerException // Built here, thrown by the caller.
{
    return new G2mlApiHandlerException(409, 'Staff have blocked this link, so it cannot be switched on. Nothing was saved.', 'is_active', 'link_blocked_by_staff'); // Never why.
}

// ============================================================================
// ✏️ PUT /api/v1/urls/{code} — change destination_url, title, tags, is_active,
//    start_date and end_date (scope urls:write)
// ============================================================================

/**
 * Handle PUT /api/v1/urls/{code}.
 *
 * Re-applies the SAME shared destination check as create and the dashboard
 * edit page — g2ml_validateLinkDestination() (#205) — before the new
 * destination is ever bound into an UPDATE. Before #205 this handler ran
 * g2ml_sanitiseURL() and g2ml_destinationHostIsAllowed() directly but SKIPPED
 * the own-short-domain check, so a PUT could point an existing link at one of
 * our own short domains even though POSTing that same destination to create
 * a link would have been refused. Org-scoped throughout: the existence
 * check, the UPDATE's WHERE clause, and the reload all bind orgHandle from
 * the verified key row.
 *
 * @param  array $keyRow
 * @param  array $context  Carries routeParams.code and the decoded body.
 * @return array
 *
 * @throws G2mlApiHandlerException  404 (not in this org), 422 (validation),
 *                                   403 (the limit on switched-on links),
 *                                   409 (staff have blocked the link), 503 (the
 *                                   database cannot be read or cannot save, the
 *                                   link limit could not be checked just then,
 *                                   or some tags were not saved, #451).
 */
function g2ml_apiHandleUrlsUpdate(array $keyRow, array $context): array
{
    $code      = _g2ml_apiUrlsRequireRouteCode($context);
    $orgHandle = (string) $keyRow['orgHandle'];
    $body      = _g2ml_apiUrlsRequestBody($context);

    // A shared-organisation key can only change its owner's links (#453).
    [$ownerSQL, $ownerTypes, $ownerParams] = g2ml_apiUrlsOwnerLimit($keyRow, 's.createdByUserUID'); // The owner limit, when there is one (#453).

    // Check the link exists in this key's organisation before changing anything.
    $existing = dbSelectOne(
        'SELECT s.urlUID, s.clickCount, s.`startDate`, s.`endDate`, s.`staffDisabledAt` FROM tblShortURLs s WHERE s.shortCode = ? AND s.orgHandle = ?' . $ownerSQL . ' AND ' . g2ml_linkNotErasedSQL('s') . ' LIMIT 1', // With the owner limit, and never an erased link (#447).
        'ss' . $ownerTypes, // Bind types, the owner's included.
        array_merge([$code, $orgHandle], $ownerParams) // Bind values, the owner's included.
    );

    // A failed read is not "no such link" (#434).
    if ($existing === false)
    {
        throw g2ml_apiUnreadableError();
    }

    // No row: answer 404, the same as for a code in another account.
    if ($existing === null)
    {
        throw new G2mlApiHandlerException(404, 'No such short URL in this account.', null, 'link_not_found');
    }

    // The parts of the UPDATE statement, built up field by field below.
    $setClauses = [];
    $setTypes   = '';
    $setParams  = [];

    // A new destination was sent.
    if (isset($body['destination_url']))
    {
        if (!is_string($body['destination_url']) || trim($body['destination_url']) === '')
        {
            throw new G2mlApiHandlerException(422, 'destination_url must be a non-empty string.', 'destination_url');
        }

        // Run the shared destination check (the same one create and the dashboard use).
        $failedReads      = dbFailedReadCount();
        $destinationCheck = g2ml_validateLinkDestination(trim($body['destination_url']));

        // Our own short domains could not all be read, so an address that
        // points at one might get through: refuse before saving (#434).
        if (dbFailedReadCount() !== $failedReads)
        {
            throw g2ml_apiUnreadableError();
        }

        if ($destinationCheck['ok'] === false)
        {
            // The API is not translated, so the plain-English message
            // g2ml_validateLinkDestination() returns is used directly — the
            // SAME message create returns for the same failure, including
            // for an own-short-domain destination, which this handler used
            // to accept.
            throw new G2mlApiHandlerException(422, $destinationCheck['error'], 'destination_url', g2ml_apiCreateErrorCode($destinationCheck));
        }

        // The checked, cleaned-up destination.
        $sanitisedDestination = $destinationCheck['url'];

        // Add the destination to the UPDATE.
        $setClauses[] = 'destinationURL = ?';
        $setTypes    .= 's';
        $setParams[]  = $sanitisedDestination;
    }

    // A title was sent.
    if (isset($body['title']))
    {
        $titleValue = _g2ml_apiUrlsValidateTitle($body);

        // An empty title clears the stored title; otherwise store the new one.
        if ($titleValue === null)
        {
            $setClauses[] = 'title = NULL';
        }
        else
        {
            $setClauses[] = 'title = ?';
            $setTypes    .= 's';
            $setParams[]  = $titleValue;
        }
    }

    // Validate the optional tags.
    $tagsToApply = _g2ml_apiUrlsValidateTags($body);

    // The start and end dates (#441). Null clears one, so "sent" is not the same as "set".
    $startDate = $existing['startDate']; // As stored, until one is sent.
    $endDate   = $existing['endDate']; // As stored, until one is sent.
    $datesSent = false; // Neither yet.

    if (array_key_exists('start_date', $body)) // A start was sent.
    {
        $startDate    = _g2ml_apiUrlsLinkDate($body['start_date'], 'start_date'); // Checked.
        $setClauses[] = '`startDate` = ?'; // Save it.
        $setTypes    .= 's'; // Text or null.
        $setParams[]  = $startDate; // The value.
        $datesSent    = true; // The order must hold.
    }

    if (array_key_exists('end_date', $body)) // An end was sent.
    {
        $endDate      = _g2ml_apiUrlsLinkDate($body['end_date'], 'end_date'); // Checked.
        $setClauses[] = '`endDate` = ?'; // Save it.
        $setTypes    .= 's'; // Text or null.
        $setParams[]  = $endDate; // The value.
        $datesSent    = true; // The order must hold.
    }

    if ($datesSent) // Only a call that changes a date is held to it.
    {
        _g2ml_apiUrlsRequireDateOrder($startDate, $endDate); // Against the stored one when only one was sent.
    }

    // Switching the link on or off (#441). Only true or false.
    $switchOn = null; // Not asked for.

    if (array_key_exists('is_active', $body)) // It was sent.
    {
        if (!is_bool($body['is_active'])) // Not true or false.
        {
            throw new G2mlApiHandlerException(422, 'is_active must be true or false.', 'is_active'); // Name the field.
        }

        $switchOn = $body['is_active']; // What is wanted.
    }

    // Tags change what the link is filed under, so they count as a change too (#441).
    if ($tagsToApply !== null) // Tags were sent.
    {
        $setClauses[] = '`updatedAt` = CURRENT_TIMESTAMP'; // So that updated_since lists it.
    }

    // Nothing to change: refuse with 422.
    if (count($setClauses) === 0 && $switchOn === null)
    {
        throw new G2mlApiHandlerException(422, 'At least one of destination_url, title, tags, is_active, start_date or end_date must be supplied.');
    }

    // A link staff have blocked is not switched on, and nothing else in the call is saved (#325, #441).
    if ($switchOn === true && $existing['staffDisabledAt'] !== null) // Blocked.
    {
        throw _g2ml_apiUrlsBlockedByStaff(); // 409.
    }

    // Everything the reply needs, apart from the row itself, is read before
    // anything is saved, so that a failed read saves nothing (#434).
    $orgDomain = _g2ml_apiUrlsOrgDomain($orgHandle);
    $windowed  = _g2ml_apiUrlsApplyStatisticsWindow([$existing], $keyRow)[0];

    // Switching on takes a place under the limit on switched-on links (#146, #327).
    $gate = null; // No place asked for.

    if ($switchOn === true) // Asked to switch on.
    {
        $gate = g2ml_linkLimitOpenForSwitchOn((int) $existing['urlUID']); // Holds the place until the link is saved.

        if (!$gate['allowed']) // Refused: nothing is saved.
        {
            g2ml_linkLimitClose($gate); // Hold nothing.

            if ($gate['reason'] === 'busy') // Somebody else held the place too long.
            {
                throw new G2mlApiHandlerException(503, 'The link limit could not be checked just then. Nothing was saved. Please try again.', null, 'link_limit_busy'); // Try again.
            }

            throw new G2mlApiHandlerException(403, 'The limit on switched-on links is reached. Nothing was saved.', 'is_active', 'link_limit_reached'); // Full.
        }

        if ($gate['switchOn']) // It is off and there is room.
        {
            $setClauses[] = '`isActive` = 1'; // Switch it on.
        }
    }

    if ($switchOn === false) // Asked to switch off.
    {
        $setClauses[] = '`isActive` = 0'; // Off.
        $setClauses[] = '`staffPreviousIsActive` = IF(`staffDisabledAt` IS NULL, NULL, 0)'; // On a blocked link, it stays off when the block goes (D-026).
    }

    try // Let go of the place on every path.
    {
        $updateResult = 0; // No row changed, unless the UPDATE below says so.

        // Run the UPDATE only when a field changed.
        if (count($setClauses) > 0)
        {
            $updateSQL = 'UPDATE tblShortURLs SET ' . implode(', ', $setClauses)
                . ' WHERE shortCode = ? AND orgHandle = ?';

            // Bind the code and organisation for the WHERE clause.
            $setTypes    .= 'ss';
            $setParams[]  = $code;
            $setParams[]  = $orgHandle;

            // The same owner limit as the read above (#453).
            [$writeSQL, $writeTypes, $writeParams] = g2ml_apiUrlsOwnerLimit($keyRow); // The owner limit, when there is one (#453).

            $updateSQL .= $writeSQL; // Nothing for a real organisation.
            $setTypes  .= $writeTypes; // Its bind type.
            $setParams  = array_merge($setParams, $writeParams); // Its value.

            $updateSQL .= ' AND ' . g2ml_linkNotErasedSQL(); // Erased while we were reading: change nothing (#447).

            if ($switchOn === true) // Switching on.
            {
                $updateSQL .= ' AND `staffDisabledAt` IS NULL'; // A block saved since the read wins: change nothing (#441).
            }

            // Run the UPDATE.
            $updateResult = dbUpdate($updateSQL, $setTypes, $setParams);

            // The database could not save it (#451).
            if ($updateResult === false)
            {
                throw _g2ml_apiUrlsWriteFault('Failed to update the short URL.'); // 503, or 500 for a refused value.
            }
        }

        // Nothing changed while switching on: was it blocked meanwhile? Asked
        // even when there was nothing to write (the link was already on, or the
        // block landed before the limit looked at it), so that the call is never
        // answered "saved" for a link staff have just blocked (#441).
        if ($updateResult === 0 && $switchOn === true)
        {
            $now = dbSelectOne('SELECT `staffDisabledAt` FROM `tblShortURLs` WHERE `urlUID` = ? LIMIT 1', 'i', [(int) $existing['urlUID']]); // Look again.

            if ($now === false) // Could not look.
            {
                throw g2ml_apiUnreadableError(); // "Try again" (503).
            }

            if (is_array($now) && $now['staffDisabledAt'] !== null) // Blocked.
            {
                throw _g2ml_apiUrlsBlockedByStaff(); // 409.
            }
        }
    }
    finally // Saved or not.
    {
        if ($gate !== null) // A place was asked for.
        {
            g2ml_linkLimitClose($gate); // The next one may go.
        }
    }

    if ($tagsToApply !== null)
    {
        // Tags are only added, never removed. How many there are to add, once tidied.
        $askedFor = count(g2ml_normaliseTags($tagsToApply)); // Words that tidy away to nothing are not counted.
        $attached = 0; // How many were linked.

        try
        {
            $attached = g2ml_attachTagsToShortURL((int) $existing['urlUID'], $orgHandle, $tagsToApply); // Those now on the link.
        }
        catch (Throwable $tagAttachError)
        {
            g2ml_serverLog('[Go2My.Link] WARNING: API tag attach failed for URL ' . $existing['urlUID'] . ': ' . $tagAttachError->getMessage());
        }

        if ($attached < $askedFor) // Some are missing: say so, rather than answer as if all were saved (#451).
        {
            throw new G2mlApiHandlerException(503, 'Not all the tags were saved; any other changes were. Send the same request again; that is safe.', 'tags', 'tags_not_saved'); // Safe to send again.
        }
    }

    // Reload the link as stored now, for the reply.
    $updatedRow = dbSelectOne(
        'SELECT s.urlUID, s.shortCode, s.destinationURL, s.title, s.isActive, '
        . 's.clickCount, s.startDate, s.endDate, s.createdAt, s.updatedAt, s.`sharedShortCode`, s.`qrCodeExternalUUID`, s.`staffDisabledAt` '
        . 'FROM tblShortURLs s '
        . 'WHERE s.shortCode = ? AND s.orgHandle = ?' . $ownerSQL . ' ' // With the owner limit, when there is one.
        . 'AND ' . g2ml_linkNotErasedSQL('s') . ' ' // An erased link is not there (#447).
        . 'LIMIT 1',
        'ss' . $ownerTypes, // Bind types, the owner's included.
        array_merge([$code, $orgHandle], $ownerParams) // Bind values, the owner's included.
    );

    // The change is saved but cannot be read back: 503, and sending it again is harmless (#434).
    if ($updatedRow === false)
    {
        throw g2ml_apiUnreadableError();
    }

    // No row on reload: it was erased while this change was being made (#447).
    if ($updatedRow === null)
    {
        throw new G2mlApiHandlerException(404, 'No such short URL in this account.', null, 'link_not_found'); // The usual answer.
    }

    // Put the click figure read before the save onto the row as stored now.
    $updatedRow['clickCountSince'] = $windowed['clickCountSince'];

    if ($windowed['clickCountSince'] !== null) // The plan shows a window of days.
    {
        $updatedRow['clickCount'] = $windowed['clickCount']; // The clicks inside it.
    }

    return _g2ml_apiUrlsFormatRow($updatedRow, $orgHandle, $orgDomain);
}

// ============================================================================
// 🗑️ DELETE /api/v1/urls/{code} — soft delete (scope urls:delete)
// ============================================================================

/**
 * Handle DELETE /api/v1/urls/{code}.
 *
 * Soft-deletes (isActive = 0), org-scoped. Idempotent: deleting an
 * already-inactive link in THIS org succeeds again rather than 404ing, but a
 * code that does not exist in this org (including one that belongs to a
 * different org) still 404s — the two cases are told apart by a scoped
 * existence check after a zero-row UPDATE, never by trusting affected_rows
 * alone (which cannot distinguish "not found" from "already inactive").
 *
 * @param  array $keyRow
 * @param  array $context  Carries routeParams.code.
 * @return array             {short_code, is_active: false}
 *
 * @throws G2mlApiHandlerException  404 when the code does not exist in this org.
 */
function g2ml_apiHandleUrlsDelete(array $keyRow, array $context): array
{
    $code      = _g2ml_apiUrlsRequireRouteCode($context);
    $orgHandle = (string) $keyRow['orgHandle'];

    // A shared-organisation key can only remove its owner's links (#453).
    [$ownerSQL, $ownerTypes, $ownerParams] = g2ml_apiUrlsOwnerLimit($keyRow); // The owner limit, when there is one (#453).

    // Switch the link off. On a link staff have blocked, it also stays off when
    // the block is removed (#325, D-026).
    $affectedRows = dbUpdate(
        'UPDATE tblShortURLs SET isActive = 0, `staffPreviousIsActive` = IF(`staffDisabledAt` IS NULL, NULL, 0) '
        . 'WHERE shortCode = ? AND orgHandle = ?' . $ownerSQL . ' AND ' . g2ml_linkNotErasedSQL(), // With the owner limit, and never an erased link (#447).
        'ss' . $ownerTypes, // Bind types, the owner's included.
        array_merge([$code, $orgHandle], $ownerParams) // Bind values, the owner's included.
    );

    // The database could not save it (#451).
    if ($affectedRows === false)
    {
        throw _g2ml_apiUrlsWriteFault('Failed to deactivate the short URL.'); // 503, or 500 for a refused value.
    }

    // No row changed: either the code is not in this organisation or the link was already inactive.
    if ($affectedRows === 0)
    {
        $existing = dbSelectOne(
            'SELECT urlUID FROM tblShortURLs WHERE shortCode = ? AND orgHandle = ?' . $ownerSQL . ' AND ' . g2ml_linkNotErasedSQL() . ' LIMIT 1', // With the owner limit, and never an erased link (#447).
            'ss' . $ownerTypes, // Bind types, the owner's included.
            array_merge([$code, $orgHandle], $ownerParams) // Bind values, the owner's included.
        );

        // A failed read is not "no such link" (#434).
        if ($existing === false)
        {
            throw g2ml_apiUnreadableError();
        }

        // No row: answer 404, the same as for a code in another account.
        if ($existing === null)
        {
            throw new G2mlApiHandlerException(404, 'No such short URL in this account.', null, 'link_not_found');
        }

        // Existed, in this org, already inactive — fall through as a
        // successful (idempotent) no-op rather than a confusing 404.
    }

    return [
        'short_code' => $code,
        'is_active'  => false,
    ];
}
