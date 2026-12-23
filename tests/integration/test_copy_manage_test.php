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
 * 🧪 Integration tests — the staff page for a test site's own values (#158)
 * ============================================================================
 *
 * Two halves, both against the test database:
 *
 *   1. The saving and resetting functions (web/_functions/test_copy_manage.php),
 *      each case in a separate PHP process, because which copy is running is
 *      fixed once per process (as tests/integration/test_copy_values_test.php
 *      does). Saving each kind writes only that copy's rows, the live tables
 *      stay exactly as they were (CHECKSUM TABLE), the site's own readers show
 *      the new value, and other copies are untouched. Resets, a damaged row, a
 *      missing table, the live copy never asking for tblTestCopyValues, and the
 *      activity log are covered too.
 *
 *   2. The page itself, by real requests to the temporary copy of the site made
 *      by debug_access_test.php: who is refused, the live copy's links, the
 *      unmarked copy's refusal, a save and a reset through the forms, and the
 *      warning with the forms switched off when the values cannot be read.
 *
 * Uses g2mlGateTest_request(), g2mlGateTest_user(), g2mlGateTest_session(),
 * g2mlGateTest_token() and g2mlGateTest_mark() from test_gate_test.php, which
 * the runner loads before any test runs.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #158
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

if (!isset($db) || !($db instanceof mysqli)) // No database to test against.
{
    return; // Skip the file.
}

require_once __DIR__ . '/settings_scope_dedupe_test.php'; // Defines the DB_ constants.

const G2ML_TCM_PAGE_PATH = '/index.php?route=staff/test-copy'; // The staff page.

// The live tables a test copy shows its own version of, and two it reads.
const G2ML_TCM_LIVE_TABLES = ['tblSettings', 'tblTranslations', 'tblLanguages', 'tblSubscriptionTiers', 'tblFeatures', 'tblTierFeatures', 'tblLinksPageTemplates', 'tblOrganisations'];

/**
 * Run PHP code as one copy of the site and return what it puts in $out.
 *
 * The program has tcm_posted(), which builds a full edit form for a row from
 * what this copy shows now, with some boxes changed.
 */
function g2mlTcm_run(string $channel, string $body): array
{
    $web    = dirname(__DIR__, 2) . '/web/'; // The real code.
    $script = '<?php' . "\n"; // The program text.

    foreach (['DB_HOST', 'DB_PORT', 'DB_USER', 'DB_PASS', 'DB_NAME', 'DB_CHARSET'] as $name) // Same database.
    {
        $script .= 'define(' . var_export($name, true) . ', ' . var_export(constant($name), true) . ');' . "\n"; // One constant.
    }

    $script .= 'define("G2ML_COPY_CHANNEL", ' . var_export($channel, true) . ');' . "\n"; // Which copy.
    $script .= 'define("G2ML_DEBUG", true);' . "\n"; // Records every query.
    $script .= 'define("ENCRYPTION_SALT", str_repeat("ab", 32));' . "\n"; // A throwaway key.

    foreach (['_functions/db_connect.php', '_functions/db_query.php', '_functions/security.php', '_functions/settings.php',
        '_functions/i18n.php', '_functions/pricing.php', '_functions/entitlements.php', '_functions/org.php',
        '_functions/activity_logger.php', '_functions/test_copy_manage.php'] as $file)
    {
        $script .= 'require_once ' . var_export($web . $file, true) . ';' . "\n"; // Load each file.
    }

    // A full edit form for one row, as the page would send it.
    $script .= 'function tcm_posted(string $kind, string $key, array $changes): array
    {
        $posted = [];
        foreach (g2ml_testCopyManageRows($kind) as $row)
        {
            if ($row["key"] !== $key) { continue; }
            $source = $row["copy"];
            if ($source === null) { $source = ["valueBoolean" => null, "valueInt" => null, "valueString" => null, "valueJSON" => null, "isUnlimited" => 0]; }
            foreach (G2ML_TEST_COPY_COLUMNS[$kind] as $column => $type)
            {
                $value = "";
                if (array_key_exists($column, $source) && $source[$column] !== null) { $value = (string) (int) $source[$column]; if (!str_starts_with($type, "flag") && !str_starts_with($type, "number")) { $value = (string) $source[$column]; } }
                $posted[$column] = $value;
            }
        }
        foreach ($changes as $column => $value) { $posted[$column] = $value; }
        return $posted;
    }' . "\n";

    $script .= '$out = [];' . "\n" . $body . "\n" . 'echo "\nRESULT:" . json_encode($out);' . "\n"; // Run, then print.

    $path = (string) tempnam(sys_get_temp_dir(), 'g2mltcm'); // A throwaway file.
    file_put_contents($path, $script); // Save the program.
    $lines = []; // Its output.
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($path) . ' 2>&1', $lines, $exit); // Run it.
    unlink($path); // Remove it.
    $last = (string) end($lines); // The result line.

    if ($exit !== 0 || !str_starts_with($last, 'RESULT:'))
    {
        throw new G2mlAssertionError('Child process failed: ' . implode("\n", $lines)); // Show what went wrong.
    }

    return (array) json_decode(substr($last, 7), true); // The decoded result.
}

/**
 * The checksum of every live table, to prove none changed.
 */
function g2mlTcm_checksums(mysqli $db): array
{
    // https://dev.mysql.com/doc/refman/8.4/en/checksum-table.html
    return $db->query('CHECKSUM TABLE `' . implode('`, `', G2ML_TCM_LIVE_TABLES) . '`')->fetch_all(MYSQLI_ASSOC); // One row per table.
}

/**
 * Every row of tblTestCopyValues, in order, without the times.
 */
function g2mlTcm_kept(mysqli $db): array
{
    return $db->query('SELECT `copyName`, `dataKind`, `rowKey`, `changedColumns` FROM `tblTestCopyValues` ORDER BY `copyName`, `dataKind`, `rowKey`')->fetch_all(MYSQLI_ASSOC); // All rows.
}

/**
 * Remove everything these tests add.
 */
function g2mlTcm_clean(mysqli $db): void
{
    $db->query('DELETE FROM `tblTestCopyValues`'); // The copy values.
    $db->query("DELETE FROM `tblSettings` WHERE `settingID` LIKE '%g2ml%test%tcm%'"); // Settings.
    $db->query("DELETE FROM `tblTranslations` WHERE `translationKey` LIKE 'g2ml.test.tcm.%'"); // Words.
    $db->query("DELETE FROM `tblOrganisations` WHERE `orgHandle` = 'tcmorg'"); // The organisation.
    $db->query("DELETE FROM `tblTierFeatures` WHERE `tierID` = 'tcmplan'"); // Plan values.
    $db->query("DELETE FROM `tblFeatures` WHERE `featureSlug` LIKE 'g2ml.test.tcm.%'"); // Features.
    $db->query("DELETE FROM `tblSubscriptionTiers` WHERE `tierID` = 'tcmplan'"); // The plan.
    $db->query("DELETE FROM `tblLinksPageTemplates` WHERE `templateSlug` = 'g2ml-tcm'"); // The design.
}

/**
 * Add the live rows these tests change on a test copy.
 */
function g2mlTcm_prepare(mysqli $db): void
{
    g2mlTcm_clean($db); // Start empty.
    $statements = [
        "INSERT INTO `tblSettings` (`settingID`, `settingScope`, `settingValue`, `settingDataType`, `isSensitive`) VALUES "
            . "('g2ml.test.tcm.name', 'System', 'live name', 'string', 0), ('g2ml.test.tcm.count', 'System', '5', 'integer', 0), "
            . "('g2ml.test.tcm.flag', 'System', 'true', 'boolean', 0), ('g2ml.test.tcm.secret', 'System', '', 'string', 1), "
            . "('security.g2ml_test_tcm', 'System', 'live', 'string', 0)",
        "INSERT INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`) VALUES ('en-GB', 'g2ml.test.tcm.word', 'live word')",
        "INSERT INTO `tblSubscriptionTiers` (`tierID`, `tierName`, `maxLinks`, `sortOrder`, `isActive`) VALUES ('tcmplan', 'Live TCM plan', 10, 950, 1)",
        "INSERT INTO `tblOrganisations` (`orgHandle`, `orgName`, `tierID`, `isActive`) VALUES ('tcmorg', 'TCM', 'tcmplan', 1)",
        "INSERT INTO `tblFeatures` (`featureSlug`, `featureName`, `valueType`, `defaultValueInt`, `isActive`, `sortOrder`) VALUES "
            . "('g2ml.test.tcm.limit', 'TCM limit', 'limit', 1, 1, 990), ('g2ml.test.tcm.other', 'TCM other', 'limit', 2, 1, 991)",
        "INSERT INTO `tblTierFeatures` (`tierID`, `featureUID`, `valueInt`) SELECT 'tcmplan', `featureUID`, 5 FROM `tblFeatures` WHERE `featureSlug` = 'g2ml.test.tcm.limit'",
        "INSERT INTO `tblLinksPageTemplates` (`templateSlug`, `templateName`, `templateHTML`, `isSystem`, `isActive`, `sortOrder`) VALUES ('g2ml-tcm', 'Live TCM design', '<p>live</p>', 1, 1, 990)",
    ];

    foreach ($statements as $statement) // Add each.
    {
        if ($db->query($statement) !== true) // It must work.
        {
            throw new RuntimeException($db->error); // Say why.
        }
    }
}

/**
 * Put rows straight into tblTestCopyValues.
 *
 * @param array<int, array{0: string, 1: string, 2: string, 3: string}> $rows  copy, kind, key, JSON.
 */
function g2mlTcm_plant(mysqli $db, array $rows): void
{
    $statement = $db->prepare('INSERT INTO `tblTestCopyValues` (`copyName`, `dataKind`, `rowKey`, `changedColumns`) VALUES (?, ?, ?, ?)'); // One row.

    foreach ($rows as [$copy, $kind, $key, $json]) // Each row.
    {
        $statement->bind_param('ssss', $copy, $kind, $key, $json); // Its values.
        $statement->execute(); // Saved.
    }

    $statement->close(); // Done.
}

/**
 * The number of activity log rows with this action.
 */
function g2mlTcm_logCount(mysqli $db, string $action): int
{
    $statement = $db->prepare('SELECT COUNT(*) FROM `tblActivityLog` WHERE `logAction` = ?'); // Count.
    $statement->bind_param('s', $action); // Which.
    $statement->execute(); // Asked.
    $count = (int) $statement->get_result()->fetch_row()[0]; // The number.
    $statement->close(); // Done.

    return $count; // It.
}

// Every reader the site uses for the six kinds, for the organisation "tcmorg".
const G2ML_TCM_READ = '
    loadSettingsCache();
    $out["setting"]  = getSetting("g2ml.test.tcm.name");
    $out["word"]     = __("g2ml.test.tcm.word");
    $out["newWord"]  = __("g2ml.test.tcm.added");
    $tier            = _g2ml_fetchOrgTierRow("tcmorg");
    $out["plan"]     = [$tier["tierName"], (int) $tier["maxLinks"]];
    $features        = _g2ml_pricingFetchFeatures();
    $out["feature"]  = null;
    foreach ($features as $feature) { if ($feature["featureSlug"] === "g2ml.test.tcm.other") { $out["feature"] = (int) $feature["defaultValueInt"]; } }
    $resolved        = g2ml_pricingResolveOrgTier("tcmorg");
    $out["values"]   = [$resolved["features"]["g2ml.test.tcm.limit"], $resolved["features"]["g2ml.test.tcm.other"]];
    $out["designs"]  = [];
    $designs         = g2ml_testCopySystemTemplates();
    if (g2ml_testCopyName() === null || !g2ml_testCopyHasDifferences("linkspage_design")) { $designs = dbSelect("SELECT `templateName` FROM `tblLinksPageTemplates` WHERE `isSystem` = 1 AND `isActive` = 1"); }
    foreach ($designs as $design) { if (str_contains((string) $design["templateName"], "TCM")) { $out["designs"][] = $design["templateName"]; } }
';

test('#158: saving each kind on a test copy writes only that copy\'s rows, leaves live alone, and the readers show it', function () use ($db): void
{
    g2mlTcm_prepare($db); // Live rows.
    $staff = g2mlGateTest_user($db, 'GlobalAdmin'); // Who makes the changes.

    try
    {
        g2mlTcm_plant($db, [['beta', 'plan', 'tcmplan', '{"tierName":"Beta TCM plan"}']]); // Beta's own value, which must survive.
        $before     = g2mlTcm_checksums($db); // Live before.
        $logsBefore = g2mlTcm_logCount($db, 'test_copy_value_changed'); // Records so far.

        // Run one save of each kind inside the alpha test copy, in a separate PHP process.
        $out = g2mlTcm_run('alpha', '
            $uid = ' . $staff['uid'] . ';
            $out["setting"] = g2ml_testCopyManageSave("setting", "System|g2ml.test.tcm.name", ["settingValue" => "alpha name"], $uid)["error"];
            $out["wording"] = g2ml_testCopyManageSave("wording", "en-GB|g2ml.test.tcm.word", ["translationValue" => "alpha word"], $uid)["error"];
            $out["added"]   = g2ml_testCopyManageSave("wording", "en-GB|g2ml.test.tcm.added", ["translationValue" => "only on alpha"], $uid)["error"];
            $out["plan"]    = g2ml_testCopyManageSave("plan", "TCMPLAN", tcm_posted("plan", "tcmplan", ["tierName" => "Alpha TCM plan", "maxLinks" => "20"]), $uid);
            $out["feature"] = g2ml_testCopyManageSave("feature", "g2ml.test.tcm.other", tcm_posted("feature", "g2ml.test.tcm.other", ["defaultValueInt" => "9"]), $uid)["error"];
            $out["value"]   = g2ml_testCopyManageSave("plan_feature", "tcmplan|g2ml.test.tcm.limit", tcm_posted("plan_feature", "tcmplan|g2ml.test.tcm.limit", ["valueInt" => "50"]), $uid)["error"];
            $out["newRow"]  = g2ml_testCopyManageSave("plan_feature", "tcmplan|g2ml.test.tcm.other", tcm_posted("plan_feature", "tcmplan|g2ml.test.tcm.other", ["valueInt" => "7"]), $uid)["error"];
            $out["design"]  = g2ml_testCopyManageSave("linkspage_design", "g2ml-tcm", tcm_posted("linkspage_design", "g2ml-tcm", ["templateName" => "Alpha TCM design", "templateHTML" => "<p>ALPHA-HTML-158</p>"]), $uid)["error"];
        ');

        assert_same(['setting' => '', 'wording' => '', 'added' => '', 'feature' => '', 'value' => '', 'newRow' => '', 'design' => ''], array_diff_key($out, ['plan' => true])); // Every save worked.
        assert_same(['', 'tcmplan', false], [$out['plan']['error'], $out['plan']['rowKey'], $out['plan']['followsLive']]); // Kept under live's spelling.
        assert_same($before, g2mlTcm_checksums($db), 'a live table changed'); // Live untouched.

        $kept = g2mlTcm_kept($db); // What is kept now.
        $alphaRows = array_values(array_filter($kept, static function (array $row): bool { return $row['copyName'] === 'alpha'; })); // Alpha's.
        assert_same(8, count($alphaRows)); // One per save.
        assert_same(9, count($kept)); // And beta's one.
        assert_true(in_array(['copyName' => 'beta', 'dataKind' => 'plan', 'rowKey' => 'tcmplan', 'changedColumns' => '{"tierName":"Beta TCM plan"}'], $kept, true), 'beta changed'); // Beta untouched.
        $plan = array_values(array_filter($alphaRows, static function (array $row): bool { return $row['dataKind'] === 'plan'; }))[0]; // Alpha's plan.
        assert_same(['tierName' => 'Alpha TCM plan', 'maxLinks' => 20], json_decode($plan['changedColumns'], true)); // Only what differs.

        $alpha = g2mlTcm_run('alpha', G2ML_TCM_READ); // The site's readers on alpha.
        assert_same('alpha name', $alpha['setting']); // Setting.
        assert_same(['alpha word', 'only on alpha'], [$alpha['word'], $alpha['newWord']]); // Wording, and a key live lacks.
        assert_same(['Alpha TCM plan', 20], $alpha['plan']); // Plan.
        assert_same(9, $alpha['feature']); // Feature.
        assert_same([50, 7], $alpha['values']); // Plan values, one with no live row.
        assert_same(['Alpha TCM design'], $alpha['designs']); // Design.

        foreach (['beta' => 'Beta TCM plan', 'live' => 'Live TCM plan'] as $other => $planName) // Neither sees alpha's values.
        {
            $seen = g2mlTcm_run($other, G2ML_TCM_READ); // Its readers.
            assert_same(['live name', 'live word', 'g2ml.test.tcm.added', $planName, 2, [5, 2], ['Live TCM design']], [$seen['setting'], $seen['word'], $seen['newWord'], $seen['plan'][0], $seen['feature'], $seen['values'], $seen['designs']], $other);
        }

        assert_same($logsBefore + 8, g2mlTcm_logCount($db, 'test_copy_value_changed')); // One record per save.
        $records = $db->query("SELECT `userUID`, `logData` FROM `tblActivityLog` WHERE `logAction` = 'test_copy_value_changed' ORDER BY `logUID` DESC LIMIT 8")->fetch_all(MYSQLI_ASSOC); // The records.
        $logs    = (string) json_encode($records); // As text.
        assert_false(str_contains($logs, 'ALPHA-HTML-158'), 'design HTML was written to the log'); // Never the HTML.
        assert_contains('Alpha TCM plan', $logs); // Other values are.
        assert_same(array_fill(0, 8, $staff['uid']), array_map('intval', array_column($records, 'userUID'))); // Who, every time.
    }
    finally
    {
        g2mlTcm_clean($db); // Tidy up.
    }
});

test('#158: a save that equals live follows live again, and keys or values that do not fit are refused', function () use ($db): void
{
    g2mlTcm_prepare($db); // Live rows.

    try
    {
        g2mlTcm_plant($db, [['alpha', 'plan', 'tcmplan', '{"maxLinks":20}'], ['alpha', 'setting', 'System|g2ml.test.tcm.count', '{"settingValue":"9"}']]); // Alpha differs.
        $before = g2mlTcm_checksums($db); // Live before.

        // Run, inside alpha, saves that match live (no change) and saves that must be refused.
        $out = g2mlTcm_run('alpha', '
            $save = function (string $kind, string $key, array $posted): string { return g2ml_testCopyManageSave($kind, $key, $posted, 0)["error"] . "/" . g2ml_testCopyManageSave($kind, $key, $posted, 0)["column"]; };
            $out["samePlan"]   = g2ml_testCopyManageSave("plan", "tcmplan", tcm_posted("plan", "tcmplan", ["maxLinks" => "10"]), 0)["followsLive"];
            $out["sameSwitch"] = g2ml_testCopyManageSave("setting", "System|g2ml.test.tcm.flag", ["settingValue" => "1"], 0)["followsLive"];
            $out["sameCount"]  = g2ml_testCopyManageSave("setting", "g2ml.test.tcm.count", ["settingValue" => "5"], 0)["followsLive"];
            $out["refusals"]   = [
                $save("setting", "System|security.g2ml_test_tcm", ["settingValue" => "x"]),
                $save("setting", "System|g2ml.test.tcm.secret", ["settingValue" => "x"]),
                $save("setting", "System|g2ml.test.tcm.nothing", ["settingValue" => "x"]),
                $save("setting", "System|g2ml.test.tcm.count", ["settingValue" => "many"]),
                $save("setting", "System|g2ml.test.tcm.flag", ["settingValue" => "yes"]),
                $save("wording", "xx-XX|g2ml.test.tcm.word", ["translationValue" => "x"]),
                $save("wording", "en-GB|not a key!", ["translationValue" => "x"]),
                $save("wording", "en-GB|g2ml.test.tcm.word", ["translationValue" => "   "]),
                $save("plan", "tcmnothing", tcm_posted("plan", "tcmplan", [])),
                $save("plan", str_repeat("a", 256), []),
                $save("plan", "tcmplan", tcm_posted("plan", "tcmplan", ["maxLinks" => "-1"])),
                $save("plan", "tcmplan", tcm_posted("plan", "tcmplan", ["tierName" => " "])),
                $save("plan", "tcmplan", tcm_posted("plan", "tcmplan", ["isActive" => "2"])),
                $save("feature", "g2ml.test.tcm.other", tcm_posted("feature", "g2ml.test.tcm.other", ["defaultValueJSON" => "{not json"])),
                $save("plan_feature", "tcmplan|g2ml.test.tcm.nothing", ["valueInt" => "1"]),
                $save("bogus", "x", []),
            ];
        ');

        assert_same([true, true, true], [$out['samePlan'], $out['sameSwitch'], $out['sameCount']]); // Each follows live.
        assert_same(['shared/', 'secret/', 'unknown_key/', 'invalid_value/settingValue', 'invalid_value/settingValue', 'unknown_language/',
            'bad_key/', 'invalid_value/translationValue', 'unknown_key/', 'key_too_long/', 'invalid_value/maxLinks', 'invalid_value/tierName',
            'invalid_value/isActive', 'invalid_value/defaultValueJSON', 'unknown_key/', 'unknown_kind/'], $out['refusals']); // Each refused for its reason.
        assert_same([], g2mlTcm_kept($db)); // Nothing kept: both rows now follow live, and nothing was added.
        assert_same($before, g2mlTcm_checksums($db), 'a live table changed'); // Live untouched.
    }
    finally
    {
        g2mlTcm_clean($db); // Tidy up.
    }
});

test('#158 review: Default-only settings keep live\'s type, values are stored trimmed, other capitals are replaced, and D-112 settings stay live\'s', function () use ($db): void
{
    g2mlTcm_prepare($db); // Live rows.

    try
    {
        $added = $db->query("INSERT INTO `tblSettings` (`settingID`, `settingScope`, `settingValue`, `settingDataType`, `isSensitive`) VALUES "
            . "('g2ml.test.tcm.dflag', 'Default', '1', 'boolean', 0), ('g2ml.test.tcm.djson', 'Default', '{\"a\":1}', 'json', 0), "
            . "('g2ml.test.tcm.dflag2', 'Default', '1', 'boolean', 0)"); // Settings live holds only as Default rows.
        assert_true($added, $db->error); // Added.
        g2mlTcm_plant($db, [
            ['alpha', 'plan', 'TCMPLAN ', '{"maxLinks":3}'], // Typed by hand with other capitals and a trailing space.
            ['alpha', 'setting', 'System|g2ml.test.tcm.dflag2', '{"settingValue":"0"}'], // Saved the generic way, under System.
            ['alpha', 'setting', 'System|shortcode.default_length', '{"settingValue":"3"}'], // A D-112 setting, planted.
            ['alpha', 'setting', 'System|g2ml.test.tcm.djson', '{"settingValue":"{\\"old\\":1}"}'], // An older System row that would outrank a Default save.
            ['alpha', 'wording', 'en-GB|g2ml.test.tcm.added', '{"translationValue":"first"}'], // A new key, first spelling.
        ]);
        $before = g2mlTcm_checksums($db); // Live before.

        $out = g2mlTcm_run('alpha', '
            $out["flag"]   = g2ml_testCopyManageSave("setting", "g2ml.test.tcm.dflag", ["settingValue" => "0"], 0);
            $out["json"]   = g2ml_testCopyManageSave("setting", "g2ml.test.tcm.djson", ["settingValue" => "{\"b\":2}"], 0)["error"];
            $out["count"]  = g2ml_testCopyManageSave("setting", "g2ml.test.tcm.count", ["settingValue" => " 7 "], 0)["error"];
            $out["plan"]   = g2ml_testCopyManageSave("plan", "tcmplan", tcm_posted("plan", "tcmplan", ["maxLinks" => "20"]), 0)["error"];
            $out["word"]   = g2ml_testCopyManageSave("wording", "EN-gb|G2ML.Test.TCM.Added", ["translationValue" => "second"], 0);
            $out["shared"] = [];
            foreach (["linkspage.adult_domains", "legal.terms_version", "shortcode.allowed_chars", "shortcode.default_length", "shortcode.anonymous_length",
                "cuercode.scan_source_param", "cuercode.scan_source_value", "captcha.turnstile_site_key", "captcha.recaptcha_site_key", "analytics.geoip_db_path"] as $id)
            {
                $out["shared"][] = g2ml_testCopyManageSave("setting", "System|" . $id, ["settingValue" => "x"], 0)["error"];
            }
            $listed = [];
            foreach (g2ml_testCopyManageSettings()["rows"] as $row) { $listed[$row["settingID"]] = [$row["key"], $row["shared"]]; }
            $out["listed"] = [$listed["g2ml.test.tcm.dflag"], $listed["shortcode.default_length"] ?? "absent"];
        ');
        assert_same(['', 'Default|g2ml.test.tcm.dflag', false], [$out['flag']['error'], $out['flag']['rowKey'], $out['flag']['followsLive']]); // Saved under live's scope.
        assert_same(['', '', ''], [$out['json'], $out['count'], $out['plan']]); // Saved.
        assert_same(array_fill(0, 10, 'shared'), $out['shared']); // Every one refused.
        assert_same(['', 'en-GB|g2ml.test.tcm.added'], [$out['word']['error'], $out['word']['rowKey']]); // The first spelling is kept.
        assert_true(in_array($out['listed'][1], ['absent', ['System|shortcode.default_length', true], ['Default|shortcode.default_length', true]], true), json_encode($out['listed'])); // Listed as live-only when live has it.
        assert_same(['Default|g2ml.test.tcm.dflag', false], $out['listed'][0]); // Changeable, under live's scope.

        $kept = []; // Alpha's rows by key.

        foreach (g2mlTcm_kept($db) as $row) // Each row.
        {
            $kept[$row['dataKind'] . ' ' . $row['rowKey']] = $row['changedColumns']; // Kept as stored.
        }

        assert_same('{"settingValue":"0"}', $kept['setting Default|g2ml.test.tcm.dflag']); // Default scope.
        assert_same('{"settingValue":"7"}', $kept['setting System|g2ml.test.tcm.count']); // Trimmed, as checked.
        assert_same('{"maxLinks":20}', $kept['plan tcmplan']); // The hand-typed key was replaced, not kept beside it.
        assert_false(isset($kept['plan TCMPLAN ']), 'the old spelling is still there'); // Gone.
        assert_false(isset($kept['setting System|g2ml.test.tcm.djson']), 'an older System row still outranks the Default save'); // Removed.
        assert_same('{"translationValue":"second"}', $kept['wording en-GB|g2ml.test.tcm.added']); // One row, first spelling, new words.

        $read = '
            loadSettingsCache();
            $out["flag"]   = getSetting("g2ml.test.tcm.dflag");
            $out["flag2"]  = getSetting("g2ml.test.tcm.dflag2");
            $out["json"]   = getSetting("g2ml.test.tcm.djson");
            $out["count"]  = getSetting("g2ml.test.tcm.count");
            $out["length"] = getSetting("shortcode.default_length", "none");
            $out["plan"]   = (int) _g2ml_fetchOrgTierRow("tcmorg")["maxLinks"];
            $out["word"]   = __("g2ml.test.tcm.added");
        ';
        $alpha = g2mlTcm_run('alpha', $read); // The site's readers on alpha.
        $live  = g2mlTcm_run('live', $read); // And on live.
        assert_same([false, false, ['b' => 2], 7, 20, 'second'], [$alpha['flag'], $alpha['flag2'], $alpha['json'], $alpha['count'], $alpha['plan'], $alpha['word']]); // Real switches off, real JSON, a number, the plan, the words as the code asks.
        assert_same([true, true, ['a' => 1], 5, 10], [$live['flag'], $live['flag2'], $live['json'], $live['count'], $live['plan']]); // Live unchanged.
        assert_same($live['length'], $alpha['length']); // D-112: always live's.
        assert_same($before, g2mlTcm_checksums($db), 'a live table changed'); // Live untouched.
    }
    finally
    {
        g2mlTcm_clean($db); // Tidy up.
    }
});

test('#158: resetting a row, a kind or the whole copy spares the other copies, and is recorded', function () use ($db): void
{
    g2mlTcm_prepare($db); // Live rows.
    $staff = g2mlGateTest_user($db, 'GlobalAdmin'); // Who resets.

    try
    {
        g2mlTcm_plant($db, [
            ['alpha', 'setting', 'System|g2ml.test.tcm.name', '{"settingValue":"a"}'], ['alpha', 'setting', 'Default|g2ml.test.tcm.name', '{"settingValue":"b"}'],
            ['alpha', 'setting', 'System|g2ml.test.tcm.count', '{"settingValue":"7"}'], ['alpha', 'plan', 'tcmplan', '{"maxLinks":3}'],
            ['alpha', 'wording', 'en-GB|g2ml.test.tcm.word', '{"translationValue":"w"}'], ['alpha', 'feature', 'g2ml.test.tcm.other', '{"isActive":0}'],
            ['beta', 'setting', 'System|g2ml.test.tcm.name', '{"settingValue":"beta"}'], ['rc', 'plan', 'tcmplan', '{"maxLinks":4}'],
        ]);
        $before     = g2mlTcm_checksums($db); // Live before.
        $logsBefore = g2mlTcm_logCount($db, 'test_copy_value_reset'); // Records so far.

        // Run resets inside alpha: one row, one whole kind, and all of its rows, plus wrong requests that must be refused.
        $out = g2mlTcm_run('alpha', '
            $uid = ' . $staff['uid'] . ';
            $out["row"]        = g2ml_testCopyManageReset("row", "setting", "System|g2ml.test.tcm.name", "", false, $uid);
            $out["unticked"]   = g2ml_testCopyManageReset("kind", "setting", "", "", false, $uid)["error"];
            $out["kind"]       = g2ml_testCopyManageReset("kind", "setting", "", "", true, $uid);
            $out["wrongName"]  = g2ml_testCopyManageReset("all", "", "", "beta", false, $uid)["error"];
            $out["noKind"]     = g2ml_testCopyManageReset("row", "bogus", "x", "", false, $uid)["error"];
            $out["all"]        = g2ml_testCopyManageReset("all", "", "", "  Alpha ", false, $uid);
        ');

        assert_same(['error' => '', 'removed' => 2, 'logged' => true], $out['row']); // Both scopes of the setting.
        assert_same('not_confirmed', $out['unticked']); // The tick is needed.
        assert_same(['error' => '', 'removed' => 1, 'logged' => true], $out['kind']); // The other setting.
        assert_same(['not_confirmed', 'unknown_kind'], [$out['wrongName'], $out['noKind']]); // Refused.
        assert_same(['error' => '', 'removed' => 3, 'logged' => true], $out['all']); // The rest of alpha's.
        assert_same([['copyName' => 'beta', 'dataKind' => 'setting', 'rowKey' => 'System|g2ml.test.tcm.name', 'changedColumns' => '{"settingValue":"beta"}'],
            ['copyName' => 'rc', 'dataKind' => 'plan', 'rowKey' => 'tcmplan', 'changedColumns' => '{"maxLinks":4}']], g2mlTcm_kept($db)); // Others untouched.
        assert_same($logsBefore + 3, g2mlTcm_logCount($db, 'test_copy_value_reset')); // Each reset recorded.
        assert_same($before, g2mlTcm_checksums($db), 'a live table changed'); // Live untouched.
    }
    finally
    {
        g2mlTcm_clean($db); // Tidy up.
    }
});

test('#158 D-071: with a damaged row saving is refused but the row can be removed; with the table gone nothing can be done', function () use ($db): void
{
    g2mlTcm_prepare($db); // Live rows.
    $migration = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_sql/migrations/053_test_copy_values.sql'); // The migration.
    $create    = substr($migration, (int) strpos($migration, 'CREATE TABLE IF NOT EXISTS')); // Its statement.

    try
    {
        g2mlTcm_plant($db, [['alpha', 'plan', 'tcmplan', 'broken'], ['alpha', 'wording', 'en-GB|g2ml.test.tcm.word', '{"translationValue":"w"}']]); // One damaged row.

        $out = g2mlTcm_run('alpha', '
            $state          = g2ml_testCopyManageState();
            $out["state"]   = [$state["tableAnswers"], $state["readable"], $state["damaged"], $state["rows"]["plan"]["tcmplan"]];
            $out["save"]    = g2ml_testCopyManageSave("setting", "System|g2ml.test.tcm.name", ["settingValue" => "x"], 0)["error"];
            $out["remove"]  = g2ml_testCopyManageReset("row", "plan", "tcmplan", "", false, 0)["error"];
            $GLOBALS["_g2ml_test_copy_cache"] = [];
            $out["after"]   = g2ml_testCopyManageState()["readable"];
            $out["saved"]   = g2ml_testCopyManageSave("setting", "System|g2ml.test.tcm.name", ["settingValue" => "x"], 0)["error"];
        ');
        assert_same([[true, false, 1, null], 'unreadable', '', true, ''], [$out['state'], $out['save'], $out['remove'], $out['after'], $out['saved']]); // Refused, removed, then allowed.
        assert_same(2, count(g2mlTcm_kept($db))); // The wording and the new setting.

        assert_true($db->query('RENAME TABLE `tblTestCopyValues` TO `tblTestCopyValues_tcm158`'), $db->error); // The table goes.
        $out = g2mlTcm_run('alpha', '
            $out["state"] = array_slice(g2ml_testCopyManageState(), 1, 2);
            $out["save"]  = g2ml_testCopyManageSave("setting", "System|g2ml.test.tcm.name", ["settingValue" => "y"], 0)["error"];
            foreach (["row", "kind", "all"] as $scope) { $out["reset"][] = g2ml_testCopyManageReset($scope, "wording", "en-GB|g2ml.test.tcm.word", "alpha", true, 0)["error"]; }
            $out["rows"]  = g2ml_testCopyManageRows("plan")[0]["changed"] ?? "none";
        ');
        assert_same(['state' => ['tableAnswers' => false, 'readable' => false], 'save' => 'unreadable', 'reset' => ['unreachable', 'unreachable', 'unreachable'], 'rows' => false], $out); // Nothing can be done; live values are listed.
    }
    finally
    {
        $db->query('DROP TABLE IF EXISTS `tblTestCopyValues`'); // In case it was made meanwhile.
        $db->query('RENAME TABLE `tblTestCopyValues_tcm158` TO `tblTestCopyValues`'); // Put back.
        $db->query($create); // Or made again if the rename never happened.
        g2mlTcm_clean($db); // Tidy up.
    }
});

test('#158: the live copy and an unmarked copy refuse everything and never ask for tblTestCopyValues', function () use ($db): void
{
    g2mlTcm_prepare($db); // Live rows.

    try
    {
        g2mlTcm_plant($db, [['alpha', 'plan', 'tcmplan', '{"maxLinks":3}']]); // A row that must stay.
        $body = '
            $out["state"]    = g2ml_testCopyManageState();
            $out["save"]     = g2ml_testCopyManageSave("plan", "tcmplan", ["maxLinks" => "1"], 0)["error"];
            $out["reset"]    = g2ml_testCopyManageReset("all", "", "", "alpha", true, 0)["error"];
            $out["lists"]    = [g2ml_testCopyManageSettings(), g2ml_testCopyManageLanguages(), g2ml_testCopyManageWordingSearch("en-GB", "", 1),
                g2ml_testCopyManageWordingChanged(), g2ml_testCopyManageWordingRow("en-GB|x"), g2ml_testCopyManageRows("plan"), g2ml_testCopyManageRows("plan_feature")];
            $out["links"]    = array_values(g2ml_testCopyManageTestAddresses());
            $out["queries"]  = count($GLOBALS["_g2ml_query_log"] ?? []);
            $out["asked"]    = str_contains(json_encode($GLOBALS["_g2ml_query_log"] ?? []), "tblTestCopyValues");
        ';

        foreach (['live', 'unknown'] as $channel) // Neither is a test copy.
        {
            $out = g2mlTcm_run($channel, $body); // Run it.
            assert_same(['copy' => null, 'tableAnswers' => false, 'readable' => false, 'rows' => [], 'damaged' => 0], $out['state'], $channel); // Nothing read.
            assert_same(['not_test_copy', 'not_test_copy'], [$out['save'], $out['reset']], $channel); // Refused.
            assert_same(array_fill(0, 7, false), $out['lists'], $channel); // No list.
            assert_same(['https://alpha.admin.go2my.link/staff/test-copy', 'https://beta.admin.go2my.link/staff/test-copy', 'https://rc.admin.go2my.link/staff/test-copy'], $out['links']); // The three addresses.
            assert_same([0, false], [$out['queries'], $out['asked']], $channel); // No query at all.
        }

        assert_same(1, count(g2mlTcm_kept($db))); // Alpha's row is still there.
    }
    finally
    {
        g2mlTcm_clean($db); // Tidy up.
    }
});

// ============================================================================
// The page
// ============================================================================

/**
 * Run with the temporary copy marked as given; afterwards unmarked again.
 */
function g2mlTcmPage_run(mysqli $db, string $channel, callable $test): void
{
    g2mlTcm_prepare($db); // Live rows.
    g2mlGateTest_mark($channel); // Which copy.

    try
    {
        $test(); // The test.
    }
    finally
    {
        g2mlGateTest_mark(''); // Back to unmarked.
        g2mlTcm_clean($db); // Tidy up.
    }
}

test('#158: only a global administrator, according to the database, may open the page', function () use ($db): void
{
    g2mlTcmPage_run($db, 'alpha', function () use ($db): void
    {
        $nobody = g2mlGateTest_request('admin', 'alpha.admin.go2my.link', G2ML_TCM_PAGE_PATH); // Not signed in.
        assert_false(str_contains($nobody['body'], 'tc_value') || str_contains($nobody['body'], 'g2ml.test.tcm.name'), 'signed out: ' . $nobody['status']); // Turned away.

        foreach ([['User', 'GlobalAdmin'], ['Admin', 'GlobalAdmin']] as $roles) // Demoted since signing in; the gate lets a named person in.
        {
            $person = g2mlGateTest_user($db, $roles[0]); // The database role.
            g2mlGateTest_name($db, $person['uid'], 'alpha'); // Allowed onto the test site.
            $cookie = 'G2ML_SESSION_ALPHA=' . g2mlGateTest_session($db, $person['uid'], $roles[1]); // The session role.
            $seen   = g2mlGateTest_request('admin', 'alpha.admin.go2my.link', G2ML_TCM_PAGE_PATH, [], $cookie); // The page.
            assert_same(403, $seen['status'], implode('/', $roles)); // Refused.
            assert_false(str_contains($seen['body'], 'tc_value') || str_contains($seen['body'], 'g2ml.test.tcm.name'), 'the page was shown to ' . implode('/', $roles)); // Nothing shown.

            $cookie = 'G2ML_SESSION_ALPHA=' . g2mlGateTest_session($db, $person['uid'], $roles[1]); // Signed in again (#368).
            $sent   = g2mlGateTest_request('admin', 'alpha.admin.go2my.link', G2ML_TCM_PAGE_PATH, ['action' => 'reset_all', 'copy_name' => 'alpha', '_csrf_token' => 'x'], $cookie); // Tried anyway.
            assert_same(403, $sent['status'], implode('/', $roles)); // Refused.
        }

        assert_same([], g2mlTcm_kept($db)); // Nothing written.
    });
});

test('#158: on the live copy the page only links to the test sites, and an unmarked copy is refused', function () use ($db): void
{
    $staff = g2mlGateTest_user($db, 'GlobalAdmin'); // The administrator.

    g2mlTcmPage_run($db, 'live', function () use ($db, $staff): void
    {
        g2mlTcm_plant($db, [['alpha', 'plan', 'tcmplan', '{"maxLinks":3}']]); // A test site's row.
        $cookie = 'G2ML_SESSION=' . g2mlGateTest_session($db, $staff['uid'], 'GlobalAdmin'); // Signed in on live.
        $page   = g2mlGateTest_request('admin', 'admin.go2my.link', G2ML_TCM_PAGE_PATH, [], $cookie); // The page.
        assert_same(200, $page['status']); // Shown.
        assert_contains('https://alpha.admin.go2my.link/staff/test-copy', $page['body']); // Alpha.
        assert_contains('https://beta.admin.go2my.link/staff/test-copy', $page['body']); // Beta.
        assert_contains('https://rc.admin.go2my.link/staff/test-copy', $page['body']); // Release candidate.
        assert_false(str_contains($page['body'], 'name="action"') || str_contains($page['body'], 'g2ml.test.tcm.name'), 'a form or a value was shown on live'); // Links only.
        assert_contains('Cache-Control: no-store', $page['headers']); // Not kept.
        assert_false(str_contains($page['body'], 'Staff: this test site'), 'the menu offers the page on live'); // The menu entry is for test sites.

        $cookie = 'G2ML_SESSION=' . g2mlGateTest_session($db, $staff['uid'], 'GlobalAdmin'); // A fresh sign-in.
        $sent   = g2mlGateTest_request('admin', 'admin.go2my.link', G2ML_TCM_PAGE_PATH, ['action' => 'reset_all', 'copy_name' => 'alpha', '_csrf_token' => 'x'], $cookie); // Tried anyway.
        assert_same(403, $sent['status']); // Refused.
        assert_same(1, count(g2mlTcm_kept($db))); // The test site's row is still there.
    });

    g2mlTcmPage_run($db, '', function () use ($db, $staff): void
    {
        $cookie = 'G2ML_SESSION=' . g2mlGateTest_session($db, $staff['uid'], 'GlobalAdmin'); // Signed in.
        $page   = g2mlGateTest_request('admin', 'admin.go2my.link', G2ML_TCM_PAGE_PATH, [], $cookie); // The page.
        assert_same(403, $page['status']); // Refused.
        assert_contains('not marked as live or as a test site', $page['body']); // Says why.
        assert_false(str_contains($page['body'], 'name="action"'), 'a form was shown on an unmarked copy'); // No form.
    });
});

test('#158: on a test copy the page saves through its form, redirects, and resets with the typed name', function () use ($db): void
{
    $staff = g2mlGateTest_user($db, 'GlobalAdmin'); // The administrator.

    g2mlTcmPage_run($db, 'alpha', function () use ($db, $staff): void
    {
        g2mlTcm_plant($db, [['beta', 'plan', 'tcmplan', '{"maxLinks":4}']]); // Beta's row.
        $before = g2mlTcm_checksums($db); // Live before.
        $cookie = 'G2ML_SESSION_ALPHA=' . g2mlGateTest_session($db, $staff['uid'], 'GlobalAdmin'); // Signed in on alpha.

        $page = g2mlGateTest_request('admin', 'alpha.admin.go2my.link', G2ML_TCM_PAGE_PATH, [], $cookie); // The page.
        assert_same(200, $page['status']); // Shown.
        assert_contains('This is the Alpha test site.', $page['body']); // Which site.
        assert_contains('g2ml.test.tcm.name', $page['body']); // A setting.
        assert_contains('Live TCM plan', $page['body']); // A plan.
        assert_contains('Live only: the same on every site', $page['body']); // Shared settings are shown as live's (D-112).
        $wording = g2mlGateTest_request('admin', 'alpha.admin.go2my.link', G2ML_TCM_PAGE_PATH . '&edit=wording&key=' . rawurlencode('en-GB|g2ml.test.tcm.word'), [], $cookie); // A wording form.
        assert_contains('name="tc_value[translationValue]"', $wording['body']); // Open.
        assert_contains('markup and scripts in them run', $wording['body']); // With the warning.
        assert_contains('Cache-Control: no-store', $page['headers']); // Not kept.
        assert_contains('Staff: this test site', $page['body']); // The menu entry.
        assert_false(str_contains($page['body'], '<fieldset disabled>') || str_contains($page['body'], '<fieldset class="d-inline" disabled>'), 'a form is switched off'); // Everything usable.

        $edit  = g2mlGateTest_request('admin', 'alpha.admin.go2my.link', G2ML_TCM_PAGE_PATH . '&edit=plan&key=tcmplan', [], $cookie); // The plan's form.
        $token = g2mlGateTest_token($edit['body'], 'name="action" value="save"', 'name="key" value="tcmplan"'); // Its token.
        assert_true($token !== '', 'no token for the plan form'); // Found.
        $fields = ['action' => 'save', 'kind' => 'plan', 'key' => 'tcmplan', '_csrf_token' => $token, 'tc_value' => [
            'tierName' => 'Web TCM plan', 'maxLinks' => '25', 'maxCustomDomains' => '', 'maxAPIRequestsPerDay' => '', 'maxLinksPages' => '',
            'hasAdvancedRedirects' => '0', 'hasAnalytics' => '0', 'hasQRCodes' => '0', 'hasAPIAccess' => '0', 'hasPrioritySupport' => '0',
            'hasCustomHTML' => '0', 'sortOrder' => '950', 'isActive' => '1']]; // The form, two boxes changed.
        $saved = g2mlGateTest_request('admin', 'alpha.admin.go2my.link', G2ML_TCM_PAGE_PATH, $fields, $cookie); // Sent.
        assert_same(303, $saved['status'], $saved['body']); // Saved, then redirected.
        $shown = g2mlGateTest_request('admin', 'alpha.admin.go2my.link', G2ML_TCM_PAGE_PATH, [], $cookie); // The result.
        assert_contains('Saved. tcmplan has its own value on this test site.', $shown['body']); // Says so.
        assert_same(['tierName' => 'Web TCM plan', 'maxLinks' => 25], json_decode((string) $db->query("SELECT `changedColumns` FROM `tblTestCopyValues` WHERE `copyName` = 'alpha'")->fetch_row()[0], true)); // Kept.

        $refused = g2mlGateTest_request('admin', 'alpha.admin.go2my.link', G2ML_TCM_PAGE_PATH, array_merge($fields, ['_csrf_token' => 'forged', 'tc_value' => array_merge($fields['tc_value'], ['maxLinks' => '99'])]), $cookie); // Forged.
        assert_same(200, $refused['status']); // Shown again.
        assert_same(25, json_decode((string) $db->query("SELECT `changedColumns` FROM `tblTestCopyValues` WHERE `copyName` = 'alpha'")->fetch_row()[0], true)['maxLinks']); // Unchanged.

        $addToken = g2mlGateTest_token($shown['body'], 'value="add_wording"'); // The add form's token.
        $added    = g2mlGateTest_request('admin', 'alpha.admin.go2my.link', G2ML_TCM_PAGE_PATH, ['action' => 'add_wording', 'wording_locale' => 'en-GB', 'wording_key' => 'not a key', 'tc_value' => ['translationValue' => 'TYPED-WORDS-158'], '_csrf_token' => $addToken], $cookie); // A key that cannot be one.
        assert_contains('A new key may hold only letters', $added['body']); // Says why.
        assert_contains('value="not a key"', $added['body']); // The key typed is put back.
        assert_contains('TYPED-WORDS-158</textarea>', $added['body']); // And the words.

        $bad = g2mlGateTest_request('admin', 'alpha.admin.go2my.link', G2ML_TCM_PAGE_PATH, array_merge($fields, ['_csrf_token' => g2mlGateTest_token($shown['body'], 'value="reset_all"'), 'action' => 'reset_all', 'copy_name' => 'beta']), $cookie); // The wrong name.
        assert_contains('Type the test site&#039;s name, alpha, exactly', $bad['body']); // Says what to do.
        assert_same(2, count(g2mlTcm_kept($db))); // Nothing removed.

        $reset = g2mlGateTest_request('admin', 'alpha.admin.go2my.link', G2ML_TCM_PAGE_PATH, ['action' => 'reset_all', 'copy_name' => 'alpha', '_csrf_token' => g2mlGateTest_token($bad['body'], 'value="reset_all"')], $cookie); // The right name.
        assert_same(303, $reset['status']); // Done, then redirected.
        assert_contains('Rows removed: 1.', g2mlGateTest_request('admin', 'alpha.admin.go2my.link', G2ML_TCM_PAGE_PATH, [], $cookie)['body']); // Says so.
        assert_same([['copyName' => 'beta', 'dataKind' => 'plan', 'rowKey' => 'tcmplan', 'changedColumns' => '{"maxLinks":4}']], g2mlTcm_kept($db)); // Beta untouched.
        assert_same($before, g2mlTcm_checksums($db), 'a live table changed'); // Live untouched.
    });
});

test('#158 D-071: the page warns in red and switches its forms off when the values cannot be read', function () use ($db): void
{
    $staff     = g2mlGateTest_user($db, 'GlobalAdmin'); // The administrator.
    $migration = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_sql/migrations/053_test_copy_values.sql'); // The migration.
    $create    = substr($migration, (int) strpos($migration, 'CREATE TABLE IF NOT EXISTS')); // Its statement.

    g2mlTcmPage_run($db, 'alpha', function () use ($db, $staff, $create): void
    {
        g2mlTcm_plant($db, [['alpha', 'plan', 'tcmplan', 'broken']]); // A damaged row.
        $cookie = 'G2ML_SESSION_ALPHA=' . g2mlGateTest_session($db, $staff['uid'], 'GlobalAdmin'); // Signed in on alpha.
        $page   = g2mlGateTest_request('admin', 'alpha.admin.go2my.link', G2ML_TCM_PAGE_PATH, [], $cookie); // The page.
        assert_contains('cannot read some of its own values', $page['body']); // The page's warning.
        assert_contains('alert-danger', $page['body']); // In red.
        assert_contains('cannot be read', $page['body']); // The row is named.
        assert_contains('<fieldset class="card-body" disabled>', g2mlGateTest_request('admin', 'alpha.admin.go2my.link', G2ML_TCM_PAGE_PATH . '&edit=plan&key=tcmplan', [], $cookie)['body']); // The edit form is off.

        $token  = g2mlGateTest_token($page['body'], 'name="action" value="follow"', 'name="key" value="tcmplan"'); // The remove button's token.
        assert_true($token !== '', 'no remove button for the damaged row'); // There is one.
        $remove = g2mlGateTest_request('admin', 'alpha.admin.go2my.link', G2ML_TCM_PAGE_PATH, ['action' => 'follow', 'kind' => 'plan', 'key' => 'tcmplan', '_csrf_token' => $token], $cookie); // Removed.
        assert_same(303, $remove['status']); // Done.
        assert_same([], g2mlTcm_kept($db)); // Gone.

        assert_true($db->query('RENAME TABLE `tblTestCopyValues` TO `tblTestCopyValues_tcmp158`'), $db->error); // The table goes.

        try
        {
            $page = g2mlGateTest_request('admin', 'alpha.admin.go2my.link', G2ML_TCM_PAGE_PATH, [], $cookie); // The page.
            assert_same(200, $page['status']); // Still shown, with live values.
            assert_contains('cannot reach its own values', $page['body']); // The warning.
            assert_contains('Live TCM plan', $page['body']); // Live values.
            assert_true(substr_count($page['body'], '<fieldset disabled>') >= 2, 'the forms are not switched off'); // Off.
        }
        finally
        {
            $db->query('DROP TABLE IF EXISTS `tblTestCopyValues`'); // In case it was made meanwhile.
            $db->query('RENAME TABLE `tblTestCopyValues_tcmp158` TO `tblTestCopyValues`'); // Put back.
            $db->query($create); // Or made again if the rename never happened.
        }
    });
});
