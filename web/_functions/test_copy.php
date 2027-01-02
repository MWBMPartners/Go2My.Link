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
 * THE RULE FOR A TEST BRANCH: its code and SQL files never change or delete an
 * existing live row (no UPDATE, DELETE or REPLACE of one). It may add new rows
 * and tables. To show a different value, it stores a difference here.
 *
 * Row keys are spelled exactly as the live row spells them:
 *   setting           "scope|settingID"       wording          "locale|key"
 *   plan              "tierID"                feature          "featureSlug"
 *   plan_feature      "tierID|featureSlug"    linkspage_design "templateSlug"
 * A difference for a plan, feature or design that live does not have is ignored,
 * because other shared rows point at the live row's number.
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
// rows (expiry times, for example) that the live site then trusts. captcha.
// holds the keys, which go in pairs, and the chosen service (D-107).
const G2ML_TEST_COPY_SHARED_PREFIXES = ['cron.', 'retention.', 'gdpr.', 'security.', 'auth.', 'org.', 'compliance.', 'captcha.', 'maintenance.'];

// Single settings that decide what is written into shared records the live site
// trusts, so they are always live's on a test copy (owner decision D-112):
//   linkspage.adult_domains         which LinksPages are marked as adult content
//   legal.terms_version             the Terms version recorded when someone agrees
//   shortcode.allowed_chars, shortcode.default_length, shortcode.anonymous_length
//                                   the shape of every new short code
//   cuercode.scan_source_param, cuercode.scan_source_value
//                                   whether a click is recorded as a QR scan (#158 review)
//   analytics.geoip_db_path         which country file fills the country in the
//                                   shared activity log (#158 review)
const G2ML_TEST_COPY_SHARED_SETTINGS = [
    'linkspage.adult_domains', 'legal.terms_version', 'shortcode.allowed_chars', 'shortcode.default_length',
    'shortcode.anonymous_length', 'cuercode.scan_source_param', 'cuercode.scan_source_value', 'analytics.geoip_db_path',
];

// The longest row key the table holds. Longer ones are refused, never cut short.
const G2ML_TEST_COPY_KEY_LENGTH = 255;

// The columns a test copy may change, and what each may hold. Identifiers, row
// numbers and ownership columns are left out, so they always come from live.
const G2ML_TEST_COPY_COLUMNS = [
    'plan' => [ // tblSubscriptionTiers.
        'tierName' => 'text', 'maxLinks' => 'number_or_none', 'maxCustomDomains' => 'number_or_none',
        'maxAPIRequestsPerDay' => 'number_or_none', 'maxLinksPages' => 'number_or_none',
        'hasAdvancedRedirects' => 'flag', 'hasAnalytics' => 'flag', 'hasQRCodes' => 'flag', 'hasAPIAccess' => 'flag',
        'hasPrioritySupport' => 'flag', 'hasCustomHTML' => 'flag', 'sortOrder' => 'number', 'isActive' => 'flag',
    ],
    'feature' => [ // tblFeatures.
        'featureName' => 'text', 'valueUnit' => 'text_or_none', 'quotaPeriod' => 'text_or_none',
        'defaultValueBoolean' => 'flag_or_none', 'defaultValueInt' => 'number_or_none',
        'defaultValueString' => 'text_or_none', 'defaultValueJSON' => 'text_or_none', 'defaultIsUnlimited' => 'flag',
        'category' => 'text', 'isMeterable' => 'flag', 'sortOrder' => 'number', 'isActive' => 'flag',
    ],
    'plan_feature' => [ // tblTierFeatures.
        'valueBoolean' => 'flag_or_none', 'valueInt' => 'number_or_none', 'valueString' => 'text_or_none',
        'valueJSON' => 'text_or_none', 'isUnlimited' => 'flag',
    ],
    'linkspage_design' => [ // tblLinksPageTemplates.
        'templateName' => 'text', 'templateDescription' => 'text_or_none', 'templateHTML' => 'text',
        'templateCSS' => 'text_or_none', 'templateThumbnail' => 'text_or_none', 'sortOrder' => 'number',
        'isActive' => 'flag',
    ],
];

// Site-wide settings that limit or switch on something that gets created or
// recorded, and how the stricter of two values is chosen (D-086):
//   switch          on only when both are on
//   protect         on when either is on
//   lowest          the smaller number
//   lowest_zero_off the smaller number, where 0 or less means "no limit"
const G2ML_TEST_COPY_GATE_SETTINGS = [
    'ratelimit.anonymous_per_hour' => 'lowest', 'ratelimit.anonymous_per_day' => 'lowest',
    'api.default_daily_limit' => 'lowest', 'api.default_per_minute' => 'lowest',
    'api.preauth_fail_per_minute' => 'lowest_zero_off', 'api.public_enabled' => 'switch',
    'api.link_creates_per_hour' => 'lowest_zero_off', // The lower number; 0 is no limit (D-174).
    'cuercode.integration_enabled' => 'switch', 'cuercode.allow_external_shortcode' => 'switch',
    'linkspage.custom_html_enabled' => 'switch', 'redirect.allow_private_destinations' => 'switch',
    'redirect.forward_utm_params' => 'switch', 'analytics.geolocation_enabled' => 'switch',
    'analytics.capture_tracking_params' => 'switch', 'analytics.log_activity' => 'switch',
    'analytics.respect_dnt' => 'protect', 'billing.usage_metering_enabled' => 'switch',
    'billing.usage_event_log_enabled' => 'switch',
    // Invitation limits (#466). Settings starting "org." are shared (above), so
    // a test copy already reads live's values; listed so the rule for limits
    // holds for them too.
    'org.invitations_per_hour' => 'lowest_zero_off', 'org.invitations_per_day' => 'lowest_zero_off',
    'org.invitations_per_person_per_hour' => 'lowest_zero_off', 'org.invitations_per_person_per_day' => 'lowest_zero_off',
    'org.max_pending_invitations' => 'lowest', // Here 0 allows none.
];

// Not a limit itself, but it decides where plan values come from, so the live
// view must read the live one.
const G2ML_TEST_COPY_LIVE_VIEW_SETTINGS = ['billing.pricing_engine_enabled'];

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

    if (in_array($name, G2ML_TEST_COPY_SHARED_SETTINGS, true)) // Decides what goes into shared records (D-112).
    {
        return true; // Shared.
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

    if (g2ml_testCopyCurrentView() === 'live') // A limit is being worked out as live would (D-086).
    {
        return []; // So no change applies.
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

    foreach (G2ML_TEST_COPY_KINDS as $dataKind) // The banner is drawn before most pages read their data.
    {
        g2ml_testCopyDifferences($dataKind); // So try every kind now; each is read once per request.
    }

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

    // The table ignores capitals and trailing spaces when matching keys, so a row
    // typed by hand as "TCMPLAN " is the same row: its spelling is replaced too,
    // because the readers match keys exactly (#158 review).
    $result = dbInsert( // Add the row, or replace the one already there.
        'INSERT INTO `tblTestCopyValues` (`copyName`, `dataKind`, `rowKey`, `changedColumns`, `changedByUserUID`, `note`) '
        . 'VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE `rowKey` = ?, `changedColumns` = ?, `changedByUserUID` = ?, `note` = ?, '
        . '`changedAt` = CURRENT_TIMESTAMP',
        'sssssissis',
        [$copyName, $dataKind, $rowKey, $json, $userUID, $note, $rowKey, $json, $userUID, $note]
    );

    unset($GLOBALS['_g2ml_test_copy_cache'][$dataKind]); // Read afresh next time.
    unset($GLOBALS['_g2ml_test_copy_templates']); // The design list may have changed.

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
    unset($GLOBALS['_g2ml_test_copy_templates']); // The design list may have changed.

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
    unset($GLOBALS['_g2ml_test_copy_templates']); // The design list too.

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
    $dataTypes = []; // Lower-case setting name => live's data type, from any scope.

    foreach ($rows as $position => $row) // Look at every live row.
    {
        $positions[$row['settingScope'] . '|' . $row['settingID']] = $position; // Remember its place.

        if (isset($row['settingDataType']) && (!isset($dataTypes[strtolower((string) $row['settingID'])]) || $row['settingScope'] === 'System')) // The System row's type wins.
        {
            $dataTypes[strtolower((string) $row['settingID'])] = $row['settingDataType']; // Remember it.
        }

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

        $dataType = 'string'; // As a new live row would be.

        if (isset($dataTypes[strtolower($settingID)])) // Live has the setting at the other scope.
        {
            $dataType = $dataTypes[strtolower($settingID)]; // Read it the same way, so a switch stays a switch.
        }

        $rows[] = [ // A row that only this copy has at this scope.
            'settingID'       => $settingID, // Its name.
            'settingScope'    => $parts[0], // Its scope.
            'settingScopeRef' => null, // Site-wide.
            'settingValue'    => $value, // This copy's value.
            'settingDefault'  => null, // No default of its own.
            'settingDataType' => $dataType, // Live's type, or text.
            'isSensitive'     => 0, // Never secret.
        ];
    }

    return $rows; // Live rows with this copy's changes on top.
}

/**
 * Whether this is a test copy with readable changes of one kind. Readers use it
 * to decide whether to run a different query; live and unknown copies never do.
 *
 * @param  string $dataKind  One of G2ML_TEST_COPY_KINDS.
 * @return bool
 */
function g2ml_testCopyHasDifferences(string $dataKind): bool
{
    $differences = g2ml_testCopyDifferences($dataKind); // Empty on live, with no query.

    if ($differences === null) // Unreadable.
    {
        return false; // Live values (D-071).
    }

    return (count($differences) > 0); // Whether anything was changed.
}

/**
 * Whether a kept value suits its column.
 *
 * @param  mixed  $value  The value from this copy.
 * @param  string $type   A type from G2ML_TEST_COPY_COLUMNS.
 * @return bool
 */
function _g2ml_testCopyValueFits(mixed $value, string $type): bool
{
    if ($value === null) // No value.
    {
        return str_ends_with($type, '_or_none'); // Only where the column allows none.
    }

    switch ($type) // By what the column holds.
    {
        case 'text': // Words.
        case 'text_or_none': // Words or nothing.
            return is_string($value); // Text only.

        case 'number': // A whole number.
        case 'number_or_none': // A number, or nothing for "unlimited".
            return (is_int($value) && $value >= 0); // Never negative.

        case 'flag': // Yes or no.
        case 'flag_or_none': // Yes, no or nothing.
            return in_array($value, [0, 1, true, false], true); // Only those.

        default: // A type that does not exist.
            return false; // Refuse.
    }
}

/**
 * Lay this copy's changed columns over one live row. Only allowed columns that
 * the row already holds are replaced, so a reader never gains a column.
 *
 * @param  string     $dataKind     A kind listed in G2ML_TEST_COPY_COLUMNS.
 * @param  string     $rowKey       The row's key.
 * @param  array      $row          The live row.
 * @param  array|null $onlyColumns  Narrow further, for a joined row; null for all.
 * @return array
 */
function g2ml_testCopyOverlayRow(string $dataKind, string $rowKey, array $row, ?array $onlyColumns = null): array
{
    $differences = g2ml_testCopyDifferences($dataKind); // Empty on live, with no query.

    if ($differences === null || !isset($differences[$rowKey])) // Unreadable, or this row is unchanged.
    {
        return $row; // Live values.
    }

    foreach ($differences[$rowKey] as $column => $value) // Each changed column.
    {
        if (!isset(G2ML_TEST_COPY_COLUMNS[$dataKind][$column]) || !array_key_exists($column, $row)) // Not allowed or not here.
        {
            continue; // Live wins.
        }

        if ($onlyColumns !== null && !in_array($column, $onlyColumns, true)) // That name belongs to another table in this row.
        {
            continue; // Leave it.
        }

        if (!_g2ml_testCopyValueFits($value, G2ML_TEST_COPY_COLUMNS[$dataKind][$column])) // The wrong sort of value.
        {
            continue; // Live wins.
        }

        if (is_bool($value)) // The database gives flags as numbers.
        {
            $value = (int) $value; // So do the same.
        }

        $row[$column] = $value; // Take this copy's value.
    }

    return $row; // The row with this copy's changes.
}

/**
 * g2ml_testCopyOverlayRow() for a list of rows keyed by one of their columns.
 *
 * @param  string $dataKind   The kind.
 * @param  array  $rows       The live rows.
 * @param  string $keyColumn  The column holding each row's key.
 * @return array
 */
function g2ml_testCopyOverlayRows(string $dataKind, array $rows, string $keyColumn): array
{
    foreach ($rows as $position => $row) // Each row.
    {
        $rows[$position] = g2ml_testCopyOverlayRow($dataKind, (string) $row[$keyColumn], $row); // Overlay it.
    }

    return $rows; // All of them.
}

/**
 * The switched-on rows, in sortOrder then row number order. Done in PHP because
 * a test copy may have changed either, which a database filter would not see.
 *
 * @param  array  $rows       Rows holding isActive, sortOrder and $uidColumn.
 * @param  string $uidColumn  The row number column.
 * @return array
 */
function g2ml_testCopyActiveInOrder(array $rows, string $uidColumn): array
{
    $active = []; // The rows kept.

    foreach ($rows as $row) // Each row.
    {
        if ((int) $row['isActive'] === 1) // Switched on.
        {
            $active[] = $row; // Keep it.
        }
    }

    usort($active, static function (array $first, array $second) use ($uidColumn): int // Put them in order.
    {
        return [(int) $first['sortOrder'], (int) $first[$uidColumn]] <=> [(int) $second['sortOrder'], (int) $second[$uidColumn]]; // Order, then number.
    });

    return $active; // Filtered and sorted.
}

/**
 * Lay this copy's changed page wording over one language's live wording.
 *
 * @param  string $locale        The language, such as "en-GB".
 * @param  array  $translations  Key => words, from live.
 * @return array
 */
function g2ml_testCopyOverlayWording(string $locale, array $translations): array
{
    $differences = g2ml_testCopyDifferences('wording'); // Empty on live, with no query.

    if ($differences === null) // Unreadable.
    {
        return $translations; // Live words (D-071).
    }

    $start = $locale . '|'; // This language's keys begin this way.
    $spellings = []; // Lower-case key => live's spelling.

    foreach (array_keys($translations) as $liveKey) // Each live key.
    {
        $spellings[strtolower((string) $liveKey)] = (string) $liveKey; // The database ignores capitals, so this does too.
    }

    foreach ($differences as $rowKey => $columns) // Each change.
    {
        if (strncasecmp((string) $rowKey, $start, strlen($start)) !== 0) // Another language, capitals aside.
        {
            continue; // Skip it.
        }

        if (!isset($columns['translationValue']) || !is_string($columns['translationValue'])) // No words.
        {
            continue; // Live wins.
        }

        $key = substr((string) $rowKey, strlen($start)); // The wording's key as the copy spells it.

        if (isset($spellings[strtolower($key)])) // Live has it, perhaps spelled with other capitals.
        {
            $key = $spellings[strtolower($key)]; // Replace live's words.
        }

        $translations[$key] = $columns['translationValue']; // This copy's words.
    }

    return $translations; // The words to show.
}

/**
 * Lay this copy's changes over one plan's feature values, after the latest
 * effective row of each has been chosen. A copy may also give the plan a value
 * for a feature that live has no row for.
 *
 * @param  array  $winners   featureUID => the plan's row for that feature.
 * @param  string $tierID    The plan.
 * @param  array  $features  The switched-on features (featureUID, featureSlug).
 * @return array
 */
function g2ml_testCopyOverlayTierFeatures(array $winners, string $tierID, array $features): array
{
    $differences = g2ml_testCopyDifferences('plan_feature'); // Empty on live, with no query.

    if ($differences === null || count($differences) === 0) // Unreadable, or nothing changed.
    {
        return $winners; // Live values.
    }

    foreach ($features as $feature) // Each feature.
    {
        $rowKey = $tierID . '|' . $feature['featureSlug']; // Its key for this plan.

        if (!isset($differences[$rowKey])) // Unchanged.
        {
            continue; // Next.
        }

        $uid = (string) $feature['featureUID']; // Where its row sits.

        if (isset($winners[$uid])) // Live has a row.
        {
            $winners[$uid] = g2ml_testCopyOverlayRow('plan_feature', $rowKey, $winners[$uid]); // Overlay it.
            continue; // Next.
        }

        $empty = ['featureUID' => $feature['featureUID'], 'tierID' => $tierID, 'valueBoolean' => null, // A blank row.
            'valueInt' => null, 'valueString' => null, 'valueJSON' => null, 'isUnlimited' => 0]; // Nothing set.
        $changed = g2ml_testCopyOverlayRow('plan_feature', $rowKey, $empty); // Add this copy's values.

        if ($changed !== $empty) // Something usable was set.
        {
            $winners[$uid] = $changed; // The plan now has this value on this copy.
        }
    }

    return $winners; // The rows to use.
}

/**
 * The switched-on built-in LinksPage designs as this test copy sees them. Only
 * for a copy that changed a design; others run their own narrower queries.
 * Read once per request.
 *
 * @return array|false  Rows in display order, or false on a database fault.
 */
function g2ml_testCopySystemTemplates(): array|false
{
    if (isset($GLOBALS['_g2ml_test_copy_templates'])) // Already read in this request.
    {
        return $GLOBALS['_g2ml_test_copy_templates']; // The same list again.
    }

    $rows = dbSelect( // Every built-in design, switched on or not.
        'SELECT `templateUID`, `templateSlug`, `templateName`, `templateDescription`, `templateHTML`, `templateCSS`, '
        . '`templateThumbnail`, `sortOrder`, `isActive` FROM `tblLinksPageTemplates` WHERE `isSystem` = 1'
    );

    if ($rows === false) // The query failed.
    {
        return false; // Say so.
    }

    $rows = g2ml_testCopyOverlayRows('linkspage_design', $rows, 'templateSlug'); // This copy's changes.

    $GLOBALS['_g2ml_test_copy_templates'] = g2ml_testCopyActiveInOrder($rows, 'templateUID'); // Filter, sort and remember.

    return $GLOBALS['_g2ml_test_copy_templates']; // The list.
}

/**
 * The red warning for staff on a test copy that cannot read its own values
 * (D-071). Visitors, live and unknown copies get nothing.
 *
 * @param  bool $viewerIsStaff  Whether a global administrator is looking.
 * @return string               HTML, or ''.
 */
function g2ml_testCopyWarningBanner(bool $viewerIsStaff): string
{
    if (!$viewerIsStaff || !g2ml_testCopyValuesUnreadable()) // Not staff, or nothing is wrong.
    {
        return ''; // Show nothing, and ask the database nothing for visitors.
    }

    $words = [ // The English used when the wording rows are missing.
        'test_copy.unreadable_heading' => 'Test site warning:',
        'test_copy.unreadable_message' => 'this test site cannot read some of its own values, so live values are shown where they are missing. Changes to this test site are refused until this is fixed.',
    ];

    foreach ($words as $key => $english) // Each piece.
    {
        if (function_exists('__') && __($key) !== $key) // A translation exists.
        {
            $words[$key] = __($key); // Use it.
        }

        $words[$key] = htmlspecialchars($words[$key], ENT_QUOTES, 'UTF-8'); // Safe for the page.
    }

    return '<div class="alert alert-danger border-danger rounded-0 mb-0 text-center" role="status" id="g2ml-test-copy-warning">' // Announced politely to screen readers.
        . '<i class="fas fa-exclamation-triangle" aria-hidden="true"></i> ' // Decoration only.
        . '<strong>' . $words['test_copy.unreadable_heading'] . '</strong> ' // The words do not rely on colour.
        . $words['test_copy.unreadable_message'] . '</div>'; // What it means.
}

/**
 * The warning for the page header. Who is looking is asked only when there is a
 * warning to show, so live and unmarked copies gain no query and no change to
 * the sign-in.
 *
 * @return string  HTML, or ''.
 */
function g2ml_testCopyHeaderWarning(): string
{
    if (g2ml_testCopyName() === null || !g2ml_testCopyValuesUnreadable()) // Not a test copy, or nothing is wrong.
    {
        return ''; // Stop before anyone's sign-in is checked.
    }

    $viewerIsStaff = false; // A visitor until shown otherwise.

    if (function_exists('getCurrentUser') && function_exists('hasMinimumRole')) // Sign-in is loaded.
    {
        $viewer = getCurrentUser(); // Who is looking.

        if ($viewer !== null && isset($viewer['role'])) // Signed in.
        {
            $viewerIsStaff = hasMinimumRole((string) $viewer['role'], 'GlobalAdmin'); // Staff are global administrators.
        }
    }

    return g2ml_testCopyWarningBanner($viewerIsStaff); // Empty for visitors.
}

// ============================================================================
// ⚖️ Limits on a test copy: the stricter of its own and live's (D-086)
// ============================================================================
// Showing a value uses the test copy's own. Allowing something to be created or
// switched on works the answer out twice, as this copy ("own") and as live
// ("live"), and both must allow it. Live and unmarked copies work it out once.

/**
 * Which single view is being worked out: 'own', 'live', or '' for neither.
 *
 * @return string
 */
function g2ml_testCopyCurrentView(): string
{
    if (isset($GLOBALS['_g2ml_test_copy_view'])) // A view is in force.
    {
        return $GLOBALS['_g2ml_test_copy_view']; // Its name.
    }

    return ''; // The ordinary state.
}

/**
 * Whether a limit must be worked out twice: a test copy that changed a plan,
 * feature, plan value or setting, and not already inside one of the two views.
 *
 * @return bool  Always false, with no query, on live and unmarked copies.
 */
function g2ml_testCopyLimitsDiffer(): bool
{
    if (g2ml_testCopyName() === null || g2ml_testCopyCurrentView() !== '') // Not a test copy, or already inside a view.
    {
        return false; // Work it out once.
    }

    foreach (['setting', 'plan', 'plan_feature', 'feature'] as $dataKind) // The kinds that can change a limit.
    {
        if (g2ml_testCopyHasDifferences($dataKind)) // Something was changed.
        {
            return true; // Compare with live.
        }
    }

    return false; // The copy's limits are live's.
}

/**
 * Run a reader as this copy ('own') or as live ('live') would see it. The plan
 * and feature answers remembered in this request are set aside meanwhile.
 *
 * @param  string   $view  'own' or 'live'.
 * @param  callable $read  The reader.
 * @return mixed           What the reader returned.
 */
function g2ml_testCopyInView(string $view, callable $read): mixed
{
    $names = ['g2ml_entitlements_org_tier_cache', 'g2ml_feature_values_cache', 'g2ml_pricing_engine_enabled_cache']; // Remembered answers.
    $kept  = []; // Their present contents.

    foreach ($names as $name) // Each one.
    {
        if (isset($GLOBALS[$name])) // It holds something.
        {
            $kept[$name] = $GLOBALS[$name]; // Keep it.
            unset($GLOBALS[$name]); // And start empty.
        }
    }

    $before = g2ml_testCopyCurrentView(); // The view in force until now.
    $GLOBALS['_g2ml_test_copy_view'] = $view; // The one asked for.

    try // Always put things back.
    {
        return $read(); // Work it out.
    }
    finally // Even after a failure.
    {
        $GLOBALS['_g2ml_test_copy_view'] = $before; // The earlier view.

        foreach ($names as $name) // Each remembered answer.
        {
            unset($GLOBALS[$name]); // Forget the view's.

            if (isset($kept[$name])) // There was one before.
            {
                $GLOBALS[$name] = $kept[$name]; // Put it back.
            }
        }
    }
}

/**
 * The smaller of two limits, where null means unlimited.
 *
 * @param  int|null $first
 * @param  int|null $second
 * @return int|null
 */
function g2ml_testCopyLowerLimit(?int $first, ?int $second): ?int
{
    if ($first === null) // No limit on one side.
    {
        return $second; // The other decides.
    }

    if ($second === null) // No limit on the other.
    {
        return $first; // The first decides.
    }

    return min($first, $second); // The tighter one.
}

/**
 * The stricter of two plan answers from entitlements.php. Where live is the
 * stricter, 'copyValues' records what this copy alone would have said.
 *
 * @param  array $own   This copy's plan.
 * @param  array $live  Live's plan.
 * @return array
 */
function g2ml_testCopyStricterTier(array $own, array $live): array
{
    if (str_starts_with((string) $own['source'], 'fail_open')) // This copy's plan could not be read.
    {
        return $live; // Live's is the one that is known.
    }

    if (str_starts_with((string) $live['source'], 'fail_open')) // Live's could not be read.
    {
        return $own; // This copy's is the one that is known.
    }

    $tier = $own; // Names and the rest come from this copy.
    $copyValues = []; // What this copy alone allowed, where live is stricter.

    foreach (['maxLinks', 'maxCustomDomains', 'maxAPIRequestsPerDay', 'maxLinksPages'] as $field) // The number limits.
    {
        $tier[$field] = g2ml_testCopyLowerLimit($own[$field], $live[$field]); // The tighter one.

        if ($tier[$field] !== $own[$field]) // Live tightened it.
        {
            $copyValues[$field] = $own[$field]; // Remember this copy's.
        }
    }

    foreach (['hasAdvancedRedirects', 'hasAnalytics', 'hasQRCodes', 'hasAPIAccess', 'hasPrioritySupport', 'hasCustomHTML'] as $field) // Yes or no.
    {
        $tier[$field] = ($own[$field] === true && $live[$field] === true); // Only when both allow.

        if ($tier[$field] !== $own[$field]) // Live refused it.
        {
            $copyValues[$field] = $own[$field]; // Remember this copy's.
        }
    }

    $tier['unlimited']  = ($own['unlimited'] === true && $live['unlimited'] === true); // Unlimited only when both are.
    $tier['copyValues'] = $copyValues; // For the refusal message.

    return $tier; // The stricter plan.
}

/**
 * The stricter of two sets of registry feature values. A set that could not be
 * read (false) makes the whole answer unreadable, which the callers already
 * treat as "no" for a yes/no feature.
 *
 * @param  array|false $own
 * @param  array|false $live
 * @return array|false
 */
function g2ml_testCopyStricterFeatures(array|false $own, array|false $live): array|false
{
    if ($own === false || $live === false) // One side is unknown.
    {
        return false; // So it is unknown whether both allow.
    }

    if ($own['unlimited'] === true) // Never gated on this copy.
    {
        $live['copyFeatures'] = []; // Nothing to compare.
        return $live; // Live decides.
    }

    if ($live['unlimited'] === true) // Never gated on live.
    {
        return $own; // This copy decides.
    }

    $features = []; // The stricter values.
    $slugs = array_keys($own['features'] + $live['features']); // Every name on either side.

    foreach ($slugs as $slug) // Each feature.
    {
        $inOwn  = array_key_exists($slug, $own['features']); // Known to this copy.
        $inLive = array_key_exists($slug, $live['features']); // Known to live.

        if ($inOwn) // Start from this copy's.
        {
            $value = $own['features'][$slug]; // Its value.
        }
        else // Only live has it.
        {
            $value = $live['features'][$slug]; // Live's value.
        }

        if (is_bool($value)) // Yes or no.
        {
            $value = ($inOwn && $inLive && $own['features'][$slug] === true && $live['features'][$slug] === true); // Both must allow.
        }
        elseif ($inOwn && $inLive && ($value === null || is_int($value))) // A number limit on both sides.
        {
            $value = g2ml_testCopyLowerLimit($value, $live['features'][$slug]); // The tighter one.
        }

        $features[$slug] = $value; // Keep it.
    }

    return ['unlimited' => false, 'features' => $features, 'copyFeatures' => $own['features']]; // With this copy's, for messages.
}

/**
 * Whether a setting value counts as "on".
 *
 * @param  mixed $value
 * @return bool
 */
function _g2ml_testCopyIsOn(mixed $value): bool
{
    if (is_string($value)) // Stored as words.
    {
        return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true); // The usual spellings.
    }

    return ($value === true || $value === 1); // A real yes.
}

/**
 * The stricter of this copy's and live's value of one gate setting.
 *
 * @param  string $settingID  A key of G2ML_TEST_COPY_GATE_SETTINGS.
 * @param  mixed  $own        This copy's value.
 * @param  mixed  $live       Live's value.
 * @return mixed
 */
function g2ml_testCopyStricterSetting(string $settingID, mixed $own, mixed $live): mixed
{
    switch (G2ML_TEST_COPY_GATE_SETTINGS[$settingID]) // How this one is compared.
    {
        case 'switch': // On only when both are.
            if (_g2ml_testCopyIsOn($own) && !_g2ml_testCopyIsOn($live)) // Live has it off.
            {
                g2ml_testCopyNoteLiveRefusal($settingID); // Any refusal now comes from live.
                return $live; // Off.
            }

            return $own; // This copy's answer is as strict.

        case 'protect': // On when either is.
            if (!_g2ml_testCopyIsOn($own) && _g2ml_testCopyIsOn($live)) // Only live protects.
            {
                return $live; // Keep the protection.
            }

            return $own; // This copy's answer is as strict.

        case 'lowest_zero_off': // 0 or less means no limit.
            if ((int) $live <= 0) // Live has no limit.
            {
                return $own; // This copy decides.
            }

            if ((int) $own > 0 && (int) $own <= (int) $live) // This copy is as tight.
            {
                return $own; // Keep it.
            }

            break; // Live is tighter.

        default: // The smaller number.
            if ((int) $own <= (int) $live) // This copy is as tight.
            {
                return $own; // Keep it.
            }
    }

    $GLOBALS['_g2ml_test_copy_own_numbers'][$settingID] = (int) $own; // For the refusal message.

    return $live; // Live's tighter number.
}

/**
 * Remember that something was refused because of the live limit.
 *
 * @param  string $gate  A plan column, feature name, setting name or gate name.
 * @return void
 */
function g2ml_testCopyNoteLiveRefusal(string $gate): void
{
    $GLOBALS['_g2ml_test_copy_live_refusals'][$gate] = true; // Kept for this request.
}

/**
 * After a plan limit refused: note it when this copy alone would have allowed.
 *
 * @param  array  $tier   A plan from g2ml_getOrgTier().
 * @param  string $field  The limit or flag that refused.
 * @param  int    $count  The current count; 0 for a yes/no flag.
 * @return void
 */
function g2ml_testCopyNoteTierRefusal(array $tier, string $field, int $count = 0): void
{
    if (!isset($tier['copyValues']) || !array_key_exists($field, $tier['copyValues'])) // Live did not tighten it.
    {
        return; // Nothing to say.
    }

    $own = $tier['copyValues'][$field]; // This copy's own answer.

    if ($own === null || $own === true || (is_int($own) && $count < $own)) // This copy would have allowed it.
    {
        g2ml_testCopyNoteLiveRefusal($field); // So live refused.
    }
}

/**
 * After a number setting refused: note it when this copy alone would have allowed.
 *
 * @param  string $settingID  The setting.
 * @param  int    $count      The current count.
 * @return void
 */
function g2ml_testCopyNoteSettingRefusal(string $settingID, int $count): void
{
    if (!isset($GLOBALS['_g2ml_test_copy_own_numbers'][$settingID])) // Live did not tighten it.
    {
        return; // Nothing to say.
    }

    $own = $GLOBALS['_g2ml_test_copy_own_numbers'][$settingID]; // This copy's own number.
    $noLimit = (G2ML_TEST_COPY_GATE_SETTINGS[$settingID] === 'lowest_zero_off' && $own <= 0); // This copy had none.

    if ($noLimit || $count < $own) // This copy would have allowed it.
    {
        g2ml_testCopyNoteLiveRefusal($settingID); // So live refused.
    }
}

/**
 * The sentence to add to a refusal that came from the live limit.
 *
 * @param  string ...$gates  The gates this message covers.
 * @return string            Plain text starting with a space, or ''. Always ''
 *                           on live and unmarked copies.
 */
function g2ml_testCopyLiveNote(string ...$gates): string
{
    foreach ($gates as $gate) // Each gate.
    {
        if (isset($GLOBALS['_g2ml_test_copy_live_refusals'][$gate])) // Live refused it.
        {
            $key   = 'test_copy.live_limit_note'; // The wording row.
            $words = ['test_copy.live_limit_note' => 'This refusal comes from the live site: a test site uses the stricter of its own limit and the live one.']; // English.

            if (function_exists('__') && __($key) !== $key) // A translation exists.
            {
                $words[$key] = __($key); // Use it.
            }

            return ' ' . $words[$key]; // Added after the refusal.
        }
    }

    return ''; // The refusal needs no extra words.
}
