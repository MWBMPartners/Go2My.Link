<?php
/**
 * Copyright (c) 2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * ============================================================================
 * 🧽 Go2My.Link — Erasing one short link for good (#447, D-165, D-170)
 * ============================================================================
 *
 * An app may ask for one of its organisation's links to be erased, so that it
 * can meet a person's request. Erasing is not switching off:
 *
 *   - everything the link held (destination, title, notes, tracking tags, QR
 *     code details, who made it) is removed, along with its schedules, device
 *     and country rules, age check, tags (with any tag name no other link
 *     uses) and LinksPage entries;
 *   - the row and its code stay, so the code is never given out again, and the
 *     redirect lookup answers "not found" for it;
 *   - one row in tblLinkErasures records who asked and when, and nothing that
 *     was erased;
 *   - the visitor details and addresses in the link's activity history and API
 *     request log are then cleared. Click counts stay (D-065).
 *
 * The erasing itself happens in one database transaction, under a lock per
 * organisation so that two calls cannot both pass the daily limit. Clearing the
 * history follows: a first pass at once, and the rest by the timed job.
 *
 * Deploying: migration 064 first, then sp_lookupShortURL, then this code. The
 * site works without the migration, and erasing then answers "try again".
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @since      #447
 *
 * 📖 References:
 *     - GET_LOCK: https://dev.mysql.com/doc/refman/8.4/en/locking-functions.html
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
$g2mlGuardScriptPath = ''; // Not reported: nothing to compare.
if (isset($_SERVER['SCRIPT_FILENAME'])) // The web server told us which script is running.
{
    $g2mlGuardScriptPath = (string) $_SERVER['SCRIPT_FILENAME']; // Use the reported path.
}
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__)) // Asked for directly.
{
    header('Location: https://go2my.link'); // Send them to the site.
    exit; // Run nothing here.
}
unset($g2mlGuardScriptPath); // Keep the global scope clean.

// g2ml_serverLog(): the server's log, with e-mail addresses masked (#347).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php'; // The server log, addresses masked.

/**
 * The lock's name, worked out by the database: one per database and
 * organisation, short enough for every server.
 */
const G2ML_LINK_ERASURE_LOCK_NAME_SQL = "CONCAT('g2ml_erase_', LEFT(SHA2(CONCAT(DATABASE(), '|', ?), 256), 40))";

/** How long to wait for another erasure of the same organisation, in seconds. */
const G2ML_LINK_ERASURE_LOCK_WAIT_SECONDS = 5;

/** Erasures an organisation may make in 24 hours when the setting is missing. */
const G2ML_LINK_ERASURE_DEFAULT_DAILY_CAP = 500;

/**
 * How long after an erasure a click may still be written for it, in minutes.
 * The history is not marked as finished before this has passed.
 */
const G2ML_LINK_ERASURE_SETTLE_MINUTES = 10;

/** How close to the link's creation a create call's log row must be, in seconds. */
const G2ML_LINK_ERASURE_CREATE_LOG_SECONDS = 120;

/** How many request log rows before the last one looked at are read again by a later pass. */
const G2ML_LINK_ERASURE_LOG_OVERLAP = 100;

// The last walk of the request log starts again from the rows made this many
// seconds before the erasure, so that a row saved late is not passed by.
const G2ML_LINK_ERASURE_LATE_LOG_SECONDS = 120;

// The most logged request bodies held in memory at once (each up to 60,000 bytes).
const G2ML_LINK_ERASURE_BODIES_PER_READ = 20;

/** The tables whose rows belong to one link and go with it. Fixed names. */
const G2ML_LINK_ERASURE_RELATED_TABLES = [ // In the order they are removed.
    'tblShortURLTags', // Its tags.
    'tblShortURLSchedules', // Its timed destinations.
    'tblShortURLDeviceRedirects', // Its device rules.
    'tblShortURLGeoRedirects', // Its country rules.
    'tblShortURLAgeGates', // Its age check.
    'tblLinksPageItems', // Its entries on LinksPages.
];

// ============================================================================
// 🔎 Is migration 064 there, and how to leave erased links out
// ============================================================================

/**
 * Does the database answer "yes" to this information_schema question? A
 * successful answer is remembered for the rest of the request.
 *
 * @param  string $what   'column' or 'table'.
 * @param  bool   $fresh  Ask again.
 * @return bool           False also when the database could not be asked.
 */
function g2ml_linkErasureSchemaHas(string $what, bool $fresh = false): bool
{
    static $known = []; // What => answer.

    if (!$fresh && isset($known[$what])) // Already asked.
    {
        return $known[$what]; // The same answer.
    }

    $sql = "SELECT COUNT(*) AS `n` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `COLUMN_NAME` = 'erasedAt'"; // The column.

    if ($what === 'table') // The record table instead.
    {
        $sql = "SELECT COUNT(*) AS `n` FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblLinkErasures'"; // Is the table there?
    }

    $row = dbSelectOne($sql); // Ask.

    if (!is_array($row)) // It could not be asked.
    {
        return false; // Not remembered, so the next call asks again.
    }

    $known[$what] = ((int) $row['n'] > 0); // Remember.

    return $known[$what]; // The answer.
}

/**
 * Can links be erased on this database?
 *
 * @param  bool $fresh  Ask the database again.
 * @return bool         True when migration 064's column and table are both there.
 */
function g2ml_linkErasureReady(bool $fresh = false): bool
{
    return g2ml_linkErasureSchemaHas('column', $fresh) && g2ml_linkErasureSchemaHas('table', $fresh); // Both.
}

/**
 * PURE — the condition that leaves erased links out.
 *
 * @param  string $alias         The table's alias in the query, or ''.
 * @param  bool   $columnExists  Whether tblShortURLs has erasedAt.
 * @return string                SQL; "1 = 1" (everything) before the migration.
 */
function g2ml_linkErasedCondition(string $alias, bool $columnExists): string
{
    if (!$columnExists) // Nothing can have been erased.
    {
        return '1 = 1'; // Every row.
    }

    if ($alias === '') // No alias.
    {
        return '`erasedAt` IS NULL'; // The column alone.
    }

    return '`' . $alias . '`.`erasedAt` IS NULL'; // Through the alias, which is fixed text from the caller's own code.
}

/**
 * The "not an erased link" condition for a query on tblShortURLs.
 *
 * @param  string $alias  The table's alias in the query, or ''.
 * @return string
 */
function g2ml_linkNotErasedSQL(string $alias = ''): string
{
    return g2ml_linkErasedCondition($alias, g2ml_linkErasureSchemaHas('column')); // As the database is now.
}

// ============================================================================
// 🚦 What may be erased
// ============================================================================

/**
 * PURE — is the link refused because staff have blocked it? (D-170: yes, so
 * that evidence of abuse is kept while the block stands.)
 *
 * @param  array<string, mixed> $link  The link's row.
 * @return bool
 */
function g2ml_linkErasureRefusedForStaffBlock(array $link): bool
{
    return !empty($link['staffDisabledAt']); // Blocked now.
}

/**
 * PURE — is the link refused because of how it was made? (D-170: only links
 * made through the API, so a stolen key cannot wipe links people made by hand.)
 *
 * @param  array<string, mixed> $link  The link's row.
 * @return bool
 */
function g2ml_linkErasureRefusedForHowMade(array $link): bool
{
    return !isset($link['createdVia']) || !in_array($link['createdVia'], ['api', 'cuercode'], true); // Not an app's link.
}

/**
 * Is this a test copy or test address? Those share the live database, so they
 * never erase (as for data downloads, D-106).
 *
 * @return bool
 */
function g2ml_linkErasureRefusedOnTestCopy(): bool
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'data_rights.php'; // The one rule for this.

    return g2ml_dataDownloadsRefusedOnTestCopy(); // Local development still works.
}

/**
 * PURE — do the QR identifiers sent match the link's? So that a wrong short
 * code cannot erase somebody else's link:
 *
 *   - anything sent must be what the link holds (a link with none holds none);
 *   - a link with a QR code must be named by it: by its UUID, or, when the link
 *     has only CueRCode's number, by that number.
 *
 * @param  array<string, mixed> $link    The link's row.
 * @param  string|null          $qrUuid  qr_external_uuid as sent, or null.
 * @param  int|null             $qrId    qr_external_id as sent, or null.
 * @return string                        '' when they match, else the field that does not.
 */
function g2ml_linkErasureQrMismatch(array $link, ?string $qrUuid, ?int $qrId): string
{
    $hasUuid = null; // The link's UUID, when it has one.
    $hasId   = null; // And CueRCode's number.

    if (isset($link['qrCodeExternalUUID'])) // It has a UUID.
    {
        $hasUuid = (string) $link['qrCodeExternalUUID']; // As stored.
    }

    if (isset($link['qrCodeExternalID'])) // It has a number.
    {
        $hasId = (int) $link['qrCodeExternalID']; // As stored.
    }

    if ($qrUuid !== null && ($hasUuid === null || strcasecmp($hasUuid, $qrUuid) !== 0)) // Sent, and not the link's.
    {
        return 'qr_external_uuid'; // Wrong UUID.
    }

    if ($qrId !== null && $hasId !== $qrId) // Sent, and not the link's.
    {
        return 'qr_external_id'; // Wrong number.
    }

    if ($hasUuid !== null && $qrUuid === null) // The link has a UUID that was not named.
    {
        return 'qr_external_uuid'; // It must be.
    }

    if ($hasUuid === null && $hasId !== null && $qrId === null) // Only a number, not named.
    {
        return 'qr_external_id'; // It must be.
    }

    return ''; // They match.
}

/**
 * How many links one organisation may erase in 24 hours. 0 switches erasing off.
 *
 * @return int
 */
function g2ml_linkErasureDailyCap(): int
{
    $value = getSetting('api.link_erasures_per_day', G2ML_LINK_ERASURE_DEFAULT_DAILY_CAP); // The setting.

    if (!is_numeric($value)) // Unusable.
    {
        return G2ML_LINK_ERASURE_DEFAULT_DAILY_CAP; // The shipped number.
    }

    return max(0, (int) $value); // Never below nothing.
}

// ============================================================================
// 🧽 Erasing
// ============================================================================

/**
 * Remove the rows that belong to one link, and any tag name that only it used
 * (a tag can name a person). Call it inside a transaction: the tag rows stay
 * locked until the end, so another link cannot take one up while we delete it.
 *
 * @param  mysqli $db
 * @param  int    $urlUID
 * @return void
 */
function g2ml_linkErasureRemoveRelated(mysqli $db, int $urlUID): void
{
    // Its tags, noted before the rows that name them are removed.
    $tags   = g2ml_erasureSelect($db, 'SELECT `tagUID` FROM `tblShortURLTags` WHERE `urlUID` = ? FOR UPDATE', 'i', [$urlUID]); // Which tags, one saved a moment ago included.
    $tagIds = array_map('intval', array_column($tags, 'tagUID')); // Their numbers.

    foreach (G2ML_LINK_ERASURE_RELATED_TABLES as $table) // Each kind.
    {
        g2ml_erasureRun($db, 'DELETE FROM `' . $table . '` WHERE `urlUID` = ?', 'i', [$urlUID]); // The table name is fixed text.
    }

    foreach ($tagIds as $tagUID) // Each tag it had.
    {
        g2ml_erasureSelect($db, 'SELECT `tagUID` FROM `tblTags` WHERE `tagUID` = ? FOR UPDATE', 'i', [$tagUID]); // Lock it.

        // A locking read, so a use another link has just saved is seen.
        $uses = g2ml_erasureSelect($db, 'SELECT `urlUID` FROM `tblShortURLTags` WHERE `tagUID` = ? LIMIT 1 LOCK IN SHARE MODE', 'i', [$tagUID]); // Anybody else?

        if (count($uses) === 0) // No link uses it now.
        {
            g2ml_erasureRun($db, 'DELETE FROM `tblTags` WHERE `tagUID` = ?', 'i', [$tagUID]); // The name goes too.
        }
    }
}

/**
 * The answer for an erasure that is recorded.
 *
 * @param  array<string, mixed> $record  Its row in tblLinkErasures.
 * @return array<string, mixed>
 */
function g2ml_linkErasureDone(array $record): array
{
    return [ // The same shape first time and every time.
        'outcome'       => 'erased', // Done, now or before.
        'erasureUID'    => (int) $record['erasureUID'], // The record.
        'shortCode'     => (string) $record['shortCode'], // Which link.
        'erasedAt'      => (string) $record['erasedAt'], // When (UTC).
        'historyErased' => ($record['historyErasedAt'] !== null), // Whether clearing the history has finished.
    ];
}

/**
 * The work of g2ml_linkErase() inside its transaction. Any database error is
 * thrown, so the caller rolls everything back.
 *
 * @param  mysqli      $db
 * @param  string      $code
 * @param  string      $orgHandle
 * @param  int         $keyOwnerUserUID
 * @param  int         $apiKeyUID
 * @param  string|null $qrUuid
 * @param  string|null $reference
 * @param  string      $requestId
 * @param  int|null    $qrId
 * @return array<string, mixed>           As g2ml_linkErase().
 */
function g2ml_linkEraseInTransaction(mysqli $db, string $code, string $orgHandle, int $keyOwnerUserUID, int $apiKeyUID, ?string $qrUuid, ?string $reference, string $requestId, ?int $qrId = null): array
{
    // A key of the shared "[default]" organisation reaches only its owner's links (#453).
    $recordSQL    = ''; // Extra condition for the record.
    $linkSQL      = ''; // Extra condition for the link.
    $ownerTypes   = ''; // Their bind types.
    $ownerParams  = []; // Their values.

    if ($orgHandle === '[default]') // The shared organisation.
    {
        $recordSQL   = ' AND `keyOwnerUserUID` = ?'; // Its record must be theirs.
        $linkSQL     = ' AND `createdByUserUID` = ?'; // And so must the link.
        $ownerTypes  = 'i'; // A number.
        $ownerParams = [$keyOwnerUserUID]; // The key's owner.
    }

    // Already erased: the same answer again. The erased row no longer says who
    // made it, so the record is asked first.
    $records = g2ml_erasureSelect($db, 'SELECT * FROM `tblLinkErasures` WHERE `orgHandle` = ? AND `shortCode` = ?' . $recordSQL . ' LIMIT 1', 'ss' . $ownerTypes, array_merge([$orgHandle, $code], $ownerParams)); // Look for the record.

    if (count($records) === 1) // Done before.
    {
        return g2ml_linkErasureDone($records[0]); // As before.
    }

    // Switched off (the cap is 0): nothing new is erased, and no link is looked for.
    $cap = g2ml_linkErasureDailyCap(); // The most allowed.

    if ($cap === 0) // Nobody may erase.
    {
        return ['outcome' => 'disabled']; // Asked after the record, so a finished erasure still answers.
    }

    // The link, locked until the end of the transaction.
    $links = g2ml_erasureSelect($db, 'SELECT * FROM `tblShortURLs` WHERE `shortCode` = ? AND `orgHandle` = ? AND `erasedAt` IS NULL' . $linkSQL . ' LIMIT 1 FOR UPDATE', 'ss' . $ownerTypes, array_merge([$code, $orgHandle], $ownerParams)); // Look for the link.

    if (count($links) === 0) // Unknown, or another organisation's.
    {
        return ['outcome' => 'not_found']; // Both look the same.
    }

    $link = $links[0]; // The one.

    if (g2ml_linkErasureRefusedForStaffBlock($link)) // D-170.
    {
        return ['outcome' => 'blocked']; // Kept for now.
    }

    if (g2ml_linkErasureRefusedForHowMade($link)) // D-170.
    {
        return ['outcome' => 'not_erasable']; // A person made it.
    }

    // The link's QR code, when it has one, must be named.
    $wrong = g2ml_linkErasureQrMismatch($link, $qrUuid, $qrId); // Do they match?

    if ($wrong !== '') // No.
    {
        return ['outcome' => 'qr_mismatch', 'field' => $wrong]; // Not the one they mean.
    }

    // The daily limit, counted from the records of the last 24 hours. In the
    // shared "[default]" organisation each key owner has their own count, so
    // that one person cannot use up everybody's.
    $since = '`orgHandle` = ? AND `erasedAt` > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR)' . $recordSQL; // Last 24 hours.
    $types = 's' . $ownerTypes; // Their bind types.
    $who   = array_merge([$orgHandle], $ownerParams); // Their values.
    $used  = (int) g2ml_erasureSelect($db, 'SELECT COUNT(*) AS `n` FROM `tblLinkErasures` WHERE ' . $since, $types, $who)[0]['n']; // How many so far.

    if ($used >= $cap) // Full.
    {
        // Room opens when enough of the oldest ones are a day old.
        $wait = g2ml_erasureSelect($db, 'SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), DATE_ADD(`erasedAt`, INTERVAL 24 HOUR)) AS `s` FROM `tblLinkErasures` WHERE ' . $since . ' ORDER BY `erasedAt` LIMIT 1 OFFSET ?', $types . 'i', array_merge($who, [$used - $cap])); // Seconds until that one is a day old.
        $retryAfter = 86400; // A whole day when nothing is there to age.

        if (count($wait) === 1) // The one whose age makes room.
        {
            $retryAfter = max(1, (int) $wait[0]['s']); // At least a second.
        }

        return ['outcome' => 'limit', 'retryAfter' => $retryAfter]; // Come back then.
    }

    $urlUID   = (int) $link['urlUID']; // The row.
    $erasedAt = (string) g2ml_erasureSelect($db, 'SELECT UTC_TIMESTAMP() AS `now`')[0]['now']; // One time for the row and its record.

    // Empty the row. The code, the organisation and how it was made stay.
    g2ml_erasureRun( // Run it, throwing on error.
        $db, // Inside the transaction.
        'UPDATE `tblShortURLs` SET `destinationURL` = NULL, `redirectAlias` = NULL, `title` = NULL, `urlNotes` = NULL, ' // What it held.
        . '`categoryID` = NULL, `utmSource` = NULL, `utmMedium` = NULL, `utmCampaign` = NULL, `utmTerm` = NULL, `utmContent` = NULL, ' // Category and tracking tags.
        . '`startDate` = NULL, `endDate` = NULL, `qrCodeExternalID` = NULL, `qrCodeExternalUUID` = NULL, `qrCodeLinkedAt` = NULL, ' // Dates and QR code.
        . '`createdByUserUID` = NULL, `keptByDeletionRequestUID` = NULL, `lastClickAt` = NULL, `staffPreviousIsActive` = NULL, ' // Who and when.
        . '`isActive` = 0, `erasedAt` = ? WHERE `urlUID` = ?', // Off, and marked.
        'si', // Bind types.
        [$erasedAt, $urlUID] // Time and row.
    );

    g2ml_linkErasureRemoveRelated($db, $urlUID); // What hung off it.

    // A stored reply from the call that made it holds its address too (#440).
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'api_idempotency.php'; // Not every caller has loaded it.
    g2ml_apiIdempotencyEmptyForLink($db, $orgHandle, (string) $link['shortCode']); // Emptied in the same transaction.

    // The record, written in the same transaction, so nothing is erased unrecorded.
    g2ml_erasureRun( // Run it, throwing on error.
        $db, // The same transaction.
        'INSERT INTO `tblLinkErasures` (`urlUID`, `orgHandle`, `shortCode`, `apiKeyUID`, `keyOwnerUserUID`, `requestReference`, `requestId`, `erasedAt`) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', // Who asked, never what was erased.
        'issiisss', // Bind types.
        [$urlUID, $orgHandle, (string) $link['shortCode'], $apiKeyUID, $keyOwnerUserUID, $reference, $requestId, $erasedAt] // Values.
    );

    $answer          = g2ml_linkErasureDone(['erasureUID' => $db->insert_id, 'shortCode' => $link['shortCode'], 'erasedAt' => $erasedAt, 'historyErasedAt' => null]); // The reply's facts.
    $answer['isNew'] = true; // Erased by this call.

    return $answer; // To the caller.
}

/**
 * Erase one link of an organisation, or say why not.
 *
 * The caller has already checked that the key may erase and that this is not a
 * test copy. The organisation and the key's
 * owner come from the verified key, never from the request.
 *
 * @param  string      $code             The short code.
 * @param  string      $orgHandle        The key's organisation.
 * @param  int         $keyOwnerUserUID  The key's owner.
 * @param  int         $apiKeyUID        The key.
 * @param  string|null $qrUuid           The QR code's id, as sent.
 * @param  string|null $reference        The app's own reference, already checked.
 * @param  string      $requestId        The reply's request id.
 * @param  int|null    $qrId             CueRCode's number for the QR code, as sent.
 * @return array<string, mixed>          'outcome': 'erased' (with erasureUID, shortCode, erasedAt,
 *                                       historyErased), 'not_found', 'blocked', 'not_erasable',
 *                                       'qr_mismatch' (with field), 'disabled', 'limit' (with
 *                                       retryAfter) or 'unavailable'
 *                                       (nothing was changed; try again).
 */
function g2ml_linkErase(string $code, string $orgHandle, int $keyOwnerUserUID, int $apiKeyUID, ?string $qrUuid, ?string $reference, string $requestId, ?int $qrId = null): array
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'data_rights.php'; // The statements that throw on error.

    $unavailable = ['outcome' => 'unavailable']; // Nothing changed.
    $db          = getDB(); // The connection.

    if ($db === null || !g2ml_linkErasureReady()) // No database, or no migration yet.
    {
        return $unavailable; // Try again later.
    }

    $locked = false; // Whether we hold the lock.
    $answer = $unavailable; // Until proved otherwise.

    try // Any failure undoes it all.
    {
        // One erasure at a time for an organisation. Without the lock nothing is erased.
        $got    = g2ml_erasureSelect($db, 'SELECT GET_LOCK(' . G2ML_LINK_ERASURE_LOCK_NAME_SQL . ', ?) AS `gotLock`', 'si', [$orgHandle, G2ML_LINK_ERASURE_LOCK_WAIT_SECONDS]); // Wait a few seconds for our turn.
        $locked = ((string) $got[0]['gotLock'] === '1'); // 0 is "timed out", NULL is an error.

        if ($locked) // It is our turn.
        {
            $db->begin_transaction(); // All or nothing.
            $answer = g2ml_linkEraseInTransaction($db, $code, $orgHandle, $keyOwnerUserUID, $apiKeyUID, $qrUuid, $reference, $requestId, $qrId); // Do the work.
            $db->commit(); // A refusal changed nothing, so committing it is harmless.
        }
    }
    catch (\Throwable $error) // Anything that went wrong.
    {
        $answer = $unavailable; // Nothing is kept.
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_linkErase failed: ' . $error->getMessage()); // For the operator.

        try // The connection may be gone.
        {
            $db->rollback(); // Undo everything.
        }
        catch (\Throwable $rollbackError) // Rolling back failed too.
        {
            g2ml_serverLog('[Go2My.Link] ERROR: g2ml_linkErase could not roll back: ' . $rollbackError->getMessage()); // Say so.
        }
    }
    finally // Whatever happened.
    {
        if ($locked) // Let the next one in, whatever happened.
        {
            try // The connection may be gone.
            {
                g2ml_erasureSelect($db, 'SELECT RELEASE_LOCK(' . G2ML_LINK_ERASURE_LOCK_NAME_SQL . ') AS `released`', 's', [$orgHandle]); // Free the lock.
            }
            catch (\Throwable $releaseError) // Could not.
            {
                g2ml_serverLog('[Go2My.Link] ERROR: g2ml_linkErase could not release its lock: ' . $releaseError->getMessage()); // Say so; it ends with the connection.
            }
        }
    }

    // Recorded in the activity log too, without the destination.
    if (isset($answer['isNew']) && function_exists('logActivity')) // Only the call that erased records it.
    {
        logActivity('link_erased', 'success', 200, [ // A security record.
            'orgHandle' => $orgHandle, // Whose link.
            'userUID'   => $keyOwnerUserUID, // Whose key.
            'apiKeyUID' => $apiKeyUID, // Which key.
            'shortCode' => $answer['shortCode'], // Which link.
            'logData'   => ['erasureUID' => $answer['erasureUID']], // Which record.
        ]);
    }

    unset($answer['isNew']); // Only needed here.

    return $answer; // What happened.
}

// ============================================================================
// 🧹 Clearing the history of an erased link
// ============================================================================

/**
 * Clear visitor details and addresses from the link's activity rows, a batch at
 * a time by primary key. Each batch starts after the last row of the one
 * before, so rows already cleared are not read again.
 *
 * @param  mysqli               $db
 * @param  array<string, mixed> $record     The erasure's row.
 * @param  float                $deadline   microtime(true) value to stop by.
 * @param  int                  $batchSize  Rows per statement.
 * @return bool                             True when no row is left to clear.
 */
function g2ml_linkErasureClearActivity(mysqli $db, array $record, float $deadline, int $batchSize): bool
{
    // Records of something done to somebody else's account or link are kept whole.
    $kept    = array_merge(G2ML_ERASURE_AUDIT_ACTIONS, ['link_erased']); // Actions left alone.
    $columns = ['destinationURL', 'requestPath', 'requestReferer', 'cityName', 'regionCode', 'qrCodeExternalID', 'logData']; // Also emptied.
    $emptied = ''; // The SET list's extra part.
    $dirty   = "`ipAddress` <> '0.0.0.0'"; // What still needs clearing.

    foreach ($columns as $column) // Each extra column.
    {
        $emptied .= ', `' . $column . '` = NULL'; // Set it to nothing.
    }

    foreach (array_merge($columns, ['userUID', 'apiKeyUID', 'requestUserAgent', 'browserVersion', 'osVersion', 'latitude', 'longitude', 'isVPN']) as $column) // Everything emptied.
    {
        $dirty .= ' OR `' . $column . '` IS NOT NULL'; // Or still filled.
    }

    // Rows written up to a little after the erasure: a click may have been in progress.
    // IDX_log_shortcode holds the rows of one code in row-number order. Without
    // naming it the database may pick another index and sort the whole history
    // for every batch.
    $find = 'SELECT `logUID` FROM `tblActivityLog` FORCE INDEX (`IDX_log_shortcode`) WHERE `shortCode` = ? AND `orgHandle` = ? AND `logUID` > ? ' // Rows of this link,
        . 'AND `createdAt` <= DATE_ADD(?, INTERVAL ' . G2ML_LINK_ERASURE_SETTLE_MINUTES . ' MINUTE) ' // up to the settling time,
        . 'AND `logAction` NOT IN (' . implode(', ', array_fill(0, count($kept), '?')) . ') ' // that may be changed,
        . 'AND (' . $dirty . ') ORDER BY `logUID` LIMIT ?'; // and still hold something.

    $last = 0; // The last row dealt with.

    while (microtime(true) < $deadline) // Batch by batch.
    {
        $rows = g2ml_erasureSelect($db, $find, 'ssis' . str_repeat('s', count($kept)) . 'i', array_merge([$record['shortCode'], $record['orgHandle'], $last, $record['erasedAt']], $kept, [$batchSize])); // The next batch.

        if (count($rows) === 0) // Nothing left.
        {
            return true; // Finished.
        }

        $ids  = array_map('intval', array_column($rows, 'logUID')); // These rows.
        $last = $ids[count($ids) - 1]; // The next batch starts after this one.

        g2ml_erasureRun( // Run it, throwing on error.
            $db, // On the same connection.
            'UPDATE `tblActivityLog` SET ' . G2ML_ERASURE_ACTIVITY_CLICK_SET . $emptied . ' WHERE `logUID` IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')', // Clear them by primary key.
            str_repeat('i', count($ids)), // Bind types.
            $ids // Values.
        );
    }

    return false; // Out of time.
}

/**
 * PURE — did this logged create call ask for the code by name, alone or as one
 * item of a bulk call? Compared trimmed, as the create handlers trim it, and in
 * any capitals. A code shaped like a secret (one of our API keys, say) is
 * hidden in the logged body, so the hidden form counts as asking for it too
 * (#459); another create whose code was hidden the same way is then emptied
 * with it, as the addresses that name such a code already are.
 *
 * @param  string $body  The logged request body (JSON).
 * @param  string $code  The erased link's code.
 * @return bool
 */
function g2ml_linkErasureBodyAsksFor(string $body, string $code): bool
{
    $decoded = json_decode($body, true); // As the handler read it.

    if (!is_array($decoded)) // Not a list of fields.
    {
        return false; // Asked for nothing.
    }

    $asked = [$decoded]; // The call itself.

    if (isset($decoded['items']) && is_array($decoded['items'])) // A bulk call.
    {
        foreach ($decoded['items'] as $item) // Each link it asked for.
        {
            $asked[] = $item; // Looked at too.
        }
    }

    $hidden = g2ml_redactLogSecrets($code); // How the log would have written this code.

    foreach ($asked as $fields) // Each one.
    {
        if (!is_array($fields) || !isset($fields['custom_code']) || !is_string($fields['custom_code'])) // Named no code.
        {
            continue; // The next one.
        }

        $named = trim($fields['custom_code']); // As the handler reads it.

        if (strcasecmp($named, $code) === 0 || ($hidden !== $code && $named === $hidden)) // This code, as typed or as hidden.
        {
            return true; // It asked.
        }
    }

    return false; // It did not.
}

/**
 * Empty the request body of these logged calls, by primary key, so that no
 * other row is locked.
 *
 * @param  mysqli          $db
 * @param  array<int, int> $ids  requestUID values; may be empty.
 * @return void
 */
function g2ml_linkErasureBlankBodies(mysqli $db, array $ids): void
{
    if (count($ids) === 0) // Nothing to do.
    {
        return; // No statement.
    }

    g2ml_erasureRun($db, 'UPDATE `tblAPIRequestLog` SET `requestBody` = NULL WHERE `requestUID` IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')', str_repeat('i', count($ids)), $ids); // These rows only.
}

/**
 * Which of these logged create calls asked for the code by name? Their bodies
 * are read a few at a time, so that memory stays low.
 *
 * @param  mysqli          $db
 * @param  array<int, int> $ids   requestUID values; may be empty.
 * @param  string          $code  The erased link's code.
 * @return array<int, int>        Those that asked for it.
 */
function g2ml_linkErasureBodiesAskingFor(mysqli $db, array $ids, string $code): array
{
    $asking = []; // The rows found.

    foreach (array_chunk($ids, G2ML_LINK_ERASURE_BODIES_PER_READ) as $few) // A few at a time.
    {
        $rows = g2ml_erasureSelect($db, 'SELECT `requestUID`, CAST(`requestBody` AS CHAR) AS `body` FROM `tblAPIRequestLog` WHERE `requestUID` IN (' . implode(', ', array_fill(0, count($few), '?')) . ') AND `requestBody` IS NOT NULL', str_repeat('i', count($few)), $few); // Their bodies.

        foreach ($rows as $row) // Each one.
        {
            if (g2ml_linkErasureBodyAsksFor((string) $row['body'], $code)) // It asked.
            {
                $asking[] = (int) $row['requestUID']; // Note it.
            }
        }
    }

    return $asking; // To be emptied.
}

/**
 * Empty the logged request bodies that may hold the link's destination or title:
 *
 *   - calls that named the link in the address (read, change, erase), with any
 *     number of slashes, by any key of the organisation. A code that looks like a
 *     secret is hidden in the logged address, so then every one of the
 *     organisation's calls with a hidden code is emptied;
 *   - refused create calls, and bulk calls whatever their status (a bulk call
 *     answers 201 even when items in it are refused), that asked for this code
 *     by name, by any key of the organisation;
 *   - create calls by the key that made the link, close to the time it was made.
 *
 * In the shared "[default]" organisation "any key of the organisation" means any
 * key of the link owner's: other people there cannot reach the link (#453), so
 * what they logged is their own and is kept (#459).
 *
 * As described above g2ml_erasureSelect() (data_rights.php), rows are found
 * with plain SELECTs, which lock nothing, and changed by primary key. The log
 * is walked in row-number order, a batch at a time, and where the walk got to
 * is kept in the erasure's record, so a later pass carries on from there.
 *
 * A refused create that did not ask for the code by name, made at another time,
 * cannot be told apart. It goes with the log's 30-day clean-up (docs/API.md).
 *
 * @param  mysqli               $db
 * @param  array<string, mixed> $record     The erasure's row.
 * @param  float                $deadline   microtime(true) value to stop by.
 * @param  int                  $batchSize  Log rows read per statement.
 * @return bool                             True when the whole log has been looked at.
 */
function g2ml_linkErasureClearRequestLog(mysqli $db, array $record, float $deadline, int $batchSize = 500): bool
{
    $code    = (string) $record['shortCode']; // Letters, digits, _ and - only, so safe inside a pattern.
    $inPath  = $code; // How the code reads in a logged address.

    if (g2ml_redactLogURL('/api/v1/urls/' . $code) !== '/api/v1/urls/' . $code) // The log hides this code.
    {
        $inPath = '(' . $code . '|\\[redacted\\])'; // So the hidden form names it too.
    }

    $named   = '^/api/v1/+(urls|erasures)/+' . $inPath . '/*$'; // The addresses that name the link.
    $creates = '^/api/v1/+urls(/+bulk)?/*$'; // The addresses that create links.
    $bulk    = '^/api/v1/+urls/+bulk/*$'; // Those that create many at once.

    // The call that made the link: its key and the time find it, through the
    // index on those two columns.
    $links = g2ml_erasureSelect($db, 'SELECT `createdViaAPIKeyUID`, `createdAt` FROM `tblShortURLs` WHERE `urlUID` = ?', 'i', [(int) $record['urlUID']]); // Which key made it, and when.

    if (count($links) === 1 && $links[0]['createdViaAPIKeyUID'] !== null) // The key is still known.
    {
        $made = g2ml_erasureSelect( // Find the rows.
            $db, // On the same connection.
            'SELECT `requestUID` FROM `tblAPIRequestLog` FORCE INDEX (`IDX_apireq_key_created`) WHERE `apiKeyUID` = ? ' // That key's calls,
            . 'AND `createdAt` BETWEEN DATE_SUB(?, INTERVAL ' . G2ML_LINK_ERASURE_CREATE_LOG_SECONDS . ' SECOND) AND DATE_ADD(?, INTERVAL ' . G2ML_LINK_ERASURE_CREATE_LOG_SECONDS . ' SECOND) ' // close to that moment,
            . 'AND `requestBody` IS NOT NULL AND `endpoint` REGEXP ?', // that created links.
            'isss', // Bind types.
            [(int) $links[0]['createdViaAPIKeyUID'], $links[0]['createdAt'], $links[0]['createdAt'], $creates] // Values.
        );
        g2ml_linkErasureBlankBodies($db, array_map('intval', array_column($made, 'requestUID'))); // Empty them.
    }

    // The organisation's keys, looked up first: a search inside the change
    // itself would lock their rows, and every API call updates its key's row.
    $keySQL    = 'SELECT `apiKeyUID` FROM `tblAPIKeys` WHERE `orgHandle` = ?'; // Which keys.
    $keyTypes  = 's'; // Its bind type.
    $keyValues = [$record['orgHandle']]; // Its value.

    // The shared organisation holds unrelated people: only the link owner's keys (#459).
    if ($record['orgHandle'] === '[default]' && $record['keyOwnerUserUID'] !== null)
    {
        $keySQL      = $keySQL . ' AND `userUID` = ?'; // Theirs alone.
        $keyTypes    = $keyTypes . 'i'; // A number.
        $keyValues[] = (int) $record['keyOwnerUserUID']; // The link's owner.
    }

    $keys   = g2ml_erasureSelect($db, $keySQL, $keyTypes, $keyValues); // Their numbers, from the database.
    $keyIds = array_map('intval', array_column($keys, 'apiKeyUID')); // Their numbers.

    if (count($keyIds) === 0) // No key is left.
    {
        return true; // So no log row belongs to the organisation.
    }

    $ofOrg = '`apiKeyUID` IN (' . implode(', ', array_fill(0, count($keyIds), '?')) . ') AND `requestBody` IS NOT NULL'; // A row of theirs that holds a body.

    // Every row in the batch is returned, wanted or not, so that one statement
    // never reads more than the batch.
    $find = 'SELECT `requestUID`, (' . $ofOrg . ' AND `endpoint` REGEXP ?) AS `named`, ' // Did it name the link?
        . '(' . $ofOrg . ' AND ((`responseCode` <> 201 AND `endpoint` REGEXP ?) OR `endpoint` REGEXP ?)) AS `toRead` ' // A create whose body must be read.
        . 'FROM `tblAPIRequestLog` FORCE INDEX (PRIMARY) WHERE `requestUID` > ? AND `requestUID` <= ? ORDER BY `requestUID` LIMIT ?'; // In row-number order.
    $types = str_repeat('i', count($keyIds)) . 's' . str_repeat('i', count($keyIds)) . 'ssiii'; // Bind types.

    // The newest row now: the walk ends there, however busy the log is.
    $end  = (int) g2ml_erasureSelect($db, 'SELECT COALESCE(MAX(`requestUID`), 0) AS `last` FROM `tblAPIRequestLog`')[0]['last']; // Where to stop.
    $done = (int) $record['requestLogCheckedUID']; // Where an earlier pass got to.
    $last = max(0, $done - G2ML_LINK_ERASURE_LOG_OVERLAP); // A few rows again, in case one was saved late.

    while (microtime(true) < $deadline) // Batch by batch.
    {
        $rows  = g2ml_erasureSelect($db, $find, $types, array_merge($keyIds, [$named], $keyIds, [$creates, $bulk, $last, $end, $batchSize])); // The next batch.
        $blank = []; // The rows to empty.
        $read  = []; // The rows whose body must be read first.

        foreach ($rows as $row) // Each row read.
        {
            $last = (int) $row['requestUID']; // The next batch starts after this one.

            if ((int) $row['named'] === 1) // It named the link.
            {
                $blank[] = $last; // Empty it.
            }
            elseif ((int) $row['toRead'] === 1) // A create that may have asked for it.
            {
                $read[] = $last; // Look inside.
            }
        }

        g2ml_linkErasureBlankBodies($db, array_merge($blank, g2ml_linkErasureBodiesAskingFor($db, $read, $code))); // By primary key.

        if ($last > $done) // Further than before.
        {
            $done = $last; // Keep it.
            g2ml_erasureRun($db, 'UPDATE `tblLinkErasures` SET `requestLogCheckedUID` = ? WHERE `erasureUID` = ?', 'ii', [$done, (int) $record['erasureUID']]); // For the next pass.
        }

        if (count($rows) < $batchSize) // That was the last batch.
        {
            return true; // Finished.
        }
    }

    return false; // Out of time.
}

/**
 * Clear what is left of one erased link's history. Safe to run any number of
 * times. It is marked as finished only once nothing is left AND ten minutes
 * have passed, so that a click that was in progress is caught too.
 *
 * The first pass after those ten minutes walks the request log again from just
 * before the erasure: a row saved late can have a lower number than rows an
 * earlier pass had already gone by.
 *
 * @param  int       $erasureUID  The record.
 * @param  float     $deadline    microtime(true) value to stop by.
 * @param  int       $batchSize   Log and activity rows per statement.
 * @param  bool|null $failed      Set to true when a database error stopped it.
 * @param-out bool   $failed
 * @return bool                   True when the history is finished.
 */
function g2ml_linkErasureFinishHistory(int $erasureUID, float $deadline, int $batchSize = 500, ?bool &$failed = null): bool
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'data_rights.php'; // The statements that throw on error.

    $failed = false; // Nothing wrong yet.
    $db     = getDB(); // The connection.

    if ($db === null) // No database.
    {
        $failed = true; // Say it failed.

        return false; // Not finished.
    }

    try // Any database error is caught below.
    {
        $records = g2ml_erasureSelect( // Read the record.
            $db, // On the same connection.
            'SELECT *, (UTC_TIMESTAMP() >= DATE_ADD(`erasedAt`, INTERVAL ' . G2ML_LINK_ERASURE_SETTLE_MINUTES . ' MINUTE)) AS `settled` FROM `tblLinkErasures` WHERE `erasureUID` = ?', // With whether ten minutes have passed.
            'i', // Bind type.
            [$erasureUID] // Which one.
        );

        if (count($records) === 0) // No such erasure.
        {
            return false; // Nothing to finish.
        }

        $record = $records[0]; // The one.

        if ($record['historyErasedAt'] !== null) // Finished before.
        {
            return true; // Nothing more to do.
        }

        // The first request log row made shortly before the erasure.
        $first = (int) g2ml_erasureSelect($db, 'SELECT COALESCE(MIN(`requestUID`), 0) AS `first` FROM `tblAPIRequestLog` FORCE INDEX (`IDX_apireq_created`) WHERE `createdAt` >= DATE_SUB(?, INTERVAL ' . G2ML_LINK_ERASURE_LATE_LOG_SECONDS . ' SECOND)', 's', [$record['erasedAt']])[0]['first']; // 0 when there is none.

        // Counted on its own, so that a pass which then fails is still counted.
        // The same statement takes the walk back, once: only when ten minutes
        // have passed and no earlier attempt was made after that. (The database
        // sets the columns in this order, so the old attempt time is read.)
        // The ten minutes are tested inside this statement, against the same
        // clock that writes lastAttemptAt: tested earlier, a pass begun just
        // before they ended would write a later attempt time without having
        // gone back, and no pass after it would (#459).
        g2ml_erasureRun( // Run it, throwing on error.
            $db, // On the same connection.
            'UPDATE `tblLinkErasures` SET `attempts` = `attempts` + 1, ' // Count it.
            . '`requestLogCheckedUID` = IF(? = 1 AND UTC_TIMESTAMP() >= DATE_ADD(`erasedAt`, INTERVAL ' . G2ML_LINK_ERASURE_SETTLE_MINUTES . ' MINUTE) AND (`lastAttemptAt` IS NULL OR `lastAttemptAt` < DATE_ADD(`erasedAt`, INTERVAL ' . G2ML_LINK_ERASURE_SETTLE_MINUTES . ' MINUTE)), LEAST(`requestLogCheckedUID`, ?), `requestLogCheckedUID`), ' // Back, never forward.
            . '`lastAttemptAt` = UTC_TIMESTAMP() WHERE `erasureUID` = ?', // Note the time.
            'iii', // Bind types.
            [(int) ($first > 0), max(0, $first - 1), $erasureUID] // Whether there is somewhere to go back to, and where.
        );

        $record['requestLogCheckedUID'] = g2ml_erasureSelect($db, 'SELECT `requestLogCheckedUID` FROM `tblLinkErasures` WHERE `erasureUID` = ?', 'i', [$erasureUID])[0]['requestLogCheckedUID']; // Where to walk from.

        // Request bodies first, with half of the time, so that neither part can starve the other.
        $logDeadline = microtime(true) + (max(0.0, $deadline - microtime(true)) / 2); // Their half.
        $logDone     = g2ml_linkErasureClearRequestLog($db, $record, $logDeadline, $batchSize); // Request bodies.
        $rowsDone    = g2ml_linkErasureClearActivity($db, $record, $deadline, $batchSize); // Activity rows.

        if (!$logDone || !$rowsDone) // Out of time.
        {
            return false; // Carry on later.
        }

        if ((int) $record['settled'] !== 1) // A click may still arrive.
        {
            return false; // Finish after the settling time.
        }

        // The last pass: anything attached while the erasure was happening.
        $db->begin_transaction(); // So the tag rows stay locked while they are checked.
        g2ml_linkErasureRemoveRelated($db, (int) $record['urlUID']); // Rows added since.
        $db->commit(); // Kept.
        g2ml_erasureRun($db, 'UPDATE `tblShortURLs` SET `lastClickAt` = NULL WHERE `urlUID` = ? AND `erasedAt` IS NOT NULL', 'i', [(int) $record['urlUID']]); // A click in progress may have set it.
        g2ml_erasureRun($db, 'UPDATE `tblLinkErasures` SET `historyErasedAt` = UTC_TIMESTAMP() WHERE `erasureUID` = ?', 'i', [$erasureUID]); // Done.

        return true; // Finished.
    }
    catch (\Throwable $error) // Anything that went wrong.
    {
        $failed = true; // Try again later.
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_linkErasureFinishHistory failed for erasure ' . $erasureUID . ': ' . $error->getMessage()); // For the operator.

        try // The connection may be gone.
        {
            $db->rollback(); // Harmless outside a transaction.
        }
        catch (\Throwable $rollbackError) // Rolling back failed too.
        {
            g2ml_serverLog('[Go2My.Link] ERROR: g2ml_linkErasureFinishHistory could not roll back: ' . $rollbackError->getMessage()); // Say so.
        }

        return false; // Not finished.
    }
}

/**
 * The timed job's part: carry on with histories that are not finished, the
 * ones tried longest ago first.
 *
 * @param  float $deadline  microtime(true) value to stop by.
 * @param  int   $limit     The most erasures to work on.
 * @return array<string, mixed>  {finished, partial (more are waiting than this run took, or
 *                               the time ran out); error when one failed} or {skipped}.
 */
function g2ml_linkErasureFinishPending(float $deadline, int $limit = 50): array
{
    if (!g2ml_linkErasureReady()) // Nothing can have been erased.
    {
        return ['skipped' => 'no_table', 'partial' => false]; // Before the migration.
    }

    $report  = ['finished' => 0, 'partial' => false]; // What is reported.
    $pending = dbSelect('SELECT `erasureUID` FROM `tblLinkErasures` WHERE `historyErasedAt` IS NULL ORDER BY `lastAttemptAt`, `erasureUID` LIMIT ?', 'i', [$limit + 1]); // Tried longest ago first, and one more to see if any are left.

    if ($pending === false) // Could not be read.
    {
        $report['error'] = 'query_failed'; // Say so.

        return $report; // Stop here.
    }

    if (count($pending) > $limit) // More than one run takes.
    {
        $pending           = array_slice($pending, 0, $limit); // This run's.
        $report['partial'] = true; // The rest wait.
    }

    foreach ($pending as $row) // One at a time.
    {
        if (microtime(true) >= $deadline) // Out of time.
        {
            $report['partial'] = true; // The rest waits.
            break; // Stop.
        }

        $failed = false; // Set by the call.

        if (g2ml_linkErasureFinishHistory((int) $row['erasureUID'], $deadline, 500, $failed)) // Finished this one?
        {
            $report['finished'] = $report['finished'] + 1; // Count it.
        }

        if ($failed) // Say so in the job's report.
        {
            $report['error'] = 'history_failed'; // Counted as a failure.
        }
    }

    if (count($pending) > $report['finished'] && microtime(true) >= $deadline) // The time ran out with some not finished.
    {
        $report['partial'] = true; // Some may be left.
    }

    return $report; // The job's figures.
}
