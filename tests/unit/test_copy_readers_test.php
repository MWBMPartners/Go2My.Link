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
 * 🧪 Unit tests — every reader of a table a test copy may change (#158)
 * ============================================================================
 *
 * A test copy keeps its own wording, plans, features and LinksPage designs. A
 * new query on those tables that does not lay the copy's changes on top would
 * silently show live values, so this list must be updated on purpose.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

require_once dirname(__DIR__, 2) . '/web/_functions/test_copy.php'; // The code under test.

/**
 * Count the places each PHP or procedure file reads those tables, comments ignored.
 *
 * @return array  "file table" => count.
 */
function g2mlReaders_find(): array
{
    $web   = dirname(__DIR__, 2) . '/web/'; // The code.
    $found = []; // What was found.

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web, FilesystemIterator::SKIP_DOTS)) as $entry) // Every file.
    {
        $name = substr($entry->getPathname(), strlen($web)); // Its path under web/.
        $isProcedure = str_starts_with($name, '_sql/procedures/'); // A stored procedure.

        if (str_starts_with($name, '_libraries/') || ($entry->getExtension() !== 'php' && !$isProcedure)) // Not our code.
        {
            continue; // Skip it.
        }

        $code = (string) file_get_contents($entry->getPathname()); // Its text.

        if ($isProcedure) // SQL comments.
        {
            $code = (string) preg_replace('/--.*$/m', '', $code); // Remove them.
        }
        else // PHP comments.
        {
            $text = ''; // The code without them.

            foreach (token_get_all($code) as $token) // Each piece.
            {
                if (!is_array($token)) // A single character.
                {
                    $text .= $token; // Keep it.
                }
                elseif ($token[0] !== T_COMMENT && $token[0] !== T_DOC_COMMENT) // Not a comment.
                {
                    $text .= $token[1]; // Keep it.
                }
            }

            $code = $text; // Search this.
        }

        preg_match_all('/\b(?:FROM|JOIN)\s+`?(tblTranslations|tblSubscriptionTiers|tblFeatures|tblTierFeatures|tblLinksPageTemplates)\b/i', $code, $matches); // Each read.

        foreach ($matches[1] as $table) // Count them.
        {
            $key = $name . ' ' . $table; // File and table.

            if (!isset($found[$key])) // First one.
            {
                $found[$key] = 0; // Start counting.
            }

            $found[$key]++; // One more.
        }
    }

    ksort($found); // A steady order.

    return $found; // The list.
}

test('#158: every query on the tables a test copy may change is known, so a new reader is noticed', function (): void
{
    $expected = [ // Each of these lays a test copy's changes over what it reads. Add a new one only once it does.
        '_functions/entitlements.php tblSubscriptionTiers' => 3, // The organisation's plan, and the first plan twice.
        '_functions/i18n.php tblTranslations' => 1, // Page wording.
        '_functions/linkspage_manage.php tblLinksPageTemplates' => 3, // The design picker, its check, and live's check on a test copy.
        '_functions/org.php tblSubscriptionTiers' => 1, // getOrganisation().
        '_functions/pricing.php tblFeatures' => 2, // The feature list, live and test copy.
        '_functions/pricing.php tblTierFeatures' => 1, // A plan's values (overlaid by the resolver).
        // The upgrade engine's "wording" check asks whether a seed's row is in the
        // database itself, so it reads the real table on purpose and never an overlay (#383, W4).
        '_functions/setup/plan_engine.php tblTranslations' => 1, // The wording probe.
        '_functions/test_copy.php tblLinksPageTemplates' => 1, // A test copy's design list.
        // The staff page /staff/test-copy shows live's rows beside the test copy's,
        // so it reads live on purpose and overlays only where it shows the copy's.
        '_functions/test_copy_manage.php tblFeatures' => 3, // The feature list, the plan values' features, and a save's check.
        '_functions/test_copy_manage.php tblLinksPageTemplates' => 1, // The built-in designs.
        '_functions/test_copy_manage.php tblSubscriptionTiers' => 3, // The plan list, the plan values' plans, and a save's check.
        '_functions/test_copy_manage.php tblTranslations' => 5, // The search (count and page), the changed list, a save and the edit form.
        'Go2My.Link/_admin/public_html/pages/org/settings/index.php tblSubscriptionTiers' => 1, // The plan drop-down.
        'Lnks.page/_functions/linkspage_resolver.php tblLinksPageTemplates' => 3, // Showing a page.
    ];
    ksort($expected); // The same order.

    assert_same($expected, g2mlReaders_find()); // Nothing new, nothing gone.
});

test('#158: only the right sort of value replaces a live one, and only in allowed columns', function (): void
{
    foreach (['number' => [0, 5], 'number_or_none' => [null, 5], 'flag' => [0, 1, true, false], 'text' => ['a'], 'text_or_none' => [null]] as $type => $values)
    {
        foreach ($values as $value) // Each accepted one.
        {
            assert_true(_g2ml_testCopyValueFits($value, $type), $type); // Fits.
        }
    }

    foreach (['number' => [null, -1, '5'], 'flag' => [2, '1', null], 'text' => [null, 5, []], 'number_or_none' => [1.5]] as $type => $values)
    {
        foreach ($values as $value) // Each refused one.
        {
            assert_false(_g2ml_testCopyValueFits($value, $type), $type); // Does not fit.
        }
    }

    foreach (G2ML_TEST_COPY_COLUMNS as $columns) // Row numbers and keys always come from live.
    {
        foreach (['tierID', 'tierUID', 'featureUID', 'featureSlug', 'templateUID', 'templateSlug', 'isSystem', 'legacyColumn', 'valueType'] as $column)
        {
            assert_false(isset($columns[$column]), $column); // Not changeable.
        }
    }
});

test('#158: on an unmarked copy the overlays return what they were given, and there is no warning', function (): void
{
    assert_same(null, g2ml_testCopyName()); // This test run is not a test copy.
    assert_same(['a' => 'live'], g2ml_testCopyOverlayWording('en-GB', ['a' => 'live'])); // Words.
    assert_same(['maxLinks' => 1], g2ml_testCopyOverlayRow('plan', 'free', ['maxLinks' => 1])); // A plan.
    assert_same([], g2ml_testCopyOverlayTierFeatures([], 'free', [['featureUID' => 1, 'featureSlug' => 'x']])); // Plan values.
    assert_false(g2ml_testCopyHasDifferences('linkspage_design')); // No different query.
    assert_same('', g2ml_testCopyWarningBanner(true)); // No warning, even for staff.
});

test('#158: the filtered list follows sortOrder, then row number', function (): void
{
    $rows = [['id' => 1, 'sortOrder' => 2, 'isActive' => 1], ['id' => 3, 'sortOrder' => 1, 'isActive' => 1],
        ['id' => 2, 'sortOrder' => 1, 'isActive' => 1], ['id' => 4, 'sortOrder' => 0, 'isActive' => 0]]; // Out of order.
    assert_same([2, 3, 1], array_column(g2ml_testCopyActiveInOrder($rows, 'id'), 'id')); // Filtered and sorted.
});

test('#158: seed 108 holds the test site words, matching the English in the code', function (): void
{
    $seed = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_sql/seeds/108_test_copy_warning.sql'); // The seed.
    $code = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/test_copy.php'); // The code.
    assert_contains('INSERT IGNORE INTO `tblTranslations`', $seed); // Safe to repeat.
    preg_match_all("/\\('en-GB', '(test_copy\\.[a-z_]+)', '([^']*)'/", $seed, $rows, PREG_SET_ORDER); // Its rows.
    assert_same(3, count($rows)); // All three.

    foreach ($rows as $row) // Each string.
    {
        assert_contains("'" . $row[1] . "' => '" . $row[2] . "'", $code, $row[1]); // Same words.
    }
});
