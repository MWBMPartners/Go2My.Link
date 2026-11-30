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
 * 🧪 Go2My.Link — What a test copy has changed (#158)
 * ============================================================================
 *
 * The test copies (alpha, beta, rc) share the live database (D-029). What a test
 * copy changes is kept in tblTestCopyValues, one row per changed live row, and
 * laid over the live rows here. Anything not changed follows live (D-070).
 *
 * Only a copy whose folder or marker file names a test copy is one: the web
 * address never decides, because the sender of a request chooses it. A copy of
 * unknown channel shows live values and may not save a site-wide setting.
 *
 * The live copy and unmarked copies never query that table. Nothing in this file
 * writes to any other table. When the table cannot be read, a test copy shows
 * live values and every change is refused (D-071).
 *
 * Dependencies: environment.php (loaded here); db_query.php at call time.
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @since      v1.0.0 — Launch Hardening (#158)
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
// Compares the real resolved paths, not just the file names (#198).
// realpath('') returns the current folder, hence the empty check.
$g2mlGuardScriptPath = ''; // The script being run; empty when unknown.

if (isset($_SERVER['SCRIPT_FILENAME'])) // The web server or command line named it.
{
    $g2mlGuardScriptPath = (string) $_SERVER['SCRIPT_FILENAME']; // Keep it as text.
}

if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__)) // This file was asked for directly.
{
    header('Location: https://go2my.link'); // Send the visitor to the site.
    exit; // Do nothing else.
}

unset($g2mlGuardScriptPath); // The name is not needed again.

require_once __DIR__ . DIRECTORY_SEPARATOR . 'environment.php'; // Tells the copies apart.
// g2ml_serverLog(): the server's log, with e-mail addresses masked (#347).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php';

// The kinds of data a test copy may keep its own version of (D-056).
const G2ML_TEST_COPY_KINDS = ['setting', 'wording', 'plan', 'plan_feature', 'feature', 'linkspage_design'];

// Settings starting like this are the same in every copy: a test copy reads the
// live value and cannot change it. auth. and org. values are stamped into shared
// rows (expiry times, for example) that the live site then trusts.
const G2ML_TEST_COPY_SHARED_PREFIXES = ['cron.', 'retention.', 'gdpr.', 'security.', 'auth.', 'org.', 'compliance.'];

// The longest row key the table holds. Longer ones are refused, never cut short.
const G2ML_TEST_COPY_KEY_LENGTH = 255;

// Differences already read in this request, by kind. null means "could not be read".
$GLOBALS['_g2ml_test_copy_cache'] = [];

/**
 * Which test copy this is, judged only by the folder's channel.
 *
 * @param  string $channel  From g2ml_copyChannel().
 * @return string|null      'alpha', 'beta', 'rc', or null for live and unknown.
 */
function g2ml_testCopyNameFor(string $channel): ?string
{
    if (g2ml_isTestEnvironment($channel)) // The folder or its marker names a test copy.
    {
        return $channel; // That name.
    }

    return null; // Live, or nothing identifies the copy.
}

/**
 * g2ml_testCopyNameFor() for the copy that is running now.
 *
 * @return string|null
 */
function g2ml_testCopyName(): ?string
{
    return g2ml_testCopyNameFor(g2ml_currentCopyChannel()); // Decide from the folder alone.
}

/**
 * Whether a copy may change site-wide settings in tblSettings.
 *
 * A copy known to be live may. A copy of unknown channel may only under PHP's
 * built-in development server, which hosting never uses and which the sender of
 * a request cannot imitate. A test copy never may.
 *
 * @param  string $channel          From g2ml_copyChannel().
 * @param  string $serverInterface  The value of PHP_SAPI.
 * @return bool
 */
function g2ml_liveSettingSavesAllowedFor(string $channel, string $serverInterface): bool
{
    if ($channel === 'live') // The live copy.
    {
        return true; // Allowed.
    }

    if ($channel === 'unknown') // Nothing identifies the copy.
    {
        return ($serverInterface === 'cli-server'); // Only local development.
    }

    return false; // A test copy, or anything unexpected.
}

/**
 * g2ml_liveSettingSavesAllowedFor() for the copy that is running now.
 *
 * @return bool
 */
function g2ml_liveSettingSavesAllowed(): bool
{
    return g2ml_liveSettingSavesAllowedFor(g2ml_currentCopyChannel(), PHP_SAPI); // Decide.
}

/**
 * Whether a setting is shared by every copy.
 *
 * @param  string $settingID  The setting key.
 * @return bool
 */
function g2ml_testCopySettingIsShared(string $settingID): bool
{
    $name = strtolower($settingID); // The database ignores capitals, so this does too.

    foreach (G2ML_TEST_COPY_SHARED_PREFIXES as $prefix) // Try each shared start.
    {
        if (str_starts_with($name, $prefix)) // It begins that way.
        {
            return true; // Shared.
        }
    }

    if (str_starts_with($name, 'captcha.') && str_contains($name, 'secret')) // A CAPTCHA secret key.
    {
        return true; // Shared, even if its row is not marked secret.
    }

    return false; // This copy may keep its own value.
}

/**
 * What this test copy has changed, for one kind of data. Read once per request.
 *
 * @param  string $dataKind  One of G2ML_TEST_COPY_KINDS.
 * @return array|null        rowKey => changed columns; empty on live and unknown
 *                           copies (no query); null when it cannot be read.
 */
function g2ml_testCopyDifferences(string $dataKind): ?array
{
    $copyName = g2ml_testCopyName(); // Which test copy, if any.

    if ($copyName === null) // Live or unknown.
    {
        return []; // Nothing differs, and the table is not touched.
    }

    if (!in_array($dataKind, G2ML_TEST_COPY_KINDS, true)) // A kind that does not exist.
    {
        return null; // Treated as unreadable, so nothing is written for it.
    }

    if (array_key_exists($dataKind, $GLOBALS['_g2ml_test_copy_cache'])) // Already read.
    {
        return $GLOBALS['_g2ml_test_copy_cache'][$dataKind]; // The same answer again.
    }

    $rows = dbSelect( // Read this copy's rows for this kind.
        'SELECT `rowKey`, `changedColumns` FROM `tblTestCopyValues` WHERE `copyName` = ? AND `dataKind` = ?',
        'ss',
        [$copyName, $dataKind]
    );

    $differences = null; // Unreadable until shown otherwise.

    if ($rows !== false) // The table answered.
    {
        $differences = []; // Readable, perhaps with nothing in it.

        foreach ($rows as $row) // Decode each row.
        {
            $columns = json_decode((string) $row['changedColumns'], true); // JSON to an array.

            if (!is_array($columns)) // A damaged row.
            {
                g2ml_serverLog('[Go2My.Link] WARNING: Unreadable test copy value: ' . $dataKind . ' ' . $row['rowKey']); // Say which.
                $differences = null; // This copy's values cannot be trusted (D-071).
                break; // Stop reading.
            }

            $differences[(string) $row['rowKey']] = $columns; // Keep it under its key.
        }
    }

    $GLOBALS['_g2ml_test_copy_cache'][$dataKind] = $differences; // Remember, failure included.

    return $differences; // Hand it back.
}

/**
 * Whether this is a test copy that cannot read its own values, so the pages are
 * showing live ones. For the warning banner (D-071).
 *
 * @return bool  Always false on live and unknown copies.
 */
function g2ml_testCopyValuesUnreadable(): bool
{
    if (g2ml_testCopyName() === null) // Live or unknown.
    {
        return false; // Nothing to warn about, and no query.
    }

    g2ml_testCopyDifferences('setting'); // Make sure at least the settings were tried.

    return in_array(null, $GLOBALS['_g2ml_test_copy_cache'], true); // Any kind that failed.
}

/**
 * Whether a change may be made: a test copy, a known kind, a readable table.
 *
 * @param  string $dataKind  The kind about to be changed.
 * @return string|null       The copy's name, or null to refuse.
 */
function _g2ml_testCopyForChange(string $dataKind): ?string
{
    $copyName = g2ml_testCopyName(); // Which test copy, if any.

    if ($copyName === null) // Live or local.
    {
        g2ml_serverLog('[Go2My.Link] ERROR: A test copy change was refused: this is not a test copy.'); // Record it.
        return null; // Refuse.
    }

    if (g2ml_testCopyDifferences($dataKind) === null) // Unknown kind or unreadable table.
    {
        g2ml_serverLog('[Go2My.Link] ERROR: A test copy change was refused: its values cannot be read.'); // Record it.
        return null; // Refuse (D-071).
    }

    return $copyName; // Allowed.
}

/**
 * Whether a row key fits the table.
 *
 * @param  string $rowKey  The readable key.
 * @return bool
 */
function _g2ml_testCopyKeyFits(string $rowKey): bool
{
    if ($rowKey === '') // No key at all.
    {
        return false; // Refuse.
    }

    return (mb_strlen($rowKey, 'UTF-8') <= G2ML_TEST_COPY_KEY_LENGTH); // Short enough to be kept whole.
}

/**
 * Keep this test copy's own version of one row. The columns given replace any
 * kept before, so pass every column that differs from live. None removes it.
 *
 * @param  string      $dataKind        One of G2ML_TEST_COPY_KINDS.
 * @param  string      $rowKey          Readable natural key, such as "System|site.name".
 * @param  array       $changedColumns  Column name => value, differing columns only.
 * @param  int|null    $userUID         Who changed it.
 * @param  string|null $note            Why (cut to 255 characters).
 * @return bool                         False when refused or not saved.
 */
function g2ml_testCopyWrite(string $dataKind, string $rowKey, array $changedColumns, ?int $userUID = null, ?string $note = null): bool
{
    if (count($changedColumns) === 0) // Nothing differs any more.
    {
        return g2ml_testCopyRemove($dataKind, $rowKey); // So keep nothing.
    }

    $copyName = _g2ml_testCopyForChange($dataKind); // May this change be made?

    if ($copyName === null || !_g2ml_testCopyKeyFits($rowKey)) // Refused, or the key is no good.
    {
        return false; // Nothing is written anywhere.
    }

    $json = json_encode($changedColumns, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); // The columns as text.

    if ($json === false) // A value that cannot be written as JSON.
    {
        return false; // Refuse.
    }

    if ($note !== null) // A note was given.
    {
        $note = mb_substr($note, 0, 255, 'UTF-8'); // Fit its column.
    }

    $result = dbInsert( // Add the row, or replace the one already there.
        'INSERT INTO `tblTestCopyValues` (`copyName`, `dataKind`, `rowKey`, `changedColumns`, `changedByUserUID`, `note`) '
        . 'VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE `changedColumns` = ?, `changedByUserUID` = ?, `note` = ?, '
        . '`changedAt` = CURRENT_TIMESTAMP',
        'ssssissis',
        [$copyName, $dataKind, $rowKey, $json, $userUID, $note, $json, $userUID, $note]
    );

    unset($GLOBALS['_g2ml_test_copy_cache'][$dataKind]); // Read afresh next time.

    return ($result !== false); // Whether it was saved.
}

/**
 * Put one row of this test copy back to following live.
 *
 * @param  string $dataKind  One of G2ML_TEST_COPY_KINDS.
 * @param  string $rowKey    Readable natural key.
 * @return bool              True also when there was nothing to remove.
 */
function g2ml_testCopyRemove(string $dataKind, string $rowKey): bool
{
    $copyName = _g2ml_testCopyForChange($dataKind); // May this change be made?

    if ($copyName === null || !_g2ml_testCopyKeyFits($rowKey)) // Refused, or the key is no good.
    {
        return false; // Nothing is removed.
    }

    $result = dbDelete( // Remove this copy's row only.
        'DELETE FROM `tblTestCopyValues` WHERE `copyName` = ? AND `dataKind` = ? AND `rowKey` = ?',
        'sss',
        [$copyName, $dataKind, $rowKey]
    );

    unset($GLOBALS['_g2ml_test_copy_cache'][$dataKind]); // Read afresh next time.

    return ($result !== false); // Whether the database accepted it.
}

/**
 * Put this whole test copy, or one kind of its data, back to following live.
 * Other copies are not touched.
 *
 * @param  string|null $dataKind  A kind, or null for everything.
 * @return bool
 */
function g2ml_testCopyReset(?string $dataKind = null): bool
{
    $kindToCheck = $dataKind; // The kind used to check that the table can be read.

    if ($kindToCheck === null) // Everything is being reset.
    {
        $kindToCheck = 'setting'; // Any kind shows whether the table answers.
    }

    $copyName = _g2ml_testCopyForChange($kindToCheck); // May this change be made?

    if ($copyName === null) // Refused.
    {
        return false; // Nothing is removed.
    }

    $sql    = 'DELETE FROM `tblTestCopyValues` WHERE `copyName` = ?'; // This copy only.
    $types  = 's'; // One text value.
    $params = [$copyName]; // The copy's name.

    if ($dataKind !== null) // Only one kind.
    {
        $sql     .= ' AND `dataKind` = ?'; // Narrow it.
        $types   .= 's'; // One more text value.
        $params[] = $dataKind; // The kind.
    }

    $result = dbDelete($sql, $types, $params); // Remove the rows.

    $GLOBALS['_g2ml_test_copy_cache'] = []; // Read everything afresh next time.

    return ($result !== false); // Whether the database accepted it.
}

/**
 * Lay this test copy's changed settings over the live Default and System rows.
 *
 * On a live or unknown copy, or when the changes cannot be read, the rows come
 * back unchanged. Shared and sensitive settings always keep the live value, and
 * only the value column is ever taken from this copy.
 *
 * @param  array $rows  Live rows: settingID, settingScope, settingValue,
 *                      settingDefault, settingDataType, isSensitive and others.
 * @return array
 */
function g2ml_testCopyOverlaySettings(array $rows): array
{
    $differences = g2ml_testCopyDifferences('setting'); // Empty on live, with no query.

    if ($differences === null || count($differences) === 0) // Unreadable, or nothing changed.
    {
        return $rows; // Live values (D-070, D-071).
    }

    $positions = []; // Where each live row sits, by its key.
    $sensitive = []; // Setting names that live marks as sensitive.

    foreach ($rows as $position => $row) // Look at every live row.
    {
        $positions[$row['settingScope'] . '|' . $row['settingID']] = $position; // Remember its place.

        if ((int) $row['isSensitive'] === 1) // A secret.
        {
            $sensitive[strtolower((string) $row['settingID'])] = true; // Never overlaid.
        }
    }

    foreach ($differences as $rowKey => $columns) // Apply each change.
    {
        $parts = explode('|', (string) $rowKey, 2); // Scope, then setting name.

        if (count($parts) !== 2 || !in_array($parts[0], ['Default', 'System'], true)) // Not a site-wide key.
        {
            continue; // Ignore it.
        }

        $settingID = $parts[1]; // The setting's name.

        if (g2ml_testCopySettingIsShared($settingID) || isset($sensitive[strtolower($settingID)])) // Shared or secret.
        {
            continue; // Live wins.
        }

        if (!array_key_exists('settingValue', $columns)) // No value was changed.
        {
            continue; // Nothing to apply.
        }

        $value = $columns['settingValue']; // This copy's value.

        if ($value !== null && !is_string($value)) // Settings are stored as text.
        {
            continue; // Ignore anything else.
        }

        if (isset($positions[$rowKey])) // Live has this row.
        {
            $rows[$positions[$rowKey]]['settingValue'] = $value; // Take this copy's value.
            continue; // Next change.
        }

        $rows[] = [ // A row that only this copy has.
            'settingID'       => $settingID, // Its name.
            'settingScope'    => $parts[0], // Its scope.
            'settingScopeRef' => null, // Site-wide.
            'settingValue'    => $value, // This copy's value.
            'settingDefault'  => null, // No default of its own.
            'settingDataType' => 'string', // As a new live row would be.
            'isSensitive'     => 0, // Never secret.
        ];
    }

    return $rows; // Live rows with this copy's changes on top.
}
