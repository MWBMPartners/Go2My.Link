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
 * 🔑 Go2My.Link — Telling people about API keys (#438)
 * ============================================================================
 *
 * When a key is made or withdrawn on the dashboard, it is written to the
 * activity log (a security record) and e-mailed:
 *
 *   - to every active administrator of the organisation;
 *   - for the shared '[default]' organisation, only to the key's owner,
 *     because strangers share it. The database says what counts as '[default]'.
 *
 * At most 20 keys made and 20 withdrawn are e-mailed about in one clock hour,
 * for each organisation (for each owner in '[default]'). Only the e-mails are
 * capped: every key is still made or withdrawn, and every record written. When a
 * record cannot be written, that e-mail is sent whatever the count, so the
 * person is not left with neither.
 *
 *   - g2ml_apiKeyRecordNotice()  writes the record
 *   - g2ml_apiKeyEmailNotice()   keeps the e-mail for the front controller
 *   - g2ml_apiKeyTell()          does both, and never throws
 *
 * Neither the key nor its stored fingerprint is ever read here, so neither can
 * reach a record or an e-mail. A record or e-mail that fails never undoes the
 * change the person made.
 *
 * Dependencies: db_query.php, activity_logger.php, admin_account_events.php;
 * email.php for sending; security.php for g2ml_words().
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @since      #438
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

/**
 * The most keys made (and, counted apart, withdrawn) e-mailed about in one hour.
 */
const G2ML_API_KEY_MAILS_PER_HOUR = 20;

require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php'; // The server log, addresses masked.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'admin_account_events.php'; // How e-mails are sent; also loads the role rules.

/**
 * Whether migration 066 has added the two "withdrawn" columns.
 *
 * @param  mysqli $db  The connection to ask on.
 * @return bool
 */
function g2ml_apiKeyWithdrawalColumnsExist(mysqli $db): bool
{
    // Both columns are added by the one migration.
    $result = $db->query("SELECT COUNT(*) AS `found` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblAPIKeys' AND `COLUMN_NAME` IN ('revokedAt', 'revokedByUserUID')");

    if (!$result instanceof mysqli_result) // Could not be asked.
    {
        return false; // Leave the columns alone.
    }

    $row = $result->fetch_assoc(); // The one row.
    $result->free(); // Done with it.

    return is_array($row) && (int) $row['found'] === 2; // Both are there.
}

/**
 * Words for an e-mail: the translation, or the English built in here when the
 * seed has not been applied.
 *
 * @param  string                $key      Translation name.
 * @param  string                $english  The words to fall back on.
 * @param  array<string, string> $values   What to put in the {name} places.
 * @return string
 */
function _g2ml_apiKeyWords(string $key, string $english, array $values = []): string
{
    $text = g2ml_words($key, $english, $values); // The translation, if there is one.

    if ($text !== $key) // There was one (or no translator is loaded).
    {
        return $text; // Use it.
    }

    // Put each value in place of its {name} marker.
    foreach ($values as $name => $value) // Each value.
    {
        $english = str_replace('{' . $name . '}', (string) $value, $english); // Filled in.
    }

    return $english; // The built-in words.
}

/**
 * Put text somebody typed on one line: each run of line breaks and control
 * characters becomes one space, so it cannot add lines of its own to an e-mail.
 *
 * @param  string $text  What was typed.
 * @return string
 */
function _g2ml_apiKeyOneLine(string $text): string
{
    $clean = preg_replace('/[\p{Cc}\p{Zl}\p{Zp}]+/u', ' ', $text); // Control characters and Unicode line ends.

    if ($clean === null) // Not valid UTF-8, so take it byte by byte.
    {
        $clean = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text); // The plain control characters.
    }

    return $clean; // One line.
}

/**
 * Is this the shared '[default]' organisation? The database decides, because it
 * ignores capitals, accents and trailing spaces in a handle and PHP does not
 * (#453). When it cannot say, the answer is yes, so that strangers are never
 * e-mailed.
 *
 * @param  string $orgHandle  The handle.
 * @return bool
 */
function g2ml_apiKeyOrgIsShared(string $orgHandle): bool
{
    $row = dbSelectOne("SELECT (`orgHandle` = '[default]') AS `isShared` FROM `tblOrganisations` WHERE `orgHandle` = ?", 's', [$orgHandle]); // Compared as the column compares.

    if (!is_array($row)) // Could not be read, or no such organisation.
    {
        return true; // Tell only the owner.
    }

    return (int) $row['isShared'] === 1; // The database's answer.
}

/**
 * Which e-mail of its kind this would be in the present clock hour, counted
 * from the security records. Only for a key whose own record was written, which
 * is then one of those counted.
 *
 * @param  string $event     'created' or 'revoked'.
 * @param  array  $facts     From g2ml_apiKeyNoticeFacts().
 * @param  bool   $isShared  Counted for the owner instead of the organisation.
 * @return array{number: int, until: string}|null  The place in the hour, and when
 *                           the hour ends (HH:00, UTC). Null when the count cannot be taken.
 */
function g2ml_apiKeyNoticeNumber(string $event, array $facts, bool $isShared): ?array
{
    $action = 'api_key_revoked'; // Withdrawals are counted apart...

    if ($event === 'created') // ...from new keys.
    {
        $action = 'api_key_created'; // Their records.
    }

    $sinceHour = "`createdAt` >= DATE_FORMAT(NOW(), '%Y-%m-%d %H:00:00')"; // The present clock hour.
    $join      = ''; // An organisation needs no other table.
    $whose     = ''; // And no other condition.
    $types     = 'sssi'; // Action, organisation, then action and key again.
    $values    = [$action, $facts['orgHandle']]; // The first two.

    if ($isShared) // Each owner has their own count.
    {
        $join     = ' INNER JOIN `tblAPIKeys` AS `k` ON `k`.`apiKeyUID` = `l`.`apiKeyUID`'; // To find the owner.
        $whose    = ' AND `k`.`userUID` = ?'; // Only theirs.
        $types    = 'ssisi'; // With the owner's number in the middle.
        $values[] = $facts['ownerUID']; // Whose.
    }

    $values[] = $action; // For this key's own record.
    $values[] = $facts['apiKeyUID']; // Which key.

    // Records up to this key's own, so two made at once get different numbers.
    $row = dbSelectOne('SELECT COUNT(*) AS `number`, DATE_FORMAT(DATE_ADD(NOW(), INTERVAL 1 HOUR), \'%H:00\') AS `until` FROM `tblActivityLog` AS `l`' . $join . ' WHERE `l`.`logAction` = ? AND `l`.' . $sinceHour . ' AND `l`.`orgHandle` = ?' . $whose . ' AND `l`.`logUID` <= COALESCE((SELECT MAX(`logUID`) FROM `tblActivityLog` WHERE `logAction` = ? AND `apiKeyUID` = ? AND ' . $sinceHour . '), 18446744073709551615)', $types, $values);

    if (!is_array($row)) // Could not be counted.
    {
        return null; // Say so.
    }

    return ['number' => (int) $row['number'], 'until' => (string) $row['until']]; // Its place in the hour, and when that ends.
}

/**
 * The details of a key that may be recorded and e-mailed. The fingerprint of
 * the key is never read.
 *
 * @param  int    $apiKeyUID  The key.
 * @param  string $orgHandle  Its organisation.
 * @return array{apiKeyUID: int, ownerUID: int, orgHandle: string, keyStart: string, keyName: string, permissions: array<int, string>, expiresAt: string}
 */
function g2ml_apiKeyNoticeFacts(int $apiKeyUID, string $orgHandle): array
{
    // Only these columns: never `apiKey`.
    $row = dbSelectOne('SELECT `userUID`, `apiKeyPrefix`, `keyName`, `permissions`, `expiresAt` FROM `tblAPIKeys` WHERE `apiKeyUID` = ? AND `orgHandle` = ?', 'is', [$apiKeyUID, $orgHandle]);

    // What is said when the key cannot be read: its number and organisation.
    $facts = ['apiKeyUID' => $apiKeyUID, 'ownerUID' => 0, 'orgHandle' => $orgHandle, 'keyStart' => '', 'keyName' => '', 'permissions' => [], 'expiresAt' => ''];

    if (!is_array($row)) // Could not be read.
    {
        g2ml_serverLog('[Go2My.Link] ERROR: the details of API key ' . $apiKeyUID . ' could not be read for its record and e-mail.'); // Written down.

        return $facts; // The little that is known.
    }

    $permissions = json_decode((string) $row['permissions'], true); // Stored as JSON.

    if (!is_array($permissions)) // Not a list.
    {
        $permissions = []; // None.
    }

    $facts['ownerUID']    = (int) $row['userUID']; // Whose key it is.
    $facts['keyStart']    = 'g2ml_' . (string) $row['apiKeyPrefix']; // The start of the key, which is no secret.
    $facts['keyName']     = (string) $row['keyName']; // What the person called it.
    $facts['permissions'] = array_values(array_map('strval', $permissions)); // What it may do.
    $facts['expiresAt']   = (string) $row['expiresAt']; // Empty when it never expires.

    return $facts; // All of it.
}

/**
 * Write the security record of a key made or withdrawn.
 *
 * @param  string $event     'created' or 'revoked'.
 * @param  array  $facts     From g2ml_apiKeyNoticeFacts().
 * @param  int    $actorUID  Who did it.
 * @return bool             Whether it was written.
 */
function g2ml_apiKeyRecordNotice(string $event, array $facts, int $actorUID): bool
{
    $context = [ // What the record holds.
        'orgHandle' => $facts['orgHandle'], // Whose key.
        'userUID'   => $actorUID, // Who did it.
        'apiKeyUID' => $facts['apiKeyUID'], // Which key.
        'logData'   => [ // Never the key or its fingerprint.
            'apiKeyUID'   => $facts['apiKeyUID'], // Again, so it stays if the column is emptied.
            'keyStart'    => $facts['keyStart'], // The start of the key.
            'keyName'     => $facts['keyName'], // Its name.
            'permissions' => $facts['permissions'], // What it may do.
            'expiresAt'   => $facts['expiresAt'], // Until when.
        ],
    ];

    // The names are written out, so the list of security records can be checked.
    if ($event === 'created') // A new key.
    {
        return logActivity('api_key_created', 'success', 200, $context); // Recorded.
    }

    return logActivity('api_key_revoked', 'success', 200, $context); // A withdrawn key.
}

/**
 * Who is told about a key.
 *
 * @param  string $orgHandle  The key's organisation.
 * @param  int    $ownerUID   The key's owner.
 * @param  bool   $isShared   From g2ml_apiKeyOrgIsShared().
 * @return array<int, string>  E-mail addresses; empty when none can be read.
 */
function g2ml_apiKeyNoticeAddresses(string $orgHandle, int $ownerUID, bool $isShared): array
{
    // The shared organisation holds strangers: only the owner is told.
    if ($isShared) // The shared one.
    {
        $rows = dbSelect('SELECT `email` FROM `tblUsers` WHERE `userUID` = ? AND `isActive` = 1 AND `isSuspended` = 0', 'i', [$ownerUID]); // The owner.
    }
    else // An ordinary organisation: its administrators, by the role that counts now (#382).
    {
        $rows = dbSelect('SELECT `u`.`email` FROM `tblUsers` AS `u` WHERE `u`.`orgHandle` = ? AND ' . g2ml_effectiveRoleSQL('u') . " IN ('Admin', 'GlobalAdmin') AND `u`.`isActive` = 1 AND `u`.`isSuspended` = 0 AND `u`.`passwordHash` <> '' ORDER BY `u`.`userUID`", 's', [$orgHandle]); // Each of them.
    }

    if (!is_array($rows)) // Could not be read.
    {
        g2ml_serverLog('[Go2My.Link] ERROR: who to tell about an API key could not be read.'); // Written down.

        return []; // Nobody.
    }

    return array_map('strval', array_column($rows, 'email')); // The addresses.
}

/**
 * Keep the e-mail about a key, to be sent by the front controller once the
 * page has gone (g2ml_sendPendingAdminNotices()).
 *
 * @param  string $event     'created' or 'revoked'.
 * @param  array  $facts     From g2ml_apiKeyNoticeFacts().
 * @param  int    $actorUID  Who did it.
 * @param  bool   $recorded  Whether the record was written.
 * @return void
 */
function g2ml_apiKeyEmailNotice(string $event, array $facts, int $actorUID, bool $recorded): void
{
    $isShared = g2ml_apiKeyOrgIsShared($facts['orgHandle']); // Strangers share it.
    $number   = null; // Not known until counted.
    $until    = ''; // When the hour ends, once known.

    if ($recorded) // With no record there is no cap: this e-mail is then the only trace they get.
    {
        try // A count that fails must not stop the e-mail.
        {
            $place = g2ml_apiKeyNoticeNumber($event, $facts, $isShared); // Its place in the hour.

            if ($place !== null) // It could be counted.
            {
                $number = $place['number']; // Which one this is.
                $until  = $place['until']; // When the hour ends.
            }
        }
        catch (\Throwable $problem) // Anything at all.
        {
            g2ml_serverLog('[Go2My.Link] ERROR: e-mails about API keys could not be counted: ' . get_class($problem)); // Written down, and sent anyway.
        }
    }

    if ($number !== null && $number > G2ML_API_KEY_MAILS_PER_HOUR) // Enough for this hour.
    {
        return; // The record stands; no e-mail.
    }

    $addresses = g2ml_apiKeyNoticeAddresses($facts['orgHandle'], $facts['ownerUID'], $isShared); // Who to tell.

    if ($addresses === []) // Nobody.
    {
        return; // Nothing to send.
    }

    $actor    = dbSelectOne('SELECT `username` FROM `tblUsers` WHERE `userUID` = ?', 'i', [$actorUID]); // Who did it.
    $who      = _g2ml_apiKeyWords('api_keys.mail_someone', 'An administrator'); // When the name cannot be read.

    if (is_array($actor)) // The name was read.
    {
        $who = (string) $actor['username']; // Use it.
    }

    $values = ['who' => $who, 'org' => $facts['orgHandle']]; // For the first sentence.

    if ($event === 'created') // A new key.
    {
        $heading = _g2ml_apiKeyWords('api_keys.mail_created_heading', 'A new API key was made'); // The heading.

        if ($isShared) // No organisation or other person to name.
        {
            $first = _g2ml_apiKeyWords('api_keys.mail_created_own', 'A new API key was made on your account.');
        }
        else // Name both.
        {
            $first = _g2ml_apiKeyWords('api_keys.mail_created', '{who} made a new API key for the organisation {org}.', $values);
        }
    }
    else // A withdrawn key.
    {
        $heading = _g2ml_apiKeyWords('api_keys.mail_revoked_heading', 'An API key was withdrawn'); // The heading.

        if ($isShared) // No organisation or other person to name.
        {
            $first = _g2ml_apiKeyWords('api_keys.mail_revoked_own', 'An API key on your account was withdrawn. It no longer works.');
        }
        else // Name both.
        {
            $first = _g2ml_apiKeyWords('api_keys.mail_revoked', '{who} withdrew an API key of the organisation {org}. It no longer works.', $values);
        }
    }

    $lines = [$first]; // The sentences, in order.

    if ($facts['keyStart'] !== '') // The details could be read.
    {
        $lines[] = _g2ml_apiKeyWords('api_keys.mail_name', 'Name: {name}', ['name' => _g2ml_apiKeyOneLine($facts['keyName'])]); // Its name, on one line.
        $lines[] = _g2ml_apiKeyWords('api_keys.mail_start', 'It starts: {start}', ['start' => $facts['keyStart']]); // Its start.
        $lines[] = _g2ml_apiKeyWords('api_keys.mail_permissions', 'Permissions: {permissions}', ['permissions' => implode(', ', $facts['permissions'])]); // What it may do.

        if ($facts['expiresAt'] === '') // It never expires.
        {
            $lines[] = _g2ml_apiKeyWords('api_keys.mail_no_expiry', 'It has no expiry date.');
        }
        else // Stored in UTC, and several people read this, so say so.
        {
            $lines[] = _g2ml_apiKeyWords('api_keys.mail_expiry', 'Expiry: {when} (UTC)', ['when' => $facts['expiresAt']]);
        }
    }

    if ($number === G2ML_API_KEY_MAILS_PER_HOUR) // The last one this hour says so.
    {
        if ($event === 'created') // New keys.
        {
            $lines[] = _g2ml_apiKeyWords('api_keys.mail_last_created', 'We will not e-mail about any more new API keys until {time} (UTC), so check the API keys page.', ['time' => $until]);
        }
        else // Withdrawals.
        {
            $lines[] = _g2ml_apiKeyWords('api_keys.mail_last_revoked', 'We will not e-mail about any more withdrawn API keys until {time} (UTC), so check the API keys page.', ['time' => $until]);
        }
    }

    $lines[] = _g2ml_apiKeyWords('api_keys.mail_worry', 'If you did not expect this, sign in, check the API keys page and change your password.'); // What to do.

    g2ml_sendAdminNoticesAfterAnswer(['addresses' => $addresses, 'subject' => 'Go2My.Link: ' . $heading, 'heading' => $heading, 'lines' => $lines]); // Sent after the page.
}

/**
 * Record and e-mail a key made or withdrawn. Never throws: the change has
 * already happened and stays.
 *
 * @param  string $event      'created' or 'revoked'.
 * @param  int    $apiKeyUID  The key.
 * @param  string $orgHandle  Its organisation.
 * @param  int    $actorUID   Who did it.
 * @return void
 */
function g2ml_apiKeyTell(string $event, int $apiKeyUID, string $orgHandle, int $actorUID): void
{
    try // Reading the key.
    {
        $facts = g2ml_apiKeyNoticeFacts($apiKeyUID, $orgHandle); // What may be said.
    }
    catch (\Throwable $problem) // Anything at all.
    {
        g2ml_serverLog('[Go2My.Link] ERROR: nothing was recorded or e-mailed about API key ' . $apiKeyUID . ': ' . get_class($problem)); // The class only.

        return; // Nothing to say.
    }

    $recorded = false; // Until the record is written.

    try // The record.
    {
        $recorded = g2ml_apiKeyRecordNotice($event, $facts, $actorUID); // Written.
    }
    catch (\Throwable $problem) // Anything at all.
    {
        g2ml_serverLog('[Go2My.Link] ERROR: API key ' . $apiKeyUID . ' was not recorded: ' . get_class($problem)); // Written down.
    }

    try // The e-mail, separately, so a failed record does not stop it.
    {
        g2ml_apiKeyEmailNotice($event, $facts, $actorUID, $recorded); // Kept to send.
    }
    catch (\Throwable $problem) // Anything at all.
    {
        g2ml_serverLog('[Go2My.Link] ERROR: nobody was e-mailed about API key ' . $apiKeyUID . ': ' . get_class($problem)); // Written down.
    }
}
