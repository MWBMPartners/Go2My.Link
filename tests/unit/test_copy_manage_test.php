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
 * 🧪 Unit tests — the staff page for a test site's own values (#158)
 * ============================================================================
 *
 * Without a database: how typed values are read and compared with live
 * (web/_functions/test_copy_manage.php), that the page asks the database who
 * the administrator is and does nothing on the live copy, that it writes no
 * table but tblTestCopyValues and the activity log, its menu entry, and that
 * its words are seeded with the English in the code. Saving, resetting and the
 * page itself are tested against a database in
 * tests/integration/test_copy_manage_test.php.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #158
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

require_once dirname(__DIR__, 2) . '/web/_functions/activity_logger.php'; // The staff actions.
require_once dirname(__DIR__, 2) . '/web/_functions/request_input.php'; // The list fields.

const G2ML_TCM_UNIT_PAGE = '/web/Go2My.Link/_admin/public_html/pages/staff/test-copy/index.php'; // The page, from the repository's top.

/**
 * Run PHP code with test_copy_manage.php loaded, in a separate process, and
 * return what it puts in $out. A separate process because that file loads the
 * settings layer, which this database-free runner must not have
 * (tests/unit/security_ssrf_host_guard_test.php checks that).
 *
 * @param  string $body  PHP code filling $out.
 * @return array
 */
function g2mlTcmUnit_run(string $body): array
{
    $web    = dirname(__DIR__, 2) . '/web/_functions/'; // The real code.
    $script = '<?php' . "\n"; // The program text.

    foreach (['security.php', 'main_site_url.php', 'test_copy_manage.php'] as $file) // What it needs.
    {
        $script .= 'require_once ' . var_export($web . $file, true) . ';' . "\n"; // Load it.
    }

    $script .= '$out = [];' . "\n" . $body . "\n" . 'echo "\nRESULT:" . json_encode($out);' . "\n"; // Run, then print.
    $path    = (string) tempnam(sys_get_temp_dir(), 'g2mltcmu'); // A throwaway file.
    file_put_contents($path, $script); // Saved.
    $lines = []; // Its output.
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($path) . ' 2>&1', $lines, $exit); // Run it.
    unlink($path); // Removed.
    $last = (string) end($lines); // The result line.
    assert_true($exit === 0 && str_starts_with($last, 'RESULT:'), 'The child process failed: ' . implode("\n", $lines)); // It ran.

    return (array) json_decode(substr($last, 7), true); // What it found.
}

test('#158: typed values are read by what each column may hold, and empty means none only where allowed', function (): void
{
    $cases = [ // [column, type, typed, expected ok, expected value]
        ['maxLinks', 'number_or_none', '', true, null], ['maxLinks', 'number_or_none', ' 25 ', true, 25],
        ['maxLinks', 'number_or_none', '-1', false, null], ['maxLinks', 'number_or_none', '2.5', false, null],
        ['sortOrder', 'number', '', false, null], ['sortOrder', 'number', '0', true, 0],
        ['sortOrder', 'number', str_repeat('9', 19), false, null],
        ['isActive', 'flag', '1', true, 1], ['isActive', 'flag', '0', true, 0], ['isActive', 'flag', '', false, null], ['isActive', 'flag', 'yes', false, null],
        ['valueBoolean', 'flag_or_none', '', true, null], ['valueBoolean', 'flag_or_none', '2', false, null],
        ['tierName', 'text', '  ', false, null], ['tierName', 'text', 'Pro', true, 'Pro'], ['tierName', 'text', str_repeat('x', 101), false, null],
        ['templateHTML', 'text', "  <p>\n</p> ", true, "  <p>\n</p> "], ['templateCSS', 'text_or_none', ' ', true, null],
        ['valueJSON', 'text_or_none', '{"a":1}', true, '{"a":1}'], ['valueJSON', 'text_or_none', '{bad', false, null],
        ['quotaPeriod', 'text_or_none', ' month ', true, 'month'], ['quotaPeriod', 'text_or_none', 'year', false, null],
        ['x', 'unknown_type', '1', false, null],
    ];

    $out = g2mlTcmUnit_run('foreach (' . var_export($cases, true) . ' as $case) { $out[] = g2ml_testCopyManageParseColumn($case[0], $case[1], $case[2]); }
        $out[] = g2ml_testCopyManageParseColumn("tierName", "text", "\xC3\x28");'); // Each case, then text that is not UTF-8.

    foreach ($cases as $index => [$column, $type, $typed, $ok, $value]) // Each case.
    {
        assert_same(['ok' => $ok, 'value' => $value], $out[$index], $column . ' ' . $type . ' ' . var_export($typed, true)); // As expected.
    }

    assert_same(['ok' => false, 'value' => null], $out[count($cases)]); // Not valid text.
});

// Run the plan-diff helpers in a separate PHP process and keep the answers.
test('#158: only the columns that differ from live are kept, and a plan value live lacks starts from "not unlimited"', function (): void
{
    $out = g2mlTcmUnit_run('
        $live   = ["tierName" => "Free", "maxLinks" => "50", "hasAnalytics" => "0", "maxCustomDomains" => null, "tierID" => "free"];
        $parsed = ["tierName" => "Free", "maxLinks" => 60, "hasAnalytics" => 0, "maxCustomDomains" => null, "tierID" => "other"];
        $out["plan"]    = g2ml_testCopyManageDiffering("plan", $live, $parsed);
        $out["new"]     = g2ml_testCopyManageDiffering("plan_feature", null, ["valueBoolean" => null, "valueInt" => 7, "valueString" => null, "valueJSON" => null, "isUnlimited" => 0]);
        $out["columns"] = g2ml_testCopyManageChangedColumns("plan", ["maxLinks" => "1"] + $live, ["maxLinks" => 2] + $live);
    ');

    assert_same(['maxLinks' => 60], $out['plan']); // The identifier is never kept.
    assert_same(['valueInt' => 7], $out['new']); // Only the number.
    assert_same(['maxLinks'], $out['columns']); // The listed difference.
});

test('#158: a setting is checked against live\'s type and allowed values, and "the same" means the same once read', function (): void
{
    $fits = [ // [value, type, allowed, expected]
        ['12', 'integer', null, true], ['-3', 'integer', null, true], ['1.5', 'integer', null, false], ['x', 'integer', null, false],
        ['1.5', 'float', null, true], ['INF', 'float', null, false], ['1', 'boolean', null, true], ['true', 'boolean', null, false],
        ['{"a":1}', 'json', null, true], ['{', 'json', null, false], ['', 'url', null, true], ['https://go2my.link/x', 'url', null, true],
        ['not a url', 'url', null, false], ['', 'email', null, true], ['a@example.com', 'email', null, true], ['nope', 'email', null, false],
        ['anything', 'string', null, true], ['anything', null, null, true], ['b', 'string', "a\nb\r\nc", true], ['d', 'string', "a\nb", false],
        [str_repeat('x', 65536), 'string', null, false],
    ];

    // Run the setting-fit, setting-same and setting-in-use helpers in a separate PHP process and keep the answers.
    $out = g2mlTcmUnit_run('foreach (' . var_export($fits, true) . ' as $case) { $out["fits"][] = g2ml_testCopyManageSettingFits($case[0], $case[1], $case[2]); }
        $out["same"]  = [g2ml_testCopyManageSettingSame("1", "true", "boolean"), g2ml_testCopyManageSettingSame("05", "5", "integer"),
            g2ml_testCopyManageSettingSame("", null, "string"), g2ml_testCopyManageSettingSame("a", "A", "string")];
        $out["inUse"] = [g2ml_testCopyManageSettingInUse(["Default" => "d", "System" => "s"]), g2ml_testCopyManageSettingInUse(["Default" => "d", "System" => null]),
            g2ml_testCopyManageSettingInUse([])];
    ');

    foreach ($fits as $index => [$value, $type, $allowed, $expected]) // Each case.
    {
        assert_same($expected, $out['fits'][$index], var_export([substr($value, 0, 20), $type, $allowed], true)); // As expected.
    }

    assert_same([true, true, false, false], $out['same']); // The same switch, the same number; live has none; capitals matter in text.
    assert_same(['s', 'd', null], $out['inUse']); // System first, then Default.
});

// Run the wording-key check and the form-name helper in a separate PHP process and keep the answers.
test('#158: a new wording key looks like the code\'s keys, and every row\'s form has its own short token name', function (): void
{
    $out = g2mlTcmUnit_run('
        $out["good"]   = g2ml_testCopyManageWordingKeyLooksValid("home.hero_title-2");
        foreach (["", "has space", "pipe|key", "semi;colon", str_repeat("a", 256)] as $key) { $out["bad"][] = g2ml_testCopyManageWordingKeyLooksValid($key); }
        $out["first"]  = g2ml_testCopyManageFormName("save", "plan", "free");
        $out["second"] = g2ml_testCopyManageFormName("save", "plan", "pro");
        $out["all"]    = g2ml_testCopyManageFormName("reset_all", "", "");
    ');

    assert_true($out['good']); // A normal key.
    assert_same([false, false, false, false, false], $out['bad']); // Not keys.
    assert_true($out['first'] !== $out['second'] && str_starts_with($out['first'], 'test_copy_save_plan_') && strlen($out['first']) === strlen('test_copy_save_plan_') + 16, $out['first']); // Different, short.
    assert_same('test_copy_reset_all', $out['all']); // The whole copy.
    assert_true(in_array('tc_value', G2ML_LIST_POST_FIELDS, true)); // The form's boxes arrive as a list.
});

// Run the test-site address and page-link helpers in a separate PHP process and keep the answers.
test('#158: the live copy links to the three test sites\' pages, built from the copies\' own addresses', function (): void
{
    $out = g2mlTcmUnit_run('
        $out["links"] = g2ml_testCopyManageTestAddresses();
        $out["urls"]  = [g2ml_testCopyManagePageURL(["view" => "", "wq" => ""]), g2ml_testCopyManagePageURL(["view" => "changed", "wq" => "a b"])];
    ');

    assert_same(['alpha' => 'https://alpha.admin.go2my.link/staff/test-copy', 'beta' => 'https://beta.admin.go2my.link/staff/test-copy',
        'rc' => 'https://rc.admin.go2my.link/staff/test-copy'], $out['links']); // All three.
    assert_same(['/staff/test-copy', '/staff/test-copy?view=changed&wq=a%20b'], $out['urls']); // Nothing to add; then escaped.
});

test('#158: the page asks the database who the administrator is, and does nothing of the test values on live', function (): void
{
    $page = (string) file_get_contents(dirname(__DIR__, 2) . G2ML_TCM_UNIT_PAGE); // The page.

    assert_contains('$staffUID = g2ml_signedInGlobalAdminUID();', $page); // The database check.
    assert_contains("header('Cache-Control: no-store, private');", $page); // Never kept.
    $admin = strpos($page, '$staffUID = g2ml_signedInGlobalAdminUID();'); // Who first.
    $copy  = strpos($page, 'if ($copyName === null) // Not a test copy.'); // Then which copy.
    $token = strpos($page, 'g2ml_validateCSRFToken('); // Then the token.
    assert_true($admin !== false && $copy !== false && $token !== false && $admin < $copy && $copy < $token, 'checked in the wrong order'); // In that order.

    $liveBranch = substr($page, $copy, (int) strpos($page, '// A test copy', $copy) - $copy); // What live and unmarked copies run.
    preg_match_all('/g2ml_testCopyManage[A-Za-z]+/', $liveBranch, $calls); // The manage functions it calls.
    assert_same(['g2ml_testCopyManageTestAddresses', 'g2ml_testCopyManageCopyLabel'], array_values(array_unique($calls[0]))); // Only the links.
    assert_contains('return; // Nothing below runs: no test value is read or written.', $liveBranch); // And it stops.
    assert_false(str_contains($page, 'dbSelect') || str_contains($page, 'dbInsert') || str_contains($page, 'dbUpdate') || str_contains($page, 'dbDelete'), 'the page queries the database itself'); // Through the functions only.
});

test('#158: the functions write only tblTestCopyValues and the activity log', function (): void
{
    $code = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/test_copy_manage.php'); // The functions.
    preg_match_all('/\b(INSERT\s+(?:IGNORE\s+)?INTO|UPDATE|DELETE\s+FROM|REPLACE\s+INTO)\s+`?([A-Za-z_]+)/i', $code, $writes); // Every write in SQL.
    assert_same(['tblTestCopyValues'], array_values(array_unique($writes[2]))); // Only that table.
    assert_false(str_contains($code, 'dbInsert(') || str_contains($code, 'dbUpdate('), 'a direct insert or update'); // No other writer.
    preg_match_all('/\b(setSetting|g2ml_testCopyWrite|g2ml_testCopyRemove|logActivity)\(/', $code, $writers); // The writers it calls.
    $names = array_values(array_unique($writers[1])); // Each writer once.
    sort($names); // A steady order.
    assert_same(['g2ml_testCopyRemove', 'g2ml_testCopyWrite', 'logActivity', 'setSetting'], $names); // Only these.
    assert_contains("logActivity('test_copy_value_changed'", $code); // Changes are recorded.
    assert_contains("logActivity('test_copy_value_reset'", $code); // Resets too.
    assert_true(in_array('test_copy_value_changed', g2ml_activityStaffActions(), true) && in_array('test_copy_value_reset', g2ml_activityStaffActions(), true)); // Always recorded.
    assert_contains("const G2ML_TEST_COPY_MANAGE_UNLISTED_COLUMNS = ['templateHTML', 'templateCSS'];", $code); // Design HTML never reaches the log.
});

test('#158: the menu offers the page to a global administrator on a test site only', function (): void
{
    $nav = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_includes/nav.php'); // The menu.
    $at  = strpos($nav, "g2ml_currentSiteURL('admin', '/staff/test-copy')"); // The link.
    assert_true($at !== false, 'no menu entry'); // There.
    $line = substr($nav, (int) strrpos(substr($nav, 0, $at), '<?php if ('), $at - (int) strrpos(substr($nav, 0, $at), '<?php if (')); // Its condition.
    assert_contains('g2ml_testCopyName() !== null', $line); // Test sites only.
    assert_contains("hasMinimumRole(\$_SESSION['user_role'], 'GlobalAdmin')", $line); // Global administrators only.
    assert_contains("__('nav.staff_test_copy')", $nav); // Its words.
});

test('#158: every word of the page is in seed 121 with the English in the code', function (): void
{
    $root = dirname(__DIR__, 2); // The repository.
    $seed = (string) file_get_contents($root . '/web/_sql/seeds/121_test_copy_values_words.sql'); // The seed.
    $code = (string) file_get_contents($root . '/web/_functions/test_copy_manage.php') . (string) file_get_contents($root . G2ML_TCM_UNIT_PAGE); // The code.

    preg_match_all("/g2ml_words\\('(test_copy_manage\\.[a-z_]+)', '((?:[^'\\\\]|\\\\.)*)'/", $code, $uses, PREG_SET_ORDER); // Every use.
    assert_true(count($uses) > 100, 'Too few words found: ' . count($uses)); // The search works.
    assert_same(count($uses), substr_count($code, "g2ml_words('"), 'A word was not recognised'); // All of them.

    $keys = ['nav.staff_test_copy' => true]; // The menu entry.
    assert_contains("('en-GB', 'nav.staff_test_copy', 'Staff: this test site''s values', 'Main navigation', 1)", $seed); // Seeded.

    foreach ($uses as $use) // Each use.
    {
        $english = str_replace("\\'", "'", $use[2]); // The text.
        $keys[$use[1]] = true; // Seen.
        assert_contains("('en-GB', '" . $use[1] . "', '" . str_replace("'", "''", $english) . "', 'Staff: test site values', 1)", $seed, $use[1]); // Seeded the same.
    }

    assert_same(count($keys), substr_count($seed, "('en-GB', '"), 'Seed 121 holds words no code uses'); // Nothing extra.
    assert_false((bool) preg_match('/^\s*(UPDATE|DELETE|REPLACE)\b/mi', $seed), 'Seed 121 changes existing rows'); // Adds only.
});

test('#158: the new files use no shorthand', function (): void
{
    $root = dirname(__DIR__, 2); // The repository.

    foreach (['/web/_functions/test_copy_manage.php', G2ML_TCM_UNIT_PAGE] as $file) // Both.
    {
        $previous = ''; // The last token that is not space or a comment.

        foreach (token_get_all((string) file_get_contents($root . $file)) as $token) // Each token.
        {
            if (is_array($token)) // A named token.
            {
                assert_false(in_array($token[0], [T_COALESCE, T_COALESCE_EQUAL, T_MATCH, T_ENDIF, T_ENDFOREACH, T_ENDWHILE, T_ENDFOR, T_ENDSWITCH, T_OPEN_TAG_WITH_ECHO], true), $file . ' line ' . $token[2]); // Banned.

                if (!in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) // Real code.
                {
                    $previous = $token[1]; // Remember it.
                }
            }
            else // A single character.
            {
                assert_false($token === '?' && !in_array($previous, ['(', ',', ':'], true), 'A ternary "?" in ' . $file); // No ternary.
                $previous = $token; // Remember it.
            }
        }
    }
});
