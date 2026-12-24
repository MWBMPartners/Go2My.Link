<?php
/**
 * Copyright (c) 2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * ============================================================================
 * 🧪 Unit tests — the written lists of SQL files are complete (#447)
 * ============================================================================
 *
 * docs/DEPLOYMENT.md and docs/MIGRATION_PLAN.md list the schema and seed files
 * by name. A file left out of a list is a file somebody importing by hand
 * misses.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #447
 * ============================================================================
 */

declare(strict_types=1);

test('#447: DEPLOYMENT.md and MIGRATION_PLAN.md name every schema and seed file', function (): void // The test runner's case.
{
    $root = dirname(__DIR__, 2); // The repository.
    $plan = (string) file_get_contents($root . '/docs/MIGRATION_PLAN.md'); // The move plan.
    $all  = (string) file_get_contents($root . '/docs/DEPLOYMENT.md'); // The deployment guide.
    $from = strpos($all, '### 🆕 New Installation'); // Where its list starts.
    $to   = strpos($all, '> 📝 Counts as at'); // Where it ends.

    assert_true($from !== false && $to !== false, 'the New Installation section was not found'); // Both ends.

    $list    = substr($all, $from, $to - $from); // The list itself.
    $missing = []; // Files not named.

    foreach (glob($root . '/web/_sql/seeds/*.sql') as $path) // Each seed.
    {
        $name = basename($path); // Its name.

        // The guide writes the first run of seeds as "001 through 023".
        if ((int) $name > 23 && !str_contains($list, '`' . $name . '`')) // Not named.
        {
            $missing[] = 'DEPLOYMENT.md: ' . $name; // Note it.
        }

        if (!str_contains($plan, 'web/_sql/seeds/' . $name)) // Not in the plan's steps.
        {
            $missing[] = 'MIGRATION_PLAN.md: ' . $name; // Note it.
        }
    }

    foreach (glob($root . '/web/_sql/schema/*.sql') as $path) // Each schema file.
    {
        $name = basename($path); // Its name.

        if (!str_contains($plan, 'web/_sql/schema/' . $name)) // Not in the plan's steps.
        {
            $missing[] = 'MIGRATION_PLAN.md: ' . $name; // Note it.
        }
    }

    assert_same('', implode(', ', $missing)); // Nothing left out.

    $schema = count(glob($root . '/web/_sql/schema/*.sql')); // How many there are.
    $seeds  = count(glob($root . '/web/_sql/seeds/*.sql')); // And seeds.

    assert_true(str_contains($list, 'All **' . $schema . '** schema files'), 'the schema count'); // Up to date.
    assert_true(str_contains($list, 'All **' . $seeds . '** seed files'), 'the seed count'); // Up to date.
    assert_true(str_contains($plan, 'All ' . $schema . ' schema files'), 'the plan\'s schema count'); // Up to date.
    assert_true(str_contains($plan, 'All ' . $seeds . ' seed files'), 'the plan\'s seed count'); // Up to date.
});
