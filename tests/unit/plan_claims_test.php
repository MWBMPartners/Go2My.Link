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
 * 🧪 Check — public words about plans and limits stay true (#209, #294 item 8)
 * ============================================================================
 *
 * Decision D-020: the pricing page shows the Free plan with its 50 active
 * links, says paid plans are coming, shows no prices, and does not describe an
 * API limit on Free. Paid plans cannot be bought, so no message may ask anybody
 * to upgrade. The 30-day statistics window is enforced since #259 (D-025), so
 * the page now says it, and the number is checked against seed 018.
 *
 * WHAT THIS CHECK CANNOT DO
 *
 * It reads source text. It does not open a page, and it cannot tell whether a
 * sentence is true, apart from the link number matching seed 001.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      v1.0.0 (#209)
 * ============================================================================
 */

declare(strict_types=1);

/**
 * Read a file given relative to the repository root.
 *
 * @param  string $relativePath
 * @return string
 */
function _g2mlPlanClaimsTestRead(string $relativePath): string
{
    $path = dirname(__DIR__, 2) . '/' . $relativePath;

    // The file must exist.
    assert_true(is_file($path), 'File not found: ' . $relativePath);

    return (string) file_get_contents($path);
}

/**
 * The translation rows of one seed file: key => English text.
 *
 * @param  string $relativePath
 * @return array<string, string>
 */
function _g2mlPlanClaimsTestSeedRows(string $relativePath): array
{
    $matches = array();
    $rows    = array();

    // Pick out every English row from the seed file's SQL.
    preg_match_all("/^\('en-GB', '([^']+)', '((?:[^']|'')*)',/m", _g2mlPlanClaimsTestRead($relativePath), $matches, PREG_SET_ORDER);

    // Keep each row's text under its key, turning doubled quotes back into single ones.
    foreach ($matches as $match)
    {
        $rows[$match[1]] = str_replace("''", "'", $match[2]);
    }

    return $rows;
}

/**
 * The files that show the words of seed 082.
 *
 * @return array<int, string>
 */
function _g2mlPlanClaimsTestFiles(): array
{
    return array(
        'web/Go2My.Link/public_html/pages/pricing/index.php',
        'web/Go2My.Link/public_html/pages/features/index.php',
        'web/Go2My.Link/public_html/pages/about/index.php',
        'web/Go2My.Link/public_html/pages/help/index.php',
        'web/Go2My.Link/public_html/pages/help/api/index.php',
        'web/Go2My.Link/public_html/pages/help/short-links/index.php',
        'web/Go2My.Link/public_html/pages/help/custom-domains/index.php',
        'web/Go2My.Link/_admin/public_html/pages/linkspage/index.php',
        'web/Go2My.Link/_admin/public_html/pages/linkspage/create/index.php',
        'web/Go2My.Link/_functions/shorturl_create.php',
        'web/Go2My.Link/_functions/link_limit.php',
        'web/Go2My.Link/_admin/public_html/pages/links/edit/index.php',
        'web/_functions/linkspage_manage.php',
    );
}

/**
 * The visible words of the pricing page: every English fallback it echoes or
 * assigns, joined together.
 *
 * @return string
 */
function _g2mlPlanClaimsTestPricingWords(): string
{
    $matches = array();

    // Pull every quoted piece of text out of the pricing page.
    preg_match_all(
        "/(?:echo |pageDesc = |pageTitle = )'((?:[^'\\\\]|\\\\.)*)';/",
        _g2mlPlanClaimsTestRead('web/Go2My.Link/public_html/pages/pricing/index.php'),
        $matches
    );

    // Some text must have been found.
    assert_true(count($matches[1]) > 5, 'The pricing page words could not be read');

    return str_replace("\\'", "'", implode("\n", $matches[1]));
}

// Test: pricing page: Free with 50 active links and "paid plans are coming" (#209, D-020)
test('pricing page: Free with 50 active links and "paid plans are coming" (#209, D-020)', function (): void
{
    $words = _g2mlPlanClaimsTestPricingWords();

    // The page must say that fewer than 50 links are switched on, that a past end date still counts and that paid plans are coming.
    assert_contains('fewer than 50 are switched on', $words);
    assert_contains('past its end date still counts', $words);
    assert_contains('Paid plans are coming', $words);

    // Read the subscription tiers seed.
    $tiers   = _g2mlPlanClaimsTestRead('web/_sql/seeds/001_subscription_tiers.sql');
    $matches = array();

    // The seed must still give the Free plan exactly 50 links, which the pricing page promises.
    assert_same(1, preg_match("/'free', 'Free'.*?(\d+),\s*-- maxLinks/s", $tiers, $matches), 'Free tier not found in seed 001');
    assert_same('50', $matches[1], 'Seed 001 no longer gives Free 50 links, so the pricing page is wrong');
});

// Test: pricing page: no prices, no unenforced limits, no unbuilt plan list (#209, D-020)
test('pricing page: no prices, no unenforced limits, no unbuilt plan list (#209, D-020)', function (): void
{
    $words = _g2mlPlanClaimsTestPricingWords();

    // The pricing page must not mention prices, currencies or the features the plans do not have.
    foreach (array('$', '£', '€', 'unlimited', 'API', 'Enterprise', 'Premium', 'Basic') as $phrase)
    {
        assert_true(stripos($words, $phrase) === false, 'The pricing page says "' . $phrase . '"');
    }

    // Read the pricing page source.
    $source = _g2mlPlanClaimsTestRead('web/Go2My.Link/public_html/pages/pricing/index.php');

    // The source must not hold a price.
    assert_true(preg_match('/[£€]|\$\d/u', $source) !== 1, 'The pricing page source holds a price');
});

// Test: pricing page: the statistics window it states is the one in the plan data (#259)
test('pricing page: the statistics window it states is the one in the plan data (#259)', function (): void
{
    assert_contains('showing the last 30 days', _g2mlPlanClaimsTestPricingWords());
    assert_same(
        1,
        preg_match("/WHEN 'free'\s+THEN 30\b.*?'analytics\.retention_days'/s", _g2mlPlanClaimsTestRead('web/_sql/seeds/018_pricing_feature_registry.sql')),
        'Seed 018 no longer gives Free 30 days of statistics, so the pricing page is wrong'
    );
});

// Test: no public wording asks anybody to upgrade, names an Owner role or promises "shared link libraries" (#209, #294)
test('no public wording asks anybody to upgrade, names an Owner role or promises "shared link libraries" (#209, #294)', function (): void
{
    $problems = array();

    // Check each page file line by line.
    foreach (_g2mlPlanClaimsTestFiles() as $file)
    {
        foreach (explode("\n", _g2mlPlanClaimsTestRead($file)) as $index => $line)
        {
            $trimmed = ltrim($line);

            // Skip comment lines.
            if (preg_match('#^(//|\*|\#|<!--)#', $trimmed) === 1)
            {
                continue;
            }

            // Every line must be free of the banned wording.
            foreach (array('please upgrade', 'upgrade your plan', 'upgrade to create', 'owners, admins', 'shared link libraries', 'thousands of links') as $phrase)
            {
                if (stripos($line, $phrase) !== false)
                {
                    $problems[] = $file . ':' . ($index + 1) . ' says "' . $phrase . '"';
                }
            }
        }
    }

    // There must be no problems.
    assert_same(array(), $problems, implode(PHP_EOL, $problems));
});

// Test: help: the country breakdown is described as conditional (#294 item 8)
test('help: the country breakdown is described as conditional (#294 item 8)', function (): void
{
    $rows = _g2mlPlanClaimsTestSeedRows('web/_sql/seeds/086_statistics_window_translations.sql');

    // The seed must hold the help answer, saying location lookup is optional and that the Free plan shows no country figures.
    assert_true(isset($rows['help.home.qa5_a_v3']), 'Seed 086 has no help.home.qa5_a_v3');
    assert_contains('only where the site operator has switched on location lookup', $rows['help.home.qa5_a_v3']);
    assert_contains('The Free plan does not show country figures', $rows['help.home.qa5_a_v3']);
});

// Test: every seed 082 text is used, and matches the English fallback in the code (#209)
test('every seed 082 text is used, and matches the English fallback in the code (#209)', function (): void
{
    $source = '';

    foreach (_g2mlPlanClaimsTestFiles() as $file)
    {
        // Undo PHP's escaping of apostrophes, so the English can be compared.
        $source .= str_replace("\\'", "'", _g2mlPlanClaimsTestRead($file));
    }

    // Read the seed rows and start an empty list of problems.
    $rows     = _g2mlPlanClaimsTestSeedRows('web/_sql/seeds/082_plans_and_pricing_translations.sql');
    $problems = array();

    // The seed must have exactly the expected number of rows.
    assert_same(21, count($rows), 'Unexpected number of rows in seed 082');

    // Replaced by newer keys in seed 084 (#327) and seed 086 (#259).
    foreach (array('pricing.free_limit_organisations', 'help.short_links.s9_item6_v2', 'pricing.free_statistics', 'help.home.qa5_a_v2') as $replaced)
    {
        assert_true(isset($rows[$replaced]), 'Seed 082 has no ' . $replaced);
        unset($rows[$replaced]);
    }

    // Each row's key must be used by a page.
    foreach ($rows as $key => $english)
    {
        if (strpos($source, "'" . $key . "'") === false)
        {
            $problems[] = $key . ' is not used';
        }

        // The "with limit" LinksPage message is built around the number in the
        // code's fallback, so its two halves are looked for separately.
        foreach (explode('{limit}', $english) as $part)
        {
            if (strpos($source, $part) === false)
            {
                $problems[] = $key . ' has different English in the code';
            }
        }
    }

    // There must be no problems.
    assert_same(array(), $problems, implode(PHP_EOL, $problems));
});

// Test: every seed 084 text is used, matches the English in the code and uses new key names (#327)
test('every seed 084 text is used, matches the English in the code and uses new key names (#327)', function (): void
{
    $source = '';

    foreach (_g2mlPlanClaimsTestFiles() as $file)
    {
        // Undo PHP's escaping of apostrophes, so the English can be compared.
        $source .= str_replace("\\'", "'", _g2mlPlanClaimsTestRead($file));
    }

    // Read the seed rows and start an empty list of problems.
    $rows     = _g2mlPlanClaimsTestSeedRows('web/_sql/seeds/084_link_limit_translations.sql');
    $problems = array();

    // The seed must have exactly the expected number of rows.
    assert_same(8, count($rows), 'Unexpected number of rows in seed 084');

    // Each row's key must be used, its English must match the code, and it must not ask for an upgrade.
    foreach ($rows as $key => $english)
    {
        if (strpos($source, "'" . $key . "'") === false)
        {
            $problems[] = $key . ' is not used';
        }

        // The English in the code must match the seed row.
        if (strpos($source, $english) === false)
        {
            $problems[] = $key . ' has different English in the code';
        }

        // The English must not ask the user to upgrade.
        if (stripos($english, 'upgrade') !== false)
        {
            $problems[] = $key . ' asks for an upgrade';
        }
    }

    // No other seed may already hold one of these keys.
    foreach (glob(dirname(__DIR__, 2) . '/web/_sql/seeds/*.sql') as $path)
    {
        $name = basename($path);

        // Skip the seed that holds the rows themselves.
        if (strpos($name, '084_') === 0)
        {
            continue;
        }

        // Any key found twice is a problem.
        foreach (array_keys(array_intersect_key($rows, _g2mlPlanClaimsTestSeedRows('web/_sql/seeds/' . $name))) as $key)
        {
            $problems[] = $key . ' is already in ' . $name;
        }
    }

    // There must be no problems.
    assert_same(array(), $problems, implode(PHP_EOL, $problems));
});

// Test: pricing page: the limit covers people without an organisation and switching back on (#327)
test('pricing page: the limit covers people without an organisation and switching back on (#327)', function (): void
{
    $words = _g2mlPlanClaimsTestPricingWords();

    // The wording must tell the owner how to switch it back on and explain that without an organisation the 50 are the user's own.
    assert_contains('switch one back on', $words);
    assert_contains('Without an organisation the 50 are your own', $words);
});

// Test: seed 082 holds only new key names (#209)
test('seed 082 holds only new key names (#209)', function (): void
{
    $newRows  = _g2mlPlanClaimsTestSeedRows('web/_sql/seeds/082_plans_and_pricing_translations.sql');
    $problems = array();

    // Check each seed other than the new one.
    foreach (glob(dirname(__DIR__, 2) . '/web/_sql/seeds/*.sql') as $path)
    {
        $name = basename($path);

        // Skip seed 082 itself.
        if (strpos($name, '082_') === 0)
        {
            continue;
        }

        // Read the rows of the other seed.
        $otherRows = _g2mlPlanClaimsTestSeedRows('web/_sql/seeds/' . $name);

        // Any key that is also in the other seed is a problem.
        foreach (array_keys(array_intersect_key($newRows, $otherRows)) as $key)
        {
            $problems[] = $key . ' is already in ' . $name;
        }
    }

    // There must be no problems.
    assert_same(array(), $problems, implode(PHP_EOL, $problems));
});
