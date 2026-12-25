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
 * 💎 Go2My.Link — Feature Entitlement / Premium-Tier Gating Layer (#146)
 * ============================================================================
 *
 * Turns the already-modelled subscription tiers (tblSubscriptionTiers,
 * tblOrganisations.tierID) into an enforceable, provider-agnostic entitlement
 * layer. Ships BEFORE billing (owner decision: gate first, bill later —
 * GlobalAdmin assigns tiers manually today via updateOrganisation()).
 *
 * Functions:
 *   - g2ml_getOrgTier()        — resolve an org's effective tier (request-cached)
 *   - g2ml_canUseFeature()     — check a has* feature flag (legacy features)
 *   - g2ml_checkLimit()        — check a max* numeric limit against a current
 *                                count (legacy features)
 *   - g2ml_featureAllowed()    — check a yes/no feature by its registry name
 *                                (NEW features, LP-01 #216 — see below)
 *   - g2ml_featureLimit()      — check a numeric limit by its registry name
 *                                (NEW features, LP-01 #216 — see below)
 *   - g2ml_featureLimitOrFallback() — as g2ml_featureLimit(), but gives a
 *                                chosen number when it cannot be read (#259)
 *   - g2ml_clearOrgTierCache() — invalidate the request caches (called by
 *                                updateOrganisation() when tierID changes)
 *
 * 🛡️ Non-negotiable robustness (per #146): FAIL OPEN on any entitlement-SYSTEM
 * error (a DB/query failure resolving a tier must NEVER block create/redirect/
 * login) — every DB read here is wrapped so a failure resolves to the
 * "unlimited" sentinel tier rather than throwing or returning a blocking
 * result. Fail CLOSED only when a limit is genuinely, provably exceeded.
 *
 * GlobalAdmin (any org) and the platform `[default]` org are ALWAYS resolved
 * to the unlimited sentinel — they are never gated, regardless of any tier
 * row that may exist.
 *
 * ONE EXCEPTION, MADE OUTSIDE THIS FILE (#327): the number of switched-on
 * links IS limited for people in no organisation. The caller
 * (web/Go2My.Link/_functions/link_limit.php) asks for the tier of the empty
 * handle '' — no organisation — which resolves to the Free fallback plan, and
 * counts that person's own links. The functions here still answer "unlimited"
 * for '[default]'.
 *
 * 🧩 TWO KINDS OF FEATURE, TWO PAIRS OF FUNCTIONS (LP-01, #216)
 *
 *   LEGACY features are the fixed has* and max* columns on tblSubscriptionTiers.
 *   g2ml_canUseFeature() and g2ml_checkLimit() read them and accept ONLY those
 *   column names. Nothing about them changed in LP-01.
 *
 *   NEW features (everything the LinksPage programme adds — hiding the
 *   branding line, SEO controls, scheduled links, statistics history and so
 *   on) have no column. Each one is a row in the feature registry
 *   (tblFeatures) with one row per plan in tblTierFeatures, and is checked
 *   with g2ml_featureAllowed() or g2ml_featureLimit() using its registry name
 *   (for example 'linkspage.hide_branding'). The owner moves a feature to a
 *   different plan by changing one tblTierFeatures row — no code change, no
 *   schema change, no deploy. The rows are seeded by
 *   web/_sql/seeds/023_linkspage_feature_registry.sql (fresh installs) and
 *   web/_sql/migrations/021_linkspage_feature_registry.sql (live databases).
 *
 *   The new pair gives the SAME answer whether the pricing engine's master
 *   switch (billing.pricing_engine_enabled) is off or on. With the switch on,
 *   g2ml_getOrgTier() already carries the engine's resolved 'features' list;
 *   with it off, they ask web/_functions/pricing.php's
 *   g2ml_pricingResolveOrgTier() directly, which reads the same rows with the
 *   same merge rules and deliberately ignores the switch.
 *
 *   The new pair is DELIBERATELY STRICTER than the legacy pair when something
 *   goes wrong:
 *     - g2ml_featureAllowed() FAILS CLOSED: a system error, or a feature name
 *       that is not in the registry (or is switched off there), answers "no"
 *       and writes one error_log line naming the feature and the org. Every
 *       feature behind it is an optional extra on a page that still works
 *       without it, so "no" can only ever hide a paid extra — it can never
 *       block creating a link, a redirect or a login. The opposite choice
 *       (fail open, like g2ml_canUseFeature()) would hand every paid extra to
 *       every free account whenever the database hiccuped.
 *     - g2ml_featureLimit() FAILS OPEN (allowed, unlimited), exactly like
 *       g2ml_checkLimit(), because a limit only ever blocks a create-type
 *       action and the house rule is that an entitlement-system fault never
 *       blocks a legitimate action.
 *   Neither function can tell you WHERE the answer came from; call
 *   g2ml_getOrgTier() when you need that.
 *
 * Dependencies: db_query.php (dbSelectOne), auth.php (getCurrentUser(),
 *               hasMinimumRole()) — both loaded earlier in page_init.php's
 *               Layer 3. Safe to require standalone (as tests do) since this
 *               file only DEFINES functions/constants; it never calls them at
 *               include time.
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @version    1.0.0
 * @since      v1.5.0 — Phase 11 (#146)
 *
 * 📖 References:
 *     - tblSubscriptionTiers schema: web/_sql/schema/011_core_subscription_tiers.sql
 *     - tblOrganisations schema:     web/_sql/schema/012_core_organisations.sql (tierID column)
 *     - Seed tiers (GBP):            web/_sql/seeds/001_subscription_tiers.sql
 *     - Feature registry tables:     web/_sql/schema/036_pricing_engine.sql
 *     - LinksPage registry rows:     web/_sql/seeds/023_linkspage_feature_registry.sql
 *     - Registry resolver:           web/_functions/pricing.php (g2ml_pricingResolveOrgTier())
 *     - GitHub issues:               #146 (legacy gating), #216 (LP-01 registry gate)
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

require_once __DIR__ . DIRECTORY_SEPARATOR . 'test_copy.php'; // A test copy's own values (#158).

// ============================================================================
// 📋 Whitelists — the ONLY column names g2ml_canUseFeature()/g2ml_checkLimit()
// will ever interpolate into a lookup. Any other value is rejected.
// ============================================================================
if (!defined('G2ML_ENTITLEMENT_FEATURE_FLAGS'))
{
    define('G2ML_ENTITLEMENT_FEATURE_FLAGS', [
        'hasAdvancedRedirects',
        'hasAnalytics',
        'hasQRCodes',
        'hasAPIAccess',
        'hasPrioritySupport',
        'hasCustomHTML',
    ]);
}

// Define the list of numeric limit columns once, for callers that check them.
if (!defined('G2ML_ENTITLEMENT_LIMIT_FIELDS'))
{
    define('G2ML_ENTITLEMENT_LIMIT_FIELDS', [
        'maxLinks',
        'maxCustomDomains',
        'maxAPIRequestsPerDay',
        'maxLinksPages',
    ]);
}

// ============================================================================
// 🗄️ Test-only lookup overrides (mirrors org.php's
// $GLOBALS['g2ml_dns_txt_lookup_override'] idiom) — let tests simulate an org
// row / fallback-tier row (including a system FAILURE, `false`) without a live
// database. Unset in normal runtime, where the real dbSelectOne() call runs.
// ============================================================================

/**
 * Fetch the raw org→tier JOIN row used to resolve an org's entitlements.
 *
 * Test-only override: set $GLOBALS['g2ml_entitlements_tier_lookup_override']
 * to a callable of shape `(string $orgHandle): array|null|false` to simulate
 * a lookup result — including a system failure (`false`) — deterministically.
 *
 * @param  string $orgHandle
 * @return array|null|false  The joined row, null when not found, false on a
 *                            DB/query system error.
 */
function _g2ml_fetchOrgTierRow(string $orgHandle): array|null|false
{
    if (isset($GLOBALS['g2ml_entitlements_tier_lookup_override'])
        && is_callable($GLOBALS['g2ml_entitlements_tier_lookup_override']))
    {
        $override = $GLOBALS['g2ml_entitlements_tier_lookup_override'];

        // Run the test's stand-in for the lookup and return what it gives.
        return $override($orgHandle);
    }

    // Read the tier the organisation is on, with all its limits and flags.
    $row = dbSelectOne(
        "SELECT t.tierID, t.tierName, t.maxLinks, t.maxCustomDomains,
                t.maxAPIRequestsPerDay, t.maxLinksPages, t.hasAdvancedRedirects,
                t.hasAnalytics, t.hasQRCodes, t.hasAPIAccess, t.hasPrioritySupport,
                t.hasCustomHTML, t.isActive
         FROM tblOrganisations o
         INNER JOIN tblSubscriptionTiers t ON o.tierID = t.tierID
         WHERE o.orgHandle = ?
         LIMIT 1",
        's',
        [$orgHandle]
    );

    if (is_array($row)) // A plan was found.
    {
        $row = g2ml_testCopyOverlayRow('plan', (string) $row['tierID'], $row); // A test copy's own plan values (#158).
    }

    return $row; // The row, null or false.
}

/**
 * Fetch the lowest-sortOrder ACTIVE tier row (the "Free" fallback tier).
 *
 * Test-only override: set $GLOBALS['g2ml_entitlements_fallback_lookup_override']
 * to a callable of shape `(): array|null|false` to simulate a result —
 * including a system failure (`false`) — deterministically.
 *
 * @return array|null|false  The fallback tier row, null when no tier is
 *                            active at all (misconfigured install), false on
 *                            a DB/query system error.
 */
function _g2ml_fetchFallbackTierRow(): array|null|false
{
    if (isset($GLOBALS['g2ml_entitlements_fallback_lookup_override'])
        && is_callable($GLOBALS['g2ml_entitlements_fallback_lookup_override']))
    {
        $override = $GLOBALS['g2ml_entitlements_fallback_lookup_override'];

        // Run the test's stand-in for the fallback lookup and return what it gives.
        return $override();
    }

    if (g2ml_testCopyHasDifferences('plan')) // Only a test copy that changed a plan.
    {
        $rows = dbSelect( // Every plan: this copy may have changed which are switched on, or their order.
            'SELECT `tierUID`, `sortOrder`, `tierID`, `tierName`, `maxLinks`, `maxCustomDomains`, `maxAPIRequestsPerDay`, '
            . '`maxLinksPages`, `hasAdvancedRedirects`, `hasAnalytics`, `hasQRCodes`, `hasAPIAccess`, '
            . '`hasPrioritySupport`, `hasCustomHTML`, `isActive` FROM `tblSubscriptionTiers`'
        );

        if ($rows === false) // The query failed.
        {
            return false; // A system error, as below.
        }

        $rows = g2ml_testCopyActiveInOrder(g2ml_testCopyOverlayRows('plan', $rows, 'tierID'), 'tierUID'); // Overlay, filter, sort.

        if (count($rows) === 0) // No plan is switched on.
        {
            return null; // As below.
        }

        unset($rows[0]['tierUID'], $rows[0]['sortOrder']); // Only the columns the live query returns.

        return $rows[0]; // The first in order.
    }

    return dbSelectOne(
        "SELECT tierID, tierName, maxLinks, maxCustomDomains, maxAPIRequestsPerDay,
                maxLinksPages, hasAdvancedRedirects, hasAnalytics, hasQRCodes,
                hasAPIAccess, hasPrioritySupport, hasCustomHTML, isActive
         FROM tblSubscriptionTiers
         WHERE isActive = 1
         ORDER BY sortOrder ASC
         LIMIT 1",
        '',
        []
    );
}

// ============================================================================
// 🔧 Internal helpers — context detection, normalisation, sentinels
// ============================================================================

/**
 * Is the CURRENT acting context a GlobalAdmin?
 *
 * Defensive: works even if auth.php has not been loaded (returns false rather
 * than a fatal error) so this file never hard-depends on load order.
 *
 * @return bool
 */
function _g2ml_entitlementsIsGlobalAdminContext(): bool
{
    if (!function_exists('getCurrentUser') || !function_exists('hasMinimumRole'))
    {
        return false;
    }

    // Find who is signed in.
    $currentUser = getCurrentUser();

    // Nobody signed in is not a GlobalAdmin.
    if ($currentUser === null)
    {
        return false;
    }

    return hasMinimumRole($currentUser['role'], 'GlobalAdmin');
}

/**
 * Coerce a nullable numeric DB value to a nullable int (NULL = unlimited).
 *
 * @param  mixed $value
 * @return int|null
 */
function _g2ml_entitlementsNormaliseNullableInt(mixed $value): ?int
{
    if ($value === null)
    {
        return null;
    }

    return (int) $value;
}

/**
 * Coerce a TINYINT(1) DB value to a strict bool.
 *
 * @param  mixed $value
 * @return bool
 */
function _g2ml_entitlementsNormaliseBool(mixed $value): bool
{
    if ((int) $value === 1)
    {
        return true;
    }

    return false;
}

/**
 * Build the normalised tier array from a real tblSubscriptionTiers-shaped row.
 *
 * @param  array  $row     Row with tierID/tierName/max-limit/has-flag columns.
 * @param  string $source  Debug/log tag for how this tier was resolved.
 * @return array
 */
function _g2ml_entitlementsNormaliseTierRow(array $row, string $source): array
{
    // Read each column once, using a safe default when the row lacks it.
    if (isset($row['tierID'])) // The row holds a value for tierID.
    {
        $rowTierID = $row['tierID']; // Use it.
    }
    else // The row holds none.
    {
        $rowTierID = ''; // Use empty text.
    }
    if (isset($row['tierName'])) // The row holds a value for tierName.
    {
        $rowTierName = $row['tierName']; // Use it.
    }
    else // The row holds none.
    {
        $rowTierName = ''; // Use empty text.
    }
    if (isset($row['maxLinks'])) // The row holds a value for maxLinks.
    {
        $rowMaxLinks = $row['maxLinks']; // Use it.
    }
    else // The row holds none.
    {
        $rowMaxLinks = null; // Use no limit.
    }
    if (isset($row['maxCustomDomains'])) // The row holds a value for maxCustomDomains.
    {
        $rowMaxCustomDomains = $row['maxCustomDomains']; // Use it.
    }
    else // The row holds none.
    {
        $rowMaxCustomDomains = null; // Use no limit.
    }
    if (isset($row['maxAPIRequestsPerDay'])) // The row holds a value for maxAPIRequestsPerDay.
    {
        $rowMaxAPIRequestsPerDay = $row['maxAPIRequestsPerDay']; // Use it.
    }
    else // The row holds none.
    {
        $rowMaxAPIRequestsPerDay = null; // Use no limit.
    }
    if (isset($row['maxLinksPages'])) // The row holds a value for maxLinksPages.
    {
        $rowMaxLinksPages = $row['maxLinksPages']; // Use it.
    }
    else // The row holds none.
    {
        $rowMaxLinksPages = null; // Use no limit.
    }
    if (isset($row['hasAdvancedRedirects'])) // The row holds a value for hasAdvancedRedirects.
    {
        $rowHasAdvancedRedirects = $row['hasAdvancedRedirects']; // Use it.
    }
    else // The row holds none.
    {
        $rowHasAdvancedRedirects = 0; // Use off.
    }
    if (isset($row['hasAnalytics'])) // The row holds a value for hasAnalytics.
    {
        $rowHasAnalytics = $row['hasAnalytics']; // Use it.
    }
    else // The row holds none.
    {
        $rowHasAnalytics = 0; // Use off.
    }
    if (isset($row['hasQRCodes'])) // The row holds a value for hasQRCodes.
    {
        $rowHasQRCodes = $row['hasQRCodes']; // Use it.
    }
    else // The row holds none.
    {
        $rowHasQRCodes = 0; // Use off.
    }
    if (isset($row['hasAPIAccess'])) // The row holds a value for hasAPIAccess.
    {
        $rowHasAPIAccess = $row['hasAPIAccess']; // Use it.
    }
    else // The row holds none.
    {
        $rowHasAPIAccess = 0; // Use off.
    }
    if (isset($row['hasPrioritySupport'])) // The row holds a value for hasPrioritySupport.
    {
        $rowHasPrioritySupport = $row['hasPrioritySupport']; // Use it.
    }
    else // The row holds none.
    {
        $rowHasPrioritySupport = 0; // Use off.
    }
    if (isset($row['hasCustomHTML'])) // The row holds a value for hasCustomHTML.
    {
        $rowHasCustomHTML = $row['hasCustomHTML']; // Use it.
    }
    else // The row holds none.
    {
        $rowHasCustomHTML = 0; // Use off.
    }

    // The normalised tier, with whole numbers, true or false flags, and the source tag.
    return [
        'tierID'               => (string) $rowTierID,
        'tierName'             => (string) $rowTierName,
        'maxLinks'             => _g2ml_entitlementsNormaliseNullableInt($rowMaxLinks),
        'maxCustomDomains'     => _g2ml_entitlementsNormaliseNullableInt($rowMaxCustomDomains),
        'maxAPIRequestsPerDay' => _g2ml_entitlementsNormaliseNullableInt($rowMaxAPIRequestsPerDay),
        'maxLinksPages'        => _g2ml_entitlementsNormaliseNullableInt($rowMaxLinksPages),
        'hasAdvancedRedirects' => _g2ml_entitlementsNormaliseBool($rowHasAdvancedRedirects),
        'hasAnalytics'         => _g2ml_entitlementsNormaliseBool($rowHasAnalytics),
        'hasQRCodes'           => _g2ml_entitlementsNormaliseBool($rowHasQRCodes),
        'hasAPIAccess'         => _g2ml_entitlementsNormaliseBool($rowHasAPIAccess),
        'hasPrioritySupport'   => _g2ml_entitlementsNormaliseBool($rowHasPrioritySupport),
        'hasCustomHTML'        => _g2ml_entitlementsNormaliseBool($rowHasCustomHTML),
        'unlimited'            => false,
        'source'               => $source,
    ];
}

/**
 * Build the "unlimited" sentinel tier — every limit NULL, every flag true.
 *
 * Returned for: the platform `[default]` org, a GlobalAdmin acting context,
 * and EVERY entitlement-system failure path (fail OPEN).
 *
 * @param  string $source  Debug/log tag for why this sentinel was returned.
 * @return array
 */
function _g2ml_entitlementsUnlimitedTier(string $source): array
{
    return [
        'tierID'               => 'unlimited',
        'tierName'             => 'Unlimited',
        'maxLinks'             => null,
        'maxCustomDomains'     => null,
        'maxAPIRequestsPerDay' => null,
        'maxLinksPages'        => null,
        'hasAdvancedRedirects' => true,
        'hasAnalytics'         => true,
        'hasQRCodes'           => true,
        'hasAPIAccess'         => true,
        'hasPrioritySupport'   => true,
        'hasCustomHTML'        => true,
        'unlimited'            => true,
        'source'               => $source,
    ];
}

/**
 * Resolve an org's tier WITHOUT the request cache (the cache wrapper is
 * g2ml_getOrgTier() below). Every branch that can fail is guarded so a
 * DB/query error or any unexpected exception resolves to the unlimited
 * sentinel (fail OPEN) rather than propagating.
 *
 * @param  string $orgHandle
 * @return array  Normalised tier array — see _g2ml_entitlementsNormaliseTierRow().
 */
function _g2ml_resolveOrgTier(string $orgHandle): array
{
    try
    {
        // The platform's own catch-all org is never gated.
        if ($orgHandle === '[default]')
        {
            return _g2ml_entitlementsUnlimitedTier('default_org');
        }

        // A GlobalAdmin acting context is never gated, regardless of which
        // org they are operating on behalf of.
        if (_g2ml_entitlementsIsGlobalAdminContext() === true)
        {
            return _g2ml_entitlementsUnlimitedTier('globaladmin');
        }

        // -------------------------------------------------------------------
        // 💷 OPTIONAL pricing-engine hook: when web/_functions/pricing.php is
        // loaded AND the operator has switched 'billing.pricing_engine_enabled'
        // ON, resolve entitlements from the flexible model instead. Any failure
        // (false/non-array) falls through to the legacy resolution below —
        // fail OPEN to OLD behaviour, never to a block. With the setting at
        // its seeded '0' this block is inert and the function behaves exactly
        // as before (see web/_sql/seeds/019_pricing_settings.sql).
        // -------------------------------------------------------------------
        if (function_exists('g2ml_pricingEngineEnabled')
            && function_exists('g2ml_pricingResolveOrgTier'))
        {
            if (g2ml_pricingEngineEnabled() === true)
            {
                $engineTier = g2ml_pricingResolveOrgTier($orgHandle);

                // Use the pricing engine's answer when it gave a usable one.
                if (is_array($engineTier))
                {
                    return $engineTier;
                }
            }
        }

        // Read the organisation's own tier from the database.
        $row = _g2ml_fetchOrgTierRow($orgHandle);

        if ($row === false)
        {
            // A DB/query SYSTEM error must never block a legitimate action.
            g2ml_serverLog(
                '[Go2My.Link] ERROR: entitlements — org tier lookup failed for org "'
                . $orgHandle . '" — failing OPEN (unlimited) so create/redirect/login are never blocked by this system.'
            );

            // Report an unlimited tier so a database fault never blocks the action.
            return _g2ml_entitlementsUnlimitedTier('fail_open_lookup_error');
        }

        if (isset($row['isActive'])) // The row says whether the tier is active.
        {
            $tierActiveRaw = $row['isActive']; // Use it.
        }
        else // No row, or no flag stored.
        {
            $tierActiveRaw = 0; // Treat it as not active.
        }
        if ($row !== null && (int) $tierActiveRaw === 1)
        {
            return _g2ml_entitlementsNormaliseTierRow($row, 'tier');
        }

        // No org row / no resolvable tier / an INACTIVE tier — fall back to
        // the lowest-sortOrder ACTIVE tier (the "Free" tier per seed 001).
        $fallbackRow = _g2ml_fetchFallbackTierRow();

        // When the fallback tier could not be read, log it and let the action through.
        if ($fallbackRow === false)
        {
            g2ml_serverLog(
                '[Go2My.Link] ERROR: entitlements — fallback Free-tier lookup failed (resolving org "'
                . $orgHandle . '") — failing OPEN (unlimited).'
            );

            // Report an unlimited tier so a database fault never blocks the action.
            return _g2ml_entitlementsUnlimitedTier('fail_open_fallback_lookup_error');
        }

        if ($fallbackRow === null)
        {
            // No active tier exists at all — a misconfigured install, not a
            // legitimate "over limit" state. Fail OPEN.
            g2ml_serverLog(
                '[Go2My.Link] ERROR: entitlements — no active subscription tier exists (misconfigured tblSubscriptionTiers) '
                . 'resolving org "' . $orgHandle . '" — failing OPEN (unlimited).'
            );

            // Report an unlimited tier, since no tier exists to apply.
            return _g2ml_entitlementsUnlimitedTier('fail_open_no_active_tier');
        }

        return _g2ml_entitlementsNormaliseTierRow($fallbackRow, 'fallback_free');
    }
    catch (Throwable $unexpectedError)
    {
        // Belt-and-braces: an entitlement bug must NEVER be able to break
        // create/redirect/login. Any unforeseen exception also fails OPEN.
        g2ml_serverLog(
            '[Go2My.Link] ERROR: entitlements — unexpected exception resolving tier for org "'
            . $orgHandle . '": ' . $unexpectedError->getMessage() . ' — failing OPEN (unlimited).'
        );

        // Report an unlimited tier so an unexpected error never blocks the action.
        return _g2ml_entitlementsUnlimitedTier('fail_open_exception');
    }
}

// ============================================================================
// 🌐 Public API
// ============================================================================

/**
 * Resolve an organisation's effective entitlement tier — request-cached.
 *
 * Resolution order:
 *   1. The platform `[default]` org             → unlimited sentinel.
 *   2. A GlobalAdmin acting context              → unlimited sentinel.
 *   3. The org's own ACTIVE tier (JOIN)           → that tier, normalised.
 *   4. No org/tier row, or an INACTIVE tier       → lowest-sortOrder ACTIVE
 *                                                    tier (Free), normalised.
 *   5. ANY entitlement-system failure at any step → unlimited sentinel
 *                                                    (fail OPEN), logged.
 *
 * @param  string $orgHandle
 * @return array  Normalised tier: tierID, tierName, maxLinks, maxCustomDomains,
 *                maxAPIRequestsPerDay, maxLinksPages (int|null, NULL=unlimited),
 *                hasAdvancedRedirects, hasAnalytics, hasQRCodes, hasAPIAccess,
 *                hasPrioritySupport (bool), unlimited (bool), source (string).
 *
 * Usage example:
 *   $tier = g2ml_getOrgTier('acme-corp');
 *   if ($tier['maxLinks'] === null) { // unlimited }
 */
function g2ml_getOrgTier(string $orgHandle): array
{
    if (!isset($GLOBALS['g2ml_entitlements_org_tier_cache'])
        || !is_array($GLOBALS['g2ml_entitlements_org_tier_cache']))
    {
        $GLOBALS['g2ml_entitlements_org_tier_cache'] = [];
    }

    // Answer from the cache when this organisation was already worked out in this request.
    if (array_key_exists($orgHandle, $GLOBALS['g2ml_entitlements_org_tier_cache']))
    {
        return $GLOBALS['g2ml_entitlements_org_tier_cache'][$orgHandle];
    }

    $countsReads = function_exists('dbFailedReadCount'); // Not there in tests with no database layer.
    $failedReads = 0; // Reads that had failed before this question.

    if ($countsReads) // The database layer is loaded.
    {
        $failedReads = dbFailedReadCount(); // Before asking.
    }

    if (g2ml_testCopyLimitsDiffer()) // A test copy with changed limits (D-086).
    {
        $read = function () use ($orgHandle): array // The ordinary resolution.
        {
            return _g2ml_resolveOrgTier($orgHandle); // Inside one view.
        };

        $tier = g2ml_testCopyStricterTier(g2ml_testCopyInView('own', $read), g2ml_testCopyInView('live', $read)); // Both must allow.
    }
    else // Live, unmarked, or nothing changed.
    {
        $tier = _g2ml_resolveOrgTier($orgHandle); // Once.
    }

    // A read failed on the way, so this answer is a guess: give it, but do not
    // keep it, so that the next question asks the database again (#434).
    if ($countsReads && dbFailedReadCount() !== $failedReads)
    {
        return $tier;
    }

    // Keep the answer for the rest of this request.
    $GLOBALS['g2ml_entitlements_org_tier_cache'][$orgHandle] = $tier;

    return $tier;
}

/**
 * Clear the request-scoped org→tier cache AND the registry feature-values
 * cache that g2ml_featureAllowed() / g2ml_featureLimit() use.
 *
 * Called by updateOrganisation() (org.php) whenever an org's tierID changes,
 * so a GlobalAdmin who reassigns a tier and then immediately acts on that org
 * within the SAME request sees the new tier rather than a stale cached one.
 * Also used by tests to reset state between cases.
 *
 * WHY BOTH CACHES (LP-01, #216): the feature-values cache is worked out FROM
 * the tier, so clearing only the tier cache would leave g2ml_featureAllowed()
 * answering from the org's OLD plan for the rest of the request. Every
 * existing caller (org.php, g2ml_clearPricingCache(), and every test file)
 * already calls this function to reset, so clearing both here means none of
 * them needs to learn about the second cache.
 *
 * @param  string|null $orgHandle  A single org to evict, or null to clear everything.
 * @return void
 */
function g2ml_clearOrgTierCache(?string $orgHandle = null): void
{
    if ($orgHandle === null)
    {
        $GLOBALS['g2ml_entitlements_org_tier_cache'] = [];
        $GLOBALS['g2ml_feature_values_cache']        = [];

        // Stop here, because everything was cleared.
        return;
    }

    // Drop just this organisation's saved answer.
    if (isset($GLOBALS['g2ml_entitlements_org_tier_cache'][$orgHandle]))
    {
        unset($GLOBALS['g2ml_entitlements_org_tier_cache'][$orgHandle]);
    }

    // array_key_exists() rather than isset(): a cached system-error result is
    // stored as `false`, and although isset() is true for false, being
    // explicit here avoids anyone later "simplifying" it into a check that
    // skips falsy entries.
    if (isset($GLOBALS['g2ml_feature_values_cache'])
        && is_array($GLOBALS['g2ml_feature_values_cache'])
        && array_key_exists($orgHandle, $GLOBALS['g2ml_feature_values_cache']))
    {
        unset($GLOBALS['g2ml_feature_values_cache'][$orgHandle]);
    }
}

/**
 * Check whether an org's tier includes a given `has*` feature flag.
 *
 * $flag is whitelisted to exactly the 6 tblSubscriptionTiers `has*` columns
 * (G2ML_ENTITLEMENT_FEATURE_FLAGS); any other value is rejected (denied)
 * rather than reaching a lookup. (This comment used to say 5; hasCustomHTML
 * was added for #49 and the count was never updated.) A NEW feature that has
 * no has* column is checked with g2ml_featureAllowed() below, never by
 * adding a column here. NOT currently used to hard-403 any existing
 * access flow (rollout decision, #146) — see the "hard gate would go here"
 * comments at web/_functions/analytics.php (analytics), the CueRCode QR
 * create path (web/Go2My.Link/_functions/shorturl_create.php), and the
 * advanced-redirects roadmap (#Phase 9) — this is exposed today for UI/API
 * callers to build upgrade CTAs and usage meters against.
 *
 * @param  string $orgHandle
 * @param  string $flag  One of G2ML_ENTITLEMENT_FEATURE_FLAGS.
 * @return bool
 *
 * Usage example:
 *   if (g2ml_canUseFeature($orgHandle, 'hasAnalytics')) { // show upgrade CTA if false }
 */
#[\NoDiscard('the answer says whether the plan allows the feature; ignoring it skips the check')]
function g2ml_canUseFeature(string $orgHandle, string $flag): bool
{
    if (!in_array($flag, G2ML_ENTITLEMENT_FEATURE_FLAGS, true))
    {
        g2ml_serverLog(
            '[Go2My.Link] WARNING: entitlements — g2ml_canUseFeature() called with an unrecognised flag "'
            . $flag . '" — denying.'
        );

        // Deny a flag name that is not known.
        return false;
    }

    // Look up the organisation's tier.
    $tier = g2ml_getOrgTier($orgHandle);

    if (isset($tier[$flag])) // The tier has a value for this flag.
    {
        $flagValue = $tier[$flag]; // Use it.
    }
    else // The tier has none.
    {
        $flagValue = false; // Treat it as off.
    }
    if ($flagValue === true)
    {
        return true;
    }

    g2ml_testCopyNoteTierRefusal($tier, $flag); // A test copy says when live refused (D-086).

    return false;
}

/**
 * Check a `max*` numeric limit against a caller-supplied current count.
 *
 * $limit is whitelisted to exactly the 4 tblSubscriptionTiers `max*` columns
 * (G2ML_ENTITLEMENT_LIMIT_FIELDS). An unrecognised $limit fails OPEN
 * (allowed, unlimited) rather than blocking — the same fail-open contract as
 * every other error path in this file, since a caller-supplied typo is an
 * entitlement-SYSTEM defect, not a genuine over-limit condition.
 *
 * A NULL limit value (the tier column itself, or the whitelist-miss fallback
 * above) always means "allowed, unlimited" — 'limit' and 'remaining' are both
 * returned as null.
 *
 * @param  string $orgHandle
 * @param  string $limit        One of G2ML_ENTITLEMENT_LIMIT_FIELDS.
 * @param  int    $currentCount The caller's current usage count (negative
 *                               values are treated as 0).
 * @return array  ['allowed' => bool, 'limit' => int|null, 'remaining' => int|null]
 *
 * Usage example:
 *   $check = g2ml_checkLimit($orgHandle, 'maxLinks', $activeLinkCount);
 *   if (!$check['allowed']) { // block the create }
 */
function g2ml_checkLimit(string $orgHandle, string $limit, int $currentCount): array
{
    if (!in_array($limit, G2ML_ENTITLEMENT_LIMIT_FIELDS, true))
    {
        g2ml_serverLog(
            '[Go2My.Link] WARNING: entitlements — g2ml_checkLimit() called with an unrecognised limit field "'
            . $limit . '" — failing OPEN (allowed, unlimited).'
        );

        // Allow the action when the limit name is not known, as the log line above says.
        return [
            'allowed'   => true,
            'limit'     => null,
            'remaining' => null,
        ];
    }

    $tier       = g2ml_getOrgTier($orgHandle);
    if (isset($tier[$limit])) // The tier has a value for this limit.
    {
        $limitValue = $tier[$limit]; // Use it.
    }
    else // The tier has none.
    {
        $limitValue = null; // Treat it as no limit.
    }

    // A tier with no value for this limit means no limit, so allow the action.
    if ($limitValue === null)
    {
        return [
            'allowed'   => true,
            'limit'     => null,
            'remaining' => null,
        ];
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

    if ($currentCountSafe < $limitValueInt)
    {
        $allowed = true;
    }
    else
    {
        $allowed = false;
        g2ml_testCopyNoteTierRefusal($tier, $limit, $currentCountSafe); // A test copy says when live refused (D-086).
    }

    // How many are left under the limit.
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

// ============================================================================
// 🧩 Registry-driven feature gate — for NEW features only (LP-01, #216)
// ============================================================================
//
// WHAT THIS IS FOR. Every feature the LinksPage programme adds (hiding the
// "Powered by Lnks.Page" line, SEO controls, scheduled links, statistics
// history and so on) is a row in the feature registry, tblFeatures, with one
// row per plan in tblTierFeatures. Callers ask g2ml_featureAllowed() or
// g2ml_featureLimit() using the feature's registry name. There is no new
// column on tblSubscriptionTiers for any of them, and there must not be:
// moving a feature between plans is meant to be a one-row UPDATE, not a
// schema change and a deploy.
//
// WHAT WAS WRONG BEFORE, AND WHAT WAS REJECTED.
//   - g2ml_canUseFeature() / g2ml_checkLimit() above only accept the fixed
//     has* and max* column names, so a new feature could not go through them
//     without a new column per feature. Rejected: that is the exact problem
//     the registry was built to remove.
//   - pricing.php's g2ml_pricingCanUse() reads registry names, but it answers
//     "no" for EVERYONE while the pricing engine's master switch is off (it
//     ships off), and it skips the '[default]' org and GlobalAdmin "never
//     gated" rules. Rejected: using it would have switched every new feature
//     off for every customer.
//   - Turning the pricing engine on so g2ml_pricingCanUse() works. Rejected
//     for this purpose: switching the engine on is a separate owner decision
//     that also changes how the LEGACY features are resolved. The functions
//     below work with the switch off or on and give the same answer.
//
// HOW IT WORKS. _g2ml_resolveFeatureValues() starts from g2ml_getOrgTier(),
// so the '[default]' org rule, the GlobalAdmin rule and the system-error
// detection all apply exactly as they do for the legacy features. If the
// engine is on, g2ml_getOrgTier() has already resolved every registry value
// (its 'features' list) and that is used as it is. If the engine is off,
// pricing.php's g2ml_pricingResolveOrgTier() is called directly: it never
// checks the switch itself, reuses this file's own org-to-tier lookups, and
// merges the SAME rows in the SAME order (registry default, then the plan's
// row, then any per-org override). One row, one merge routine, both modes.
//
// WHAT IT CANNOT DO.
//   - It does not enforce anything by itself. Callers must check on the
//     server when a setting is SAVED and again when the page is SHOWN, using
//     the page's own orgHandle (an admin-screen check is only for showing an
//     upgrade note). A page whose org row was deleted has a NULL orgHandle:
//     pass '' — it resolves to the Free fallback plan — never skip the check.
//   - It does not tell you whether a plan simply has no row for a feature.
//     A missing tblTierFeatures row falls back to the registry default, which
//     is "off" / the seeded number for every LinksPage feature, and that is
//     answered silently (it is a normal "not on this plan", not a fault).
//   - It does not know about the legacy has* / max* columns. For those, keep
//     using g2ml_canUseFeature() / g2ml_checkLimit().
// ============================================================================

/**
 * Work out every registry feature value for an org, WITHOUT the request cache
 * (the cache wrapper is _g2ml_resolveFeatureValues() below).
 *
 * Returns one of three shapes:
 *   - ['unlimited' => true,  'features' => []]
 *       The platform '[default]' org or a GlobalAdmin acting context. Never
 *       gated, as for the legacy features.
 *   - ['unlimited' => false, 'features' => ['linkspage.seo' => true, ...]]
 *       A normal org. Every ACTIVE registry feature is present, keyed by its
 *       registry name: a yes/no feature holds true or false, a limit holds an
 *       int, or null for unlimited.
 *   - false
 *       A system error: a failed database read, a missing pricing.php, or an
 *       unexpected exception. The caller decides what that means (the
 *       yes/no check denies, the limit check allows).
 *
 * @param  string $orgHandle  The org whose plan decides; '' for a page with no org.
 * @return array|false
 */
function _g2ml_resolveFeatureValuesUncached(string $orgHandle): array|false
{
    try
    {
        // -------------------------------------------------------------------
        // a. Start from the org's tier, so the never-gated and system-error
        //    rules are exactly the ones the legacy features use.
        // -------------------------------------------------------------------
        $tier = g2ml_getOrgTier($orgHandle);

        // Start with no source name.
        $tierSource = '';

        // Keep the tier's source name when it has one.
        if (isset($tier['source']))
        {
            $tierSource = (string) $tier['source'];
        }

        if (isset($tier['unlimited'])) // The tier says whether it is unlimited.
        {
            $tierUnlimitedFlag = $tier['unlimited']; // Use it.
        }
        else // The tier does not say.
        {
            $tierUnlimitedFlag = false; // Treat it as limited.
        }
        if ($tierUnlimitedFlag === true)
        {
            // ---------------------------------------------------------------
            // b. '[default]' and GlobalAdmin: never gated.
            // ---------------------------------------------------------------
            if ($tierSource === 'default_org' || $tierSource === 'globaladmin')
            {
                return [
                    'unlimited' => true,
                    'features'  => [],
                ];
            }

            // ---------------------------------------------------------------
            // c. Every other "unlimited" answer from g2ml_getOrgTier() is its
            //    fail-OPEN sentinel for a system error (source 'fail_open_…').
            //    For the legacy features that sentinel means "allow". Here it
            //    must NOT: it would give every paid extra to every free org
            //    for as long as the database was unwell. So it is reported
            //    as a system error. An unlimited answer with any source we do
            //    not recognise is treated the same way (the safe direction)
            //    and logged, so a future new source is noticed.
            // ---------------------------------------------------------------
            if (str_starts_with($tierSource, 'fail_open') === false)
            {
                g2ml_serverLog(
                    '[Go2My.Link] ERROR: entitlements — feature gate got an unrecognised unlimited tier source "'
                    . $tierSource . '" for org "' . $orgHandle . '" — treating it as a system error.'
                );
            }

            // Report a system error to the caller.
            return false;
        }

        // -------------------------------------------------------------------
        // d. Engine ON and it resolved: g2ml_getOrgTier() already carries
        //    every registry value. Use it as it is.
        // -------------------------------------------------------------------
        if (isset($tier['features']) && is_array($tier['features']))
        {
            return [
                'unlimited' => false,
                'features'  => $tier['features'],
            ];
        }

        // -------------------------------------------------------------------
        // e. Engine OFF (or ON but its resolution failed, in which case
        //    g2ml_getOrgTier() fell back to the legacy columns and has no
        //    'features' list): ask the registry resolver directly. It does
        //    not check the master switch and uses the same merge rules.
        // -------------------------------------------------------------------
        if (!function_exists('g2ml_pricingResolveOrgTier'))
        {
            g2ml_serverLog(
                '[Go2My.Link] ERROR: entitlements — web/_functions/pricing.php is not loaded, so the feature registry cannot be read for org "'
                . $orgHandle . '" — treating it as a system error.'
            );

            // Report a system error to the caller.
            return false;
        }

        // Ask the pricing code for the organisation's feature values.
        $resolvedTier = g2ml_pricingResolveOrgTier($orgHandle);

        if (!is_array($resolvedTier)
            || !isset($resolvedTier['features'])
            || !is_array($resolvedTier['features']))
        {
            // g2ml_pricingResolveOrgTier() has already written its own
            // error_log line saying which lookup failed.
            return false;
        }

        // Report the feature values from the pricing code.
        return [
            'unlimited' => false,
            'features'  => $resolvedTier['features'],
        ];
    }
    catch (Throwable $unexpectedError)
    {
        g2ml_serverLog(
            '[Go2My.Link] ERROR: entitlements — unexpected exception reading the feature registry for org "'
            . $orgHandle . '": ' . $unexpectedError->getMessage() . ' — treating it as a system error.'
        );

        // Report a system error to the caller.
        return false;
    }
}

/**
 * Work out every registry feature value for an org — request-cached per org.
 *
 * The cache lives in $GLOBALS['g2ml_feature_values_cache'][$orgHandle], and
 * g2ml_clearOrgTierCache() clears it together with the tier cache. An answer
 * worked out while a read failed is not kept (#451), as in g2ml_getOrgTier(). A
 * system error that no read caused is still kept, so that a page checking many
 * features does not repeat the same log lines for each one.
 *
 * @param  string $orgHandle
 * @return array|false  See _g2ml_resolveFeatureValuesUncached().
 */
function _g2ml_resolveFeatureValues(string $orgHandle): array|false
{
    if (!isset($GLOBALS['g2ml_feature_values_cache'])
        || !is_array($GLOBALS['g2ml_feature_values_cache']))
    {
        $GLOBALS['g2ml_feature_values_cache'] = [];
    }

    // Answer from the cache when this organisation was already worked out in this request.
    if (array_key_exists($orgHandle, $GLOBALS['g2ml_feature_values_cache']))
    {
        return $GLOBALS['g2ml_feature_values_cache'][$orgHandle];
    }

    $countsReads = function_exists('dbFailedReadCount'); // Not there in tests with no database layer.
    $failedReads = 0; // Reads that had failed before this question.

    if ($countsReads) // The database layer is loaded.
    {
        $failedReads = dbFailedReadCount(); // Before asking.
    }

    if (g2ml_testCopyLimitsDiffer()) // A test copy with changed limits (D-086).
    {
        $read = function () use ($orgHandle): array|false // The ordinary resolution.
        {
            return _g2ml_resolveFeatureValuesUncached($orgHandle); // Inside one view.
        };

        $featureValues = g2ml_testCopyStricterFeatures(g2ml_testCopyInView('own', $read), g2ml_testCopyInView('live', $read)); // Both must allow.
    }
    else // Live, unmarked, or nothing changed.
    {
        $featureValues = _g2ml_resolveFeatureValuesUncached($orgHandle); // Once.
    }

    // A read failed on the way, so this answer is a guess: give it, but do not
    // keep it, so that the next question asks the database again (#451).
    if ($countsReads && dbFailedReadCount() !== $failedReads) // Something could not be read.
    {
        return $featureValues; // Given, not kept.
    }

    // Keep the answer for the rest of this request.
    $GLOBALS['g2ml_feature_values_cache'][$orgHandle] = $featureValues;

    return $featureValues;
}

/**
 * May this org use this yes/no feature? — for NEW features in the registry.
 *
 * Answers from the org's plan row in tblTierFeatures (merged with the
 * registry default and any per-org override), identically whether the
 * pricing engine's master switch is off or on.
 *
 * FAILS CLOSED. Each of these answers false:
 *   - a system error working out the org's features (one error_log line
 *     naming the feature and the org);
 *   - a feature name that is not in tblFeatures, or is switched off there
 *     (isActive = 0) — almost always a misspelt name (one error_log line);
 *   - a name that belongs to a limit rather than a yes/no feature (one
 *     error_log line — use g2ml_featureLimit() for those);
 *   - a plan with no row for the feature: the registry default applies,
 *     which is "off" for every LinksPage feature (no log line; this is an
 *     ordinary "not on your plan").
 * This is deliberately the opposite of g2ml_canUseFeature()'s fail-open rule.
 * Every feature behind this function is an optional extra on a page that
 * still works without it, so a "no" can only ever hide a paid extra; it can
 * never block creating a link, a redirect or a login.
 *
 * ALWAYS ALLOWED: the '[default]' org and a GlobalAdmin acting context, as
 * for the legacy features. (For them an unknown name is also allowed and not
 * logged — the registry is not read at all for them.)
 *
 * @param  string $orgHandle    The org whose plan decides. For a LinksPage,
 *                              the PAGE's orgHandle; '' if that is NULL.
 * @param  string $featureSlug  The registry name, e.g. 'linkspage.hide_branding'.
 * @return bool
 *
 * Usage example:
 *   if (g2ml_featureAllowed($pageOrgHandle, 'linkspage.hide_branding'))
 *   {
 *       // leave the branding line out
 *   }
 */
function g2ml_featureAllowed(string $orgHandle, string $featureSlug): bool
{
    $featureValues = _g2ml_resolveFeatureValues($orgHandle);

    // When the features could not be worked out, log it and deny, which only hides an optional extra.
    if ($featureValues === false)
    {
        g2ml_serverLog(
            '[Go2My.Link] ERROR: entitlements — g2ml_featureAllowed() could not work out the features for org "'
            . $orgHandle . '" while checking "' . $featureSlug
            . '" (a system error; see the earlier log line for the cause) — denying. Fail closed: this can only hide an optional extra.'
        );

        // Report no.
        return false;
    }

    // An unlimited organisation may use every feature.
    if ($featureValues['unlimited'] === true)
    {
        return true;
    }

    // Deny a feature name that is not in the registry, and log it.
    if (!array_key_exists($featureSlug, $featureValues['features']))
    {
        g2ml_serverLog(
            '[Go2My.Link] WARNING: entitlements — g2ml_featureAllowed() called with an unrecognised or inactive feature slug "'
            . $featureSlug . '" for org "' . $orgHandle
            . '" — denying. Check the name against tblFeatures (web/_sql/seeds/023_linkspage_feature_registry.sql).'
        );

        // Report no.
        return false;
    }

    // The feature's resolved value.
    $featureValue = $featureValues['features'][$featureSlug];

    // A value that is not on or off means the wrong kind of check was used, so deny and log it.
    if (!is_bool($featureValue))
    {
        g2ml_serverLog(
            '[Go2My.Link] WARNING: entitlements — g2ml_featureAllowed() called with "' . $featureSlug
            . '", which is not a yes/no feature (use g2ml_featureLimit() for limits), for org "' . $orgHandle . '" — denying.'
        );

        // Report no.
        return false;
    }

    // Allowed only when the feature resolved to on.
    if ($featureValue === true)
    {
        return true;
    }

    if (isset($featureValues['copyFeatures'][$featureSlug]) && $featureValues['copyFeatures'][$featureSlug] === true) // Only live refused.
    {
        g2ml_testCopyNoteLiveRefusal($featureSlug); // Say so (D-086).
    }

    return false;
}

/**
 * Check a numeric limit for this org — for NEW features in the registry.
 *
 * Same result shape as g2ml_checkLimit():
 *   ['allowed' => bool, 'limit' => int|null, 'remaining' => int|null]
 * where 'limit' null means unlimited. Answers identically whether the pricing
 * engine's master switch is off or on.
 *
 * To READ a limit rather than test a count against it (for example how many
 * days of statistics this plan may see), call it with a count of 0 and use
 * ['limit'], treating null as unlimited:
 *   $retentionDays = g2ml_featureLimit($org, 'linkspage.analytics_retention_days', 0)['limit'];
 *
 * FAILS OPEN (allowed, unlimited), exactly like g2ml_checkLimit(), for: a
 * system error, a name not in the registry (or switched off there), a name
 * that is not a limit, and an unlimited value. A limit only ever blocks a
 * create-type action, and the house rule (#146) is that a fault in the
 * entitlement system must never block a legitimate action. The first three
 * of those also write one error_log line so the fault is visible. A caller
 * that uses a limit as a WINDOW on what somebody may see (statistics history)
 * should use g2ml_featureLimitOrFallback() below, so a fault does not show
 * everything (#259, decision D-045).
 *
 * ALWAYS UNLIMITED: the '[default]' org and a GlobalAdmin acting context.
 *
 * @param  string $orgHandle     The org whose plan decides; '' for a page with no org.
 * @param  string $featureSlug   The registry name, e.g. 'linkspage.analytics_retention_days'.
 * @param  int    $currentCount  The caller's current usage count (negative
 *                               values are treated as 0).
 * @return array  ['allowed' => bool, 'limit' => int|null, 'remaining' => int|null]
 */
function g2ml_featureLimit(string $orgHandle, string $featureSlug, int $currentCount): array
{
    $unlimitedResult = [
        'allowed'   => true,
        'limit'     => null,
        'remaining' => null,
    ];

    // Work out the organisation's feature values.
    $featureValues = _g2ml_resolveFeatureValues($orgHandle);

    // When the features could not be worked out, log it and allow, so a fault never blocks creating something.
    if ($featureValues === false)
    {
        g2ml_serverLog(
            '[Go2My.Link] ERROR: entitlements — g2ml_featureLimit() could not work out the features for org "'
            . $orgHandle . '" while checking "' . $featureSlug
            . '" (a system error; see the earlier log line for the cause) — failing OPEN (allowed, unlimited).'
        );

        // Report the open answer.
        return $unlimitedResult;
    }

    // An unlimited organisation has no limit.
    if ($featureValues['unlimited'] === true)
    {
        return $unlimitedResult;
    }

    // An unknown feature name allows the action, and is logged.
    if (!array_key_exists($featureSlug, $featureValues['features']))
    {
        g2ml_serverLog(
            '[Go2My.Link] WARNING: entitlements — g2ml_featureLimit() called with an unrecognised or inactive feature slug "'
            . $featureSlug . '" for org "' . $orgHandle
            . '" — failing OPEN (allowed, unlimited). Check the name against tblFeatures (web/_sql/seeds/023_linkspage_feature_registry.sql).'
        );

        // Report the open answer.
        return $unlimitedResult;
    }

    // The feature's resolved value is its limit.
    $limitValue = $featureValues['features'][$featureSlug];

    // null is how the registry resolver reports "unlimited" (isUnlimited = 1).
    if ($limitValue === null)
    {
        return $unlimitedResult;
    }

    // A value that is not a number means the wrong kind of check was used, so allow and log it.
    if (!is_int($limitValue))
    {
        g2ml_serverLog(
            '[Go2My.Link] WARNING: entitlements — g2ml_featureLimit() called with "' . $featureSlug
            . '", which is not a limit (use g2ml_featureAllowed() for yes/no features), for org "' . $orgHandle
            . '" — failing OPEN (allowed, unlimited).'
        );

        // Report the open answer.
        return $unlimitedResult;
    }

    // The comparison below is the same as g2ml_checkLimit()'s, on purpose, so
    // the two limit checks can never disagree about where the line falls.
    $limitValueInt = $limitValue;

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

        if (isset($featureValues['copyFeatures']) && array_key_exists($featureSlug, $featureValues['copyFeatures'])) // A test copy's own value is known.
        {
            $ownLimit = $featureValues['copyFeatures'][$featureSlug]; // What this copy alone allows.

            if ($ownLimit === null || $currentCountSafe < $ownLimit) // Only live refused.
            {
                g2ml_testCopyNoteLiveRefusal($featureSlug); // Say so (D-086).
            }
        }
    }

    // How many are left under the limit.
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
 * Read a limit's number, giving $whenUnreadable instead of "unlimited" when it
 * cannot be read: a system error, a name that is not in the registry (or is
 * switched off there), or a value that is not a limit. For limits that guard
 * what somebody may SEE, where "allow" would show too much (#259, decision
 * D-045). Everything that limits creating something keeps g2ml_featureLimit().
 *
 * The '[default]' org and a GlobalAdmin acting context are unlimited, as there.
 *
 * @param  string $orgHandle       The org whose plan decides; '' for no org.
 * @param  string $featureSlug     The registry name.
 * @param  int    $whenUnreadable  The number to use when it cannot be read.
 * @return int|null                The number, or null for unlimited.
 */
function g2ml_featureLimitOrFallback(string $orgHandle, string $featureSlug, int $whenUnreadable): ?int
{
    $featureValues = _g2ml_resolveFeatureValues($orgHandle);

    // When the features could be worked out, look for this feature's number.
    if ($featureValues !== false)
    {
        if ($featureValues['unlimited'] === true)
        {
            return null;
        }

        // When the feature is in the registry, read its value.
        if (array_key_exists($featureSlug, $featureValues['features']))
        {
            $limitValue = $featureValues['features'][$featureSlug];

            // Return a number, or null when it is unlimited.
            if ($limitValue === null || is_int($limitValue))
            {
                return $limitValue;
            }
        }
    }

    // Log that the value could not be read, and say which number is used instead.
    g2ml_serverLog(
        '[Go2My.Link] ERROR: entitlements — could not read "' . $featureSlug . '" for org "' . $orgHandle
        . '" — using ' . $whenUnreadable . '.'
    );

    return $whenUnreadable;
}
