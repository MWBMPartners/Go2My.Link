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
 * 🧪 Check — the house-style baseline comparison only ever lets the count fall (#341)
 * ============================================================================
 *
 * Uses made-up reports and baselines. Covers: counting a PHP_CodeSniffer
 * report per file and kind, a rise failing, a fall passing (and saying so), a
 * file missing from the baseline failing, the baseline refusing to be raised,
 * and the real baseline file being readable.
 *
 * NOT covered: PHP_CodeSniffer itself (it is run by the workflow, and by hand
 * with the phar), so whether the sniffs find every shorthand is not tested here.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #341
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/scripts/ci-house-style-lib.php'; // The functions under test.

/**
 * A made-up PHP_CodeSniffer report: two ?? and one match in one file, one ternary in another.
 *
 * @return array<string, mixed>
 */
function _g2mlHouseStyleTestReport(): array
{
    return array(
        'files' => array(
            '/repo/web/a.php' => array('messages' => array(
                array('source' => 'HouseStyle.Shorthand.NoShorthand.Coalesce'), // First ??.
                array('source' => 'HouseStyle.Shorthand.NoShorthand.Coalesce'), // Second ??.
                array('source' => 'HouseStyle.Shorthand.NoShorthand.Match'),    // A match.
            )),
            '/repo/web/b.php' => array('messages' => array(
                array('source' => 'Squiz.PHP.DisallowInlineIf.Found'), // A ternary.
            )),
            '/repo/web/clean.php' => array('messages' => array()), // Nothing wrong.
        ),
    );
}

test('House style: a report is counted per file and kind, with paths from the root (#341)', function (): void
{
    $counts = g2mlHouseStyle_counts(_g2mlHouseStyleTestReport(), '/repo'); // Count it.

    assert_same(
        array(
            'web/a.php' => array('HouseStyle.Shorthand.NoShorthand.Coalesce' => 2, 'HouseStyle.Shorthand.NoShorthand.Match' => 1),
            'web/b.php' => array('Squiz.PHP.DisallowInlineIf.Found' => 1),
        ),
        $counts
    ); // Clean files are left out.
});

test('House style: the same counts as the baseline pass with nothing to lower (#341)', function (): void
{
    $counts = g2mlHouseStyle_counts(_g2mlHouseStyleTestReport(), '/repo'); // What was found.
    $result = g2mlHouseStyle_compare($counts, $counts); // Compare with itself.

    assert_same(array(), $result['problems']); // Nothing wrong.
    assert_same(array(), $result['lowered']); // Nothing to lower.
});

test('House style: a count that rises fails (#341)', function (): void
{
    $baseline = g2mlHouseStyle_counts(_g2mlHouseStyleTestReport(), '/repo'); // The allowance.
    $current  = $baseline; // Start from it.
    $current['web/a.php']['HouseStyle.Shorthand.NoShorthand.Coalesce'] = 3; // One more ??.
    $result = g2mlHouseStyle_compare($baseline, $current); // Compare.

    assert_same(1, count($result['problems'])); // One failure.
    assert_contains('web/a.php: 3 x HouseStyle.Shorthand.NoShorthand.Coalesce', $result['problems'][0]); // Names file, kind and count.
    assert_contains('allows 2', $result['problems'][0]); // And the allowance.
});

test('House style: a count that falls passes and says the baseline can be lowered (#341)', function (): void
{
    $baseline = g2mlHouseStyle_counts(_g2mlHouseStyleTestReport(), '/repo'); // The allowance.
    $current  = $baseline; // Start from it.
    $current['web/a.php']['HouseStyle.Shorthand.NoShorthand.Coalesce'] = 1; // One ?? fixed.
    unset($current['web/b.php']); // The ternary fixed.
    $result = g2mlHouseStyle_compare($baseline, $current); // Compare.

    assert_same(array(), $result['problems']); // Still passes.
    assert_same(2, count($result['lowered'])); // Two places to lower.
});

test('House style: a file that is not in the baseline fails if it has any problem (#341)', function (): void
{
    $baseline = g2mlHouseStyle_counts(_g2mlHouseStyleTestReport(), '/repo'); // The allowance.
    $current  = $baseline; // Start from it.
    $current['web/new.php'] = array('HouseStyle.Shorthand.NoShorthand.Match' => 1); // A new file with shorthand.
    $result = g2mlHouseStyle_compare($baseline, $current); // Compare.

    assert_same(1, count($result['problems'])); // One failure.
    assert_contains('web/new.php', $result['problems'][0]); // Names the file.
    assert_contains('not in the baseline', $result['problems'][0]); // And why.
});

test('House style: a known file with a new kind of problem fails (#341)', function (): void
{
    $baseline = g2mlHouseStyle_counts(_g2mlHouseStyleTestReport(), '/repo'); // The allowance.
    $current  = $baseline; // Start from it.
    $current['web/b.php']['HouseStyle.Shorthand.NoShorthand.Coalesce'] = 1; // A kind b.php did not have.
    $result = g2mlHouseStyle_compare($baseline, $current); // Compare.

    assert_same(1, count($result['problems'])); // One failure.
    assert_contains('the baseline allows 0', $result['problems'][0]); // No allowance for that kind.
});

test('House style: writing the baseline is refused when any count would rise, and allowed when it falls (#341)', function (): void
{
    $existing = g2mlHouseStyle_counts(_g2mlHouseStyleTestReport(), '/repo'); // The baseline on disk.
    $higher   = $existing; // A candidate.
    $higher['web/a.php']['HouseStyle.Shorthand.NoShorthand.Match'] = 2; // One higher.
    $newFile  = $existing; // Another candidate.
    $newFile['web/new.php'] = array('Squiz.PHP.DisallowInlineIf.Found' => 1); // A file not listed.
    $lower    = $existing; // A third candidate.
    unset($lower['web/b.php']); // Lower.

    assert_same(1, count(g2mlHouseStyle_raises($existing, $higher))); // Refused.
    assert_same(1, count(g2mlHouseStyle_raises($existing, $newFile))); // Refused.
    assert_same(array(), g2mlHouseStyle_raises($existing, $lower)); // Allowed.
    assert_same(array(), g2mlHouseStyle_raises($existing, $existing)); // Same is allowed.
});

test('House style: the baseline text reads back to the same counts, and an empty one stays an object (#341)', function (): void
{
    $counts = g2mlHouseStyle_counts(_g2mlHouseStyleTestReport(), '/repo'); // Some counts.

    assert_same($counts, g2mlHouseStyle_decode(g2mlHouseStyle_encode($counts))); // Round trip.
    assert_same(array(), g2mlHouseStyle_decode(g2mlHouseStyle_encode(array()))); // Empty round trip.
    assert_contains('"files": {}', g2mlHouseStyle_encode(array())); // Written as {} not [].
    assert_same(null, g2mlHouseStyle_decode('not json')); // Rubbish is refused.
});

test('House style: the real baseline, ruleset and custom check exist and fit together (#341)', function (): void
{
    $root     = dirname(__DIR__, 2); // The repository root.
    $baseline = g2mlHouseStyle_decode((string) file_get_contents($root . '/.github/lint/house-style-baseline.json')); // The real baseline.

    assert_true(is_array($baseline), 'The baseline file must be readable.'); // Readable.
    assert_true(is_file($root . '/.github/lint/HouseStyle/Sniffs/Shorthand/NoShorthandSniff.php'), 'The custom check is missing.'); // Present.
    assert_contains('NoShorthandSniff.php', (string) file_get_contents($root . '/.github/lint/house-style.xml')); // The ruleset uses it.

    foreach ($baseline as $file => $kinds) // Every file in the baseline.
    {
        assert_true(is_file($root . '/' . $file), 'The baseline lists a file that does not exist: ' . $file); // Still there (delete the entry when a file goes).
    }
});
