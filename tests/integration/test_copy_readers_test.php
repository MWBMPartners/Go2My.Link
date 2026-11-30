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
 * 🧪 Integration tests — a test copy's own wording, plans and designs (#158)
 * ============================================================================
 *
 * Each case runs the real readers as one copy of the site, in a separate
 * process, against the test database.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

if (!isset($db) || !($db instanceof mysqli)) // No database to test against.
{
    return; // Skip the file.
}

require_once __DIR__ . '/settings_scope_dedupe_test.php'; // Defines the DB_ constants.

/**
 * Run PHP code as one copy of the site and return what it puts in $out.
 */
function g2mlTcr_run(string $channel, string $body): array
{
    $web    = dirname(__DIR__, 2) . '/web/'; // The real code.
    $script = '<?php' . "\n"; // The program text.

    foreach (['DB_HOST', 'DB_PORT', 'DB_USER', 'DB_PASS', 'DB_NAME', 'DB_CHARSET'] as $name) // Same database.
    {
        $script .= 'define(' . var_export($name, true) . ', ' . var_export(constant($name), true) . ');' . "\n"; // One constant.
    }

    $script .= 'define("G2ML_COPY_CHANNEL", ' . var_export($channel, true) . ');' . "\n"; // Which copy.
    $script .= 'define("G2ML_DEBUG", true);' . "\n"; // Records every query.

    foreach (['_functions/db_connect.php', '_functions/db_query.php', '_functions/security.php', '_functions/settings.php',
        '_functions/i18n.php', '_functions/pricing.php', '_functions/entitlements.php', '_functions/org.php',
        '_functions/linkspage_manage.php', '_functions/api_auth.php', '_functions/api_ratelimit.php', 'Lnks.page/_functions/linkspage_resolver.php'] as $file)
    {
        $script .= 'require_once ' . var_export($web . $file, true) . ';' . "\n"; // Load each file.
    }

    $script .= '$out = [];' . "\n" . $body . "\n" . 'echo "\nRESULT:" . json_encode($out);' . "\n"; // Run, then print.

    $path = (string) tempnam(sys_get_temp_dir(), 'g2mltcr'); // A throwaway file.
    file_put_contents($path, $script); // Save the program.
    $lines = []; // Its output.
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($path) . ' 2>/dev/null', $lines, $exit); // Run it.
    unlink($path); // Remove it.
    $last = (string) end($lines); // The result line.

    if ($exit !== 0 || !str_starts_with($last, 'RESULT:'))
    {
        throw new G2mlAssertionError('Child process failed: ' . implode("\n", $lines)); // Show what went wrong.
    }

    return (array) json_decode(substr($last, 7), true); // The decoded result.
}

// Calls every reader once, for the organisation "tcrorg".
const G2ML_TCR_READ = '
    $out["word"]     = __("g2ml.test.tcr.word");
    $out["orgTier"]  = _g2ml_fetchOrgTierRow("tcrorg");
    $out["first"]    = _g2ml_fetchFallbackTierRow();
    $features        = _g2ml_pricingFetchFeatures();
    $out["features"] = array_column($features, "featureSlug");
    $resolved        = g2ml_pricingResolveOrgTier("tcrorg");
    $out["limit"]    = $resolved["features"]["g2ml.test.tcr.limit"] ?? "absent";
    $out["extra"]    = $resolved["features"]["g2ml.test.tcr.extra"] ?? "absent";
    $org             = getOrganisation("tcrorg");
    $out["org"]      = [$org["tierName"], $org["maxLinks"], (int) $org["isActive"]];
    $list            = g2ml_linkspageManageListSystemTemplates();
    $out["designs"]  = array_column($list, "templateName");
    $uid             = (int) dbSelectOne("SELECT `templateUID` FROM `tblLinksPageTemplates` WHERE `templateSlug` = ?", "s", ["g2ml-tcr"])["templateUID"];
    $out["valid"]    = g2ml_linkspageManageIsValidSystemTemplate($uid);
    $out["byUID"]    = g2ml_linkspageLoadSystemTemplate($uid)["templateName"] ?? null;
    $out["default"]  = g2ml_linkspageLoadDefaultSystemTemplate()["templateSlug"] ?? null;
    $out["banner"]   = g2ml_testCopyWarningBanner(true);
    $out["visitor"]  = g2ml_testCopyWarningBanner(false);
    $out["sql"]      = array_map(static function (array $entry): string { return trim(preg_replace("/\s+/", " ", $entry["sql"])); }, $GLOBALS["_g2ml_query_log"]);
';

/**
 * Remove everything these tests add.
 */
function g2mlTcr_clean(mysqli $db): void
{
    $db->query('DELETE FROM `tblTestCopyValues`'); // The copy values.
    $db->query("DELETE FROM `tblTranslations` WHERE `translationKey` LIKE 'g2ml.test.tcr.%'"); // Words.
    $db->query("DELETE FROM `tblOrganisations` WHERE `orgHandle` = 'tcrorg'"); // The organisation.
    $db->query("DELETE FROM `tblTierFeatures` WHERE `tierID` IN ('tcrplan', 'tcrfirst')"); // Plan values.
    $db->query("DELETE FROM `tblFeatures` WHERE `featureSlug` LIKE 'g2ml.test.tcr.%'"); // Features.
    $db->query("DELETE FROM `tblSubscriptionTiers` WHERE `tierID` IN ('tcrplan', 'tcrfirst')"); // Plans.
    $db->query("DELETE FROM `tblLinksPageTemplates` WHERE `templateSlug` = 'g2ml-tcr'"); // The design.
}

/**
 * Add live rows, and alpha's differences from them.
 */
function g2mlTcr_prepare(mysqli $db): void
{
    g2mlTcr_clean($db); // Start empty.
    $statements = [ // Live rows first.
        "INSERT INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`) VALUES ('en-GB', 'g2ml.test.tcr.word', 'live word')",
        "INSERT INTO `tblSubscriptionTiers` (`tierID`, `tierName`, `maxLinks`, `sortOrder`, `isActive`) VALUES ('tcrplan', 'Live plan', 10, 900, 1), ('tcrfirst', 'Hidden plan', 1, 0, 0)",
        "INSERT INTO `tblOrganisations` (`orgHandle`, `orgName`, `tierID`, `isActive`) VALUES ('tcrorg', 'TCR', 'tcrplan', 1)",
        "INSERT INTO `tblFeatures` (`featureSlug`, `featureName`, `valueType`, `defaultValueInt`, `isActive`) VALUES ('g2ml.test.tcr.limit', 'L', 'limit', 1, 1), ('g2ml.test.tcr.extra', 'E', 'limit', 2, 0)",
        "INSERT INTO `tblTierFeatures` (`tierID`, `featureUID`, `valueInt`) SELECT 'tcrplan', `featureUID`, 5 FROM `tblFeatures` WHERE `featureSlug` = 'g2ml.test.tcr.limit'",
        "INSERT INTO `tblLinksPageTemplates` (`templateSlug`, `templateName`, `templateHTML`, `isSystem`, `isActive`, `sortOrder`) VALUES ('g2ml-tcr', 'Live design', '<p></p>', 1, 0, 0)",
    ];

    foreach ($statements as $statement) // Add each.
    {
        if ($db->query($statement) !== true) // It must work.
        {
            throw new RuntimeException($db->error); // Say why.
        }
    }

    $differences = [ // What alpha changed.
        ['wording', 'en-GB|g2ml.test.tcr.word', ['translationValue' => 'alpha word']],
        ['plan', 'tcrplan', ['tierName' => 'Alpha plan', 'maxLinks' => 20, 'isActive' => 1]],
        ['plan', 'tcrfirst', ['isActive' => true, 'sortOrder' => 0]],
        ['feature', 'g2ml.test.tcr.extra', ['isActive' => 1]],
        ['plan_feature', 'tcrplan|g2ml.test.tcr.limit', ['valueInt' => 50]],
        ['plan_feature', 'tcrplan|g2ml.test.tcr.extra', ['valueInt' => 7]],
        ['linkspage_design', 'g2ml-tcr', ['templateName' => 'Alpha design', 'isActive' => 1]],
    ];

    foreach ($differences as [$kind, $key, $columns]) // Store each.
    {
        $json      = json_encode($columns); // As text.
        $statement = $db->prepare("INSERT INTO `tblTestCopyValues` (`copyName`, `dataKind`, `rowKey`, `changedColumns`) VALUES ('alpha', ?, ?, ?)");
        $statement->bind_param('sss', $kind, $key, $json); // The values.
        $statement->execute(); // Save it.
        $statement->close(); // Done.
    }
}

/**
 * Every row of the live tables, to prove nothing changed.
 */
function g2mlTcr_liveRows(mysqli $db): array
{
    $all = []; // Table => rows.

    foreach (['tblTranslations', 'tblSubscriptionTiers', 'tblFeatures', 'tblTierFeatures', 'tblLinksPageTemplates', 'tblOrganisations'] as $table)
    {
        $all[$table] = $db->query('SELECT * FROM `' . $table . '` ORDER BY 1')->fetch_all(MYSQLI_ASSOC); // In order.
    }

    return $all; // The lot.
}

test('#158: a test copy sees its own wording, plans and designs; live and unmarked copies run today\'s queries', function () use ($db): void
{
    g2mlTcr_prepare($db); // Rows and differences.

    try
    {
        $before = g2mlTcr_liveRows($db); // Live before.
        $alpha  = g2mlTcr_run('alpha', G2ML_TCR_READ); // The copy with changes.
        $live   = g2mlTcr_run('live', G2ML_TCR_READ); // Live.
        $local  = g2mlTcr_run('unknown', G2ML_TCR_READ); // Unmarked.
        $beta   = g2mlTcr_run('beta', G2ML_TCR_READ); // A test copy with no changes.

        assert_same('alpha word', $alpha['word']); // Wording.
        assert_same(['Alpha plan', 20], [$alpha['orgTier']['tierName'], $alpha['orgTier']['maxLinks']]); // The organisation's plan.
        assert_same(['tcrfirst', 'Hidden plan'], [$alpha['first']['tierID'], $alpha['first']['tierName']]); // Switched on and sorted first.
        assert_false(isset($alpha['first']['sortOrder'])); // Same columns as live.
        assert_true(in_array('g2ml.test.tcr.extra', $alpha['features'], true)); // Switched on here.
        assert_same([50, 7], [$alpha['limit'], $alpha['extra']]); // Changed value, and one live has no row for (the resolver shows the copy's own).
        assert_same(['Alpha plan', 20, 1], $alpha['org']); // The organisation's own isActive is untouched.
        assert_same('Alpha design', $alpha['designs'][0]); // Switched on and sorted first.
        assert_same([false, 'Alpha design', 'default'], [$alpha['valid'], $alpha['byUID'], $alpha['default']]); // Shown here, but live has it off, so it cannot be chosen (D-086).
        assert_same('', $alpha['banner']); // Readable, so no warning.

        foreach ([$live, $local, $beta] as $other) // None of these has changes.
        {
            assert_same(['live word', 'Live plan', 10, 5, 'absent'], [$other['word'], $other['orgTier']['tierName'], $other['orgTier']['maxLinks'], $other['limit'], $other['extra']]);
            assert_false(in_array('Live design', $other['designs'], true)); // Switched off on live.
            assert_same([false, null, ''], [$other['valid'], $other['byUID'], $other['banner']]); // Live view.
        }

        assert_same($live['sql'], $local['sql']); // The same queries.
        assert_false(str_contains(implode(' ', $live['sql']), 'tblTestCopyValues')); // Never the new table.
        // The queries as they were before test copies existed.
        $today = [
            'SELECT translationKey, translationValue FROM tblTranslations WHERE localeCode = ?',
            'SELECT t.tierID, t.tierName, t.maxLinks, t.maxCustomDomains, t.maxAPIRequestsPerDay, t.maxLinksPages, t.hasAdvancedRedirects, t.hasAnalytics, t.hasQRCodes, t.hasAPIAccess, t.hasPrioritySupport, t.hasCustomHTML, t.isActive FROM tblOrganisations o INNER JOIN tblSubscriptionTiers t ON o.tierID = t.tierID WHERE o.orgHandle = ? LIMIT 1',
            'SELECT tierID, tierName, maxLinks, maxCustomDomains, maxAPIRequestsPerDay, maxLinksPages, hasAdvancedRedirects, hasAnalytics, hasQRCodes, hasAPIAccess, hasPrioritySupport, hasCustomHTML, isActive FROM tblSubscriptionTiers WHERE isActive = 1 ORDER BY sortOrder ASC LIMIT 1',
            'SELECT featureUID, featureSlug, featureName, valueType, valueUnit, quotaPeriod, defaultValueBoolean, defaultValueInt, defaultValueString, defaultValueJSON, defaultIsUnlimited, category, isMeterable, legacyColumn, sortOrder FROM tblFeatures WHERE isActive = 1 ORDER BY sortOrder ASC',
            'SELECT tierFeatureUID, tierID, featureUID, valueBoolean, valueInt, valueString, valueJSON, isUnlimited, effectiveFrom, effectiveUntil FROM tblTierFeatures WHERE tierID = ? AND (effectiveFrom IS NULL OR effectiveFrom <= NOW()) AND (effectiveUntil IS NULL OR effectiveUntil > NOW())',
            'SELECT o.*, t.tierName, t.maxLinks, t.maxCustomDomains, t.maxLinksPages FROM tblOrganisations o LEFT JOIN tblSubscriptionTiers t ON o.tierID = t.tierID WHERE o.orgHandle = ? AND o.isActive = 1 LIMIT 1',
            'SELECT templateUID, templateName, templateDescription, templateHTML, templateCSS, templateThumbnail FROM tblLinksPageTemplates WHERE isSystem = 1 AND isActive = 1 ORDER BY sortOrder ASC, templateUID ASC',
            'SELECT templateUID FROM tblLinksPageTemplates WHERE templateUID = ? AND isSystem = 1 AND isActive = 1 LIMIT 1',
            'SELECT templateUID, templateSlug, templateName, templateHTML, templateCSS FROM tblLinksPageTemplates WHERE templateUID = ? AND isSystem = 1 AND isActive = 1 LIMIT 1',
            'SELECT templateUID, templateSlug, templateName, templateHTML, templateCSS FROM tblLinksPageTemplates WHERE templateSlug = ? AND isSystem = 1 AND isActive = 1 LIMIT 1',
        ];

        foreach ($today as $sql) // Each is still run, word for word.
        {
            assert_true(in_array($sql, $live['sql'], true), $sql); // Present.
        }

        assert_same($before, g2mlTcr_liveRows($db), 'A live row changed'); // Nothing written.
    }
    finally
    {
        g2mlTcr_clean($db); // Tidy up.
    }
});

test('#158 D-071: unreadable or damaged values show live ones, with the warning for staff only', function () use ($db): void
{
    g2mlTcr_prepare($db); // Rows and differences.
    $migration = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_sql/migrations/053_test_copy_values.sql'); // The migration.
    $create    = substr($migration, (int) strpos($migration, 'CREATE TABLE IF NOT EXISTS')); // Its statement.

    try
    {
        $db->query("UPDATE `tblTestCopyValues` SET `changedColumns` = 'broken' WHERE `dataKind` = 'linkspage_design'"); // Damage one kind.
        $out = g2mlTcr_run('alpha', G2ML_TCR_READ); // Read it.
        assert_same(['alpha word', false], [$out['word'], $out['valid']]); // Other kinds work; designs show live.
        assert_contains('g2ml-test-copy-warning', $out['banner']); // Staff are told.

        $db->query('DROP TABLE `tblTestCopyValues`'); // Remove the table.
        $out = g2mlTcr_run('alpha', G2ML_TCR_READ); // Read again.
        assert_same(['live word', 'Live plan', 5, false], [$out['word'], $out['orgTier']['tierName'], $out['limit'], $out['valid']]); // Live values.
        assert_contains('role="status"', $out['banner']); // Announced politely.
        assert_contains('Test site warning:', $out['banner']); // In words.
        assert_same('', $out['visitor']); // Not shown to visitors.
        assert_same('', g2mlTcr_run('live', G2ML_TCR_READ)['banner']); // Never on live.
    }
    finally
    {
        $db->query($create); // Put the table back.
        g2mlTcr_clean($db); // Tidy up.
    }
});

// Asks every "may this be created?" check once, for the organisation "tcrorg".
const G2ML_TCR_GATES = '
    $tier            = g2ml_getOrgTier("tcrorg");
    $out["tier"]     = [$tier["maxLinks"], $tier["maxLinksPages"], $tier["maxCustomDomains"], $tier["hasCustomHTML"], $tier["hasAPIAccess"]];
    $links           = g2ml_checkLimit("tcrorg", "maxLinks", 15);
    $out["links"]    = [$links["allowed"], $links["limit"], g2ml_testCopyLiveNote("maxLinks") !== ""];
    $pages           = g2ml_checkLimit("tcrorg", "maxLinksPages", 3);
    $out["pages"]    = [$pages["allowed"], $pages["limit"], g2ml_testCopyLiveNote("maxLinksPages") !== ""];
    $out["html"]     = [g2ml_canUseFeature("tcrorg", "hasCustomHTML"), g2ml_testCopyLiveNote("hasCustomHTML") !== ""];
    $out["feature"]  = g2ml_featureLimit("tcrorg", "g2ml.test.tcr.limit", 7)["limit"];
    $out["yesno"]    = [g2ml_featureAllowed("tcrorg", "g2ml.test.tcr.yes"), g2ml_testCopyLiveNote("g2ml.test.tcr.yes") !== ""];
    $out["api"]      = g2ml_apiPlanAccess((int) dbSelectOne("SELECT `userUID` FROM `tblUsers` WHERE `username` = ?", "s", ["tcruser"])["userUID"], "tcrorg");
    $out["daily"]    = g2ml_apiCheckRateLimit(["apiKeyUID" => 0, "orgHandle" => "tcrorg"])["limit"];
    loadSettingsCache();
    $out["switch"]   = [getSetting("linkspage.custom_html_enabled", false), getSetting("analytics.respect_dnt", true)];
    $out["anon"]     = (int) getSetting("ratelimit.anonymous_per_hour", 10);
    $out["shown"]    = getOrganisation("tcrorg")["maxLinks"];
    $out["sql"]      = array_column($GLOBALS["_g2ml_query_log"], "sql");
';

test('#158 D-086: creating or switching on uses the stricter of the test copy and live', function () use ($db): void
{
    g2mlTcr_prepare($db); // Rows and differences.

    try
    {
        $statements = [ // Live limits, to be made looser on alpha, and looser ones to be made tighter.
            "UPDATE `tblSubscriptionTiers` SET `maxLinksPages` = 9, `hasCustomHTML` = 0, `hasAPIAccess` = 1, `maxAPIRequestsPerDay` = 100 WHERE `tierID` = 'tcrplan'",
            "INSERT INTO `tblFeatures` (`featureSlug`, `featureName`, `valueType`, `defaultValueBoolean`, `isActive`) VALUES ('g2ml.test.tcr.yes', 'Y', 'boolean', 0, 1)",
            "INSERT INTO `tblUsers` (`username`, `email`, `passwordHash`, `firstName`, `lastName`, `role`, `orgHandle`) VALUES ('tcruser', 'tcr@example.com', 'x', 'T', 'C', 'User', 'tcrorg')",
            "UPDATE `tblTestCopyValues` SET `changedColumns` = '{\"maxLinks\":20,\"maxLinksPages\":2,\"hasCustomHTML\":1,\"hasAPIAccess\":0,\"maxAPIRequestsPerDay\":500}' WHERE `dataKind` = 'plan' AND `rowKey` = 'tcrplan'",
            "INSERT INTO `tblTestCopyValues` (`copyName`, `dataKind`, `rowKey`, `changedColumns`) VALUES ('alpha', 'feature', 'g2ml.test.tcr.yes', '{\"defaultValueBoolean\":1}'),"
            . " ('alpha', 'setting', 'System|linkspage.custom_html_enabled', '{\"settingValue\":\"1\"}'), ('alpha', 'setting', 'System|analytics.respect_dnt', '{\"settingValue\":\"0\"}'),"
            . " ('alpha', 'setting', 'System|ratelimit.anonymous_per_hour', '{\"settingValue\":\"100000\"}')",
        ];

        foreach ($statements as $statement) // Add each.
        {
            assert_true($db->query($statement), $db->error); // It must work.
        }

        $alpha = g2mlTcr_run('alpha', G2ML_TCR_GATES); // The test copy.
        $live  = g2mlTcr_run('live', G2ML_TCR_GATES); // Live.

        assert_same([10, 2, $live['tier'][2], false, false], $alpha['tier']); // The tighter of each.
        assert_same([false, 10, true], $alpha['links']); // Live's 10 refuses although alpha says 20.
        assert_same([false, 2, false], $alpha['pages']); // Alpha's own 2 refuses, so no live note.
        assert_same([false, true], $alpha['html']); // Alpha says yes, live says no.
        assert_same(5, $alpha['feature']); // Live's 5, not alpha's 50.
        assert_same([false, true], $alpha['yesno']); // Both must allow.
        assert_same(['not_included', 'allowed'], [$alpha['api'], $live['api']]); // Alpha refuses on its own.
        assert_same(100, $alpha['daily']); // Live's 100, not alpha's 500.
        assert_same($live['switch'], $alpha['switch']); // Neither the switch nor the protection is looser than live.
        assert_same($live['anon'], $alpha['anon']); // Live's rate limit.
        assert_same(20, $alpha['shown']); // Showing still uses alpha's own value.
        assert_same([false, false], [$live['links'][2], $live['html'][1]]); // Live never adds the sentence.
        assert_false(str_contains(implode(' ', $live['sql']), 'tblTestCopyValues')); // Never the new table.
    }
    finally
    {
        $db->query("DELETE FROM `tblUsers` WHERE `username` = 'tcruser'"); // The user.
        g2mlTcr_clean($db); // Tidy up.
    }
});

test('#158: the header on live checks nobody\'s sign-in and asks the database nothing', function (): void
{
    $body = '
        $_SESSION = ["user_uid" => 1, "user_session_token" => "x"];
        $out["html"]    = g2ml_testCopyHeaderWarning();
        $out["queries"] = count($GLOBALS["_g2ml_query_log"] ?? []);
        $out["session"] = array_keys($_SESSION);
    ';
    $body = 'require_once ' . var_export(dirname(__DIR__, 2) . '/web/_functions/auth.php', true) . ';' . $body; // Real sign-in code.

    foreach (['live', 'unknown'] as $channel) // Neither is a test copy.
    {
        $out = g2mlTcr_run($channel, $body); // Run it.
        assert_same(['', 0, ['user_uid', 'user_session_token']], [$out['html'], $out['queries'], $out['session']], $channel); // Nothing happened.
    }
});

test('#158: wording matches capitals aside, and the design list is read once per request', function () use ($db): void
{
    g2mlTcr_prepare($db); // Rows and differences.

    try
    {
        assert_true($db->query("UPDATE `tblTestCopyValues` SET `rowKey` = 'EN-gb|G2ML.Test.TCR.Word' WHERE `dataKind` = 'wording'"), $db->error); // Other capitals.
        $out = g2mlTcr_run('alpha', '
            $out["word"] = __("g2ml.test.tcr.word");
            g2ml_testCopySystemTemplates();
            g2ml_testCopySystemTemplates();
            $out["reads"] = count(array_filter($GLOBALS["_g2ml_query_log"], static function (array $entry): bool { return str_contains($entry["sql"], "tblLinksPageTemplates"); }));
        ');
        assert_same(['alpha word', 1], [$out['word'], $out['reads']]); // Matched, and one read.
    }
    finally
    {
        g2mlTcr_clean($db); // Tidy up.
    }
});
