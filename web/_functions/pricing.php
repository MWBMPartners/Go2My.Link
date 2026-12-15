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
 * 💷 Go2My.Link — Flexible Pricing & Entitlement Engine Resolver (scaffold)
 * ============================================================================
 *
 * Data-driven replacement for the HARD-CODED tblSubscriptionTiers has* and
 * max* columns, built on top of web/_sql/schema/036_pricing_engine.sql. This file
 * is DISABLED BY DEFAULT: every public function first checks
 * g2ml_pricingEngineEnabled(), which reads tblSettings
 * 'billing.pricing_engine_enabled' — seeded '0' by
 * web/_sql/seeds/019_pricing_settings.sql. While that setting is off, the
 * guarded hook in web/_functions/entitlements.php's _g2ml_resolveOrgTier()
 * never calls into this file, so the LEGACY features (the has* and max* columns)
 * behave byte-for-byte as before until an operator flips that switch.
 *
 * ONE DELIBERATE EXCEPTION (LP-01, #216): entitlements.php's
 * g2ml_featureAllowed() / g2ml_featureLimit() — the gate for NEW features
 * that have no has* or max* column (the LinksPage programme's
 * linkspage.hide_branding and friends) — call g2ml_pricingResolveOrgTier()
 * DIRECTLY whether the switch is on or off. That resolver never checks the
 * switch itself, so the registry rows in tblFeatures / tblTierFeatures are
 * read by the same merge routine in both modes and a new feature gives the
 * same answer either way. It changes nothing for the legacy features.
 *
 * FIXED (LP-01, #216): the switches could never actually be turned on. They
 * are 'boolean' settings, getSetting() returns a real PHP true for them, and
 * this file compared with `=== '1'`. See _g2ml_pricingSettingIsOn().
 *
 * Like entitlements.php, this file only DEFINES functions/constants at
 * include time — no top-level side effects, no queries run merely by
 * requiring it — so it is safe to require standalone (tests do exactly
 * that).
 *
 * PUBLIC API PRESERVED: this file NEVER changes the signatures or behaviour
 * of entitlements.php's g2ml_getOrgTier(), g2ml_canUseFeature(),
 * g2ml_checkLimit(), or their two whitelist constants. It offers a SEPARATE,
 * ADDITIVE set of functions for new call sites once the engine is live:
 *
 *   - g2ml_pricingEngineEnabled()    — is the master switch on? (request-cached)
 *   - g2ml_pricingResolveOrgTier()   — the legacy-shaped resolver entitlements.php
 *                                      hooks into (plus a 'features' sub-array
 *                                      of every granular slug for new callers)
 *   - g2ml_pricingCanUse()           — granular boolean feature check
 *   - g2ml_pricingGetLimit()         — granular limit/quota check
 *   - g2ml_pricingMeterUsage()       — records metered usage (no-op unless
 *                                      billing.usage_metering_enabled is on)
 *   - g2ml_clearPricingCache()       — invalidate this file's request caches
 *
 * FAIL-OPEN CONTRACT (non-negotiable, mirrors entitlements.php): every DB
 * read here is guarded so a query/system failure resolves to `false`
 * (resolver) or an "allowed"/no-op result (granular checks/metering) rather
 * than throwing or blocking a legitimate action. g2ml_pricingResolveOrgTier()
 * returning anything other than an array tells the caller (entitlements.php)
 * to fall through to the LEGACY resolution path, which itself fails open to
 * the unlimited sentinel — so a bug in this file can never newly block
 * create/redirect/login.
 *
 * MERGE ORDER (safe-floor default → tier value → org override):
 *   1. tblFeatures.default* — the safe floor used when a tier has no row at
 *      all for a feature (defaults are "off"/0/not-unlimited, so a forgotten
 *      mapping can never accidentally grant a premium capability).
 *   2. tblTierFeatures — the tier's own currently-effective value (latest
 *      effectiveFrom <= NOW(), effectiveUntil NULL or > NOW()).
 *   3. tblOrgFeatureOverrides — applied IN overrideUID ORDER so multiple
 *      'adjust' rows accumulate deterministically: 'deny' forces off,
 *      'grant' forces on, 'set' replaces the value (incl. isUnlimited),
 *      'adjust' adds adjustDelta to the numeric value, floored at 0.
 *
 * Dependencies: db_query.php (dbSelect/dbInsert), settings.php (getSetting) —
 * both loaded earlier in page_init.php's Layer 2. Also REUSES (at CALL time,
 * not include time) entitlements.php's private org→tier fetchers
 * (_g2ml_fetchOrgTierRow()/_g2ml_fetchFallbackTierRow()) so org/tier/
 * fallback/GlobalAdmin resolution semantics stay byte-identical between the
 * legacy and pricing-engine paths — including their test-only lookup-override
 * globals. page_init.php loads this file immediately BEFORE entitlements.php,
 * but that only affects include ORDER, not availability: by the time any
 * caller actually INVOKES g2ml_pricingResolveOrgTier(), page_init.php has
 * finished requiring both files, so both function sets already exist.
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @version    1.0.0
 * @since      v1.6.0 — Pricing Engine phase (scaffold — inert until
 *             billing.pricing_engine_enabled is switched on)
 *
 * 📖 References:
 *     - Tables:               web/_sql/schema/036_pricing_engine.sql
 *     - Feature/backfill seed: web/_sql/seeds/018_pricing_feature_registry.sql
 *     - Engine-switch seed:   web/_sql/seeds/019_pricing_settings.sql
 *     - Legacy API preserved: web/_functions/entitlements.php
 *     - Guarded hook:         entitlements.php's _g2ml_resolveOrgTier()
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

// g2ml_serverLog(): the server's log, with e-mail addresses masked (#347)
require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php';

require_once __DIR__ . DIRECTORY_SEPARATOR . 'environment.php';

require_once __DIR__ . DIRECTORY_SEPARATOR . 'test_copy.php'; // A test copy's own values (#158).

// ============================================================================
// 🔑 Constants
// ============================================================================
if (!defined('G2ML_PRICING_SETTING_MASTER'))
{
    define('G2ML_PRICING_SETTING_MASTER', 'billing.pricing_engine_enabled');
}

// ============================================================================
// 🗄️ Test-only lookup overrides — mirror entitlements.php's
// $GLOBALS['g2ml_entitlements_tier_lookup_override'] idiom. Each override, when
// set to a callable, is checked BEFORE the real DB call, so tests never touch
// a live database. Unset in normal runtime.
// ============================================================================

/**
 * Fetch every ACTIVE tblFeatures row (request-cached by the caller).
 *
 * Test-only override: set $GLOBALS['g2ml_pricing_features_override'] to a
 * callable of shape `(): array|false` to simulate a result — including a
 * system failure (`false`) — deterministically.
 *
 * @return array|false  List of feature rows, or false on a DB/query system error.
 */
function _g2ml_pricingFetchFeatures(): array|false
{
    if (isset($GLOBALS['g2ml_pricing_features_override'])
        && is_callable($GLOBALS['g2ml_pricing_features_override']))
    {
        $override = $GLOBALS['g2ml_pricing_features_override'];

        // Run the test's stand-in instead of the database and return what it gives.
        return $override();
    }

    if (g2ml_testCopyHasDifferences('feature')) // Only a test copy that changed a feature.
    {
        $rows = dbSelect( // Every feature: this copy may have changed which are switched on, or their order.
            'SELECT `featureUID`, `featureSlug`, `featureName`, `valueType`, `valueUnit`, `quotaPeriod`, '
            . '`defaultValueBoolean`, `defaultValueInt`, `defaultValueString`, `defaultValueJSON`, `defaultIsUnlimited`, '
            . '`category`, `isMeterable`, `legacyColumn`, `sortOrder`, `isActive` FROM `tblFeatures`'
        );

        if ($rows === false) // The query failed.
        {
            return false; // A system error, as below.
        }

        return g2ml_testCopyActiveInOrder(g2ml_testCopyOverlayRows('feature', $rows, 'featureSlug'), 'featureUID'); // Overlay, filter, sort.
    }

    return dbSelect(
        "SELECT featureUID, featureSlug, featureName, valueType, valueUnit, quotaPeriod,
                defaultValueBoolean, defaultValueInt, defaultValueString, defaultValueJSON,
                defaultIsUnlimited, category, isMeterable, legacyColumn, sortOrder
         FROM tblFeatures
         WHERE isActive = 1
         ORDER BY sortOrder ASC",
        '',
        []
    );
}

/**
 * Fetch every tblTierFeatures row for a tier (effective-dating is applied by
 * the WHERE clause; picking the LATEST effectiveFrom per feature is done by
 * the caller in PHP — see _g2ml_pricingReduceLatestEffective()).
 *
 * Test-only override: set $GLOBALS['g2ml_pricing_tier_features_override'] to a
 * callable of shape `(string $tierID): array|false`.
 *
 * @param  string $tierID
 * @return array|false  List of currently-effective tier-feature rows, or
 *                        false on a DB/query system error.
 */
function _g2ml_pricingFetchTierFeatures(string $tierID): array|false
{
    if (isset($GLOBALS['g2ml_pricing_tier_features_override'])
        && is_callable($GLOBALS['g2ml_pricing_tier_features_override']))
    {
        $override = $GLOBALS['g2ml_pricing_tier_features_override'];

        // Run the test's stand-in for this tier and return what it gives.
        return $override($tierID);
    }

    return dbSelect(
        "SELECT tierFeatureUID, tierID, featureUID, valueBoolean, valueInt, valueString, valueJSON,
                isUnlimited, effectiveFrom, effectiveUntil
         FROM tblTierFeatures
         WHERE tierID = ?
           AND (effectiveFrom IS NULL OR effectiveFrom <= NOW())
           AND (effectiveUntil IS NULL OR effectiveUntil > NOW())",
        's',
        [$tierID]
    );
}

/**
 * Fetch every ACTIVE, currently-effective tblOrgFeatureOverrides row for an
 * org, ordered by overrideUID so multiple 'adjust' rows accumulate
 * deterministically.
 *
 * Test-only override: set $GLOBALS['g2ml_pricing_org_overrides_override'] to a
 * callable of shape `(string $orgHandle): array|false`.
 *
 * @param  string $orgHandle
 * @return array|false  List of override rows in overrideUID order, or false
 *                        on a DB/query system error.
 */
function _g2ml_pricingFetchOrgOverrides(string $orgHandle): array|false
{
    if (isset($GLOBALS['g2ml_pricing_org_overrides_override'])
        && is_callable($GLOBALS['g2ml_pricing_org_overrides_override']))
    {
        $override = $GLOBALS['g2ml_pricing_org_overrides_override'];

        // Run the test's stand-in for this organisation and return what it gives.
        return $override($orgHandle);
    }

    return dbSelect(
        "SELECT overrideUID, orgHandle, featureUID, overrideMode, valueBoolean, valueInt,
                valueString, valueJSON, isUnlimited, adjustDelta, effectiveFrom, effectiveUntil
         FROM tblOrgFeatureOverrides
         WHERE orgHandle = ?
           AND isActive = 1
           AND (effectiveFrom IS NULL OR effectiveFrom <= NOW())
           AND (effectiveUntil IS NULL OR effectiveUntil > NOW())
         ORDER BY overrideUID ASC",
        's',
        [$orgHandle]
    );
}

// ============================================================================
// 🔧 Internal helpers — merge maths, JSON decoding, request caches
// ============================================================================

/**
 * Read one tblSettings value through getSetting(), with a test-only override
 * seam — mirrors the fetch-override idiom above so tests can drive
 * engine/metering switches deterministically without loading settings.php
 * (and without redefining the global getSetting() function itself, which
 * would leak into every other unit test file sharing this process).
 *
 * Test-only override: set $GLOBALS['g2ml_pricing_setting_override'] to a
 * callable of shape `(string $settingID, mixed $default): mixed`.
 *
 * @param  string $settingID
 * @param  mixed  $default
 * @return mixed
 */
function _g2ml_pricingReadSetting(string $settingID, mixed $default): mixed
{
    if (isset($GLOBALS['g2ml_pricing_setting_override'])
        && is_callable($GLOBALS['g2ml_pricing_setting_override']))
    {
        $override = $GLOBALS['g2ml_pricing_setting_override'];

        // Run the test's stand-in for this setting and return what it gives.
        return $override($settingID, $default);
    }

    // Use the normal settings reader when it is loaded.
    if (function_exists('getSetting'))
    {
        return getSetting($settingID, $default);
    }

    return $default;
}

/**
 * Does a raw on/off setting value mean "on"? (LP-01, #216)
 *
 * WHY THIS EXISTS: the billing.* switches are stored with
 * settingDataType = 'boolean' (seed 019). getSetting() runs every value
 * through settings.php's _g2ml_castSettingValue(), which turns a 'boolean'
 * setting into a real PHP true or false — never the text '1'. This file used
 * to test `=== '1'`, so an operator who set the switch to 1 in the database
 * still got "off": the engine could never actually be switched on. A default
 * value passed in by the caller (the string '0') or a test override can
 * still arrive as text, so this accepts every form a "yes" can take.
 *
 * Mirrors g2ml_linkspageCustomHtmlKillSwitchEnabled() in html_sanitiser.php,
 * which reads its own 'boolean' setting the same way for the same reason.
 *
 * Returns true for: boolean true, the integer 1, and the text '1', 'true',
 * 'yes' or 'on' (any letter case, surrounding spaces ignored). Everything
 * else — false, 0, '0', '', null, any other text, arrays — is "off", so an
 * unexpected value can only ever leave a switch OFF, never turn it on.
 *
 * @param  mixed $value  The value returned by _g2ml_pricingReadSetting().
 * @return bool
 */
function _g2ml_pricingSettingIsOn(mixed $value): bool
{
    if ($value === true || $value === 1)
    {
        return true;
    }

    // Text values are compared in lower case with the spaces trimmed off.
    if (is_string($value))
    {
        $normalisedValue = strtolower(trim($value));

        // Accept the four words that mean yes.
        if (in_array($normalisedValue, ['1', 'true', 'yes', 'on'], true))
        {
            return true;
        }
    }

    return false;
}

/**
 * Decode a JSON column value that may already be an array (test fixtures),
 * a JSON string (real DB rows), or null. Invalid JSON degrades to null
 * (logged) rather than throwing.
 *
 * @param  mixed $rawValue
 * @return mixed  The decoded value (array/scalar), or null.
 */
function _g2ml_pricingDecodeJSON(mixed $rawValue): mixed
{
    if ($rawValue === null)
    {
        return null;
    }

    // A value that is already a list needs no decoding.
    if (is_array($rawValue))
    {
        return $rawValue;
    }

    // Anything that is not text, or is empty text, means there is no value.
    if (!is_string($rawValue) || $rawValue === '')
    {
        return null;
    }

    // Decode the text as JSON, into arrays.
    $decoded = json_decode($rawValue, true);

    // Text that is not valid JSON is logged as a warning.
    if (json_last_error() !== JSON_ERROR_NONE)
    {
        g2ml_serverLog('[Go2My.Link] WARNING: pricing — invalid JSON value encountered during resolution: ' . json_last_error_msg());

        // Invalid JSON gives no value.
        return null;
    }

    return $decoded;
}

/**
 * Reduce a list of currently-effective tblTierFeatures rows to one row per
 * featureUID — the row with the LATEST effectiveFrom (NULL = oldest, so a
 * dated row always wins over an undated one).
 *
 * @param  array $tierFeatureRows
 * @return array  Keyed by featureUID (as a string) => the winning row.
 */
function _g2ml_pricingReduceLatestEffective(array $tierFeatureRows): array
{
    $winners = [];

    // Look at every tier row in turn.
    foreach ($tierFeatureRows as $row)
    {
        $featureUIDKey = (string) $row['featureUID'];

        // The first row seen for a feature wins for now, and later rows may replace it.
        if (!isset($winners[$featureUIDKey]))
        {
            $winners[$featureUIDKey] = $row;
            continue;
        }

        if (isset($row['effectiveFrom'])) // This row has a start date.
        {
            $candidateEffectiveFrom = $row['effectiveFrom']; // Use it.
        }
        else // The row has no start date.
        {
            $candidateEffectiveFrom = null; // Treat it as undated.
        }
        if (isset($winners[$featureUIDKey]['effectiveFrom'])) // The row held so far has a start date.
        {
            $currentEffectiveFrom = $winners[$featureUIDKey]['effectiveFrom']; // Use it.
        }
        else // The row held so far has no start date.
        {
            $currentEffectiveFrom = null; // Treat it as undated.
        }

        if ($candidateEffectiveFrom === null)
        {
            // An undated row never beats an already-stored row (NULL = oldest).
            continue;
        }

        // When the row held so far has no start date, any dated row beats it.
        if ($currentEffectiveFrom === null)
        {
            $winners[$featureUIDKey] = $row;
            continue;
        }

        // A later start date replaces the row held so far.
        if (strtotime($candidateEffectiveFrom) > strtotime($currentEffectiveFrom))
        {
            $winners[$featureUIDKey] = $row;
        }
    }

    return $winners;
}

/**
 * Resolve one feature's final value by applying the merge order (default →
 * tier → ordered org overrides) for the feature's own valueType.
 *
 * @param  array      $featureRow       The tblFeatures row (defaults, valueType).
 * @param  array|null $tierFeatureRow   The tier's winning tblTierFeatures row, or null.
 * @param  array      $orgOverrideRows  This feature's tblOrgFeatureOverrides rows, in overrideUID order.
 * @return array{valueType: string, value: mixed, isUnlimited: bool}
 */
function _g2ml_pricingResolveFeatureValue(array $featureRow, ?array $tierFeatureRow, array $orgOverrideRows): array
{
    $valueType   = (string) $featureRow['valueType'];
    $isUnlimited = false;
    $value       = null;

    // -------------------------------------------------------------------
    // 1. Safe-floor default.
    // -------------------------------------------------------------------
    if ($valueType === 'boolean')
    {
        if (isset($featureRow['defaultValueBoolean'])) // The default on/off value is stored.
        {
            $defaultBooleanRaw = $featureRow['defaultValueBoolean']; // Use it.
        }
        else // Nothing is stored.
        {
            $defaultBooleanRaw = 0; // Treat it as off.
        }
        $value = ((int) $defaultBooleanRaw === 1); // On only when the stored number is 1.
    }
    elseif ($valueType === 'limit' || $valueType === 'quota')
    {
        if (isset($featureRow['defaultIsUnlimited'])) // The default unlimited flag is stored.
        {
            $defaultUnlimitedRaw = $featureRow['defaultIsUnlimited']; // Use it.
        }
        else // Nothing is stored.
        {
            $defaultUnlimitedRaw = 0; // Treat it as off.
        }
        $isUnlimited = ((int) $defaultUnlimitedRaw === 1); // On only when the stored number is 1.

        if ($isUnlimited === true)
        {
            $value = null;
        }
        elseif ($featureRow['defaultValueInt'] !== null)
        {
            $value = (int) $featureRow['defaultValueInt'];
        }
        else
        {
            $value = null;
        }
    }
    elseif ($valueType === 'enum')
    {
        if (isset($featureRow['defaultValueString'])) // A default text value is stored.
        {
            $value = $featureRow['defaultValueString']; // Use it.
        }
        else // Nothing is stored.
        {
            $value = null; // Treat it as no value.
        }
    }
    else
    {
        // 'config'
        if (isset($featureRow['defaultValueJSON'])) // The default settings text is stored.
        {
            $defaultJsonRaw = $featureRow['defaultValueJSON']; // Use it.
        }
        else // Nothing is stored.
        {
            $defaultJsonRaw = null; // Treat it as no value.
        }
        $value = _g2ml_pricingDecodeJSON($defaultJsonRaw); // Turn the stored text into a value.
    }

    // -------------------------------------------------------------------
    // 2. Tier value (when the tier has its own currently-effective row).
    // -------------------------------------------------------------------
    if ($tierFeatureRow !== null)
    {
        if ($valueType === 'boolean')
        {
            if (isset($tierFeatureRow['valueBoolean'])) // The tier's on/off value is stored.
            {
                $tierBooleanRaw = $tierFeatureRow['valueBoolean']; // Use it.
            }
            else // Nothing is stored.
            {
                $tierBooleanRaw = 0; // Treat it as off.
            }
            $value = ((int) $tierBooleanRaw === 1); // On only when the stored number is 1.
        }
        elseif ($valueType === 'limit' || $valueType === 'quota')
        {
            if (isset($tierFeatureRow['isUnlimited'])) // The tier's unlimited flag is stored.
            {
                $tierUnlimitedRaw = $tierFeatureRow['isUnlimited']; // Use it.
            }
            else // Nothing is stored.
            {
                $tierUnlimitedRaw = 0; // Treat it as off.
            }
            $isUnlimited = ((int) $tierUnlimitedRaw === 1); // On only when the stored number is 1.

            if ($isUnlimited === true)
            {
                $value = null;
            }
            elseif ($tierFeatureRow['valueInt'] !== null)
            {
                $value = (int) $tierFeatureRow['valueInt'];
            }
            else
            {
                $value = null;
            }
        }
        elseif ($valueType === 'enum')
        {
            if (isset($tierFeatureRow['valueString'])) // The tier's text value is stored.
            {
                $value = $tierFeatureRow['valueString']; // Use it.
            }
            else // Nothing is stored.
            {
                $value = null; // Treat it as no value.
            }
        }
        else
        {
            if (isset($tierFeatureRow['valueJSON'])) // The tier's settings text is stored.
            {
                $tierJsonRaw = $tierFeatureRow['valueJSON']; // Use it.
            }
            else // Nothing is stored.
            {
                $tierJsonRaw = null; // Treat it as no value.
            }
            $value = _g2ml_pricingDecodeJSON($tierJsonRaw); // Turn the stored text into a value.
        }
    }

    // -------------------------------------------------------------------
    // 3. Org overrides, applied in overrideUID order.
    // -------------------------------------------------------------------
    foreach ($orgOverrideRows as $overrideRow)
    {
        if (isset($overrideRow['overrideMode'])) // The override names a mode.
        {
            $modeRaw = $overrideRow['overrideMode']; // Use it.
        }
        else // No mode stored.
        {
            $modeRaw = 'set'; // Treat it as a plain set.
        }
        $mode = (string) $modeRaw; // The mode as text.

        // A deny override switches the feature off or sets its limit to 0, or clears the value for other kinds, then the next override is read.
        if ($mode === 'deny')
        {
            if ($valueType === 'boolean')
            {
                $value = false;
            }
            elseif ($valueType === 'limit' || $valueType === 'quota')
            {
                $isUnlimited = false;
                $value       = 0;
            }
            else
            {
                $value = null;
            }

            // Nothing more to do for a deny: go to the next override.
            continue;
        }

        // A grant override switches the feature on or makes its limit unlimited, then the next override is read.
        if ($mode === 'grant')
        {
            if ($valueType === 'boolean')
            {
                $value = true;
            }
            elseif ($valueType === 'limit' || $valueType === 'quota')
            {
                $isUnlimited = true;
                $value       = null;
            }

            // Nothing more to do for a grant: go to the next override.
            continue;
        }

        if ($mode === 'set')
        {
            if ($valueType === 'boolean')
            {
                if (isset($overrideRow['valueBoolean'])) // The override's on/off value is stored.
                {
                    $overrideBooleanRaw = $overrideRow['valueBoolean']; // Use it.
                }
                else // Nothing is stored.
                {
                    $overrideBooleanRaw = 0; // Treat it as off.
                }
                $value = ((int) $overrideBooleanRaw === 1); // On only when the stored number is 1.
            }
            elseif ($valueType === 'limit' || $valueType === 'quota')
            {
                if (isset($overrideRow['isUnlimited'])) // The override's unlimited flag is stored.
                {
                    $overrideUnlimitedRaw = $overrideRow['isUnlimited']; // Use it.
                }
                else // Nothing is stored.
                {
                    $overrideUnlimitedRaw = 0; // Treat it as off.
                }
                $isUnlimited = ((int) $overrideUnlimitedRaw === 1); // On only when the stored number is 1.

                if ($isUnlimited === true)
                {
                    $value = null;
                }
                elseif ($overrideRow['valueInt'] !== null)
                {
                    $value = (int) $overrideRow['valueInt'];
                }
                else
                {
                    $value = null;
                }
            }
            elseif ($valueType === 'enum')
            {
                if (isset($overrideRow['valueString'])) // The override's text value is stored.
                {
                    $value = $overrideRow['valueString']; // Use it.
                }
                else // Nothing is stored.
                {
                    $value = null; // Treat it as no value.
                }
            }
            else
            {
                if (isset($overrideRow['valueJSON'])) // The override's settings text is stored.
                {
                    $overrideJsonRaw = $overrideRow['valueJSON']; // Use it.
                }
                else // Nothing is stored.
                {
                    $overrideJsonRaw = null; // Treat it as no value.
                }
                $value = _g2ml_pricingDecodeJSON($overrideJsonRaw); // Turn the stored text into a value.
            }

            // Nothing more to do for a set: go to the next override.
            continue;
        }

        if ($mode === 'adjust')
        {
            if (($valueType === 'limit' || $valueType === 'quota') && $isUnlimited === false)
            {
                if (isset($overrideRow['adjustDelta'])) // The override stores an amount to add.
                {
                    $deltaRaw = $overrideRow['adjustDelta']; // Use it.
                }
                else // No amount stored.
                {
                    $deltaRaw = 0; // Treat it as no change.
                }
                $delta = (int) $deltaRaw; // The amount as a whole number.
                $currentValue = 0;

                // Start from the value so far, or 0 when there is none.
                if ($value !== null)
                {
                    $currentValue = (int) $value;
                }

                // Add the stored amount, which may be negative.
                $adjustedValue = $currentValue + $delta;

                // A limit can never go below 0.
                if ($adjustedValue < 0)
                {
                    $adjustedValue = 0;
                }

                // Keep the adjusted number as the value.
                $value = $adjustedValue;
            }

            // Nothing more to do for an adjust: go to the next override.
            continue;
        }
    }

    return [
        'valueType'   => $valueType,
        'value'       => $value,
        'isUnlimited' => $isUnlimited,
    ];
}

// ============================================================================
// 🌐 Public API
// ============================================================================

/**
 * Is the flexible pricing engine's MASTER switch on?
 *
 * Reads tblSettings 'billing.pricing_engine_enabled' via getSetting()
 * (through _g2ml_pricingReadSetting()), which is seeded '0' by
 * web/_sql/seeds/019_pricing_settings.sql — so this returns false on every
 * install until an operator explicitly flips it. Request-cached so repeated
 * calls within one request never re-hit the settings cache.
 *
 * FIXED (LP-01, #216): this used to compare the setting with `=== '1'`. But
 * the setting is declared 'boolean', and getSetting() hands back a real PHP
 * true for it (settings.php, _g2ml_castSettingValue()), so the comparison was
 * always false and the switch could never be turned on. It now goes through
 * _g2ml_pricingSettingIsOn(), which accepts true, 1, '1', 'true', 'yes' and
 * 'on'. The seeded value is still '0': this makes the switch WORK, it does
 * not turn the engine on.
 *
 * @return bool
 */
function g2ml_pricingEngineEnabled(): bool
{
    if (isset($GLOBALS['g2ml_pricing_engine_enabled_cache'])
        && is_bool($GLOBALS['g2ml_pricing_engine_enabled_cache']))
    {
        return $GLOBALS['g2ml_pricing_engine_enabled_cache'];
    }

    // The engine counts as off unless the master switch is read as on.
    $enabled = false;

    // Read the master switch. Any unexpected error is logged and leaves the engine off.
    try
    {
        $enabled = _g2ml_pricingSettingIsOn(_g2ml_pricingReadSetting(G2ML_PRICING_SETTING_MASTER, '0'));
    }
    catch (Throwable $unexpectedError)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: pricing — unexpected exception reading the master switch: ' . $unexpectedError->getMessage() . ' — treating the engine as OFF.');
        $enabled = false;
    }

    // Keep the answer for the rest of this request, so the setting is read once.
    $GLOBALS['g2ml_pricing_engine_enabled_cache'] = $enabled;

    return $enabled;
}

/**
 * Resolve an organisation's effective entitlement tier via the flexible
 * pricing engine, emitted in the SAME legacy shape entitlements.php's
 * _g2ml_entitlementsNormaliseTierRow() produces (tierID, tierName, max*
 * limits, has* flags, unlimited, source), PLUS a 'features' sub-array keyed
 * by every ACTIVE feature slug for new granular callers.
 *
 * Does NOT itself check g2ml_pricingEngineEnabled(), and this function
 * always attempts a full resolution when called. It has more than one
 * caller, and they need different things:
 *   - entitlements.php's guarded hook in _g2ml_resolveOrgTier() checks the
 *     switch before calling, and only calls when it is on.
 *   - g2ml_pricingCanUse() / g2ml_pricingGetLimit() and the unit tests call
 *     it directly.
 *   - entitlements.php's g2ml_featureAllowed() / g2ml_featureLimit() (via
 *     _g2ml_resolveFeatureValues()) call it directly with the switch OFF.
 *     They are the gate for new features that have no has* / max* column.
 *
 * Must never check the master switch: entitlements.php's
 * g2ml_featureAllowed() / g2ml_featureLimit() call this directly with the
 * engine off (LP-01, #216). If a switch check were added here, every
 * new-feature yes/no check would answer "no" for every customer on every
 * install where the engine is off, which is all of them today. That failure
 * would be silent. Only the "identical answers with the switch '0', '1',
 * false and true" tests in tests/unit/feature_gate_test.php would catch it,
 * through their switch-'0' and switch-false runs. This comment used to
 * name the guarded hook as the only caller, which stopped being true in
 * LP-01.
 *
 * FAIL-OPEN: any DB/system error at any step returns false so the caller
 * falls back to the legacy resolver (which itself fails open to the
 * unlimited sentinel) — this function must never throw.
 *
 * @param  string $orgHandle
 * @return array|false
 */
function g2ml_pricingResolveOrgTier(string $orgHandle): array|false
{
    try
    {
        if (!function_exists('_g2ml_fetchOrgTierRow') || !function_exists('_g2ml_fetchFallbackTierRow'))
        {
            g2ml_serverLog('[Go2My.Link] ERROR: pricing — entitlements.php helpers are unavailable; cannot resolve org "' . $orgHandle . '" — falling back to legacy resolution.');

            // Report that the resolution cannot be done here, so the caller uses the older path.
            return false;
        }

        // ---------------------------------------------------------------
        // 1. Resolve org → tierID (identical semantics to the legacy path,
        //    including the lowest-sortOrder ACTIVE fallback).
        // ---------------------------------------------------------------
        $tierRow = _g2ml_fetchOrgTierRow($orgHandle);

        // When the lookup of the organisation's tier failed, log it and fall back to the older path.
        if ($tierRow === false)
        {
            g2ml_serverLog('[Go2My.Link] ERROR: pricing — org tier lookup failed for org "' . $orgHandle . '" — falling back to legacy resolution.');

            // Report the failure to the caller.
            return false;
        }

        if (isset($tierRow['isActive'])) // The tier row says whether it is active.
        {
            $tierActiveRaw = $tierRow['isActive']; // Use it.
        }
        else // No row, or no flag stored.
        {
            $tierActiveRaw = 0; // Treat it as not active.
        }
        if ($tierRow !== null && (int) $tierActiveRaw === 1)
        {
            $resolvedTierID   = (string) $tierRow['tierID'];
            $resolvedTierName = (string) $tierRow['tierName'];
        }
        else
        {
            $fallbackRow = _g2ml_fetchFallbackTierRow();

            // When no fallback tier could be read, log it and fall back to the older path.
            if ($fallbackRow === false || $fallbackRow === null)
            {
                g2ml_serverLog('[Go2My.Link] ERROR: pricing — fallback tier lookup failed/empty resolving org "' . $orgHandle . '" — falling back to legacy resolution.');

                // Report the failure to the caller.
                return false;
            }

            // Use the fallback tier.
            $resolvedTierID   = (string) $fallbackRow['tierID'];
            $resolvedTierName = (string) $fallbackRow['tierName'];
        }

        // ---------------------------------------------------------------
        // 2. Load ACTIVE features.
        // ---------------------------------------------------------------
        $features = _g2ml_pricingFetchFeatures();

        // When the list of features could not be read, log it and fall back to the older path.
        if ($features === false)
        {
            g2ml_serverLog('[Go2My.Link] ERROR: pricing — feature registry lookup failed resolving org "' . $orgHandle . '" — falling back to legacy resolution.');

            // Report the failure to the caller.
            return false;
        }

        // ---------------------------------------------------------------
        // 3. Load the tier's currently-effective tblTierFeatures rows,
        //    reduced to one (latest-effectiveFrom) row per feature.
        // ---------------------------------------------------------------
        $tierFeatureRows = _g2ml_pricingFetchTierFeatures($resolvedTierID);

        // When the tier's own feature rows could not be read, log it and fall back to the older path.
        if ($tierFeatureRows === false)
        {
            g2ml_serverLog('[Go2My.Link] ERROR: pricing — tier-feature lookup failed for tier "' . $resolvedTierID . '" — falling back to legacy resolution.');

            // Report the failure to the caller.
            return false;
        }

        $tierFeatureByFeatureUID = _g2ml_pricingReduceLatestEffective($tierFeatureRows);
        // A test copy's own plan values, laid over the row chosen for each feature (#158).
        $tierFeatureByFeatureUID = g2ml_testCopyOverlayTierFeatures($tierFeatureByFeatureUID, $resolvedTierID, $features);

        // ---------------------------------------------------------------
        // 4. Load the org's ACTIVE, currently-effective overrides.
        // ---------------------------------------------------------------
        $orgOverrideRows = _g2ml_pricingFetchOrgOverrides($orgHandle);

        // When the organisation's overrides could not be read, log it and fall back to the older path.
        if ($orgOverrideRows === false)
        {
            g2ml_serverLog('[Go2My.Link] ERROR: pricing — org-override lookup failed for org "' . $orgHandle . '" — falling back to legacy resolution.');

            // Report the failure to the caller.
            return false;
        }

        // Group the overrides by feature, keeping their order.
        $orgOverridesByFeatureUID = [];

        // Go through each override.
        foreach ($orgOverrideRows as $overrideRow)
        {
            $featureUIDKey = (string) $overrideRow['featureUID'];

            // Start a list for a feature seen for the first time.
            if (!isset($orgOverridesByFeatureUID[$featureUIDKey]))
            {
                $orgOverridesByFeatureUID[$featureUIDKey] = [];
            }

            // Add this override to its feature's list.
            $orgOverridesByFeatureUID[$featureUIDKey][] = $overrideRow;
        }

        // ---------------------------------------------------------------
        // 5. Merge per feature.
        // ---------------------------------------------------------------
        $resolvedFeatures = [];

        // Work out the final value of each feature in turn.
        foreach ($features as $featureRow)
        {
            $featureUIDKey = (string) $featureRow['featureUID'];
            $slug          = (string) $featureRow['featureSlug'];

            if (isset($tierFeatureByFeatureUID[$featureUIDKey])) // The tier has its own row for this feature.
            {
                $tierFeatureRow = $tierFeatureByFeatureUID[$featureUIDKey]; // Use it.
            }
            else // Nothing is stored.
            {
                $tierFeatureRow = null; // Treat it as no value.
            }
            if (isset($orgOverridesByFeatureUID[$featureUIDKey])) // The organisation has overrides for this feature.
            {
                $featureOverrides = $orgOverridesByFeatureUID[$featureUIDKey]; // Use them.
            }
            else // No overrides for this feature.
            {
                $featureOverrides = []; // Use an empty list.
            }

            // Merge the default, the tier row and the overrides into one value for this feature.
            $resolvedFeatures[$slug] = _g2ml_pricingResolveFeatureValue($featureRow, $tierFeatureRow, $featureOverrides);
        }

        // ---------------------------------------------------------------
        // 6. Umbrella rule: hasAdvancedRedirects reports ON when the
        //    umbrella row itself is ON OR any granular redirects.* flag
        //    resolved true.
        // ---------------------------------------------------------------
        if (isset($resolvedFeatures['redirects.advanced']))
        {
            $anyGranularRedirectOn = false;

            // Look at every resolved feature other than the umbrella one.
            foreach ($resolvedFeatures as $slug => $resolvedValue)
            {
                if ($slug === 'redirects.advanced')
                {
                    continue;
                }

                // Note when a more specific redirect feature is on.
                if (str_starts_with($slug, 'redirects.') && $resolvedValue['value'] === true)
                {
                    $anyGranularRedirectOn = true;
                }
            }

            // When any specific redirect feature is on, the umbrella one counts as on too.
            if ($anyGranularRedirectOn === true)
            {
                $resolvedFeatures['redirects.advanced']['value'] = true;
            }
        }

        // ---------------------------------------------------------------
        // 7. Emit the legacy-shaped array via legacyColumn mapping.
        // ---------------------------------------------------------------
        $legacyShaped = [
            'tierID'               => $resolvedTierID,
            'tierName'             => $resolvedTierName,
            'maxLinks'             => null,
            'maxCustomDomains'     => null,
            'maxAPIRequestsPerDay' => null,
            'maxLinksPages'        => null,
            'hasAdvancedRedirects' => false,
            'hasAnalytics'         => false,
            'hasQRCodes'           => false,
            'hasAPIAccess'         => false,
            'hasPrioritySupport'   => false,
            'hasCustomHTML'        => false,
        ];

        foreach ($features as $featureRow)
        {
            if (isset($featureRow['legacyColumn'])) // A legacy column name is stored.
            {
                $legacyColumn = $featureRow['legacyColumn']; // Use it.
            }
            else // Nothing is stored.
            {
                $legacyColumn = null; // Treat it as no value.
            }

            // Skip a feature that has no old-style column to fill.
            if ($legacyColumn === null || $legacyColumn === '')
            {
                continue;
            }

            $slug     = (string) $featureRow['featureSlug'];
            if (isset($resolvedFeatures[$slug])) // This feature was resolved earlier.
            {
                $resolved = $resolvedFeatures[$slug]; // Use it.
            }
            else // Nothing is stored.
            {
                $resolved = null; // Treat it as no value.
            }

            // Skip a feature that was not resolved.
            if ($resolved === null)
            {
                continue;
            }

            // Fill the old-style column: empty for unlimited, true or false for an on/off feature, empty for no value, otherwise a whole number.
            if ($resolved['isUnlimited'] === true)
            {
                $legacyShaped[$legacyColumn] = null;
            }
            elseif ($resolved['valueType'] === 'boolean')
            {
                $legacyShaped[$legacyColumn] = ($resolved['value'] === true);
            }
            elseif ($resolved['value'] === null)
            {
                $legacyShaped[$legacyColumn] = null;
            }
            else
            {
                $legacyShaped[$legacyColumn] = (int) $resolved['value'];
            }
        }

        // Fixed fields that every result carries.
        $legacyShaped['unlimited'] = false;
        $legacyShaped['source']    = 'pricing_engine';

        // ---------------------------------------------------------------
        // 8. Additionally expose every granular slug for new callers.
        // ---------------------------------------------------------------
        $featuresOut = [];

        // Collect the resolved value of every feature, by name.
        foreach ($resolvedFeatures as $slug => $resolvedValue)
        {
            $featuresOut[$slug] = $resolvedValue['value'];
        }

        // Add that list to the result.
        $legacyShaped['features'] = $featuresOut;

        // Hand back the finished result. Any unexpected error is logged and reported as a failure.
        return $legacyShaped;
    }
    catch (Throwable $unexpectedError)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: pricing — unexpected exception resolving org "' . $orgHandle . '": ' . $unexpectedError->getMessage() . ' — falling back to legacy resolution.');

        // Report the failure to the caller.
        return false;
    }
}

/**
 * Granular boolean feature check for NEW call sites (uses the full dot-
 * namespaced featureSlug registry, not the legacy has* whitelist).
 *
 * Returns false whenever the engine is OFF — existing callers must keep
 * using g2ml_canUseFeature() until an operator switches the engine on; this
 * function is for code written AFTER that migration.
 *
 * ⚠️ Do NOT use this to gate a new feature today (LP-01, #216). Because it
 * denies everybody while the engine is off — and skips the '[default]' org
 * and GlobalAdmin "never gated" rules — it would switch a new feature off
 * for every customer. Use entitlements.php's g2ml_featureAllowed() /
 * g2ml_featureLimit() instead: they read the same registry rows and give
 * the same answer with the engine off or on.
 *
 * @param  string $orgHandle
 * @param  string $featureSlug
 * @return bool
 */
function g2ml_pricingCanUse(string $orgHandle, string $featureSlug): bool
{
    if (g2ml_testCopyLimitsDiffer()) // A test copy with changed limits (D-086).
    {
        $read = function () use ($orgHandle, $featureSlug): bool // The same check.
        {
            return g2ml_pricingCanUse($orgHandle, $featureSlug); // Inside one view.
        };
        $own  = g2ml_testCopyInView('own', $read); // This copy's answer.
        $live = g2ml_testCopyInView('live', $read); // Live's answer.

        if ($own && !$live) // Only live refused.
        {
            g2ml_testCopyNoteLiveRefusal($featureSlug); // Say so.
        }

        return ($own && $live); // Both must allow.
    }

    // When the engine is off, say no, so the caller uses the older check.
    if (g2ml_pricingEngineEnabled() !== true)
    {
        return false;
    }

    // Work out the organisation's tier and features.
    $tier = g2ml_pricingResolveOrgTier($orgHandle);

    // When that could not be worked out, log it and say no.
    if (!is_array($tier) || !isset($tier['features']) || !is_array($tier['features']))
    {
        g2ml_serverLog('[Go2My.Link] WARNING: pricing — g2ml_pricingCanUse() could not resolve org "' . $orgHandle . '" — denying.');

        // Report no.
        return false;
    }

    // When the feature name is not known, log it and say no.
    if (!array_key_exists($featureSlug, $tier['features']))
    {
        g2ml_serverLog('[Go2My.Link] WARNING: pricing — g2ml_pricingCanUse() called with an unrecognised/inactive feature slug "' . $featureSlug . '" — denying.');

        // Report no.
        return false;
    }

    // The feature is allowed only when it resolved to on.
    if ($tier['features'][$featureSlug] === true)
    {
        return true;
    }

    return false;
}

/**
 * Granular limit/quota check for NEW call sites, same contract shape as
 * g2ml_checkLimit(): fail-OPEN (allowed, unlimited) on an unrecognised slug
 * or a system error, since a caller-supplied typo or an engine outage is an
 * entitlement-SYSTEM defect, not a genuine over-limit condition.
 *
 * @param  string $orgHandle
 * @param  string $featureSlug
 * @param  int    $currentCount  The caller's current usage count (negative
 *                                values are treated as 0).
 * @return array  ['allowed' => bool, 'limit' => int|null, 'remaining' => int|null]
 */
function g2ml_pricingGetLimit(string $orgHandle, string $featureSlug, int $currentCount): array
{
    if (g2ml_testCopyLimitsDiffer()) // A test copy with changed limits (D-086).
    {
        $read = function () use ($orgHandle, $featureSlug, $currentCount): array // The same check.
        {
            return g2ml_pricingGetLimit($orgHandle, $featureSlug, $currentCount); // Inside one view.
        };
        $own  = g2ml_testCopyInView('own', $read); // This copy's answer.
        $live = g2ml_testCopyInView('live', $read); // Live's answer.

        if ($live['limit'] !== null && g2ml_testCopyLowerLimit($own['limit'], $live['limit']) !== $own['limit']) // Live is tighter.
        {
            if ($own['allowed'] && !$live['allowed']) // Only live refused.
            {
                g2ml_testCopyNoteLiveRefusal($featureSlug); // Say so.
            }

            return $live; // The tighter answer.
        }

        return $own; // This copy's is as tight.
    }

    // The answer used whenever the check cannot be done: allowed, with no limit.
    $failOpen = [
        'allowed'   => true,
        'limit'     => null,
        'remaining' => null,
    ];

    // When the engine is off, allow the action.
    if (g2ml_pricingEngineEnabled() !== true)
    {
        return $failOpen;
    }

    // Work out the organisation's tier and features.
    $tier = g2ml_pricingResolveOrgTier($orgHandle);

    // When that could not be worked out, log it and allow the action.
    if (!is_array($tier) || !isset($tier['features']) || !is_array($tier['features']))
    {
        g2ml_serverLog('[Go2My.Link] WARNING: pricing — g2ml_pricingGetLimit() could not resolve org "' . $orgHandle . '" — failing OPEN (allowed, unlimited).');

        // Report the open answer.
        return $failOpen;
    }

    // When the feature name is not known, log it and allow the action.
    if (!array_key_exists($featureSlug, $tier['features']))
    {
        g2ml_serverLog('[Go2My.Link] WARNING: pricing — g2ml_pricingGetLimit() called with an unrecognised/inactive feature slug "' . $featureSlug . '" — failing OPEN (allowed, unlimited).');

        // Report the open answer.
        return $failOpen;
    }

    // The feature's resolved value is its limit.
    $limitValue = $tier['features'][$featureSlug];

    // A limit with no value means no limit, so allow the action.
    if ($limitValue === null)
    {
        return $failOpen;
    }

    // The limit as a whole number.
    $limitValueInt = (int) $limitValue;

    // A negative count is treated as 0.
    if ($currentCount < 0)
    {
        $currentCountSafe = 0;
    }
    else
    {
        $currentCountSafe = $currentCount;
    }

    // The action is allowed while the count is below the limit.
    if ($currentCountSafe < $limitValueInt)
    {
        $allowed = true;
    }
    else
    {
        $allowed = false;
    }

    // How many are left, never below 0.
    $remaining = $limitValueInt - $currentCountSafe;

    // Never report a negative number left.
    if ($remaining < 0)
    {
        $remaining = 0;
    }

    return [
        'allowed'   => $allowed,
        'limit'     => $limitValueInt,
        'remaining' => $remaining,
    ];
}

/**
 * Probabilistic prune of old tblUsageEvents rows (1-in-100 request sweep),
 * mirroring tblAPIRequestLog's retention pattern (api_ratelimit.php) — no
 * cron dependency on Dreamhost shared hosting.
 *
 * @return void
 */
function _g2ml_pricingPruneUsageEvents(): void
{
    $retentionDays = (int) _g2ml_pricingReadSetting('billing.usage_event_retention_days', 90);

    // A retention of 0 days or less means keep every event, so delete nothing.
    if ($retentionDays <= 0)
    {
        return;
    }

    // Delete the events older than the retention period.
    dbDelete(
        'DELETE FROM tblUsageEvents WHERE createdAt < DATE_SUB(NOW(), INTERVAL ? DAY)',
        'i',
        [$retentionDays]
    );
}

/**
 * Record metered usage for a meterable feature. A NO-OP (returns true
 * without touching the database) unless 'billing.usage_metering_enabled' is
 * on — so this is safe to sprinkle into call sites ahead of the engine (or
 * even ahead of PAYG) going live.
 *
 * FIXED (LP-01, #216): both switches read here —
 * 'billing.usage_metering_enabled' and 'billing.usage_event_log_enabled' —
 * used to be compared with `=== '1'`. Both are declared 'boolean' in seed
 * 019, so getSetting() returns a real PHP true for them and the comparison
 * could never succeed: metering could not be switched on. They now go
 * through _g2ml_pricingSettingIsOn(). Both are still seeded '0' (off).
 *
 * Metering failures are LOGGED and return false but NEVER throw — the
 * caller must never let a metering failure block the underlying action
 * (creating a link, serving a redirect, etc.).
 *
 * @param  string      $orgHandle
 * @param  string      $featureSlug   Must be an ACTIVE, isMeterable=1 feature.
 * @param  int         $quantity      Units consumed by this event (default 1).
 * @param  string|null $eventRef      Optional idempotency reference for the
 *                                     optional fine-grained event ledger.
 * @return bool
 */
function g2ml_pricingMeterUsage(string $orgHandle, string $featureSlug, int $quantity = 1, ?string $eventRef = null): bool
{
    try
    {
        $meteringEnabled = _g2ml_pricingSettingIsOn(_g2ml_pricingReadSetting('billing.usage_metering_enabled', '0'));

        // When metering is off, record nothing and report success.
        if ($meteringEnabled !== true)
        {
            return true;
        }

        // Read the list of features.
        $features = _g2ml_pricingFetchFeatures();

        // When the list could not be read, log it and report failure.
        if ($features === false)
        {
            g2ml_serverLog('[Go2My.Link] ERROR: pricing — feature registry lookup failed metering "' . $featureSlug . '" for org "' . $orgHandle . '" — usage not recorded.');

            // Report failure to the caller.
            return false;
        }

        // Find the feature being metered. Start with nothing found.
        $featureUID  = null;
        $isMeterable = false;
        $quotaPeriod = null;

        foreach ($features as $featureRow)
        {
            if ((string) $featureRow['featureSlug'] === $featureSlug)
            {
                $featureUID  = (int) $featureRow['featureUID'];
                if (isset($featureRow['isMeterable'])) // The meterable flag is stored.
                {
                    $meterableRaw = $featureRow['isMeterable']; // Use it.
                }
                else // Nothing is stored.
                {
                    $meterableRaw = 0; // Treat it as off.
                }
                $isMeterable = ((int) $meterableRaw === 1); // On only when the stored number is 1.
                if (isset($featureRow['quotaPeriod'])) // A quota period is stored.
                {
                    $quotaPeriod = $featureRow['quotaPeriod']; // Use it.
                }
                else // Nothing is stored.
                {
                    $quotaPeriod = null; // Treat it as no value.
                }
                break;
            }
        }

        // Refuse to record usage for a feature that is unknown or not meterable.
        if ($featureUID === null || $isMeterable !== true)
        {
            g2ml_serverLog('[Go2My.Link] WARNING: pricing — g2ml_pricingMeterUsage() called for an unknown/non-meterable feature slug "' . $featureSlug . '" — usage not recorded.');

            // Report failure to the caller.
            return false;
        }

        if ($quotaPeriod === 'day')
        {
            $periodType  = 'day';
            $periodStart = date('Y-m-d');
        }
        elseif ($quotaPeriod === 'billing_period')
        {
            // Aligning to a subscription's own anniversary is left for the
            // billing-integration phase; a calendar-month bucket is a safe,
            // conservative stand-in until then.
            $periodType  = 'billing_period';
            $periodStart = date('Y-m-01');
        }
        else
        {
            $periodType  = 'month';
            $periodStart = date('Y-m-01');
        }

        // Add to the usage counter for this period, creating it when it is the first use.
        $counterUpserted = dbInsert(
            'INSERT INTO tblUsageCounters (orgHandle, featureUID, periodType, periodStart, usedCount, lastEventAt) '
            . 'VALUES (?, ?, ?, ?, ?, NOW()) '
            . 'ON DUPLICATE KEY UPDATE usedCount = usedCount + VALUES(usedCount), lastEventAt = VALUES(lastEventAt)',
            'sissi',
            [$orgHandle, $featureUID, $periodType, $periodStart, $quantity]
        );

        // When the counter could not be updated, log it and report failure.
        if ($counterUpserted === false)
        {
            g2ml_serverLog('[Go2My.Link] ERROR: pricing — usage counter UPSERT failed for org "' . $orgHandle . '", feature "' . $featureSlug . '" — usage not recorded (the underlying action was NOT blocked by this).');

            // Report failure to the caller.
            return false;
        }

        // Check whether single usage events are to be kept as well.
        $eventLogEnabled = _g2ml_pricingSettingIsOn(_g2ml_pricingReadSetting('billing.usage_event_log_enabled', '0'));

        // When single events are kept, save this one.
        if ($eventLogEnabled === true)
        {
            $eventInserted = dbInsert(
                'INSERT INTO tblUsageEvents (orgHandle, featureUID, quantity, eventRef) VALUES (?, ?, ?, ?)',
                'siis',
                [$orgHandle, $featureUID, $quantity, $eventRef]
            );

            // A failed event save is only logged, because the counter was already updated.
            if ($eventInserted === false)
            {
                g2ml_serverLog('[Go2My.Link] WARNING: pricing — usage EVENT log insert failed for org "' . $orgHandle . '", feature "' . $featureSlug . '" — the counter update above still succeeded.');
            }

            // Only the live copy prunes: test copies share its database (#158).
            if (g2ml_cleanupAllowed() && mt_rand(1, 100) === 1)
            {
                _g2ml_pricingPruneUsageEvents();
            }
        }

        // Report that the usage was recorded. Any unexpected error is logged and reported as a failure.
        return true;
    }
    catch (Throwable $unexpectedError)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: pricing — unexpected exception metering "' . $featureSlug . '" for org "' . $orgHandle . '": ' . $unexpectedError->getMessage() . ' — usage not recorded (never blocks the action).');

        // Report failure to the caller.
        return false;
    }
}

/**
 * Clear this file's request-scoped caches (currently just the engine-enabled
 * flag). Mirrors entitlements.php's g2ml_clearOrgTierCache() shape (an
 * optional orgHandle, ignored here since the engine-enabled flag is global —
 * kept for signature symmetry and future per-org caching). Also invalidates
 * entitlements.php's own tier cache (function_exists-guarded) so a caller
 * that changes pricing-engine data mid-request cannot see a stale legacy-path
 * tier either.
 *
 * @param  string|null $orgHandle  Present for signature symmetry with
 *                                  g2ml_clearOrgTierCache(); unused because
 *                                  the only cache here (the engine flag) is
 *                                  global, not per-org.
 * @return void
 */
function g2ml_clearPricingCache(?string $orgHandle = null): void
{
    unset($GLOBALS['g2ml_pricing_engine_enabled_cache']);

    // Also clear the entitlements cache when that file is loaded.
    if (function_exists('g2ml_clearOrgTierCache'))
    {
        g2ml_clearOrgTierCache($orgHandle);
    }
}
