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
 * ⚙️ Go2My.Link — Settings Manager
 * ============================================================================
 *
 * Reads and writes application settings from tblSettings with scope cascade:
 *   User > Organisation > System > Default
 *
 * Settings are cached in memory after first load. Default + System scopes are
 * loaded eagerly during bootstrap; Organisation and User scopes are loaded
 * lazily on first request.
 *
 * Sensitive settings (isSensitive = 1) are decrypted at load time using
 * g2ml_decrypt() from security.php.
 *
 * On a test copy (alpha, beta, rc), site-wide settings that copy has changed are
 * laid over the live ones, and saving one writes only to tblTestCopyValues
 * (#158, test_copy.php). Shared and secret settings cannot be saved there, and a
 * copy nothing identifies cannot save any site-wide setting. Organisation and
 * person settings are shared.
 *
 * Dependencies: db_connect.php (getDB()), db_query.php (dbSelect(), dbInsert(),
 *               dbUpdate()), security.php (g2ml_encrypt(), g2ml_decrypt())
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @version    0.3.0
 * @since      Phase 2
 *
 * 📖 References:
 *     - tblSettings schema: web/_sql/schema/010_core_settings.sql
 *     - Seed data: web/_sql/seeds/003_default_settings.sql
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

require_once __DIR__ . DIRECTORY_SEPARATOR . 'test_copy.php'; // A test copy's own settings (#158).
// g2ml_serverLog(): the server's log, with e-mail addresses masked (#347)
require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php';

// ============================================================================
// 💾 Settings Cache
// ============================================================================
// Settings are cached per-scope in a global array. The structure is:
//   $_g2ml_settings_cache['Default']['site.name'] = 'Go2My.Link'
//   $_g2ml_settings_cache['System']['site.name'] = 'Custom Name'
//   $_g2ml_settings_cache['Organisation:myorg']['site.name'] = 'Org Custom'
//   $_g2ml_settings_cache['User:42']['site.name'] = 'User Pref'
//
// The '_loaded' key tracks which scopes have been loaded from DB.
// ============================================================================

// Start with empty caches; the loaders below fill them and record which scopes are done.
$GLOBALS['_g2ml_settings_cache'] = [];
$GLOBALS['_g2ml_settings_loaded'] = [];

/**
 * Load Default and System settings into cache.
 *
 * Called during bootstrap (page_init.php). Loads all settings at Default and
 * System scope in a single query. Sensitive values are decrypted.
 *
 * @return void
 */
function loadSettingsCache(): void
{
    $rows = dbSelect(
        "SELECT settingID, settingScope, settingScopeRef, settingValue, settingDefault,
                settingDataType, isSensitive
         FROM tblSettings
         WHERE settingScope IN ('Default', 'System')
         ORDER BY settingScope ASC",
        '',
        []
    );

    // When the query fails, log it and return. The cache is left as it was and is not marked as loaded, so callers use their defaults. Nothing tries again by itself: code that must know asks g2ml_settingsReadNow(), which tries once more.
    if ($rows === false)
    {
        g2ml_serverLog('[Go2My.Link] WARNING: Failed to load settings cache from database.');
        return;
    }

    // A test copy compares some limits and switches with live's (D-086).
    if (g2ml_testCopyName() !== null) // Only a test copy needs live's values kept.
    {
        _g2ml_keepLiveGateSettings($rows); // Before the copy's changes go on top.
    }

    // On a test copy, lay its own changes over the live rows (#158). The live
    // copy gets the rows back untouched, without another query.
    $rows = g2ml_testCopyOverlaySettings($rows);

    foreach ($rows as $row)
    {
        $cacheKey = $row['settingScope'];
        if (isset($row['settingValue'])) // This setting has its own saved value.
        {
            $value = $row['settingValue']; // Use it.
        }
        else // Nothing saved for it.
        {
            $value = $row['settingDefault']; // Fall back to the default.
        }

        // Decrypt sensitive values
        if ((int) $row['isSensitive'] === 1 && $value !== null && $value !== '')
        {
            $decrypted = g2ml_decrypt($value);

            // Use the decrypted text, or log which setting could not be decrypted and keep the stored text.
            if ($decrypted !== false)
            {
                $value = $decrypted;
            }
            else
            {
                g2ml_serverLog('[Go2My.Link] WARNING: Failed to decrypt setting: ' . $row['settingID']);
            }
        }

        // Cast the value to the appropriate PHP type
        $value = _g2ml_castSettingValue($value, $row['settingDataType']);

        // Store the finished value under its scope and setting name.
        $GLOBALS['_g2ml_settings_cache'][$cacheKey][$row['settingID']] = $value;
    }

    // Remember that both site-wide scopes are now loaded.
    $GLOBALS['_g2ml_settings_loaded']['Default'] = true;
    $GLOBALS['_g2ml_settings_loaded']['System']  = true;
}

/**
 * Whether the site-wide settings were read from the database on this request
 * (#376, #377). When they could not be read, getSetting() answers every
 * question with the default written in the code, which is not the same as the
 * setting being empty: an anti-robot key "reads as empty", and a sign-in
 * length reads as the built-in one. Code that would act on such a value in a
 * way that cannot be undone (letting a form through without the check,
 * cutting a sign-in short) asks this first.
 *
 * @return bool  True once loadSettingsCache() has read the settings.
 */
function g2ml_settingsLoaded(): bool
{
    // Set only by a successful loadSettingsCache().
    return (isset($GLOBALS['_g2ml_settings_loaded']['System']) && $GLOBALS['_g2ml_settings_loaded']['System'] === true);
}

/**
 * g2ml_settingsLoaded(), but when the read at the start of the page failed it
 * is tried once more first, at most once a request, because a short database
 * fault may have passed (#376, #377).
 *
 * @return bool  True when the settings are read now.
 */
function g2ml_settingsReadNow(): bool
{
    // Tried again at most once a request.
    static $triedAgain = false;

    // Read already.
    if (g2ml_settingsLoaded())
    {
        return true; // Known.
    }

    // One more try; a failure is logged by loadSettingsCache() itself.
    if (!$triedAgain)
    {
        $triedAgain = true; // Never twice.
        loadSettingsCache(); // Reads them, or logs why not.
    }

    // Read now, or still unknown.
    return g2ml_settingsLoaded();
}

/**
 * Keep live's values of the settings a test copy compares with (D-086). None of
 * them is secret, so nothing needs decrypting.
 *
 * @param  array $rows  The live Default and System rows.
 * @return void
 */
function _g2ml_keepLiveGateSettings(array $rows): void
{
    $GLOBALS['_g2ml_settings_live'] = []; // Start empty.

    foreach ($rows as $row) // Each live row.
    {
        $name = (string) $row['settingID']; // The setting.

        if (!isset(G2ML_TEST_COPY_GATE_SETTINGS[$name]) && !in_array($name, G2ML_TEST_COPY_LIVE_VIEW_SETTINGS, true)) // Not compared.
        {
            continue; // Skip it.
        }

        $value = $row['settingValue']; // Live's value.

        if ($value === null) // None set.
        {
            $value = $row['settingDefault']; // Its default.
        }

        $GLOBALS['_g2ml_settings_live'][$row['settingScope']][$name] = _g2ml_castSettingValue($value, $row['settingDataType']); // Keep it.
    }
}

/**
 * Load Organisation-scope settings into cache (lazy).
 *
 * Called on first getSetting() request for an org scope.
 *
 * @param  string $orgHandle  The organisation handle
 * @return void
 */
function _g2ml_loadOrgSettings(string $orgHandle): void
{
    $cacheKey = 'Organisation:' . $orgHandle;

    if (isset($GLOBALS['_g2ml_settings_loaded'][$cacheKey]))
    {
        return; // Already loaded
    }

    // Read every setting that belongs to this organisation.
    $rows = dbSelect(
        "SELECT settingID, settingValue, settingDefault, settingDataType, isSensitive
         FROM tblSettings
         WHERE settingScope = 'Organisation' AND settingScopeRef = ?",
        's',
        [$orgHandle]
    );

    // On a database error load nothing; getSetting will fall through to the wider scopes.
    if ($rows === false)
    {
        return;
    }

    foreach ($rows as $row)
    {
        if (isset($row['settingValue'])) // This setting has its own saved value.
        {
            $value = $row['settingValue']; // Use it.
        }
        else // Nothing saved for it.
        {
            $value = $row['settingDefault']; // Fall back to the default.
        }

        // A secret value is stored encrypted, so decrypt it before use.
        if ((int) $row['isSensitive'] === 1 && $value !== null && $value !== '')
        {
            $decrypted = g2ml_decrypt($value);

            // Use the decrypted text; if decryption fails the stored text is kept.
            if ($decrypted !== false)
            {
                $value = $decrypted;
            }
        }

        // Turn the stored text into the type the setting declares.
        $value = _g2ml_castSettingValue($value, $row['settingDataType']);

        // Store the finished value under this organisation and setting name.
        $GLOBALS['_g2ml_settings_cache'][$cacheKey][$row['settingID']] = $value;
    }

    // Remember this organisation's settings are loaded so the query is not repeated.
    $GLOBALS['_g2ml_settings_loaded'][$cacheKey] = true;
}

/**
 * Load User-scope settings into cache (lazy).
 *
 * Called on first getSetting() request for a user scope.
 *
 * @param  int $userUID  The user's UID
 * @return void
 */
function _g2ml_loadUserSettings(int $userUID): void
{
    $cacheKey = 'User:' . $userUID;

    if (isset($GLOBALS['_g2ml_settings_loaded'][$cacheKey]))
    {
        return; // Already loaded
    }

    // Read every setting that belongs to this user.
    $rows = dbSelect(
        "SELECT settingID, settingValue, settingDefault, settingDataType, isSensitive
         FROM tblSettings
         WHERE settingScope = 'User' AND settingScopeRef = ?",
        's',
        [(string) $userUID]
    );

    // On a database error load nothing; getSetting will fall through to the wider scopes.
    if ($rows === false)
    {
        return;
    }

    foreach ($rows as $row)
    {
        if (isset($row['settingValue'])) // This setting has its own saved value.
        {
            $value = $row['settingValue']; // Use it.
        }
        else // Nothing saved for it.
        {
            $value = $row['settingDefault']; // Fall back to the default.
        }

        // A secret value is stored encrypted, so decrypt it before use.
        if ((int) $row['isSensitive'] === 1 && $value !== null && $value !== '')
        {
            $decrypted = g2ml_decrypt($value);

            // Use the decrypted text; if decryption fails the stored text is kept.
            if ($decrypted !== false)
            {
                $value = $decrypted;
            }
        }

        // Turn the stored text into the type the setting declares.
        $value = _g2ml_castSettingValue($value, $row['settingDataType']);

        // Store the finished value under this user and setting name.
        $GLOBALS['_g2ml_settings_cache'][$cacheKey][$row['settingID']] = $value;
    }

    // Remember this user's settings are loaded so the query is not repeated.
    $GLOBALS['_g2ml_settings_loaded'][$cacheKey] = true;
}

// ============================================================================
// 📖 Get Setting
// ============================================================================

/**
 * Retrieve a setting value with scope cascade.
 *
 * Checks scopes in priority order: User > Organisation > System > Default.
 * Returns the first found value. If no value exists in any scope, returns
 * the provided default.
 *
 * @param  string      $settingID   The setting key (e.g., 'site.name', 'redirect.max_hops')
 * @param  mixed       $default     Default value if not found in any scope
 * @param  string|null $orgHandle   Organisation handle for org-scope lookup (optional)
 * @param  int|null    $userUID     User UID for user-scope lookup (optional)
 * @return mixed                    The setting value, cast to its declared data type
 *
 * Usage example:
 *   $siteName = getSetting('site.name');
 *   $maxHops  = getSetting('redirect.max_hops', 3);
 *   $orgName  = getSetting('org.display_name', null, 'myorg');
 */
function getSetting(string $settingID, mixed $default = null, ?string $orgHandle = null, ?int $userUID = null): mixed
{
    // A test copy uses the stricter of its own and live's limits and switches (D-086).
    if (isset(G2ML_TEST_COPY_GATE_SETTINGS[$settingID]) && g2ml_testCopyHasDifferences('setting') && g2ml_testCopyCurrentView() === '') // Only then.
    {
        $read = function () use ($settingID, $default, $orgHandle, $userUID): mixed // The same question again.
        {
            return getSetting($settingID, $default, $orgHandle, $userUID); // Answered inside one view.
        };

        return g2ml_testCopyStricterSetting($settingID, g2ml_testCopyInView('own', $read), g2ml_testCopyInView('live', $read)); // The stricter.
    }

    // Check User scope first (highest priority)
    if ($userUID !== null)
    {
        _g2ml_loadUserSettings($userUID);
        $cacheKey = 'User:' . $userUID;

        // The user has their own value for this setting, so it wins.
        if (isset($GLOBALS['_g2ml_settings_cache'][$cacheKey][$settingID]))
        {
            return $GLOBALS['_g2ml_settings_cache'][$cacheKey][$settingID];
        }
    }

    // Check Organisation scope
    if ($orgHandle !== null)
    {
        _g2ml_loadOrgSettings($orgHandle);
        $cacheKey = 'Organisation:' . $orgHandle;

        // The organisation has its own value for this setting, so it wins.
        if (isset($GLOBALS['_g2ml_settings_cache'][$cacheKey][$settingID]))
        {
            return $GLOBALS['_g2ml_settings_cache'][$cacheKey][$settingID];
        }
    }

    // Live's view of a test copy reads the kept live values instead (D-086).
    if (g2ml_testCopyCurrentView() === 'live' && (isset(G2ML_TEST_COPY_GATE_SETTINGS[$settingID]) || in_array($settingID, G2ML_TEST_COPY_LIVE_VIEW_SETTINGS, true))) // Only these.
    {
        foreach (['System', 'Default'] as $liveScope) // In the usual order.
        {
            if (isset($GLOBALS['_g2ml_settings_live'][$liveScope][$settingID])) // Live has it.
            {
                return $GLOBALS['_g2ml_settings_live'][$liveScope][$settingID]; // Live's value.
            }
        }

        return $default; // Live has none.
    }

    // Check System scope
    if (isset($GLOBALS['_g2ml_settings_cache']['System'][$settingID]))
    {
        return $GLOBALS['_g2ml_settings_cache']['System'][$settingID];
    }

    // Check Default scope
    if (isset($GLOBALS['_g2ml_settings_cache']['Default'][$settingID]))
    {
        return $GLOBALS['_g2ml_settings_cache']['Default'][$settingID];
    }

    // No value found in any scope — return the provided default
    return $default;
}

// ============================================================================
// ✏️ Set Setting
// ============================================================================

/**
 * Write a setting value to the database and update the cache.
 *
 * If a row already exists for this settingID + scope + scopeRef, it updates
 * the value. Otherwise, it inserts a new row.
 *
 * Sensitive settings are encrypted (AES-256-GCM) before storage.
 *
 * ⚠️  $isSensitive defaults to NULL, meaning "inherit from the existing row".
 *     It is deliberately NOT a plain `bool $isSensitive = false`: with that
 *     signature, any caller updating an existing sensitive row without passing
 *     the flag silently rewrote isSensitive to 0 and stored the secret in
 *     PLAINTEXT. Nothing surfaced the downgrade, because the read path falls
 *     back to the raw stored string when decryption fails — so a plaintext
 *     secret kept working exactly like an encrypted one.
 *
 *     A sensitive row can therefore never be implicitly downgraded; clearing
 *     the flag now requires passing false explicitly.
 *
 * @param  string      $settingID     The setting key
 * @param  mixed       $value         The value to store
 * @param  string      $scope         Target scope: Default, System, Organisation, or User
 * @param  string|null $scopeRef      Scope reference: orgHandle or userUID
 * @param  bool|null   $isSensitive   True = encrypt, false = store plainly,
 *                                    null (default) = keep the existing row's
 *                                    setting; false for a brand-new row
 * @return bool                       True on success, false on failure or when
 *                                    this copy may not save the setting (#158)
 *
 * Usage example:
 *   setSetting('site.name', 'My Custom Name', 'System');
 *   setSetting('org.welcome_message', 'Hello!', 'Organisation', 'myorg');
 *   setSetting('user.theme', 'dark', 'User', '42');
 *   setSetting('captcha.turnstile_secret_key', $secret, 'System', null, true);
 */
function setSetting(string $settingID, mixed $value, string $scope = 'System', ?string $scopeRef = null, ?bool $isSensitive = null): bool
{
    // Validate scope
    $validScopes = ['Default', 'System', 'Organisation', 'User'];

    // Refuse a scope name that does not exist, so a typo cannot create stray rows.
    if (!in_array($scope, $validScopes, true))
    {
        g2ml_serverLog('[Go2My.Link] ERROR: setSetting called with invalid scope: ' . $scope);
        return false;
    }

    // Convert value to string for storage
    $stringValue = _g2ml_settingToString($value);

    // A site-wide setting reaches tblSettings only from a copy allowed to change
    // the live one (#158).
    if (in_array($scope, ['Default', 'System'], true) && !g2ml_liveSettingSavesAllowed())
    {
        if (g2ml_testCopyName() !== null && !g2ml_testCopySettingIsShared($settingID)) // A test copy may keep its own.
        {
            return _g2ml_setTestCopySetting($settingID, $value, $stringValue, $scope, $scopeRef, $isSensitive); // Test copy only.
        }

        g2ml_serverLog('[Go2My.Link] ERROR: This copy cannot change the live setting: ' . $settingID); // Record why.
        return false; // Refuse: nothing is written and the cache is unchanged.
    }

    // Look the row up BEFORE encrypting: the caller may have left $isSensitive
    // as null, in which case the existing row decides whether this value must
    // be encrypted. Encrypting first would mean deciding before we know.
    $existing = dbSelectOne(
        "SELECT settingUID, isSensitive FROM tblSettings
         WHERE settingID = ? AND settingScope = ? AND (settingScopeRef = ? OR (settingScopeRef IS NULL AND ? IS NULL))",
        'ssss',
        [$settingID, $scope, $scopeRef, $scopeRef]
    );

    if ($existing === false)
    {
        return false; // Query error
    }

    // Resolve the effective sensitivity.
    //
    // null means "inherit": keep whatever the existing row already declares, so
    // a caller that simply updates a secret's VALUE can never silently strip
    // its encryption. A brand-new row defaults to not sensitive.
    if ($isSensitive === null)
    {
        if ($existing !== null)
        {
            $effectiveIsSensitive = ((int) $existing['isSensitive'] === 1);
        }
        else
        {
            $effectiveIsSensitive = false;
        }
    }
    else
    {
        $effectiveIsSensitive = $isSensitive;
    }

    // Encrypt if sensitive
    if ($effectiveIsSensitive && $stringValue !== null && $stringValue !== '')
    {
        $encrypted = g2ml_encrypt($stringValue);

        // If encryption fails, save nothing rather than store a secret in plain text.
        if ($encrypted === false)
        {
            g2ml_serverLog('[Go2My.Link] ERROR: Failed to encrypt setting: ' . $settingID);
            return false;
        }

        // From here on the encrypted text is what gets saved.
        $stringValue = $encrypted;
    }

    // The database column holds the sensitivity as 1 or 0.
    if ($effectiveIsSensitive)
    {
        $isSensitiveInt = 1;
    }
    else
    {
        $isSensitiveInt = 0;
    }

    if ($existing !== null)
    {
        // Update existing row
        $result = dbUpdate(
            "UPDATE tblSettings SET settingValue = ?, isSensitive = ? WHERE settingUID = ?",
            'sii',
            [$stringValue, $isSensitiveInt, (int) $existing['settingUID']]
        );
    }
    else
    {
        // Insert new row. It keeps the data type of the seeded Default row of
        // the same setting, so a switch stays a switch and a number stays a
        // number. Without this the new row would get the column's default
        // type, 'string', and would hide the Default row's type from every
        // reader (the System row is read after the Default row).
        $typeRow = dbSelectOne(
            "SELECT `settingDataType` FROM `tblSettings`
             WHERE `settingID` = ? AND `settingScope` = 'Default' AND `settingScopeRef` IS NULL",
            's',
            [$settingID]
        );

        if ($typeRow === false) // The type could not be read.
        {
            return false; // Query error: write nothing.
        }

        if ($typeRow !== null && isset($typeRow['settingDataType']) && $typeRow['settingDataType'] !== '') // A seeded Default row says what type this is.
        {
            $result = dbInsert(
                "INSERT INTO tblSettings (settingID, settingScope, settingScopeRef, settingValue, settingDataType, isSensitive)
                 VALUES (?, ?, ?, ?, ?, ?)",
                'sssssi',
                [$settingID, $scope, $scopeRef, $stringValue, (string) $typeRow['settingDataType'], $isSensitiveInt]
            );
        }
        else // No Default row: the column's own default type applies, as before.
        {
            $result = dbInsert(
                "INSERT INTO tblSettings (settingID, settingScope, settingScopeRef, settingValue, isSensitive)
                 VALUES (?, ?, ?, ?, ?)",
                'ssssi',
                [$settingID, $scope, $scopeRef, $stringValue, $isSensitiveInt]
            );
        }
    }

    // A failed write means the cache must not be changed either.
    if ($result === false)
    {
        return false;
    }

    // Update the cache with the unencrypted value
    $cacheKey = $scope;

    // Organisation and user settings are cached under a name that includes who they belong to.
    if ($scope === 'Organisation' && $scopeRef !== null)
    {
        $cacheKey = 'Organisation:' . $scopeRef;
    }
    elseif ($scope === 'User' && $scopeRef !== null)
    {
        $cacheKey = 'User:' . $scopeRef;
    }

    // Keep the cache in step with what was just saved, so later reads see it at once.
    $GLOBALS['_g2ml_settings_cache'][$cacheKey][$settingID] = $value;

    // Tell the caller the setting was saved.
    return true;
}

/**
 * Save a site-wide setting for this test copy only (#158). Reads tblSettings,
 * never writes it. Refuses secrets, and refuses when the test copy's values
 * cannot be read (D-071). A value equal to live's removes the copy's own value,
 * so the copy follows live again (D-070).
 *
 * @param  string      $settingID    The setting key.
 * @param  mixed       $value        The value as given, for the cache.
 * @param  string|null $stringValue  The value as it would be stored.
 * @param  string      $scope        'Default' or 'System'.
 * @param  string|null $scopeRef     Must be null: these scopes are site-wide.
 * @param  bool|null   $isSensitive  As for setSetting().
 * @return bool
 */
function _g2ml_setTestCopySetting(string $settingID, mixed $value, ?string $stringValue, string $scope, ?string $scopeRef, ?bool $isSensitive): bool
{
    if ($scopeRef !== null || $isSensitive === true) // Not site-wide, or a secret.
    {
        g2ml_serverLog('[Go2My.Link] ERROR: A test copy cannot save this setting: ' . $settingID); // Record it.
        return false; // Refuse.
    }

    $liveRows = dbSelect( // The live rows of this setting, to compare with.
        "SELECT `settingID`, `settingScope`, `settingValue`, `isSensitive` FROM `tblSettings` "
        . "WHERE `settingID` = ? AND `settingScope` IN ('Default', 'System') AND `settingScopeRef` IS NULL",
        's',
        [$settingID]
    );

    if ($liveRows === false) // The live settings could not be read.
    {
        return false; // Refuse.
    }

    $keyName     = $settingID; // The name used in the row key.
    $sameAsLive  = false; // Whether the new value is the live one.

    foreach ($liveRows as $liveRow) // Each scope live holds.
    {
        $keyName = (string) $liveRow['settingID']; // Use live's spelling.

        if ((int) $liveRow['isSensitive'] === 1 || g2ml_testCopySettingIsShared($keyName)) // Secret, or shared under another spelling.
        {
            g2ml_serverLog('[Go2My.Link] ERROR: A test copy cannot save this setting: ' . $settingID); // Record it.
            return false; // Refuse.
        }

        if ($liveRow['settingScope'] === $scope && $liveRow['settingValue'] === $stringValue) // Nothing differs.
        {
            $sameAsLive = true; // Follow live.
        }
    }

    $rowKey = $scope . '|' . $keyName; // For example "System|site.name".

    if ($sameAsLive) // The copy needs no value of its own.
    {
        $saved = g2ml_testCopyRemove('setting', $rowKey); // Forget any it had.
    }
    else // A real difference.
    {
        $userUID = null; // Unknown unless someone is signed in.

        if (isset($_SESSION['user_uid']) && (int) $_SESSION['user_uid'] > 0) // Someone is.
        {
            $userUID = (int) $_SESSION['user_uid']; // Record who.
        }

        $saved = g2ml_testCopyWrite('setting', $rowKey, ['settingValue' => $stringValue], $userUID); // Keep it.
    }

    if ($saved) // It worked.
    {
        $GLOBALS['_g2ml_settings_cache'][$scope][$settingID] = $value; // Use it for the rest of this request.
    }

    return $saved; // Whether it was saved.
}

// ============================================================================
// 🔧 Type Casting Helpers
// ============================================================================

/**
 * Cast a raw setting value string to its declared PHP type.
 *
 * @param  mixed       $value     The raw value (usually a string from the DB)
 * @param  string|null $dataType  The declared type: string, integer, float, boolean, json, url, email
 * @return mixed                  The cast value
 */
function _g2ml_castSettingValue(mixed $value, ?string $dataType): mixed
{
    if ($value === null)
    {
        return null;
    }

    if ($dataType === 'integer') // A whole number.
    {
        return (int) $value; // Cast to int.
    }
    elseif ($dataType === 'float') // A decimal number.
    {
        return (float) $value; // Cast to float.
    }
    elseif ($dataType === 'boolean') // A yes/no switch.
    {
        return in_array(strtolower((string) $value), ['1', 'true', 'yes', 'on'], true); // These words mean true.
    }
    elseif ($dataType === 'json') // Structured data stored as text.
    {
        return json_decode((string) $value, true); // Decode into an array.
    }
    else // string, url, email, or any unknown type: all stored as strings.
    {
        return (string) $value; // Plain text.
    }
}

/**
 * Convert a PHP value to a string for database storage.
 *
 * @param  mixed       $value  The PHP value to convert
 * @return string|null         The string representation
 */
function _g2ml_settingToString(mixed $value): ?string
{
    if ($value === null)
    {
        return null;
    }

    // Booleans are stored as 1 and 0.
    if (is_bool($value))
    {
        if ($value) {
            return '1';
        } else {
            return '0';
        }
    }

    // Lists and objects are stored as JSON text.
    if (is_array($value) || is_object($value))
    {
        return json_encode($value);
    }

    // Everything else (numbers and text) is stored as its text form.
    return (string) $value;
}

/**
 * Get all settings for a specific scope (for admin panels, export, etc.).
 *
 * @param  string      $scope     The scope to retrieve (Default, System, Organisation, User)
 * @param  string|null $scopeRef  Scope reference (orgHandle or userUID)
 * @return array                  Associative array of settingID => value
 */
function getAllSettings(string $scope = 'Default', ?string $scopeRef = null): array
{
    $cacheKey = $scope;

    // Organisation and user scopes are cached under a name that includes who they belong to, and loaded on first use.
    if ($scope === 'Organisation' && $scopeRef !== null)
    {
        $cacheKey = 'Organisation:' . $scopeRef;
        _g2ml_loadOrgSettings($scopeRef);
    }
    elseif ($scope === 'User' && $scopeRef !== null)
    {
        $cacheKey = 'User:' . $scopeRef;
        _g2ml_loadUserSettings((int) $scopeRef);
    }

    if (isset($GLOBALS['_g2ml_settings_cache'][$cacheKey])) // Settings were loaded for this scope.
    {
        $cachedSettings = $GLOBALS['_g2ml_settings_cache'][$cacheKey]; // Take them.
    }
    else // Nothing cached for this scope.
    {
        $cachedSettings = []; // Return an empty list.
    }

    return $cachedSettings; // The settings for the scope.
}
