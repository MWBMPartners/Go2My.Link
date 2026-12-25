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
 * 🔁 Go2My.Link — Safe retries: the Idempotency-Key header (#440)
 * ============================================================================
 *
 * A program that sends a create call and loses the reply cannot know whether
 * the link was made. If it sends the call with a name of its own (the
 * Idempotency-Key header), sending it again gives the same answer and makes
 * nothing new.
 *
 * HOW IT WORKS
 *   - A name belongs to one API key and lasts 24 hours.
 *   - While a call with a name is running, it holds a database lock made from
 *     the key and the name. A row that says "running" while nobody holds that
 *     lock therefore belongs to a call that stopped part-way.
 *   - The row is claimed by inserting it; a unique key over (API key, name)
 *     stops two calls claiming one name even without the lock.
 *   - Only successful replies are kept. A refusal or a 503 frees the name. An
 *     unexpected fault (500) does not, because the link may have been made; nor
 *     does a database connection lost while a link was being saved.
 *   - A call that has ended is answered from its row without taking the lock.
 *   - Rows are never deleted. After 24 hours, or when the name is freed, the
 *     name is taken off the row (activeKeyHash becomes NULL), the request's
 *     fingerprint is blanked and the stored reply is emptied. The reply is also emptied when its link or its owner's
 *     account is erased, because it holds web addresses.
 *   - Neither the header's value nor the request body is stored: only a
 *     fingerprint (SHA-256) of each.
 *
 * Table tblAPIIdempotency: schema/067_api_idempotency.sql (migration 067).
 * Without it, a call that sends the header is refused with 503: the header is
 * never ignored.
 *
 * Dependencies: db_query.php (the lock, claim and store); data_rights.php (the
 * two erasure functions, which run inside an erasure's transaction).
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @since      #440
 *
 * 📖 References:
 *     - GET_LOCK: https://dev.mysql.com/doc/refman/8.4/en/locking-functions.html
 *     - The header: https://datatracker.ietf.org/doc/draft-ietf-httpapi-idempotency-key-header/
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
$g2mlGuardScriptPath = ''; // Not reported: treat it as empty so the guard does nothing.
if (isset($_SERVER['SCRIPT_FILENAME'])) // The web server told us which script is running.
{
    $g2mlGuardScriptPath = (string) $_SERVER['SCRIPT_FILENAME']; // Use the reported path.
}
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__)) // Asked for directly.
{
    header('Location: https://go2my.link'); // Send them away.
    exit; // Nothing more.
}
unset($g2mlGuardScriptPath); // Keep the global scope clean.

/**
 * The name of the database lock a running call holds, worked out in SQL from
 * "key number|fingerprint of the name". It includes the database's name because
 * lock names are shared by the whole database server, and it is hashed to stay
 * within the 64-character limit.
 */
const G2ML_API_IDEMPOTENCY_LOCK_NAME_SQL = "CONCAT('g2ml_idem_', LEFT(SHA2(CONCAT(DATABASE(), '|', ?), 256), 40))"; // 50 characters.

/**
 * How long a caller is told to wait while the first call is still running.
 */
const G2ML_API_IDEMPOTENCY_RETRY_SECONDS = 5; // Seconds.

/**
 * Whether an Idempotency-Key header's value may be used: 1 to 255 visible ASCII
 * characters, with no spaces. Pure.
 *
 * @param  string $name  The header's value.
 * @return bool
 */
function g2ml_apiIdempotencyNameValid(string $name): bool // Yes or no.
{
    return preg_match('/^[\x21-\x7E]{1,255}$/D', $name) === 1; // From "!" to "~".
}

/**
 * A fingerprint of what a call asks for: its route and its body. Two bodies
 * that differ only in spacing or in the order of an object's fields are the
 * same request. Pure.
 *
 * @param  string               $route    The route, such as "urls".
 * @param  array<mixed>         $body     The decoded body.
 * @param  string               $rawBody  The body as sent, used if it cannot be rewritten.
 * @return string                         64 hexadecimal characters.
 */
function g2ml_apiIdempotencyRequestHash(string $route, array $body, string $rawBody): string // The fingerprint.
{
    $written = json_encode(_g2ml_apiIdempotencySorted($body)); // One way of writing it.

    if ($written === false) // It cannot be rewritten.
    {
        $written = $rawBody; // Compare what was sent.
    }

    return hash('sha256', $route . "\n" . $written); // Route and body together.
}

/**
 * A value with every object's fields in name order. Lists keep their order.
 *
 * @param  mixed $value  A decoded JSON value.
 * @return mixed
 */
function _g2ml_apiIdempotencySorted(mixed $value): mixed // The same value, sorted.
{
    if (!is_array($value)) // A plain value.
    {
        return $value; // As it is.
    }

    if (!array_is_list($value)) // An object: the order of its fields means nothing.
    {
        ksort($value, SORT_STRING); // By name.
    }

    foreach ($value as $key => $inner) // Each value inside.
    {
        $value[$key] = _g2ml_apiIdempotencySorted($inner); // Sorted too.
    }

    return $value; // The sorted copy.
}

/**
 * Claim a name for one call, or say what to answer instead.
 *
 * When 'state' is 'claimed', the lock is held: run the call, then call one of
 * g2ml_apiIdempotencyStore(), ...Release() or ...Unfinished(), which let go.
 * Every other state holds nothing.
 *
 * @param  int    $apiKeyUID    The key.
 * @param  string $name         The header's value, already checked.
 * @param  string $requestHash  g2ml_apiIdempotencyRequestHash().
 * @return array{state: string, uid: int, lock: string, status: int, data: mixed}
 *         state is 'claimed', 'replay' (status and data hold the reply),
 *         'reused' (another request used the name), 'in_progress', 'unfinished'
 *         (the first call stopped part-way), 'removed' (the stored reply was
 *         erased) or 'unreadable'.
 */
#[\NoDiscard('the call may run only when state is claimed')]
function g2ml_apiIdempotencyOpen(int $apiKeyUID, string $name, string $requestHash): array // The answer.
{
    $keyHash  = hash('sha256', $name); // The name itself is never stored.
    $lockName = $apiKeyUID . '|' . $keyHash; // What the lock is made from.
    $gate     = ['state' => 'unreadable', 'uid' => 0, 'lock' => '', 'status' => 0, 'data' => null]; // Refused until proved otherwise.

    // A call that has ended is answered from its row, without the lock: a repeat
    // holding the lock would otherwise make the next one look "still running".
    $row = _g2ml_apiIdempotencyRow($apiKeyUID, $keyHash); // What the name holds now.

    if ($row === false) // It could not be read.
    {
        return $gate; // Refused.
    }

    if (is_array($row) && (int) $row['expired'] !== 1 && ($row['state'] !== 'running' || !hash_equals((string) $row['requestHash'], $requestHash))) // Nothing to wait for.
    {
        return _g2ml_apiIdempotencyAnswer($gate, $row, $requestHash); // Answered from the row.
    }

    $lock = dbSelectOne('SELECT GET_LOCK(' . G2ML_API_IDEMPOTENCY_LOCK_NAME_SQL . ', 0) AS `gotLock`', 's', [$lockName]); // No waiting.

    if (!is_array($lock) || $lock['gotLock'] === null) // The lock could not be asked for.
    {
        return $gate; // Refused.
    }

    if ((int) $lock['gotLock'] !== 1) // Another call holds it now.
    {
        $gate['state'] = 'in_progress'; // Still running.

        return $gate; // Come back shortly.
    }

    $gate['lock'] = $lockName; // Held.
    $gate         = _g2ml_apiIdempotencyClaim($gate, $apiKeyUID, $keyHash, $requestHash); // Read the row, or insert one.

    if ($gate['state'] !== 'claimed') // Nothing will run.
    {
        g2ml_apiIdempotencyClose($gate); // Let go.
        $gate['lock'] = ''; // Nothing held.
    }

    return $gate; // The answer.
}

/**
 * The row that holds a name for a key.
 *
 * @param  int    $apiKeyUID  The key.
 * @param  string $keyHash    The fingerprint of the name.
 * @return array<string, mixed>|null|false  The row, null when the name is free,
 *                                          false when it cannot be read.
 */
function _g2ml_apiIdempotencyRow(int $apiKeyUID, string $keyHash): array|null|false // One row.
{
    return dbSelectOne( // The row that holds the name.
        'SELECT `idempotencyUID`, `requestHash`, `state`, `statusCode`, `replyData`, `expiresAt` <= NOW() AS `expired` ' // What it says.
        . 'FROM `tblAPIIdempotency` WHERE `apiKeyUID` = ? AND `activeKeyHash` = ? LIMIT 1', // This key and name.
        'is', // Bind types.
        [$apiKeyUID, $keyHash] // Values.
    );
}

/**
 * What to answer for a name that is already taken. Nothing is ever run.
 *
 * The row may say "running" only when the caller holds the name's lock, or when
 * the request differs from the row's.
 *
 * @param  array{state: string, uid: int, lock: string, status: int, data: mixed} $gate  The answer so far.
 * @param  array<string, mixed> $row          From _g2ml_apiIdempotencyRow(), not expired.
 * @param  string               $requestHash  This call's fingerprint.
 * @return array{state: string, uid: int, lock: string, status: int, data: mixed}
 */
function _g2ml_apiIdempotencyAnswer(array $gate, array $row, string $requestHash): array // From the row.
{
    if (!hash_equals((string) $row['requestHash'], $requestHash)) // A different request.
    {
        $gate['state'] = 'reused'; // Refused.

        return $gate; // Nothing runs.
    }

    if ($row['state'] === 'done') // It finished.
    {
        $gate['state'] = 'removed'; // Unless the reply is still there.

        if ($row['replyData'] !== null) // Still stored.
        {
            $data = json_decode((string) $row['replyData'], true); // As it was answered.

            if (is_array($data)) // Readable.
            {
                $gate['state']  = 'replay'; // Answer it again.
                $gate['status'] = (int) $row['statusCode']; // The same status.
                $gate['data']   = $data; // The same data.
            }
        }

        return $gate; // Nothing runs.
    }

    // It says "running" and we hold the lock, so that call has stopped; or
    // it ended with an unknown outcome. Either way, nothing is run again.
    if ($row['state'] === 'running') // Not marked yet.
    {
        dbUpdate("UPDATE `tblAPIIdempotency` SET `state` = 'unfinished' WHERE `idempotencyUID` = ? AND `state` = 'running'", 'i', [(int) $row['idempotencyUID']]); // Say so on the row.
    }

    $gate['state'] = 'unfinished'; // The caller must check for itself.

    return $gate; // Nothing runs.
}

/**
 * The work of g2ml_apiIdempotencyOpen() while the name's lock is held. The row
 * is read before one is inserted, so that a repeat logs no duplicate-key error.
 *
 * @param  array{state: string, uid: int, lock: string, status: int, data: mixed} $gate  The answer so far.
 * @return array{state: string, uid: int, lock: string, status: int, data: mixed}
 */
function _g2ml_apiIdempotencyClaim(array $gate, int $apiKeyUID, string $keyHash, string $requestHash): array // Read or insert.
{
    for ($attempt = 1; $attempt <= 3; $attempt++) // Again after setting an old row aside, or losing a race.
    {
        $row = _g2ml_apiIdempotencyRow($apiKeyUID, $keyHash); // What the name holds.

        if ($row === false) // It could not be read.
        {
            return $gate; // Unreadable.
        }

        if ($row === null) // The name is free.
        {
            $inserted = dbInsert( // Claim it.
                'INSERT INTO `tblAPIIdempotency` (`apiKeyUID`, `keyHash`, `activeKeyHash`, `requestHash`, `state`, `createdAt`, `expiresAt`) ' // A new row.
                . "VALUES (?, ?, ?, ?, 'running', NOW(), DATE_ADD(NOW(), INTERVAL 24 HOUR))", // Kept for a day.
                'isss', // Bind types.
                [$apiKeyUID, $keyHash, $keyHash, $requestHash] // Values.
            );

            if (is_int($inserted)) // Ours.
            {
                $gate['state'] = 'claimed'; // The call may run.
                $gate['uid']   = $inserted; // Its row.

                return $gate; // With the lock held.
            }

            if (dbLastErrno() !== 1062) // Not "already there": the table cannot be written.
            {
                return $gate; // Unreadable.
            }

            continue; // Somebody else's row: read it.
        }

        if ((int) $row['expired'] !== 1) // Still taken.
        {
            return _g2ml_apiIdempotencyAnswer($gate, $row, $requestHash); // Nothing runs.
        }

        $freed = dbUpdate( // Over a day old: take the name off it, and empty it.
            "UPDATE `tblAPIIdempotency` SET `activeKeyHash` = NULL, `requestHash` = '', `replyData` = NULL, `emptiedAt` = NOW() WHERE `idempotencyUID` = ?", // The row stays.
            'i', // Bind type.
            [(int) $row['idempotencyUID']] // This row.
        );

        if ($freed === false) // Could not.
        {
            return $gate; // Unreadable.
        }
    }

    return $gate; // Unreadable.
}

/**
 * Keep a successful reply, and let go of the name's lock.
 *
 * If it cannot be kept, the row stays "running" and a repeat is answered
 * "unfinished": the call is never run twice. The same happens, on purpose, when
 * a bulk row's outcome is unknown (a lost database connection).
 *
 * @param  array{state: string, uid: int, lock: string, status: int, data: mixed} $gate  From g2ml_apiIdempotencyOpen().
 * @param  string $orgHandle  The key's organisation.
 * @param  mixed  $data       The reply's "data".
 * @param  int    $status     The reply's status.
 * @return void
 */
function g2ml_apiIdempotencyStore(array $gate, string $orgHandle, mixed $data, int $status): void // Keep it.
{
    if (is_array($data) && isset($data['results'])) // A bulk create.
    {
        foreach ($data['results'] as $result) // Each row.
        {
            if (isset($result['error_code']) && $result['error_code'] === 'create_outcome_unknown') // A link that may exist.
            {
                g2ml_apiIdempotencyUnfinished($gate, $status); // Never replayed as finished: check first.

                return; // Done, and the lock let go.
            }
        }
    }

    $written = json_encode($data); // As text.

    if ($written !== false) // It can be kept.
    {
        // The reply is saved first and marked "done" last: a repeat reads a
        // "done" row without the lock, so it must not see one until the check
        // for an erased link is over.
        $saved = dbUpdate( // The reply.
            'UPDATE `tblAPIIdempotency` SET `statusCode` = ?, `replyData` = ? ' // Kept.
            . 'WHERE `idempotencyUID` = ? AND `apiKeyUID` IS NOT NULL AND `emptiedAt` IS NULL', // Not one erased meanwhile.
            'isi', // Bind types.
            [$status, $written, $gate['uid']] // Values.
        );

        if ($saved !== false) // It is there.
        {
            if (!_g2ml_apiIdempotencyEmptyIfErased($gate['uid'], $orgHandle, $data)) // Not checked, or not emptied.
            {
                g2ml_apiIdempotencyUnfinished($gate, $status); // Never replayed, and never said to be "removed".

                return; // Done, and the lock let go.
            }

            dbUpdate( // Finished.
                "UPDATE `tblAPIIdempotency` SET `state` = 'done', `finishedAt` = NOW() " // Now it may be replayed.
                . 'WHERE `idempotencyUID` = ? AND `apiKeyUID` IS NOT NULL AND `statusCode` IS NOT NULL', // Only when the reply was saved.
                'i', // Bind type.
                [$gate['uid']] // Value.
            );
        }
    }

    g2ml_apiIdempotencyClose($gate); // The next call may look.
}

/**
 * Empty a reply just stored when one of its links has been erased meanwhile: a
 * long bulk call can outlast the erasure of its first link. A reply whose links
 * cannot be checked is emptied too, because it may hold an erased address.
 *
 * @param  int    $uid        The row.
 * @param  string $orgHandle  The key's organisation.
 * @param  mixed  $data       The reply's "data".
 * @return bool              True when the row may be marked "done"; false when
 *                           the links could not be checked, or an erased
 *                           link's reply could not be emptied.
 */
function _g2ml_apiIdempotencyEmptyIfErased(int $uid, string $orgHandle, mixed $data): bool // Check the links.
{
    if (!function_exists('g2ml_linkErasureReady') || !g2ml_linkErasureReady()) // Nothing can be erased without migration 064.
    {
        return true; // Nothing to check.
    }

    $codes = []; // The links named in the reply.
    $rows  = [$data]; // A single create.

    if (is_array($data) && isset($data['results'])) // A bulk create.
    {
        $rows = $data['results']; // One entry per row.
    }

    foreach ($rows as $row) // Each entry.
    {
        if (is_array($row) && isset($row['short_code'])) // It made a link.
        {
            $codes[] = (string) $row['short_code']; // Its code.
        }
    }

    if ($codes === []) // No links.
    {
        return true; // Nothing to check.
    }

    $marks  = implode(', ', array_fill(0, count($codes), '?')); // One placeholder each.
    $erased = dbSelectOne( // Is any of them erased?
        'SELECT `urlUID` FROM `tblShortURLs` WHERE `orgHandle` = ? AND `shortCode` IN (' . $marks . ') AND `erasedAt` IS NOT NULL LIMIT 1 LOCK IN SHARE MODE', // Waits for an erasure that has not finished saving.
        's' . str_repeat('s', count($codes)), // Bind types.
        array_merge([$orgHandle], $codes) // Values.
    );

    if ($erased === null) // None is erased.
    {
        return true; // The reply stays.
    }

    $emptied = dbUpdate('UPDATE `tblAPIIdempotency` SET `replyData` = NULL, `emptiedAt` = NOW() WHERE `idempotencyUID` = ?', 'i', [$uid]); // One is, or may be: keep nothing.

    if ($erased === false) // Not checked: "removed" might be untrue.
    {
        return false; // Leave it unfinished.
    }

    return $emptied !== false; // "Done" only when the address has gone.
}

/**
 * Free the name after a refusal or a 503, and let go of its lock. The row is
 * kept.
 *
 * @param  array{state: string, uid: int, lock: string, status: int, data: mixed} $gate  From g2ml_apiIdempotencyOpen().
 * @param  int $status  The status answered.
 * @return void
 */
function g2ml_apiIdempotencyRelease(array $gate, int $status): void // Nothing was made.
{
    dbUpdate( // The name may be used again.
        "UPDATE `tblAPIIdempotency` SET `state` = 'released', `activeKeyHash` = NULL, `requestHash` = '', `statusCode` = ?, `finishedAt` = NOW() WHERE `idempotencyUID` = ?", // The row stays.
        'ii', // Bind types.
        [$status, $gate['uid']] // Values.
    );
    g2ml_apiIdempotencyClose($gate); // Let go.
}

/**
 * Mark a call that ended in an unexpected fault, and let go of the lock. The
 * name stays taken for its 24 hours, because a link may have been made.
 *
 * @param  array{state: string, uid: int, lock: string, status: int, data: mixed} $gate  From g2ml_apiIdempotencyOpen().
 * @param  int $status  The status answered.
 * @return void
 */
function g2ml_apiIdempotencyUnfinished(array $gate, int $status): void // Unknown outcome.
{
    dbUpdate( // Say so.
        "UPDATE `tblAPIIdempotency` SET `state` = 'unfinished', `statusCode` = ?, `finishedAt` = NOW() WHERE `idempotencyUID` = ?", // The name stays.
        'ii', // Bind types.
        [$status, $gate['uid']] // Values.
    );
    g2ml_apiIdempotencyClose($gate); // Let go.
}

/**
 * Let go of a name's lock. Safe when none is held.
 *
 * @param  array{state: string, uid: int, lock: string, status: int, data: mixed} $gate  From g2ml_apiIdempotencyOpen().
 * @return void
 */
function g2ml_apiIdempotencyClose(array $gate): void // Release.
{
    if ($gate['lock'] === '') // Nothing held.
    {
        return; // Nothing to do.
    }

    dbSelectOne('SELECT RELEASE_LOCK(' . G2ML_API_IDEMPOTENCY_LOCK_NAME_SQL . ') AS `released`', 's', [$gate['lock']]); // The same name.
}

// ============================================================================
// 🧽 Emptying stored replies
// ============================================================================

/**
 * Whether the table is there (migration 067). Asked on the given connection, so
 * that an erasure's transaction can skip it on a database without the table.
 *
 * @param  mysqli $db
 * @return bool
 */
function g2ml_apiIdempotencyTableExists(mysqli $db): bool // Yes or no.
{
    $found = g2ml_erasureSelect($db, "SELECT COUNT(*) AS `n` FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblAPIIdempotency'"); // Look it up.

    return (int) $found[0]['n'] === 1; // There or not.
}

/**
 * Empty every stored reply that names one link, inside the erasure's
 * transaction (link_erasure.php). Errors are thrown, so that nothing is erased
 * while a stored reply still holds its address.
 *
 * The match ignores capitals, as the database does, so it can empty the reply
 * for a code that differs only in capitals. That only costs a repeat its
 * replay.
 *
 * @param  mysqli $db         The erasure's connection.
 * @param  string $orgHandle  The link's organisation.
 * @param  string $code       The link's code.
 * @return void
 */
function g2ml_apiIdempotencyEmptyForLink(mysqli $db, string $orgHandle, string $code): void // For an erased link.
{
    if (!g2ml_apiIdempotencyTableExists($db)) // Before migration 067.
    {
        return; // Nothing is stored.
    }

    $text = '%"short_code":"' . addcslashes($code, '\\%_') . '"%'; // How the reply writes it, taken literally.

    g2ml_erasureRun( // Empty them.
        $db, // Inside the transaction.
        'UPDATE `tblAPIIdempotency` AS `i` INNER JOIN `tblAPIKeys` AS `k` ON `k`.`apiKeyUID` = `i`.`apiKeyUID` ' // Each reply's key.
        . 'SET `i`.`replyData` = NULL, `i`.`emptiedAt` = NOW() ' // Emptied, not deleted.
        . 'WHERE `k`.`orgHandle` = ? AND `i`.`activeKeyHash` IS NOT NULL AND `i`.`replyData` LIKE ?', // This organisation's live replies naming it.
        'ss', // Bind types.
        [$orgHandle, $text] // Values.
    );
}

/**
 * Empty every stored reply made by one person's keys, inside account erasure
 * (data_rights.php). Run it before the keys are removed.
 *
 * @param  mysqli $db       The erasure's connection.
 * @param  int    $userUID  The person.
 * @return void
 */
function g2ml_apiIdempotencyEmptyForOwner(mysqli $db, int $userUID): void // For an erased account.
{
    if (!g2ml_apiIdempotencyTableExists($db)) // Before migration 067.
    {
        return; // Nothing is stored.
    }

    g2ml_erasureRun( // Empty them.
        $db, // Inside the transaction.
        'UPDATE `tblAPIIdempotency` AS `i` INNER JOIN `tblAPIKeys` AS `k` ON `k`.`apiKeyUID` = `i`.`apiKeyUID` ' // Each reply's key.
        . 'SET `i`.`replyData` = NULL, `i`.`activeKeyHash` = NULL, `i`.`requestHash` = \'\', `i`.`emptiedAt` = NOW() WHERE `k`.`userUID` = ?', // Theirs.
        'i', // Bind type.
        [$userUID] // The person.
    );
}

/**
 * The timed job's part: take the name off rows over 24 hours old and empty
 * their replies. No row is deleted.
 *
 * @param  int   $batchSize  How many rows at a time.
 * @param  float $deadline   Stop by this time (microtime).
 * @return array{emptied: int, partial: bool, error?: string}
 */
function g2ml_apiIdempotencyEmptyExpired(int $batchSize, float $deadline): array // What was done.
{
    $report = ['emptied' => 0, 'partial' => false]; // Nothing yet.
    $there  = dbSelectOne("SELECT COUNT(*) AS `n` FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblAPIIdempotency'"); // Migration 067?

    if (!is_array($there) || (int) $there['n'] !== 1) // No table.
    {
        return $report; // Nothing to do.
    }

    while (true) // A batch at a time.
    {
        $changed = dbUpdate( // The oldest first.
            "UPDATE `tblAPIIdempotency` SET `activeKeyHash` = NULL, `requestHash` = '', `replyData` = NULL, `emptiedAt` = NOW() " // Empty it.
            . 'WHERE `activeKeyHash` IS NOT NULL AND `expiresAt` <= NOW() ORDER BY `idempotencyUID` LIMIT ' . max(1, $batchSize) // Over a day old.
        );

        if ($changed === false) // Could not.
        {
            $report['error'] = 'Stored API replies could not be emptied.'; // Counted as a failure.

            return $report; // Stop.
        }

        $report['emptied'] += $changed; // So far.

        if ($changed < $batchSize) // No more.
        {
            return $report; // Done.
        }

        if (microtime(true) >= $deadline) // Out of time.
        {
            $report['partial'] = true; // More next time.

            return $report; // Stop.
        }
    }
}
