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
 * 🧪 Go2My.Link — Seeing, changing and resetting a test copy's own values (#158)
 * ============================================================================
 *
 * The rules and the saving behind the dashboard page /staff/test-copy, where a
 * global administrator on a test copy (alpha, beta or rc) sees the live value
 * and the test copy's own value of each setting, piece of wording, plan,
 * feature, plan value and built-in LinksPage design, changes them, and puts
 * them back to following live (D-056, D-070, D-071, D-086).
 *
 * This file does NOT check who is asking: the page does that first.
 *
 * What it may write: rows of tblTestCopyValues for the copy that is running,
 * and the activity log. Nothing else. Settings are saved through setSetting()
 * (settings.php), which on a test copy writes only to tblTestCopyValues. Every
 * other kind goes through g2ml_testCopyWrite() and g2ml_testCopyRemove()
 * (test_copy.php). The resets delete this copy's rows only.
 *
 * On the live copy and on a copy nothing identifies, every function here
 * refuses or answers "nothing" WITHOUT any database query, so the live site
 * never reads tblTestCopyValues.
 *
 * Saving is refused while any of this copy's values cannot be read (D-071).
 * Removing rows (the resets) is still allowed then, as long as the table
 * answers, so a damaged row can be cleared from the page.
 *
 * Dependencies: test_copy.php, settings.php, pricing.php (loaded here);
 *               db_query.php and activity_logger.php at call time.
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
$g2mlGuardScriptPath = ''; // The script being run; empty when unknown.

if (isset($_SERVER['SCRIPT_FILENAME'])) // The web server or command line named it.
{
    $g2mlGuardScriptPath = (string) $_SERVER['SCRIPT_FILENAME']; // Keep it as text.
}

// https://www.php.net/manual/en/function.realpath.php
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__)) // This file was asked for directly.
{
    header('Location: https://go2my.link'); // Send the visitor to the site.
    exit; // Do nothing else.
}

unset($g2mlGuardScriptPath); // The name is not needed again.

require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php'; // g2ml_serverLog().
require_once __DIR__ . DIRECTORY_SEPARATOR . 'test_copy.php'; // The overlay, the writes and the views.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'settings.php'; // setSetting() and the setting types.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'pricing.php'; // How a plan value is picked.

// How many wording rows one page of the search shows.
const G2ML_TEST_COPY_MANAGE_PAGE_SIZE = 50;

// The longest text each column may hold: the live column's own size, so a test
// copy never shows something live could not store. Columns not listed are not text.
const G2ML_TEST_COPY_MANAGE_TEXT_LIMITS = [
    'tierName'            => 100, // tblSubscriptionTiers.
    'featureName'         => 150, // tblFeatures.
    'valueUnit'           => 50, // tblFeatures.
    'quotaPeriod'         => 20, // tblFeatures (one of three words, checked too).
    'defaultValueString'  => 255, // tblFeatures.
    'defaultValueJSON'    => 65535, // tblFeatures (JSON, checked too).
    'category'            => 50, // tblFeatures.
    'valueString'         => 255, // tblTierFeatures.
    'valueJSON'           => 65535, // tblTierFeatures (JSON, checked too).
    'templateName'        => 100, // tblLinksPageTemplates.
    'templateDescription' => 65535, // tblLinksPageTemplates.
    'templateHTML'        => 1000000, // tblLinksPageTemplates: a generous cap on a very large column.
    'templateCSS'         => 1000000, // tblLinksPageTemplates: the same.
    'templateThumbnail'   => 500, // tblLinksPageTemplates.
    'translationValue'    => 65535, // tblTranslations.
    'settingValue'        => 65535, // tblSettings.
];

// Columns that must hold JSON when they hold anything.
const G2ML_TEST_COPY_MANAGE_JSON_COLUMNS = ['defaultValueJSON', 'valueJSON'];

// The only words tblFeatures.quotaPeriod accepts.
const G2ML_TEST_COPY_MANAGE_QUOTA_PERIODS = ['day', 'month', 'billing_period'];

// Columns edited in a large box rather than a one-line box.
const G2ML_TEST_COPY_MANAGE_LONG_COLUMNS = ['templateHTML', 'templateCSS', 'templateDescription', 'defaultValueJSON', 'valueJSON'];

// Columns whose values are never written to the activity log or shown in a list.
const G2ML_TEST_COPY_MANAGE_UNLISTED_COLUMNS = ['templateHTML', 'templateCSS'];

// ============================================================================
// 🧮 Pure rules (no database)
// ============================================================================

/**
 * PURE — read one typed value for a column, by what the column may hold.
 *
 * Empty means "none" (or "unlimited" for a limit) only where the column allows
 * none; a column that must hold something refuses empty.
 *
 * @param  string $column  The column's name.
 * @param  string $type    A type from G2ML_TEST_COPY_COLUMNS.
 * @param  string $text    What was typed or chosen.
 * @return array{ok: bool, value: mixed}
 */
function g2ml_testCopyManageParseColumn(string $column, string $type, string $text): array
{
    $refused = ['ok' => false, 'value' => null]; // The answer for a value that cannot be used.
    $trimmed = trim($text); // Spaces around a number or a choice mean nothing.

    switch ($type) // By what the column holds.
    {
        case 'number': // A whole number, never empty.
        case 'number_or_none': // A whole number, or empty for none or unlimited.
            if ($trimmed === '') // Nothing typed.
            {
                if ($type === 'number_or_none') // Empty is allowed here.
                {
                    return ['ok' => true, 'value' => null]; // None or unlimited.
                }

                return $refused; // A number is needed.
            }

            // \A and \z anchor to the very start and end: https://www.php.net/manual/en/regexp.reference.anchors.php
            if (preg_match('/\A[0-9]{1,18}\z/', $trimmed) !== 1) // Not a whole number of 18 digits or fewer.
            {
                return $refused; // Refuse: never negative, never a fraction.
            }

            return ['ok' => true, 'value' => (int) $trimmed]; // The number.

        case 'flag': // Yes or no.
        case 'flag_or_none': // Yes, no, or not set.
            if ($trimmed === '1') // Yes.
            {
                return ['ok' => true, 'value' => 1]; // Stored as a number, as the database gives it.
            }

            if ($trimmed === '0') // No.
            {
                return ['ok' => true, 'value' => 0]; // The same.
            }

            if ($trimmed === '' && $type === 'flag_or_none') // Not set, where allowed.
            {
                return ['ok' => true, 'value' => null]; // None.
            }

            return $refused; // Anything else.

        case 'text': // Words that must be there.
        case 'text_or_none': // Words, or empty for none.
            if ($trimmed === '') // Nothing but spaces.
            {
                if ($type === 'text_or_none') // Empty is allowed here.
                {
                    return ['ok' => true, 'value' => null]; // None.
                }

                return $refused; // Words are needed.
            }

            $limit = 65535; // The size of an ordinary text column.

            if (isset(G2ML_TEST_COPY_MANAGE_TEXT_LIMITS[$column])) // The column has its own size.
            {
                $limit = G2ML_TEST_COPY_MANAGE_TEXT_LIMITS[$column]; // Use it.
            }

            if (mb_strlen($text, 'UTF-8') > $limit || !mb_check_encoding($text, 'UTF-8')) // Too long, or not valid text.
            {
                return $refused; // Refuse rather than cut it short.
            }

            // https://www.php.net/manual/en/function.json-validate.php
            if (in_array($column, G2ML_TEST_COPY_MANAGE_JSON_COLUMNS, true) && !json_validate($text)) // Not JSON.
            {
                return $refused; // Refuse.
            }

            if ($column === 'quotaPeriod' && !in_array($trimmed, G2ML_TEST_COPY_MANAGE_QUOTA_PERIODS, true)) // Not one of the three words.
            {
                return $refused; // Refuse.
            }

            if ($column === 'quotaPeriod') // One of the three words.
            {
                return ['ok' => true, 'value' => $trimmed]; // Without spaces.
            }

            return ['ok' => true, 'value' => $text]; // As typed: spacing in HTML and CSS matters.

        default: // A type that does not exist.
            return $refused; // Refuse.
    }
}

/**
 * PURE — a live database value in the form g2ml_testCopyManageParseColumn()
 * gives, so the two can be compared exactly.
 *
 * @param  mixed  $value  As the database gave it (text, or null).
 * @param  string $type   A type from G2ML_TEST_COPY_COLUMNS.
 * @return mixed
 */
function g2ml_testCopyManageLiveValue(mixed $value, string $type): mixed
{
    if ($value === null) // No value.
    {
        return null; // Stays none.
    }

    if (str_starts_with($type, 'number')) // A number column.
    {
        return (int) $value; // As a number.
    }

    if (str_starts_with($type, 'flag')) // A yes or no column.
    {
        if ((int) $value === 1 || $value === true) // Yes.
        {
            return 1; // As a number.
        }

        return 0; // No.
    }

    return (string) $value; // Text.
}

/**
 * PURE — the columns of a parsed row that differ from the live row.
 *
 * @param  string     $dataKind  A kind listed in G2ML_TEST_COPY_COLUMNS.
 * @param  array|null $liveRow   The live row, or null when live has none.
 * @param  array      $parsed    Column => value from g2ml_testCopyManageParseColumn().
 * @return array                 Column => value, the differing columns only.
 */
function g2ml_testCopyManageDiffering(string $dataKind, ?array $liveRow, array $parsed): array
{
    $changed = []; // Nothing differs yet.

    foreach ($parsed as $column => $value) // Each column given.
    {
        if (!isset(G2ML_TEST_COPY_COLUMNS[$dataKind][$column])) // Not a column a test copy may change.
        {
            continue; // Ignore it.
        }

        $liveValue = null; // Live has nothing unless shown otherwise.

        if ($liveRow !== null && array_key_exists($column, $liveRow)) // Live has this column.
        {
            $liveValue = g2ml_testCopyManageLiveValue($liveRow[$column], G2ML_TEST_COPY_COLUMNS[$dataKind][$column]); // In the same form.
        }
        elseif ($column === 'isUnlimited') // A plan value live has no row for: "not unlimited".
        {
            $liveValue = 0; // As a new live row would be.
        }

        if ($liveValue !== $value) // Different.
        {
            $changed[$column] = $value; // Keep it.
        }
    }

    return $changed; // Only the differences.
}

/**
 * PURE — whether typed text suits a setting, by the live row's data type and,
 * where live lists them, its allowed values.
 *
 * @param  string      $value     What was typed.
 * @param  string|null $dataType  tblSettings.settingDataType.
 * @param  string|null $allowed   tblSettings.settingValuesAllowed (one per line), or null.
 * @return bool
 */
function g2ml_testCopyManageSettingFits(string $value, ?string $dataType, ?string $allowed = null): bool
{
    if (strlen($value) > G2ML_TEST_COPY_MANAGE_TEXT_LIMITS['settingValue'] || !mb_check_encoding($value, 'UTF-8')) // Too long, or not valid text.
    {
        return false; // Refuse.
    }

    if ($allowed !== null && trim($allowed) !== '') // Live lists the values it accepts.
    {
        $choices = array_map('trim', preg_split('/\R/', $allowed)); // One per line.

        if (!in_array(trim($value), $choices, true)) // Not one of them.
        {
            return false; // Refuse.
        }
    }

    switch ($dataType) // By the live row's type.
    {
        case 'integer': // A whole number, perhaps negative.
            return (preg_match('/\A-?[0-9]{1,18}\z/', trim($value)) === 1); // Digits only.

        case 'float': // Any number.
            return (is_numeric(trim($value)) && is_finite((float) trim($value))); // A real number.

        case 'boolean': // On or off.
            return in_array($value, ['0', '1'], true); // From the page's own choice.

        case 'json': // JSON text.
            return json_validate($value); // https://www.php.net/manual/en/function.json-validate.php

        case 'url': // A web address, or nothing.
            if ($value === '') // Nothing.
            {
                return true; // Allowed: live may be empty too.
            }

            return (filter_var($value, FILTER_VALIDATE_URL) !== false); // https://www.php.net/manual/en/filter.filters.validate.php

        case 'email': // An e-mail address, or nothing.
            if ($value === '') // Nothing.
            {
                return true; // Allowed.
            }

            return (filter_var($value, FILTER_VALIDATE_EMAIL) !== false); // A real-looking address.

        default: // Words.
            return true; // Anything.
    }
}

/**
 * PURE — typed text as it is checked and stored: without surrounding spaces for
 * a number, switch, web address or e-mail address, or where live lists the
 * allowed values. Text and JSON are kept exactly as typed.
 *
 * @param  string      $value     What was typed.
 * @param  string|null $dataType  tblSettings.settingDataType.
 * @param  string|null $allowed   tblSettings.settingValuesAllowed, or null.
 * @return string
 */
function g2ml_testCopyManageSettingNormalise(string $value, ?string $dataType, ?string $allowed = null): string
{
    if (in_array($dataType, ['integer', 'float', 'boolean', 'url', 'email'], true)) // Spaces mean nothing here.
    {
        return trim($value); // Without them.
    }

    if ($allowed !== null && trim($allowed) !== '') // Compared with a list, trimmed.
    {
        return trim($value); // Stored the way it was compared.
    }

    return $value; // As typed.
}

/**
 * PURE — whether typed text means the same as live's value, once both are read
 * as the setting's type (so "true" and "1" are the same switch).
 *
 * @param  string      $typed     What was typed.
 * @param  string|null $liveRaw   Live's value as stored (value, else default), or null.
 * @param  string|null $dataType  tblSettings.settingDataType.
 * @return bool
 */
function g2ml_testCopyManageSettingSame(string $typed, ?string $liveRaw, ?string $dataType): bool
{
    if ($liveRaw === null) // Live has no value.
    {
        return false; // Anything typed differs.
    }

    return (_g2ml_castSettingValue($typed, $dataType) === _g2ml_castSettingValue($liveRaw, $dataType)); // Read the same way the site reads them.
}

/**
 * PURE — whether text could be a new wording key: 1 to 255 letters, digits,
 * dots, hyphens and underscores, as the keys the code uses are.
 *
 * @param  string $key
 * @return bool
 */
function g2ml_testCopyManageWordingKeyLooksValid(string $key): bool
{
    return (preg_match('/\A[A-Za-z0-9_.\-]{1,255}\z/', $key) === 1); // The whole text must fit.
}

/**
 * PURE — a setting's value as the site would use it, from its Default and
 * System values: System first, then Default, skipping one that is empty (null).
 *
 * @param  array<string, string|null> $byScope  'System' and/or 'Default' => value (value, else default).
 * @return string|null
 */
function g2ml_testCopyManageSettingInUse(array $byScope): ?string
{
    foreach (['System', 'Default'] as $scope) // The order getSetting() uses.
    {
        if (isset($byScope[$scope])) // This scope has a value.
        {
            return $byScope[$scope]; // It wins.
        }
    }

    return null; // Neither has one.
}

/**
 * PURE — one plan value (a tblTierFeatures row) in words, for the lists.
 *
 * @param  array|null $row  The row, or null when there is none.
 * @return string           Plain text; escape it where it is printed.
 */
function g2ml_testCopyManagePlanValueText(?array $row): string
{
    if ($row === null) // No row.
    {
        return g2ml_words('test_copy_manage.plan_value_none', 'No value: the feature\'s own default applies.'); // Say so.
    }

    if (isset($row['isUnlimited']) && (int) $row['isUnlimited'] === 1) // Unlimited.
    {
        return g2ml_words('test_copy_manage.value_unlimited', 'Unlimited'); // Say so.
    }

    $parts = []; // Each value that is set.

    if (isset($row['valueBoolean'])) // A yes or no.
    {
        if ((int) $row['valueBoolean'] === 1) // Yes.
        {
            $parts[] = g2ml_words('test_copy_manage.value_yes', 'Yes'); // The word.
        }
        else // No.
        {
            $parts[] = g2ml_words('test_copy_manage.value_no', 'No'); // The word.
        }
    }

    foreach (['valueInt', 'valueString', 'valueJSON'] as $column) // The other values.
    {
        if (isset($row[$column])) // Set.
        {
            $parts[] = (string) $row[$column]; // As it is.
        }
    }

    if (count($parts) === 0) // Nothing at all.
    {
        return g2ml_words('test_copy_manage.value_empty', 'Empty'); // Say so.
    }

    return implode('; ', $parts); // All of them.
}

/**
 * PURE — the three test copies' addresses for this page, for the live copy,
 * which only links to them.
 *
 * @return array<string, string>  copy name => address.
 */
function g2ml_testCopyManageTestAddresses(): array
{
    $addresses = []; // Filled below.

    foreach (['alpha', 'beta', 'rc'] as $copyName) // Each test copy.
    {
        $addresses[$copyName] = g2ml_siteBaseURL('admin', $copyName) . '/staff/test-copy'; // Its dashboard's page.
    }

    return $addresses; // All three.
}

/**
 * PURE — the form token name for one form on the page. A row's key is hashed so
 * that any key makes a short, safe name, and every row has its own (#147).
 *
 * @param  string $action  'save', 'follow', 'reset_kind' or 'reset_all'.
 * @param  string $kind    The kind, or '' for the whole copy.
 * @param  string $rowKey  The row's key, or ''.
 * @return string
 */
function g2ml_testCopyManageFormName(string $action, string $kind, string $rowKey): string
{
    $name = 'test_copy_' . $action; // The action.

    if ($kind !== '') // For one kind.
    {
        $name .= '_' . $kind; // Add it.
    }

    if ($rowKey !== '') // For one row.
    {
        $name .= '_' . substr(hash('sha256', $rowKey), 0, 16); // https://www.php.net/manual/en/function.hash.php
    }

    return $name; // For example "test_copy_save_plan_1a2b3c4d5e6f7a8b".
}

// ============================================================================
// 📖 Reading (test copies only; live and unmarked copies ask nothing)
// ============================================================================

/**
 * How this copy's own rows stand: whether the table answers, whether every
 * kind can be read, and every row by kind (null for a damaged row).
 *
 * @return array{copy: string|null, tableAnswers: bool, readable: bool, rows: array<string, array<string, array|null>>, damaged: int}
 */
function g2ml_testCopyManageState(): array
{
    $state = ['copy' => g2ml_testCopyName(), 'tableAnswers' => false, 'readable' => false, 'rows' => [], 'damaged' => 0]; // Nothing known yet.

    if ($state['copy'] === null) // Live or unmarked.
    {
        return $state; // No query at all.
    }

    // https://www.php.net/manual/en/mysqli.quickstart.prepared-statements.php
    $rows = dbSelect( // Every row of this copy.
        'SELECT `dataKind`, `rowKey`, `changedColumns` FROM `tblTestCopyValues` WHERE `copyName` = ? ORDER BY `dataKind`, `rowKey`',
        's',
        [$state['copy']]
    );

    if ($rows === false) // The table is missing or the database did not answer.
    {
        return $state; // Nothing can be changed or removed.
    }

    $state['tableAnswers'] = true; // It answered.

    foreach ($rows as $row) // Each row.
    {
        $columns = json_decode((string) $row['changedColumns'], true); // JSON to an array.

        if (!is_array($columns)) // Damaged.
        {
            $columns = null; // Marked as unreadable.
            $state['damaged']++; // Counted.
        }

        $state['rows'][(string) $row['dataKind']][(string) $row['rowKey']] = $columns; // Kept under its kind and key.
    }

    $state['readable'] = !g2ml_testCopyValuesUnreadable(); // Whether the pages can use every kind (D-071).

    return $state; // The whole picture.
}

/**
 * The site-wide settings, with live's value and this copy's. Secret settings are
 * left out: their values are never shown. Shared settings (the same in every
 * copy, D-112) are listed with live's value only, marked 'shared'.
 *
 * @return array{rows: array<int, array>, hidden: int}|false  false on a database fault or when not a test copy.
 */
function g2ml_testCopyManageSettings(): array|false
{
    if (g2ml_testCopyName() === null) // Live or unmarked.
    {
        return false; // No query.
    }

    $liveRows = dbSelect( // The live Default and System rows, as loadSettingsCache() reads them.
        "SELECT `settingID`, `settingScope`, `settingScopeRef`, `settingValue`, `settingDefault`, `settingDataType`, "
        . "`settingValuesAllowed`, `settingDescription`, `isSensitive` FROM `tblSettings` "
        . "WHERE `settingScope` IN ('Default', 'System') AND `settingScopeRef` IS NULL ORDER BY `settingID`, `settingScope`"
    );

    if ($liveRows === false) // The database did not answer.
    {
        return false; // Say so.
    }

    $settings = []; // Lower-case name => what is known about it.
    $hidden   = []; // Lower-case names of secret settings.

    foreach ($liveRows as $row) // Each live row.
    {
        $name = strtolower((string) $row['settingID']); // The database ignores capitals, so this does too.

        if ((int) $row['isSensitive'] === 1) // Secret.
        {
            $hidden[$name] = true; // Never listed, never changed here.
            continue; // Next row.
        }

        if (!isset($settings[$name])) // The first row of this setting.
        {
            $settings[$name] = ['settingID' => (string) $row['settingID'], 'dataType' => (string) $row['settingDataType'], // Live's spelling and type.
                'allowed' => $row['settingValuesAllowed'], 'description' => (string) $row['settingDescription'], 'live' => [], 'copy' => []]; // The rest.
        }

        if ($row['settingScope'] === 'System') // The System row decides the type when there is one.
        {
            $settings[$name]['dataType'] = (string) $row['settingDataType']; // Its type.
            $settings[$name]['allowed']  = $row['settingValuesAllowed']; // Its allowed values.
        }

        $value = $row['settingValue']; // The stored value.

        if ($value === null) // None stored.
        {
            $value = $row['settingDefault']; // Its default, as loadSettingsCache() does.
        }

        $settings[$name]['live'][(string) $row['settingScope']] = $value; // Live's value at this scope.
    }

    foreach (array_keys($hidden) as $name) // A setting with any secret row.
    {
        unset($settings[$name]); // Never listed.
    }

    $overlaid = g2ml_testCopyOverlaySettings($liveRows); // This copy's values on top (live's when unreadable).

    foreach ($overlaid as $row) // Each row as this copy sees it.
    {
        $name = strtolower((string) $row['settingID']); // Its name.

        if (!isset($settings[$name]) || $row['settingScopeRef'] !== null) // Not a listed setting, or not site-wide.
        {
            continue; // Skip it.
        }

        $value = $row['settingValue']; // This copy's value.

        if ($value === null) // None.
        {
            $value = $row['settingDefault']; // Its default.
        }

        $settings[$name]['copy'][(string) $row['settingScope']] = $value; // This copy's value at this scope.
    }

    $differences = g2ml_testCopyDifferences('setting'); // This copy's own rows; null when unreadable.
    $keptKeys    = []; // Lower-case row keys this copy keeps.

    if (is_array($differences)) // Readable.
    {
        foreach (array_keys($differences) as $rowKey) // Each kept row.
        {
            $keptKeys[strtolower((string) $rowKey)] = true; // Remember it.
        }
    }

    $list = []; // The rows to show.

    foreach ($settings as $name => $setting) // Each listed setting.
    {
        $shared  = g2ml_testCopySettingIsShared($setting['settingID']); // The same in every copy (D-112).
        $changed = (!$shared && (isset($keptKeys['system|' . $name]) || isset($keptKeys['default|' . $name]))); // This copy keeps a value it uses.
        $scope   = 'Default'; // Saved under the scope live has, so live's data type is kept.

        if (array_key_exists('System', $setting['live'])) // Live has a System row.
        {
            $scope = 'System'; // That one.
        }

        $list[]  = [ // One row.
            'key'         => $scope . '|' . $setting['settingID'], // The key it is saved under.
            'shared'      => $shared, // Live's value only, never changed here.
            'settingID'   => $setting['settingID'], // Live's spelling.
            'dataType'    => $setting['dataType'], // Live's type.
            'allowed'     => $setting['allowed'], // Live's allowed values, or null.
            'description' => $setting['description'], // What it is for.
            'live'        => g2ml_testCopyManageSettingInUse($setting['live']), // Live's value in use.
            'copy'        => g2ml_testCopyManageSettingInUse($setting['copy']), // This copy's value in use.
            'changed'     => $changed, // Whether this copy keeps its own.
        ];
    }

    return ['rows' => $list, 'hidden' => count($hidden)]; // The list, and how many were left out.
}

/**
 * The languages live knows, in their own order.
 *
 * @return array<int, array{localeCode: string, languageName: string}>|false
 */
function g2ml_testCopyManageLanguages(): array|false
{
    if (g2ml_testCopyName() === null) // Live or unmarked.
    {
        return false; // No query.
    }

    return dbSelect('SELECT `localeCode`, `languageName` FROM `tblLanguages` ORDER BY `sortOrder`, `localeCode`'); // Every language, used or not.
}

/**
 * One page of live wording for a language, found by part of its key, with this
 * copy's words beside each.
 *
 * @param  string $locale  The language, as live spells it.
 * @param  string $search  Part of the key; '' for all.
 * @param  int    $page    From 1.
 * @return array{rows: array<int, array>, total: int, page: int, pages: int}|false
 */
function g2ml_testCopyManageWordingSearch(string $locale, string $search, int $page): array|false
{
    if (g2ml_testCopyName() === null) // Live or unmarked.
    {
        return false; // No query.
    }

    // LIKE treats % and _ as wildcards and \ as their escape, so they are escaped
    // to be found as themselves: https://dev.mysql.com/doc/refman/8.4/en/string-comparison-functions.html
    $pattern = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%'; // Anywhere in the key.

    $count = dbSelectOne( // How many match.
        'SELECT COUNT(*) AS `total` FROM `tblTranslations` WHERE `localeCode` = ? AND `translationKey` LIKE ?',
        'ss',
        [$locale, $pattern]
    );

    if (!is_array($count)) // The database did not answer.
    {
        return false; // Say so.
    }

    $total = (int) $count['total']; // The number found.
    $pages = max(1, (int) ceil($total / G2ML_TEST_COPY_MANAGE_PAGE_SIZE)); // At least one page.
    $page  = min(max(1, $page), $pages); // Within range.

    $rows = dbSelect( // This page of them.
        'SELECT `localeCode`, `translationKey`, `translationValue` FROM `tblTranslations` WHERE `localeCode` = ? AND `translationKey` LIKE ? '
        . 'ORDER BY `translationKey` LIMIT ? OFFSET ?',
        'ssii',
        [$locale, $pattern, G2ML_TEST_COPY_MANAGE_PAGE_SIZE, ($page - 1) * G2ML_TEST_COPY_MANAGE_PAGE_SIZE]
    );

    if ($rows === false) // The database did not answer.
    {
        return false; // Say so.
    }

    $list = []; // The rows to show.

    foreach ($rows as $row) // Each live row.
    {
        $live = [(string) $row['translationKey'] => (string) $row['translationValue']]; // Live's words.
        $copy = g2ml_testCopyOverlayWording((string) $row['localeCode'], $live); // This copy's, matched as the pages match them.
        $list[] = [ // One row.
            'key'     => $row['localeCode'] . '|' . $row['translationKey'], // Its row key.
            'live'    => (string) $row['translationValue'], // Live's words.
            'copy'    => (string) $copy[(string) $row['translationKey']], // This copy's words.
            'changed' => g2ml_testCopyManageWordingKept((string) $row['localeCode'], (string) $row['translationKey']), // Whether this copy keeps its own.
        ];
    }

    return ['rows' => $list, 'total' => $total, 'page' => $page, 'pages' => $pages]; // The page.
}

/**
 * Whether this copy keeps its own words for a key, matched as the pages match
 * them (capitals aside).
 *
 * @param  string $locale
 * @param  string $key
 * @return bool
 */
function g2ml_testCopyManageWordingKept(string $locale, string $key): bool
{
    $differences = g2ml_testCopyDifferences('wording'); // This copy's words; null when unreadable.

    if (!is_array($differences)) // Unreadable, or not a test copy.
    {
        return false; // Live words are shown.
    }

    foreach (array_keys($differences) as $rowKey) // Each kept row.
    {
        if (strcasecmp((string) $rowKey, $locale . '|' . $key) === 0) // The same key, capitals aside.
        {
            return true; // Kept.
        }
    }

    return false; // Not kept.
}

/**
 * Every piece of wording this copy keeps, with live's words beside it. A row
 * for a language live does not know is marked as not used.
 *
 * @return array<int, array>|false
 */
function g2ml_testCopyManageWordingChanged(): array|false
{
    if (g2ml_testCopyName() === null) // Live or unmarked.
    {
        return false; // No query.
    }

    $differences = g2ml_testCopyDifferences('wording'); // This copy's words.

    if (!is_array($differences)) // Unreadable.
    {
        return []; // Nothing to list; the damaged rows are listed elsewhere.
    }

    $languages = g2ml_testCopyManageLanguages(); // Live's languages.

    if ($languages === false) // The database did not answer.
    {
        return false; // Say so.
    }

    $known = []; // Lower-case code => live's spelling.

    foreach ($languages as $language) // Each language.
    {
        $known[strtolower((string) $language['localeCode'])] = (string) $language['localeCode']; // Remember it.
    }

    $list = []; // The rows to show.

    foreach ($differences as $rowKey => $columns) // Each kept row.
    {
        $parts = explode('|', (string) $rowKey, 2); // Language, then key.
        $used  = (count($parts) === 2 && isset($known[strtolower($parts[0])])); // A language live knows.
        $live  = null; // Live's words, if any.

        if ($used) // Look live's words up.
        {
            $row = dbSelectOne( // The live row, capitals aside.
                'SELECT `translationValue` FROM `tblTranslations` WHERE `localeCode` = ? AND `translationKey` = ? LIMIT 1',
                'ss',
                [$parts[0], $parts[1]]
            );

            if ($row === false) // The database did not answer.
            {
                return false; // Say so.
            }

            if (is_array($row)) // Live has it.
            {
                $live = (string) $row['translationValue']; // Live's words.
            }
        }

        $copy = null; // This copy's words.

        if (isset($columns['translationValue']) && is_string($columns['translationValue'])) // Usable words.
        {
            $copy = $columns['translationValue']; // Them.
        }

        $list[] = ['key' => (string) $rowKey, 'live' => $live, 'copy' => $copy, 'changed' => true, 'used' => ($used && $copy !== null)]; // One row.
    }

    return $list; // All of them.
}

/**
 * The live rows of one kind that has columns (plan, feature, linkspage_design),
 * keyed by their row key, with only the columns a test copy may change.
 *
 * @param  string $dataKind  'plan', 'feature' or 'linkspage_design'.
 * @return array<string, array>|false
 */
function _g2ml_testCopyManageLiveRows(string $dataKind): array|false
{
    $columns = '`' . implode('`, `', array_keys(G2ML_TEST_COPY_COLUMNS[$dataKind])) . '`'; // The allowed columns, from a fixed list.

    if ($dataKind === 'plan') // tblSubscriptionTiers.
    {
        $rows    = dbSelect('SELECT `tierID` AS `rowKey`, ' . $columns . ' FROM `tblSubscriptionTiers` ORDER BY `sortOrder`, `tierUID`'); // Every plan.
    }
    elseif ($dataKind === 'feature') // tblFeatures.
    {
        $rows    = dbSelect('SELECT `featureSlug` AS `rowKey`, `valueType`, ' . $columns . ' FROM `tblFeatures` ORDER BY `sortOrder`, `featureUID`'); // Every feature.
    }
    else // tblLinksPageTemplates: the built-in designs only.
    {
        $rows    = dbSelect('SELECT `templateSlug` AS `rowKey`, ' . $columns . ' FROM `tblLinksPageTemplates` WHERE `isSystem` = 1 ORDER BY `sortOrder`, `templateUID`'); // Every built-in design.
    }

    if ($rows === false) // The database did not answer.
    {
        return false; // Say so.
    }

    $byKey = []; // Row key => row.

    foreach ($rows as $row) // Each row.
    {
        $key = (string) $row['rowKey']; // Live's spelling.
        unset($row['rowKey']); // Not a column of its own.
        $byKey[$key] = $row; // Kept.
    }

    return $byKey; // All of them.
}

/**
 * The rows of a kind with columns, as live has them and as this copy shows them.
 *
 * @param  string $dataKind  'plan', 'feature', 'plan_feature' or 'linkspage_design'.
 * @return array<int, array{key: string, label: string, live: array|null, copy: array|null, changed: bool}>|false
 */
function g2ml_testCopyManageRows(string $dataKind): array|false
{
    if (g2ml_testCopyName() === null || !isset(G2ML_TEST_COPY_COLUMNS[$dataKind])) // Live, unmarked, or not such a kind.
    {
        return false; // No query.
    }

    if ($dataKind === 'plan_feature') // Plan values are worked out per plan.
    {
        return _g2ml_testCopyManagePlanValueRows(); // Their own reader.
    }

    $liveRows = _g2ml_testCopyManageLiveRows($dataKind); // The live rows.

    if ($liveRows === false) // The database did not answer.
    {
        return false; // Say so.
    }

    $differences = g2ml_testCopyDifferences($dataKind); // This copy's rows; null when unreadable.
    $labels      = ['plan' => 'tierName', 'feature' => 'featureName', 'linkspage_design' => 'templateName']; // The column that names a row.
    $list        = []; // The rows to show.

    foreach ($liveRows as $key => $row) // Each live row.
    {
        $changed = (is_array($differences) && isset($differences[$key])); // This copy keeps its own, under live's spelling.
        $list[]  = [ // One row.
            'key'     => (string) $key, // Its row key.
            'label'   => (string) $row[$labels[$dataKind]], // Its live name.
            'live'    => $row, // Live's columns.
            'copy'    => g2ml_testCopyOverlayRow($dataKind, (string) $key, $row), // As this copy shows it.
            'changed' => $changed, // Whether this copy keeps its own.
        ];
    }

    return $list; // All of them.
}

/**
 * Every plan's value for every feature, as live picks it (the latest effective
 * row, worked out in the live view) and as this copy shows it.
 *
 * @return array<int, array>|false
 */
function _g2ml_testCopyManagePlanValueRows(): array|false
{
    $plans    = dbSelect('SELECT `tierID`, `tierName` FROM `tblSubscriptionTiers` ORDER BY `sortOrder`, `tierUID`'); // Every plan.
    $features = dbSelect('SELECT `featureUID`, `featureSlug`, `featureName` FROM `tblFeatures` ORDER BY `sortOrder`, `featureUID`'); // Every feature.

    if ($plans === false || $features === false) // The database did not answer.
    {
        return false; // Say so.
    }

    $differences = g2ml_testCopyDifferences('plan_feature'); // This copy's rows; null when unreadable.
    $list        = []; // The rows to show.

    foreach ($plans as $plan) // Each plan.
    {
        $tierID  = (string) $plan['tierID']; // Live's spelling.
        $winners = g2ml_testCopyInView('live', static function () use ($tierID): array|false // As pricing picks them on live.
        {
            $rows = _g2ml_pricingFetchTierFeatures($tierID); // The plan's current rows.

            if ($rows === false) // The database did not answer.
            {
                return false; // Say so.
            }

            return _g2ml_pricingReduceLatestEffective($rows); // The latest one per feature.
        });

        if ($winners === false) // The database did not answer.
        {
            return false; // Say so.
        }

        foreach ($features as $feature) // Each feature.
        {
            $key     = $tierID . '|' . $feature['featureSlug']; // Its row key.
            $uid     = (string) $feature['featureUID']; // Where live's row sits.
            $live    = null; // Live has none unless shown otherwise.
            $compare = ['valueBoolean' => null, 'valueInt' => null, 'valueString' => null, 'valueJSON' => null, 'isUnlimited' => 0]; // A blank row.

            if (isset($winners[$uid])) // Live has a row.
            {
                $live    = $winners[$uid]; // It.
                $compare = $live; // Overlaid below.
            }

            $copy    = g2ml_testCopyOverlayRow('plan_feature', $key, $compare); // As this copy shows it.
            $changed = (is_array($differences) && isset($differences[$key])); // This copy keeps its own.

            if ($live === null && !$changed) // Neither has a value.
            {
                $copy = null; // The feature's default applies on both.
            }

            $list[] = ['key' => $key, 'label' => $plan['tierName'] . ' — ' . $feature['featureName'], 'live' => $live, 'copy' => $copy, 'changed' => $changed]; // One row.
        }
    }

    return $list; // All of them.
}

// ============================================================================
// ✏️ Saving
// ============================================================================

/**
 * Save this test copy's own value of one row, or remove it when it now equals
 * live. Only that copy's row in tblTestCopyValues is written.
 *
 * @param  string $dataKind  One of G2ML_TEST_COPY_KINDS.
 * @param  string $rowKey    The row's key (settings: "System|name").
 * @param  array  $posted    Column => typed text ('settingValue' for a setting,
 *                           'translationValue' for wording).
 * @param  int    $staffUID  The administrator.
 * @return array{error: string, column: string, rowKey: string, followsLive: bool, logged: bool}
 *   error is '' on success, or 'not_test_copy', 'unknown_kind', 'unreadable',
 *   'key_too_long', 'unknown_key', 'unknown_language', 'bad_key', 'shared',
 *   'secret', 'invalid_value' (column says which) or 'save_failed'.
 */
function g2ml_testCopyManageSave(string $dataKind, string $rowKey, array $posted, int $staffUID): array
{
    $answer = ['error' => '', 'column' => '', 'rowKey' => $rowKey, 'followsLive' => false, 'logged' => false]; // Nothing done yet.

    if (g2ml_testCopyName() === null) // Live or unmarked.
    {
        $answer['error'] = 'not_test_copy'; // Refuse, with no query.
        return $answer; // Stop.
    }

    if (!in_array($dataKind, G2ML_TEST_COPY_KINDS, true)) // Not a kind.
    {
        $answer['error'] = 'unknown_kind'; // Refuse.
        return $answer; // Stop.
    }

    if (g2ml_testCopyValuesUnreadable()) // Some of this copy's values cannot be read (D-071).
    {
        $answer['error'] = 'unreadable'; // Refuse every save.
        return $answer; // Stop.
    }

    if ($rowKey === '' || mb_strlen($rowKey, 'UTF-8') > G2ML_TEST_COPY_KEY_LENGTH) // No key, or longer than the table holds.
    {
        $answer['error'] = 'key_too_long'; // Refused, never cut short.

        if ($rowKey === '') // No key at all.
        {
            $answer['error'] = 'unknown_key'; // Say so instead.
        }

        return $answer; // Stop.
    }

    if ($dataKind === 'setting') // Settings have their own rules.
    {
        return _g2ml_testCopyManageSaveSetting($rowKey, $posted, $staffUID); // Through setSetting().
    }

    if ($dataKind === 'wording') // Wording has one column and may add a key.
    {
        return _g2ml_testCopyManageSaveWording($rowKey, $posted, $staffUID); // Its own reader.
    }

    $found = _g2ml_testCopyManageFindLiveRow($dataKind, $rowKey); // Live's row and spelling.

    if ($found === false) // The database did not answer.
    {
        $answer['error'] = 'save_failed'; // Say so.
        return $answer; // Stop.
    }

    if ($found === null) // Live has no such row.
    {
        $answer['error'] = 'unknown_key'; // Refuse: shared rows point at live's row numbers.
        return $answer; // Stop.
    }

    $answer['rowKey'] = $found['key']; // Live's spelling.
    $parsed           = []; // The typed values, read.

    foreach (G2ML_TEST_COPY_COLUMNS[$dataKind] as $column => $type) // Each column a test copy may change.
    {
        if (!isset($posted[$column]) || !is_string($posted[$column])) // Not sent.
        {
            $answer['error']  = 'invalid_value'; // Every column must be sent.
            $answer['column'] = $column; // Which.
            return $answer; // Stop.
        }

        $read = g2ml_testCopyManageParseColumn($column, $type, $posted[$column]); // Read it.

        if (!$read['ok']) // Not usable.
        {
            $answer['error']  = 'invalid_value'; // Say so.
            $answer['column'] = $column; // Which.
            return $answer; // Stop.
        }

        $parsed[$column] = $read['value']; // Keep it.
    }

    $changed = g2ml_testCopyManageDiffering($dataKind, $found['row'], $parsed); // Only what differs from live.

    return _g2ml_testCopyManageStore($dataKind, $found['key'], $changed, $staffUID); // Saved, or removed.
}

/**
 * Live's row for a key of a kind with columns, and live's spelling of the key.
 *
 * @param  string $dataKind  'plan', 'feature', 'plan_feature' or 'linkspage_design'.
 * @param  string $rowKey    The key as given.
 * @return array{key: string, row: array|null}|null|false  null when live has no
 *         such plan, feature or design; false on a database fault. For a plan
 *         value, row is null when live has no row (allowed).
 */
function _g2ml_testCopyManageFindLiveRow(string $dataKind, string $rowKey): array|null|false
{
    if ($dataKind !== 'plan_feature') // A plan, feature or design.
    {
        $rows = _g2ml_testCopyManageLiveRows($dataKind); // Every live row of the kind.

        if ($rows === false) // The database did not answer.
        {
            return false; // Say so.
        }

        foreach ($rows as $key => $row) // Each live row.
        {
            if (strcasecmp((string) $key, $rowKey) === 0) // The database ignores capitals, so this does too.
            {
                return ['key' => (string) $key, 'row' => $row]; // Live's spelling and row.
            }
        }

        return null; // Live has none.
    }

    $parts = explode('|', $rowKey, 2); // Plan, then feature.

    if (count($parts) !== 2) // Not that shape.
    {
        return null; // No such row.
    }

    $plan    = dbSelectOne('SELECT `tierID` FROM `tblSubscriptionTiers` WHERE `tierID` = ? LIMIT 1', 's', [$parts[0]]); // The plan.
    $feature = dbSelectOne('SELECT `featureUID`, `featureSlug` FROM `tblFeatures` WHERE `featureSlug` = ? LIMIT 1', 's', [$parts[1]]); // The feature.

    if ($plan === false || $feature === false) // The database did not answer.
    {
        return false; // Say so.
    }

    if ($plan === null || $feature === null) // Either is missing on live.
    {
        return null; // Refuse.
    }

    $tierID  = (string) $plan['tierID']; // Live's spelling.
    $winners = g2ml_testCopyInView('live', static function () use ($tierID): array|false // As pricing picks it on live.
    {
        $rows = _g2ml_pricingFetchTierFeatures($tierID); // The plan's current rows.

        if ($rows === false) // The database did not answer.
        {
            return false; // Say so.
        }

        return _g2ml_pricingReduceLatestEffective($rows); // The latest one per feature.
    });

    if ($winners === false) // The database did not answer.
    {
        return false; // Say so.
    }

    $row = null; // Live has no row unless shown otherwise (allowed for a plan value).

    if (isset($winners[(string) $feature['featureUID']])) // Live has one.
    {
        $row = $winners[(string) $feature['featureUID']]; // It.
    }

    return ['key' => $tierID . '|' . $feature['featureSlug'], 'row' => $row]; // Live's spelling and row.
}

/**
 * Save the differing columns, or remove the row when nothing differs, then
 * record it.
 *
 * @param  string $dataKind
 * @param  string $rowKey    Live's spelling.
 * @param  array  $changed   The differing columns only.
 * @param  int    $staffUID
 * @return array{error: string, column: string, rowKey: string, followsLive: bool, logged: bool}
 */
function _g2ml_testCopyManageStore(string $dataKind, string $rowKey, array $changed, int $staffUID): array
{
    $answer = ['error' => '', 'column' => '', 'rowKey' => $rowKey, 'followsLive' => (count($changed) === 0), 'logged' => false]; // What will be done.

    if (count($changed) === 0) // Everything equals live.
    {
        $saved = g2ml_testCopyRemove($dataKind, $rowKey); // Follow live again (D-070).
    }
    else // Something differs.
    {
        $saved = g2ml_testCopyWrite($dataKind, $rowKey, $changed, $staffUID); // This copy only.
    }

    if (!$saved) // The database or the copy rules refused.
    {
        $answer['error'] = 'save_failed'; // Say so.
        return $answer; // Stop.
    }

    $answer['logged'] = _g2ml_testCopyManageLogChange($dataKind, $rowKey, $changed, $staffUID); // Record it.

    return $answer; // Done.
}

/**
 * Save a site-wide setting for this copy through setSetting(), which on a test
 * copy writes only to tblTestCopyValues.
 *
 * @param  string $rowKey    "System|name" or just "name".
 * @param  array  $posted    Holds 'settingValue'.
 * @param  int    $staffUID
 * @return array
 */
function _g2ml_testCopyManageSaveSetting(string $rowKey, array $posted, int $staffUID): array
{
    $settingID = $rowKey; // The name, unless a scope is in front.

    if (preg_match('/\A(System|Default)\|(.+)\z/is', $rowKey, $found) === 1) // A scope is in front.
    {
        $settingID = $found[2]; // The name after it.
    }

    $answer = ['error' => '', 'column' => '', 'rowKey' => 'System|' . $settingID, 'followsLive' => false, 'logged' => false]; // Nothing done yet; the scope is settled below.

    if (g2ml_testCopySettingIsShared($settingID)) // The same in every copy.
    {
        $answer['error'] = 'shared'; // Refuse.
        return $answer; // Stop.
    }

    $liveRows = dbSelect( // Live's rows of this setting.
        "SELECT `settingID`, `settingScope`, `settingValue`, `settingDefault`, `settingDataType`, `settingValuesAllowed`, `isSensitive` "
        . "FROM `tblSettings` WHERE `settingID` = ? AND `settingScope` IN ('Default', 'System') AND `settingScopeRef` IS NULL",
        's',
        [$settingID]
    );

    if ($liveRows === false) // The database did not answer.
    {
        $answer['error'] = 'save_failed'; // Say so.
        return $answer; // Stop.
    }

    if (count($liveRows) === 0) // Live has no such setting.
    {
        $answer['error'] = 'unknown_key'; // Refuse.
        return $answer; // Stop.
    }

    $spelled  = (string) $liveRows[0]['settingID']; // Live's spelling.
    $dataType = (string) $liveRows[0]['settingDataType']; // Its type.
    $allowed  = $liveRows[0]['settingValuesAllowed']; // Its allowed values.
    $byScope  = []; // Live's value at each scope.

    foreach ($liveRows as $row) // Each scope.
    {
        if ((int) $row['isSensitive'] === 1 || g2ml_testCopySettingIsShared((string) $row['settingID'])) // Secret.
        {
            $answer['error'] = 'secret'; // Refuse, and never show it.
            return $answer; // Stop.
        }

        if ($row['settingScope'] === 'System') // The System row decides the type.
        {
            $dataType = (string) $row['settingDataType']; // Its type.
            $allowed  = $row['settingValuesAllowed']; // Its allowed values.
        }

        $value = $row['settingValue']; // The stored value.

        if ($value === null) // None stored.
        {
            $value = $row['settingDefault']; // Its default.
        }

        $byScope[(string) $row['settingScope']] = $value; // Kept.
    }

    $scope = 'Default'; // Saved under the scope live has, so the overlay keeps live's data type (#158 review).

    if (array_key_exists('System', $byScope)) // Live has a System row.
    {
        $scope = 'System'; // That one, as setSetting() would.
    }

    $answer['rowKey'] = $scope . '|' . $spelled; // The key it is saved under.

    if (!isset($posted['settingValue']) || !is_string($posted['settingValue'])) // Nothing sent.
    {
        $answer['error']  = 'invalid_value'; // Say so.
        $answer['column'] = 'settingValue'; // Which.
        return $answer; // Stop.
    }

    $typed = g2ml_testCopyManageSettingNormalise($posted['settingValue'], $dataType, $allowed); // Trimmed as it is checked.

    if (!g2ml_testCopyManageSettingFits($typed, $dataType, $allowed)) // Not of the setting's type.
    {
        $answer['error']  = 'invalid_value'; // Say so.
        $answer['column'] = 'settingValue'; // Which.
        return $answer; // Stop.
    }

    if (g2ml_testCopyManageSettingSame($typed, g2ml_testCopyManageSettingInUse($byScope), $dataType)) // It means what live means.
    {
        $saved = (g2ml_testCopyRemove('setting', 'System|' . $spelled) && g2ml_testCopyRemove('setting', 'Default|' . $spelled)); // Follow live again (D-070).
        $answer['followsLive'] = true; // Say so.
        $changed = []; // Nothing differs.
    }
    else // A real difference.
    {
        $saved   = setSetting($spelled, $typed, $scope); // On a test copy this writes only tblTestCopyValues (settings.php).
        $other   = 'System'; // The other level, whose row would outrank or shadow this one.

        if ($scope === 'System') // Saved at System.
        {
            $other = 'Default'; // The other one.
        }

        if ($saved) // Saved: a row of this copy's at the other level must not decide instead.
        {
            $saved = g2ml_testCopyRemove('setting', $other . '|' . $spelled); // Removed; true when there was none.
        }
        $changed = ['settingValue' => $typed]; // What was saved.
    }

    if (!$saved) // Refused or not saved.
    {
        $answer['error'] = 'save_failed'; // Say so.
        return $answer; // Stop.
    }

    $answer['logged'] = _g2ml_testCopyManageLogChange('setting', $answer['rowKey'], $changed, $staffUID); // Record it.

    return $answer; // Done.
}

/**
 * Save this copy's words for one key. A key live does not have may be added in
 * a language live knows.
 *
 * @param  string $rowKey    "locale|key".
 * @param  array  $posted    Holds 'translationValue'.
 * @param  int    $staffUID
 * @return array
 */
function _g2ml_testCopyManageSaveWording(string $rowKey, array $posted, int $staffUID): array
{
    $answer = ['error' => '', 'column' => '', 'rowKey' => $rowKey, 'followsLive' => false, 'logged' => false]; // Nothing done yet.
    $parts  = explode('|', $rowKey, 2); // Language, then key.

    if (count($parts) !== 2 || $parts[1] === '') // Not that shape.
    {
        $answer['error'] = 'bad_key'; // Refuse.
        return $answer; // Stop.
    }

    $language = dbSelectOne('SELECT `localeCode` FROM `tblLanguages` WHERE `localeCode` = ? LIMIT 1', 's', [$parts[0]]); // The language.

    if ($language === false) // The database did not answer.
    {
        $answer['error'] = 'save_failed'; // Say so.
        return $answer; // Stop.
    }

    if ($language === null) // A language live does not know.
    {
        $answer['error'] = 'unknown_language'; // Refuse.
        return $answer; // Stop.
    }

    $live = dbSelectOne( // Live's words for the key.
        'SELECT `localeCode`, `translationKey`, `translationValue` FROM `tblTranslations` WHERE `localeCode` = ? AND `translationKey` = ? LIMIT 1',
        'ss',
        [$parts[0], $parts[1]]
    );

    if ($live === false) // The database did not answer.
    {
        $answer['error'] = 'save_failed'; // Say so.
        return $answer; // Stop.
    }

    $liveWords = null; // Live has none unless shown otherwise.
    $spelled   = $language['localeCode'] . '|' . $parts[1]; // A new key keeps the spelling given.

    if (is_array($live)) // Live has the key.
    {
        $liveWords = (string) $live['translationValue']; // Its words.
        $spelled   = $live['localeCode'] . '|' . $live['translationKey']; // Live's spelling.
    }
    elseif (!g2ml_testCopyManageWordingKeyLooksValid($parts[1])) // A new key that does not look like one.
    {
        $answer['error'] = 'bad_key'; // Refuse.
        return $answer; // Stop.
    }
    else // A new key: keep the spelling this copy first gave it.
    {
        $kept = g2ml_testCopyDifferences('wording'); // This copy's words (readable: checked before).

        if (is_array($kept)) // Readable.
        {
            foreach (array_keys($kept) as $keptKey) // Each kept key.
            {
                if (strcasecmp((string) $keptKey, $spelled) === 0) // The same key with other capitals.
                {
                    $spelled = (string) $keptKey; // The first spelling, which the code may already ask for.
                }
            }
        }
    }

    if (mb_strlen($spelled, 'UTF-8') > G2ML_TEST_COPY_KEY_LENGTH) // Longer than the table holds.
    {
        $answer['error'] = 'key_too_long'; // Refused, never cut short.
        return $answer; // Stop.
    }

    $answer['rowKey'] = $spelled; // As it will be kept.
    $typed            = ''; // Nothing sent yet.

    if (isset($posted['translationValue']) && is_string($posted['translationValue'])) // Sent.
    {
        $typed = $posted['translationValue']; // The words.
    }

    $read = g2ml_testCopyManageParseColumn('translationValue', 'text', $typed); // Words are needed.

    if (!$read['ok']) // Empty or too long.
    {
        $answer['error']  = 'invalid_value'; // Say so.
        $answer['column'] = 'translationValue'; // Which.
        return $answer; // Stop.
    }

    $changed = []; // Nothing differs yet.

    if ($read['value'] !== $liveWords) // Different from live.
    {
        $changed['translationValue'] = $read['value']; // Keep it.
    }

    return _g2ml_testCopyManageStore('wording', $spelled, $changed, $staffUID); // Saved, or removed.
}

// ============================================================================
// ↩️ Putting back to live
// ============================================================================

/**
 * Remove this copy's own rows, so it follows live again: one row, one kind, or
 * everything. Allowed while a row is damaged, as long as the table answers.
 * Other copies' rows are never touched.
 *
 * @param  string $scope       'row', 'kind' or 'all'.
 * @param  string $dataKind    The kind ('row' and 'kind').
 * @param  string $rowKey      The row's key ('row'). For a setting, both its
 *                             System and Default rows go.
 * @param  string $typedName   'all': the copy's name, typed to confirm.
 * @param  bool   $understood  'kind': the confirmation box.
 * @param  int    $staffUID    The administrator.
 * @return array{error: string, removed: int, logged: bool}
 *   error is '' on success, or 'not_test_copy', 'invalid', 'unknown_kind',
 *   'unknown_key', 'not_confirmed', 'unreachable' or 'save_failed'.
 */
function g2ml_testCopyManageReset(string $scope, string $dataKind, string $rowKey, string $typedName, bool $understood, int $staffUID): array
{
    $answer   = ['error' => '', 'removed' => 0, 'logged' => false]; // Nothing done yet.
    $copyName = g2ml_testCopyName(); // Which test copy, if any.

    if ($copyName === null) // Live or unmarked.
    {
        $answer['error'] = 'not_test_copy'; // Refuse, with no query.
        return $answer; // Stop.
    }

    if (!in_array($scope, ['row', 'kind', 'all'], true)) // Not a reset.
    {
        $answer['error'] = 'invalid'; // Refuse.
        return $answer; // Stop.
    }

    if ($scope !== 'all' && !in_array($dataKind, G2ML_TEST_COPY_KINDS, true)) // Not a kind.
    {
        $answer['error'] = 'unknown_kind'; // Refuse.
        return $answer; // Stop.
    }

    if ($scope === 'row' && ($rowKey === '' || mb_strlen($rowKey, 'UTF-8') > G2ML_TEST_COPY_KEY_LENGTH)) // No usable key.
    {
        $answer['error'] = 'unknown_key'; // Refuse.
        return $answer; // Stop.
    }

    if (($scope === 'kind' && !$understood) || ($scope === 'all' && strtolower(trim($typedName)) !== $copyName)) // Not confirmed.
    {
        $answer['error'] = 'not_confirmed'; // Ask again.
        return $answer; // Stop.
    }

    $count = dbSelectOne('SELECT COUNT(*) AS `rowCount` FROM `tblTestCopyValues` WHERE `copyName` = ?', 's', [$copyName]); // Does the table answer?

    if (!is_array($count)) // Missing or unreachable.
    {
        $answer['error'] = 'unreachable'; // Refuse (D-071).
        return $answer; // Stop.
    }

    $sql    = 'DELETE FROM `tblTestCopyValues` WHERE `copyName` = ?'; // This copy only.
    $types  = 's'; // One text value so far.
    $params = [$copyName]; // The copy's name.

    if ($scope !== 'all') // One kind, or one row of it.
    {
        $sql     .= ' AND `dataKind` = ?'; // Narrow it.
        $types   .= 's'; // One more text value.
        $params[] = $dataKind; // The kind.
    }

    if ($scope === 'row' && $dataKind === 'setting' && preg_match('/\A(System|Default)\|(.+)\z/is', $rowKey, $found) === 1) // A setting: both scopes.
    {
        $sql     .= ' AND `rowKey` IN (?, ?)'; // Either scope.
        $types   .= 'ss'; // Two more text values.
        $params[] = 'System|' . $found[2]; // Its System row.
        $params[] = 'Default|' . $found[2]; // Its Default row.
    }
    elseif ($scope === 'row') // Any other row.
    {
        $sql     .= ' AND `rowKey` = ?'; // That key (capitals aside, by the table's collation).
        $types   .= 's'; // One more text value.
        $params[] = $rowKey; // The key.
    }

    $deleted = dbDelete($sql, $types, $params); // Remove them.

    $GLOBALS['_g2ml_test_copy_cache'] = []; // Read everything afresh next time.
    unset($GLOBALS['_g2ml_test_copy_templates']); // The design list too.

    if ($deleted === false) // The database refused.
    {
        $answer['error'] = 'save_failed'; // Say so.
        return $answer; // Stop.
    }

    $answer['removed'] = (int) $deleted; // How many went.
    $details           = ['copy' => $copyName, 'scope' => $scope, 'removed' => (int) $deleted]; // What was done.

    if ($scope !== 'all') // One kind, or one row.
    {
        $details['kind'] = $dataKind; // Which kind.
    }

    if ($scope === 'row') // One row.
    {
        $details['rowKey'] = $rowKey; // Which.
    }

    $answer['logged'] = false; // Unless the log takes it.

    if (function_exists('logActivity')) // The activity log is loaded.
    {
        $answer['logged'] = logActivity('test_copy_value_reset', 'success', 200, ['userUID' => $staffUID, 'logData' => $details]); // Record it.
    }

    return $answer; // Done.
}

/**
 * Record a saved change in the activity log. Design HTML and CSS are never
 * written there; other values are cut to 200 characters.
 *
 * @param  string $dataKind
 * @param  string $rowKey
 * @param  array  $changed   The columns saved (empty: follows live again).
 * @param  int    $staffUID
 * @return bool              Whether the log took it.
 */
function _g2ml_testCopyManageLogChange(string $dataKind, string $rowKey, array $changed, int $staffUID): bool
{
    if (!function_exists('logActivity')) // The activity log is not loaded.
    {
        return false; // Nothing recorded.
    }

    $values = []; // Column => value, where it may be shown.

    foreach ($changed as $column => $value) // Each saved column.
    {
        if (in_array($column, G2ML_TEST_COPY_MANAGE_UNLISTED_COLUMNS, true)) // Design HTML or CSS.
        {
            $values[$column] = '(' . mb_strlen((string) $value, 'UTF-8') . ' characters)'; // Only its size.
            continue; // Next.
        }

        if (is_string($value)) // Text.
        {
            $value = mb_substr($value, 0, 200, 'UTF-8'); // Cut short.
        }

        $values[$column] = $value; // Kept.
    }

    $details = ['copy' => g2ml_testCopyName(), 'kind' => $dataKind, 'rowKey' => $rowKey, 'followsLive' => (count($changed) === 0), 'values' => $values]; // What was done.

    return logActivity('test_copy_value_changed', 'success', 200, ['userUID' => $staffUID, 'logData' => $details]); // Record it.
}

/**
 * One piece of wording as live has it and as this copy shows it, for the edit
 * form. A key live does not have is allowed in a language live knows.
 *
 * @param  string $rowKey  "locale|key".
 * @return array{key: string, live: string|null, copy: string|null, changed: bool}|null|false
 *         null when the language is not known or the key cannot be one.
 */
function g2ml_testCopyManageWordingRow(string $rowKey): array|null|false
{
    if (g2ml_testCopyName() === null) // Live or unmarked.
    {
        return false; // No query.
    }

    $parts = explode('|', $rowKey, 2); // Language, then key.

    if (count($parts) !== 2 || $parts[1] === '') // Not that shape.
    {
        return null; // No such row.
    }

    $language = dbSelectOne('SELECT `localeCode` FROM `tblLanguages` WHERE `localeCode` = ? LIMIT 1', 's', [$parts[0]]); // The language.

    if ($language === false) // The database did not answer.
    {
        return false; // Say so.
    }

    if ($language === null) // Not known.
    {
        return null; // No such row.
    }

    $live = dbSelectOne( // Live's words.
        'SELECT `localeCode`, `translationKey`, `translationValue` FROM `tblTranslations` WHERE `localeCode` = ? AND `translationKey` = ? LIMIT 1',
        'ss',
        [$parts[0], $parts[1]]
    );

    if ($live === false) // The database did not answer.
    {
        return false; // Say so.
    }

    $key       = $language['localeCode'] . '|' . $parts[1]; // As given, for a new key.
    $liveWords = null; // None unless live has some.
    $words     = []; // Key => words, for the overlay.

    if (is_array($live)) // Live has it.
    {
        $key       = $live['localeCode'] . '|' . $live['translationKey']; // Live's spelling.
        $liveWords = (string) $live['translationValue']; // Its words.
        $words     = [(string) $live['translationKey'] => $liveWords]; // For the overlay.
    }
    elseif (!g2ml_testCopyManageWordingKeyLooksValid($parts[1])) // Cannot be a key.
    {
        return null; // No such row.
    }

    $shown = g2ml_testCopyOverlayWording((string) $language['localeCode'], $words); // As the pages would show it.
    $copy  = null; // This copy has none unless shown otherwise.

    foreach ($shown as $shownKey => $shownWords) // Each key shown.
    {
        if (strcasecmp((string) $shownKey, $parts[1]) === 0) // This key, capitals aside.
        {
            $copy = (string) $shownWords; // Its words.
        }
    }

    $kept = g2ml_testCopyManageWordingKept((string) $language['localeCode'], $parts[1]); // Whether this copy keeps its own.

    return ['key' => $key, 'live' => $liveWords, 'copy' => $copy, 'changed' => $kept]; // The row.
}

// ============================================================================
// 🗣️ Words for the page (plain text; escape where printed)
// ============================================================================

/**
 * PURE — the address of the page with the given query values.
 *
 * @param  array<string, string> $query  Name => value; empty values are left out.
 * @return string
 */
function g2ml_testCopyManagePageURL(array $query): string
{
    $kept = []; // The values to put in the address.

    foreach ($query as $name => $value) // Each value.
    {
        if ($value !== '') // Not empty.
        {
            $kept[$name] = $value; // Keep it.
        }
    }

    if (count($kept) === 0) // Nothing to add.
    {
        return '/staff/test-copy'; // The page itself.
    }

    // https://www.php.net/manual/en/function.http-build-query.php
    return '/staff/test-copy?' . http_build_query($kept, '', '&', PHP_QUERY_RFC3986); // With the values.
}

/**
 * A test copy's name as people know it.
 *
 * @param  string $copyName  'alpha', 'beta' or 'rc'.
 * @return string
 */
function g2ml_testCopyManageCopyLabel(string $copyName): string
{
    if ($copyName === 'alpha') // Alpha.
    {
        return g2ml_words('test_copy_manage.copy_alpha', 'Alpha'); // Its name.
    }

    if ($copyName === 'beta') // Beta.
    {
        return g2ml_words('test_copy_manage.copy_beta', 'Beta'); // Its name.
    }

    return g2ml_words('test_copy_manage.copy_rc', 'Release candidate'); // rc.
}

/**
 * The heading of one kind's section.
 *
 * @param  string $dataKind
 * @return string
 */
function g2ml_testCopyManageKindLabel(string $dataKind): string
{
    $labels = [ // Kind => words.
        'setting'          => g2ml_words('test_copy_manage.kind_setting', 'Settings'),
        'wording'          => g2ml_words('test_copy_manage.kind_wording', 'Wording'),
        'plan'             => g2ml_words('test_copy_manage.kind_plan', 'Plans'),
        'feature'          => g2ml_words('test_copy_manage.kind_feature', 'Features'),
        'plan_feature'     => g2ml_words('test_copy_manage.kind_plan_feature', 'Plan values'),
        'linkspage_design' => g2ml_words('test_copy_manage.kind_linkspage_design', 'LinksPage designs'),
    ];

    if (isset($labels[$dataKind])) // A known kind.
    {
        return $labels[$dataKind]; // Its words.
    }

    return $dataKind; // Anything else, as it is.
}

/**
 * The label of one column in the edit form.
 *
 * @param  string $column
 * @return string
 */
function g2ml_testCopyManageColumnLabel(string $column): string
{
    $labels = [ // Column => words.
        'tierName'             => g2ml_words('test_copy_manage.col_tier_name', 'Plan name'),
        'maxLinks'             => g2ml_words('test_copy_manage.col_max_links', 'Most switched-on links (empty: no limit)'),
        'maxCustomDomains'     => g2ml_words('test_copy_manage.col_max_custom_domains', 'Most short domains (empty: no limit)'),
        'maxAPIRequestsPerDay' => g2ml_words('test_copy_manage.col_max_api_requests_per_day', 'Most API requests a day (empty: no limit)'),
        'maxLinksPages'        => g2ml_words('test_copy_manage.col_max_links_pages', 'Most LinksPages (empty: no limit)'),
        'hasAdvancedRedirects' => g2ml_words('test_copy_manage.col_has_advanced_redirects', 'Advanced redirects'),
        'hasAnalytics'         => g2ml_words('test_copy_manage.col_has_analytics', 'Statistics'),
        'hasQRCodes'           => g2ml_words('test_copy_manage.col_has_qr_codes', 'QR codes'),
        'hasAPIAccess'         => g2ml_words('test_copy_manage.col_has_api_access', 'API access'),
        'hasPrioritySupport'   => g2ml_words('test_copy_manage.col_has_priority_support', 'Priority support'),
        'hasCustomHTML'        => g2ml_words('test_copy_manage.col_has_custom_html', 'Own HTML on LinksPages'),
        'sortOrder'            => g2ml_words('test_copy_manage.col_sort_order', 'Position in lists (lowest first)'),
        'isActive'             => g2ml_words('test_copy_manage.col_is_active', 'Switched on'),
        'featureName'          => g2ml_words('test_copy_manage.col_feature_name', 'Feature name'),
        'valueUnit'            => g2ml_words('test_copy_manage.col_value_unit', 'Unit (empty: none)'),
        'quotaPeriod'          => g2ml_words('test_copy_manage.col_quota_period', 'Quota period: day, month or billing_period (empty: none)'),
        'defaultValueBoolean'  => g2ml_words('test_copy_manage.col_default_value_boolean', 'Default yes or no'),
        'defaultValueInt'      => g2ml_words('test_copy_manage.col_default_value_int', 'Default number (empty: none)'),
        'defaultValueString'   => g2ml_words('test_copy_manage.col_default_value_string', 'Default text (empty: none)'),
        'defaultValueJSON'     => g2ml_words('test_copy_manage.col_default_value_json', 'Default JSON (empty: none)'),
        'defaultIsUnlimited'   => g2ml_words('test_copy_manage.col_default_is_unlimited', 'Unlimited by default'),
        'category'             => g2ml_words('test_copy_manage.col_category', 'Category'),
        'isMeterable'          => g2ml_words('test_copy_manage.col_is_meterable', 'Use is counted'),
        'valueBoolean'         => g2ml_words('test_copy_manage.col_value_boolean', 'Yes or no'),
        'valueInt'             => g2ml_words('test_copy_manage.col_value_int', 'Number (empty: none)'),
        'valueString'          => g2ml_words('test_copy_manage.col_value_string', 'Text (empty: none)'),
        'valueJSON'            => g2ml_words('test_copy_manage.col_value_json', 'JSON (empty: none)'),
        'isUnlimited'          => g2ml_words('test_copy_manage.col_is_unlimited', 'Unlimited'),
        'templateName'         => g2ml_words('test_copy_manage.col_template_name', 'Design name'),
        'templateDescription'  => g2ml_words('test_copy_manage.col_template_description', 'Description (empty: none)'),
        'templateHTML'         => g2ml_words('test_copy_manage.col_template_html', 'HTML'),
        'templateCSS'          => g2ml_words('test_copy_manage.col_template_css', 'CSS (empty: none)'),
        'templateThumbnail'    => g2ml_words('test_copy_manage.col_template_thumbnail', 'Picture address (empty: none)'),
        'settingValue'         => g2ml_words('test_copy_manage.col_setting_value', 'Value on this test site'),
        'translationValue'     => g2ml_words('test_copy_manage.col_translation_value', 'Words on this test site'),
    ];

    if (isset($labels[$column])) // A known column.
    {
        return $labels[$column]; // Its words.
    }

    return $column; // Anything else, as it is.
}

/**
 * What a setting's type accepts, in words.
 *
 * @param  string $dataType  tblSettings.settingDataType.
 * @return string
 */
function g2ml_testCopyManageSettingTypeWords(string $dataType): string
{
    $words = [ // Type => words.
        'integer' => g2ml_words('test_copy_manage.type_integer', 'A whole number.'),
        'float'   => g2ml_words('test_copy_manage.type_float', 'A number.'),
        'boolean' => g2ml_words('test_copy_manage.type_boolean', 'On or off.'),
        'json'    => g2ml_words('test_copy_manage.type_json', 'JSON text.'),
        'url'     => g2ml_words('test_copy_manage.type_url', 'A web address, or empty.'),
        'email'   => g2ml_words('test_copy_manage.type_email', 'An e-mail address, or empty.'),
    ];

    if (isset($words[$dataType])) // A known type.
    {
        return $words[$dataType]; // Its words.
    }

    return g2ml_words('test_copy_manage.type_string', 'Text.'); // Words.
}

/**
 * One value for a list cell: "Not set" for none, yes or no for a switch, the
 * size only for design HTML and CSS, and long text cut to 300 characters.
 *
 * @param  string $type    A type from G2ML_TEST_COPY_COLUMNS, or 'text'.
 * @param  string $column  The column's name.
 * @param  mixed  $value
 * @return string
 */
function g2ml_testCopyManageCellText(string $type, string $column, mixed $value): string
{
    if ($value === null) // None.
    {
        return g2ml_words('test_copy_manage.value_not_set', 'Not set'); // Say so.
    }

    if (in_array($column, G2ML_TEST_COPY_MANAGE_UNLISTED_COLUMNS, true)) // Design HTML or CSS.
    {
        return g2ml_words('test_copy_manage.value_characters', '({count} characters)', ['count' => (string) mb_strlen((string) $value, 'UTF-8')]); // Only its size.
    }

    if (str_starts_with($type, 'flag')) // A switch.
    {
        if ((int) $value === 1) // Yes.
        {
            return g2ml_words('test_copy_manage.value_yes', 'Yes'); // The word.
        }

        return g2ml_words('test_copy_manage.value_no', 'No'); // The word.
    }

    $text = (string) $value; // As text.

    if (mb_strlen($text, 'UTF-8') > 300) // Long.
    {
        $text = mb_substr($text, 0, 300, 'UTF-8') . '…'; // Cut, and say so.
    }

    return $text; // The value.
}

/**
 * PURE — the columns whose values differ between live's row and this copy's.
 *
 * @param  string     $dataKind  A kind listed in G2ML_TEST_COPY_COLUMNS.
 * @param  array|null $live
 * @param  array|null $copy
 * @return array<int, string>
 */
function g2ml_testCopyManageChangedColumns(string $dataKind, ?array $live, ?array $copy): array
{
    $columns = []; // None yet.

    foreach (G2ML_TEST_COPY_COLUMNS[$dataKind] as $column => $type) // Each column.
    {
        $liveValue = null; // None unless live has one.
        $copyValue = null; // The same for this copy.

        if ($live !== null && array_key_exists($column, $live)) // Live has it.
        {
            $liveValue = g2ml_testCopyManageLiveValue($live[$column], $type); // In one form.
        }

        if ($copy !== null && array_key_exists($column, $copy)) // This copy has it.
        {
            $copyValue = g2ml_testCopyManageLiveValue($copy[$column], $type); // In the same form.
        }

        if ($liveValue !== $copyValue) // Different.
        {
            $columns[] = $column; // Listed.
        }
    }

    return $columns; // The differing ones.
}
