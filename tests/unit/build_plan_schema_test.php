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
 * 🧪 Unit tests — the build programme plan matches its schema
 * ============================================================================
 *
 * File: tests/unit/build_plan_schema_test.php
 *
 * WHAT THIS CHECKS
 *
 * `.claude/programme/build-plan.json` is the machine-readable plan for the
 * build programme agreed with the owner on 2026-09-21/22 (the decisions
 * themselves are GitHub issue #243). A build run reads it to find each item's
 * plan, so a typo in it sends a builder off with the wrong instructions.
 * `.claude/programme/build-plan.schema.json` describes the file's shape.
 *
 * The house rule is that every JSON file the project keeps gets a schema, and
 * that the schema is wired into something that actually runs — "a schema
 * nothing ever runs is a document, not a check". This test is that wiring.
 *
 * WHAT THIS CANNOT DO, said plainly
 *
 * It is NOT a full JSON Schema validator. It reads the schema file and checks
 * the parts that would really hurt if they were wrong: the required keys at
 * the top level, the required fields and the enumerated values on every item,
 * the shape of the build order, and the cross-references between the three
 * (every key in the build order exists as an item; every item has a GitHub
 * issue number). Full validation against the whole schema waits for the
 * separate job of wiring `web/_functions/json_validator.php` into the test
 * suite, which is tracked in issue #78 — this test deliberately does not
 * duplicate that work, and it says so here rather than implying more coverage
 * than it has.
 *
 * It also cannot tell whether a plan is a GOOD plan. That is what the review
 * loop is for.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      2026-09-23
 * ============================================================================
 */

declare(strict_types=1);

// ============================================================================
// Helpers
// ============================================================================

/**
 * Reads a JSON file from the repository root and decodes it to an array.
 *
 * Returns null when the file is missing or is not valid JSON, so each test
 * can say which of the two went wrong rather than dying on a type error.
 *
 * @param  string $relativePath Path relative to the repository root.
 * @return array<string, mixed>|null
 */
function g2ml_test_read_json_file(string $relativePath): ?array
{
    $fullPath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . $relativePath;

    // A missing file gives null.
    if (!is_file($fullPath))
    {
        return null;
    }

    // Read the whole file.
    $raw = file_get_contents($fullPath);

    // A file that cannot be read gives null.
    if ($raw === false)
    {
        return null;
    }

    // Decode the JSON text into an array.
    $decoded = json_decode($raw, true);

    // Text that is not valid JSON, or not an array, gives null.
    if (!is_array($decoded))
    {
        return null;
    }

    return $decoded;
}

// ============================================================================
// Tests
// ============================================================================

// The plan file and its schema must both exist and be valid JSON.
test('build plan: the plan file and its schema are both present and valid JSON', function (): void
{
    $plan   = g2ml_test_read_json_file('.claude/programme/build-plan.json');
    $schema = g2ml_test_read_json_file('.claude/programme/build-plan.schema.json');

    // Neither file may be missing or broken.
    assert_true($plan !== null, 'build-plan.json is missing or is not valid JSON');
    assert_true($schema !== null, 'build-plan.schema.json is missing or is not valid JSON');
});

// The plan must have every key the schema marks as required at the top level.
test('build plan: every key the schema marks as required at the top level is present', function (): void
{
    $plan   = g2ml_test_read_json_file('.claude/programme/build-plan.json');
    $schema = g2ml_test_read_json_file('.claude/programme/build-plan.schema.json');

    // Without both files there is nothing to compare, so fail and stop.
    if ($plan === null || $schema === null)
    {
        assert_true(false, 'plan or schema could not be read');

        // Stop this test here.
        return;
    }

    if (isset($schema['required'])) // The schema lists its required keys.
    {
        $required = $schema['required']; // Use that list.
    }
    else // No list given.
    {
        $required = []; // Treat it as empty, which the next check then rejects.
    }

    // The schema must list at least one required key.
    assert_true(count($required) > 0, 'the schema lists no required top-level keys, which cannot be right');

    // Each required key must be in the plan.
    foreach ($required as $key)
    {
        assert_true(array_key_exists($key, $plan), 'the plan is missing the required top-level key: ' . $key);
    }
});

// Every item must have the required fields and only allowed values.
test('build plan: every item has the fields the schema requires, and allowed values only', function (): void
{
    $plan   = g2ml_test_read_json_file('.claude/programme/build-plan.json');
    $schema = g2ml_test_read_json_file('.claude/programme/build-plan.schema.json');

    // Without both files there is nothing to compare, so fail and stop.
    if ($plan === null || $schema === null)
    {
        assert_true(false, 'plan or schema could not be read');

        // Stop this test here.
        return;
    }

    if (isset($schema['properties']['items']['additionalProperties'])) // The schema describes an item.
    {
        $itemSchema = $schema['properties']['items']['additionalProperties']; // Use that description.
    }
    else // No description.
    {
        $itemSchema = []; // Treat it as empty.
    }

    if (isset($itemSchema['required'])) // The item description lists its required fields.
    {
        $requiredFields = $itemSchema['required']; // Use that list.
    }
    else // No list given.
    {
        $requiredFields = []; // Treat it as empty, which the check below rejects.
    }

    if (isset($itemSchema['properties']['builder_tier']['enum'])) // The allowed builder tiers are listed.
    {
        $allowedTiers = $itemSchema['properties']['builder_tier']['enum']; // Use that list.
    }
    else // None listed.
    {
        $allowedTiers = []; // Treat it as empty, which the check below rejects.
    }

    if (isset($itemSchema['properties']['commit_type']['enum'])) // The allowed commit types are listed.
    {
        $allowedCommitType = $itemSchema['properties']['commit_type']['enum']; // Use that list.
    }
    else // None listed.
    {
        $allowedCommitType = []; // Treat it as empty.
    }

    // The schema must list required fields and allowed builder tiers.
    assert_true(count($requiredFields) > 0, 'the schema lists no required fields for an item');
    assert_true(count($allowedTiers) > 0, 'the schema lists no allowed builder tiers');

    if (isset($plan['items'])) // The plan has items.
    {
        $items = $plan['items']; // Use them.
    }
    else // No items.
    {
        $items = []; // Treat it as empty, which the check below rejects.
    }

    // The plan must have at least one item.
    assert_true(count($items) > 0, 'the plan contains no items');

    // Check each item in turn.
    foreach ($items as $key => $item)
    {
        foreach ($requiredFields as $field)
        {
            assert_true(array_key_exists($field, $item), 'item ' . $key . ' is missing the required field: ' . $field);
        }

        // The builder tier, when given, must be one the schema allows.
        if (array_key_exists('builder_tier', $item))
        {
            assert_true(
                in_array($item['builder_tier'], $allowedTiers, true),
                'item ' . $key . ' has a builder tier the schema does not allow: ' . (string) $item['builder_tier']
            );
        }

        // The commit type, when given, must be one the schema allows.
        if (array_key_exists('commit_type', $item))
        {
            assert_true(
                in_array($item['commit_type'], $allowedCommitType, true),
                'item ' . $key . ' has a commit type the schema does not allow: ' . (string) $item['commit_type']
            );
        }

        // A plan a builder cannot act on is worse than no plan: it looks like
        // instructions and is not. A handful of characters is never enough.
        if (array_key_exists('plan', $item))
        {
            assert_true(
                strlen((string) $item['plan']) > 200,
                'item ' . $key . ' has a plan too short to build from'
            );
        }

        // Acceptance criteria, when given, must not be empty.
        if (array_key_exists('acceptance_criteria', $item))
        {
            assert_true(
                count($item['acceptance_criteria']) > 0,
                'item ' . $key . ' has no acceptance criteria, so nothing says when it is finished'
            );
        }
    }
});

// The build order and the items must agree with each other.
test('build plan: the build order and the items agree with each other', function (): void
{
    $plan = g2ml_test_read_json_file('.claude/programme/build-plan.json');

    // Without the plan there is nothing to check, so fail and stop.
    if ($plan === null)
    {
        assert_true(false, 'plan could not be read');

        // Stop this test here.
        return;
    }

    if (isset($plan['items'])) // The plan has items.
    {
        $items = $plan['items']; // Use them.
    }
    else // No items.
    {
        $items = []; // Treat it as empty.
    }

    if (isset($plan['build_order'])) // The plan has a build order.
    {
        $order = $plan['build_order']; // Use it.
    }
    else // No build order.
    {
        $order = []; // Treat it as empty, which the check below rejects.
    }

    if (isset($plan['issue_of'])) // The plan maps items to issue numbers.
    {
        $issueOf = $plan['issue_of']; // Use that map.
    }
    else // No map.
    {
        $issueOf = []; // Treat it as empty.
    }

    // The plan must have a build order.
    assert_true(count($order) > 0, 'the plan has no build order');

    // The item keys seen so far in the build order.
    $keysInOrder = [];

    foreach ($order as $batch)
    {
        assert_true(array_key_exists('batch', $batch), 'a batch has no name');
        assert_true(array_key_exists('keys', $batch), 'a batch has no keys');
        if (isset($batch['batch'])) // The batch has a name.
        {
            $batchName = $batch['batch']; // Use it in the message.
        }
        else // No name.
        {
            $batchName = '?'; // Show a question mark in the message.
        }

        // A batch must hold at least one item.
        assert_true(count($batch['keys']) > 0, 'batch ' . (string) $batchName . ' has no items in it');

        // Each key must be a real item, and must appear only once in the whole order.
        foreach ($batch['keys'] as $key)
        {
            assert_true(
                array_key_exists($key, $items),
                'the build order names ' . $key . ', which is not an item in the plan'
            );

            // A key may not appear twice in the build order.
            assert_false(
                in_array($key, $keysInOrder, true),
                $key . ' appears more than once in the build order'
            );

            // Remember that this key has been seen.
            $keysInOrder[] = $key;
        }
    }

    // Every item must be either somewhere in the build order or already
    // recorded as finished, or it would simply never be built and nobody would
    // notice. (An item can be finished without ever appearing in the order:
    // LP-10 and LP-12 were already being built when this order was written.)
    $finishedKeys = [];

    if (isset($plan['progress']['done'])) // The plan records finished items.
    {
        $doneEntries = $plan['progress']['done']; // Use that list.
    }
    else // None recorded.
    {
        $doneEntries = []; // Treat it as empty.
    }

    foreach ($doneEntries as $entry)
    {
        if (isset($entry['key'])) // The entry names its item.
        {
            $entryKey = $entry['key']; // Use that name.
        }
        else // No name.
        {
            $entryKey = ''; // Use an empty name.
        }

        // Remember the key of the finished item.
        $finishedKeys[] = (string) $entryKey;
    }

    // Each item must be in the build order or already finished.
    foreach ($items as $key => $item)
    {
        assert_true(
            in_array($key, $keysInOrder, true) || in_array((string) $key, $finishedKeys, true),
            'item ' . $key . ' is in the plan but neither in the build order nor recorded as finished, so it would never be built'
        );
    }

    // Every item needs a GitHub issue: that issue is where its plan is posted
    // and where the work is recorded.
    foreach ($items as $key => $item)
    {
        assert_true(
            array_key_exists($key, $issueOf) && (int) $issueOf[$key] > 0,
            'item ' . $key . ' has no GitHub issue number in issue_of'
        );
    }
});

// Each item must depend only on items that exist.
test('build plan: each item depends only on items that exist', function (): void
{
    $plan = g2ml_test_read_json_file('.claude/programme/build-plan.json');

    // Without the plan there is nothing to check, so fail and stop.
    if ($plan === null)
    {
        assert_true(false, 'plan could not be read');

        // Stop this test here.
        return;
    }

    if (isset($plan['items'])) // The plan has items.
    {
        $items = $plan['items']; // Use them.
    }
    else // No items.
    {
        $items = []; // Treat it as empty.
    }

    foreach ($items as $key => $item)
    {
        if (isset($item['depends_on'])) // The item lists what it depends on.
        {
            $dependencies = $item['depends_on']; // Use that list.
        }
        else // Nothing listed.
        {
            $dependencies = []; // It depends on nothing.
        }

        // Each thing the item depends on must be an item in the plan.
        foreach ($dependencies as $dependency)
        {
            assert_true(
                array_key_exists($dependency, $items),
                'item ' . $key . ' says it depends on ' . $dependency . ', which is not an item in the plan'
            );
        }
    }
});

// The progress section must name real items and commit ids that look real.
test('build plan: the progress section names real items and real-looking commits', function (): void
{
    $plan = g2ml_test_read_json_file('.claude/programme/build-plan.json');

    // Without the plan there is nothing to check, so fail and stop.
    if ($plan === null)
    {
        assert_true(false, 'plan could not be read');

        // Stop this test here.
        return;
    }

    // The progress section is optional in the schema, because a freshly
    // written plan has no progress yet.
    if (!array_key_exists('progress', $plan))
    {
        assert_true(true, 'no progress section yet, which is allowed');

        // Stop this test here, because there is nothing more to check.
        return;
    }

    // The progress section and the plan's items.
    $progress = $plan['progress'];

    if (isset($plan['items'])) // The plan has items.
    {
        $items = $plan['items']; // Use them.
    }
    else // No items.
    {
        $items = []; // Treat it as empty.
    }

    // The progress section must say when it was last true and which branch is being worked on.
    assert_true(array_key_exists('updated', $progress), 'the progress section does not say when it was last true');
    assert_true(array_key_exists('branch', $progress), 'the progress section does not name the working branch');

    if (isset($progress['done'])) // The progress section lists finished items.
    {
        $progressDone = $progress['done']; // Use that list.
    }
    else // None listed.
    {
        $progressDone = []; // Treat it as empty.
    }

    // Each finished entry must have a commit that looks like a commit id.
    foreach ($progressDone as $entry)
    {
        assert_true(array_key_exists('commit', $entry), 'a finished entry has no commit');

        // A short commit id is hexadecimal and at least seven characters. This
        // catches a placeholder left behind ("TODO", "xxx") rather than proving
        // the commit exists — only git can do that.
        if (isset($entry['key'])) // The entry names its item.
        {
            $entryLabel = $entry['key']; // Use that name in the message.
        }
        else // No name.
        {
            $entryLabel = '?'; // Show a question mark in the message.
        }

        // The commit must be 7 to 40 hexadecimal characters.
        assert_true(
            preg_match('/^[0-9a-f]{7,40}$/', (string) $entry['commit']) === 1,
            'finished entry ' . (string) $entryLabel . ' has a commit that does not look like a commit id: ' . (string) $entry['commit']
        );
    }

    if (isset($progress['next'])) // The progress section lists what is next.
    {
        $nextKeys = $progress['next']; // Use that list.
    }
    else // None listed.
    {
        $nextKeys = []; // Treat it as empty.
    }

    // Each item named as next must be an item in the plan.
    foreach ($nextKeys as $key)
    {
        assert_true(
            array_key_exists($key, $items),
            'the progress section says ' . $key . ' is next, but that is not an item in the plan'
        );
    }
});
