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
 * and the real baseline file being readable. The checks for the copyright header,
 * the doc block above a function and a comment in each group of lines (#336) run
 * PHP_CodeSniffer when a phar is available (G2ML_PHPCS_PHAR or phpcs.phar in the
 * repository root) and say NOT RUN otherwise.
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

/**
 * Find a PHP_CodeSniffer phar for the sniff tests: the G2ML_PHPCS_PHAR setting, or phpcs.phar in the repository root.
 *
 * @return string The path, or an empty string when there is none.
 */
function _g2mlHouseStyleTestPhar(): string
{
    $fromEnvironment = getenv('G2ML_PHPCS_PHAR'); // The setting, if any.

    if (is_string($fromEnvironment) && $fromEnvironment !== '' && is_file($fromEnvironment)) // Set and present.
    {
        return $fromEnvironment; // Use it.
    }

    $inRoot = dirname(__DIR__, 2) . '/phpcs.phar'; // The place the workflow puts it.

    if (is_file($inRoot)) // Present.
    {
        return $inRoot; // Use it.
    }

    return ''; // None found.
}

/**
 * Run one house-style check over a piece of PHP and return the counts per kind.
 *
 * @param  string $phar   The phar to run.
 * @param  string $sniff  The check to run, such as HouseStyle.Comments.GroupComment.
 * @param  string $source The PHP file's text.
 * @return int The number of findings.
 */
function _g2mlHouseStyleTestRun(string $phar, string $sniff, string $source): int
{
    $root = dirname(__DIR__, 2); // The repository root.
    $file = tempnam(sys_get_temp_dir(), 'g2mlhs'); // A scratch file.
    $path = $file . '.php'; // With the right extension.
    rename($file, $path); // Rename it.
    file_put_contents($path, $source); // Write the text.

    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($phar) . ' --standard=' . escapeshellarg($root . '/.github/lint/house-style.xml') . ' --sniffs=' . escapeshellarg($sniff) . ' --report=json -q ' . escapeshellarg($path); // The command.
    $output  = shell_exec($command . ' 2>/dev/null'); // Run it.
    unlink($path); // Tidy up.
    $report  = json_decode((string) $output, true); // Read the report.

    assert_true(is_array($report) && isset($report['files']), 'PHP_CodeSniffer gave no report for ' . $sniff); // It worked.

    $found = 0; // The count.

    foreach ($report['files'] as $entry) // One file.
    {
        $found = $found + count($entry['messages']); // Add its messages.
    }

    return $found; // Done.
}

test('House style: the new comment checks are in the ruleset and the scan covers web/ and tests/ (#336)', function (): void
{
    $root    = dirname(__DIR__, 2); // The repository root.
    $ruleset = (string) file_get_contents($root . '/.github/lint/house-style.xml'); // The ruleset.
    $script  = (string) file_get_contents($root . '/scripts/ci-house-style.php'); // The script.

    foreach (array('FileHeader', 'FunctionDocBlock', 'GroupComment') as $name) // Each new check.
    {
        assert_true(is_file($root . '/.github/lint/HouseStyle/Sniffs/Comments/' . $name . 'Sniff.php'), $name . ' is missing.'); // Present.
        assert_contains($name . 'Sniff.php', $ruleset); // And used.
    }

    assert_contains('<file>web</file>', $ruleset); // web/ is scanned.
    assert_contains('<file>tests</file>', $ruleset); // tests/ too.
    assert_contains("'/tests'", $script); // The script passes tests/ as well.
    assert_contains('web/_libraries/*', $ruleset); // Copied libraries are left out.
    assert_contains('*/vendor/*', $ruleset); // And vendor folders.
});

test('House style: a rewrite keeps the existing note, and there is no way to raise the baseline (#336)', function (): void
{
    $root   = dirname(__DIR__, 2); // The repository root.
    $script = (string) file_get_contents($root . '/scripts/ci-house-style.php'); // The script.
    $some   = array('web/x.php' => array('HouseStyle.Comments.GroupComment.Missing' => 2)); // A tiny baseline.
    $more   = array('web/x.php' => array('HouseStyle.Comments.GroupComment.Missing' => 3)); // One group more.
    $text   = g2mlHouseStyle_encode($some, 'A note written by hand.'); // With a kept note.

    assert_same('A note written by hand.', g2mlHouseStyle_note($text)); // The note is read back.
    assert_same($some, g2mlHouseStyle_decode($text)); // And the counts too.
    assert_contains('This list may only shrink', g2mlHouseStyle_note(g2mlHouseStyle_encode($some))); // No note given: the standard one.
    assert_same('', g2mlHouseStyle_note('not json')); // Rubbish gives none.
    assert_same(1, count(g2mlHouseStyle_raises($some, $more))); // A rise is refused.
    assert_false(strpos($script, 'allow-rise') !== false, 'The --allow-rise flag must not exist.'); // No way round it.
});

test('House style: the baseline of a branch is compared with the target branch, and only a rise fails (#336)', function (): void
{
    $root    = dirname(__DIR__, 2); // The repository root.
    $base    = tempnam(sys_get_temp_dir(), 'g2mlbase'); // The target branch's copy.
    $real    = g2mlHouseStyle_decode((string) file_get_contents($root . '/.github/lint/house-style-baseline.json')); // This branch's baseline.
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/scripts/ci-house-style.php') . ' --compare-base=' . escapeshellarg($base); // The script.

    file_put_contents($base, g2mlHouseStyle_encode($real)); // The same baseline.
    exec($command . ' 2>&1', $output, $status); // Compare.
    assert_same(0, $status, 'The same baseline must pass: ' . implode(' ', $output)); // Passes.

    $lower = $real; // A target branch with a lower number.
    $key   = array_key_first($lower); // Any file.
    $kind  = array_key_first($lower[$key]); // Any kind.
    $lower[$key][$kind] = $lower[$key][$kind] - 1; // One less on the target.
    file_put_contents($base, g2mlHouseStyle_encode($lower)); // Save it.
    exec($command . ' 2>&1', $output2, $status2); // Compare.
    assert_same(1, $status2, 'A rise over the target branch must fail.'); // Fails.

    $higher = $real; // A target branch with a higher number.
    $higher[$key][$kind] = $higher[$key][$kind] + 5; // Five more on the target.
    file_put_contents($base, g2mlHouseStyle_encode($higher)); // Save it.
    exec($command . ' 2>&1', $output3, $status3); // Compare.
    assert_same(0, $status3, 'A fall must pass.'); // Passes.

    unlink($base); // Tidy up.
    $workflow = (string) file_get_contents($root . '/.github/workflows/quality.yml'); // The workflow.
    assert_contains('--compare-base=', $workflow); // The job runs the comparison.
    assert_contains('origin/${BASE}:.github/lint/house-style-baseline.json', $workflow); // Against the target branch.
    assert_contains('fetch-depth: 0', $workflow); // With its history.
});

test('House style: the file header check, the function doc block check and the group comment check find what they should (#336)', function (): void
{
    $phar = _g2mlHouseStyleTestPhar(); // The tool.

    if ($phar === '') // Not available here.
    {
        echo '    NOT RUN: no phpcs.phar (set G2ML_PHPCS_PHAR or put phpcs.phar in the repository root).' . PHP_EOL; // Say so plainly.
        return; // Nothing more to do.
    }

    $header = "<?php\n/**\n * Copyright (c) MWBM Partners Ltd.\n */\n"; // A proper header.

    // File header.
    assert_same(1, _g2mlHouseStyleTestRun($phar, 'HouseStyle.Comments.FileHeader', "<?php\n// Just a note.\necho 1;\n"), 'A file without a copyright word must fail.'); // No word.
    assert_same(1, _g2mlHouseStyleTestRun($phar, 'HouseStyle.Comments.FileHeader', "<?php\necho 1;\n"), 'A file with no comment at the top must fail.'); // No comment.
    assert_same(0, _g2mlHouseStyleTestRun($phar, 'HouseStyle.Comments.FileHeader', $header . "echo 1;\n"), 'A file with the header must pass.'); // Good.

    // Function doc block.
    assert_same(0, _g2mlHouseStyleTestRun($phar, 'HouseStyle.Comments.FunctionDocBlock', $header . "\n/**\n * Does a thing.\n */\nfunction a(): void\n{\n}\n"), 'A documented function must pass.'); // Good.
    assert_same(1, _g2mlHouseStyleTestRun($phar, 'HouseStyle.Comments.FunctionDocBlock', $header . "\nfunction a(): void\n{\n}\n"), 'An undocumented function must fail.'); // Bad.
    assert_same(1, _g2mlHouseStyleTestRun($phar, 'HouseStyle.Comments.FunctionDocBlock', $header . "\n/**\n * Too far above.\n */\n\nfunction a(): void\n{\n}\n"), 'A doc block with a blank line before the function does not count.'); // Bad.
    assert_same(1, _g2mlHouseStyleTestRun($phar, 'HouseStyle.Comments.FunctionDocBlock', $header . "\n// Not a doc block.\nfunction a(): void\n{\n}\n"), 'A plain comment is not a doc block.'); // Bad.
    assert_same(0, _g2mlHouseStyleTestRun($phar, 'HouseStyle.Comments.FunctionDocBlock', $header . "\n\$f = function (): void\n{\n};\n"), 'A closure needs no doc block.'); // Skipped.
    assert_same(0, _g2mlHouseStyleTestRun($phar, 'HouseStyle.Comments.FunctionDocBlock', $header . "\nclass A\n{\n    /**\n     * Does a thing.\n     */\n    #[Foo]\n    final public static function a(): void\n    {\n    }\n}\n"), 'Modifiers and attributes between block and function are skipped.'); // Good.
    assert_same(1, _g2mlHouseStyleTestRun($phar, 'HouseStyle.Comments.FunctionDocBlock', $header . "\nclass A\n{\n    public function a(): void\n    {\n    }\n}\n"), 'An undocumented method must fail.'); // Bad.

    assert_same(0, _g2mlHouseStyleTestRun($phar, 'HouseStyle.Comments.FileHeader', "<?php declare(strict_types=1);\n/**\n * Copyright (c) MWBM Partners Ltd.\n */\necho 1;\n"), 'A declare line before the header is allowed.'); // Good.

    // Group comment.
    assert_same(1, _g2mlHouseStyleTestRun($phar, 'HouseStyle.Comments.GroupComment', $header . "\n\$a = 1;\n\$b = 2;\n"), 'A group with no comment must fail.'); // Bad.
    assert_same(0, _g2mlHouseStyleTestRun($phar, 'HouseStyle.Comments.GroupComment', $header . "\n\$a = 1; // Comment on a line.\n\$b = 2;\n"), 'A group with a comment on one line must pass.'); // Good.
    assert_same(0, _g2mlHouseStyleTestRun($phar, 'HouseStyle.Comments.GroupComment', $header . "\n// Comment above the group.\n\$a = 1;\n\$b = 2;\n"), 'A group under a comment must pass.'); // Good.
    assert_same(1, _g2mlHouseStyleTestRun($phar, 'HouseStyle.Comments.GroupComment', $header . "\n// First group.\n\$a = 1;\n\n\$b = 2;\n"), 'A blank line starts a new group, which needs its own comment.'); // One bad.
    assert_same(1, _g2mlHouseStyleTestRun($phar, 'HouseStyle.Comments.GroupComment', $header . "\n/**\n * Does a thing.\n */\nfunction a(): void\n{\n\n    \$x = 1;\n}\n\n/**\n * Another.\n */\nfunction b(): void\n{\n    // Fine.\n    \$y = 2;\n}\n"), 'Only the uncommented group inside a function body counts.'); // Function a has one bare group after a blank line; function b is commented.

    $g = 'HouseStyle.Comments.GroupComment'; // Short name.

    // Exemptions.
    assert_same(0, _g2mlHouseStyleTestRun($phar, $g, "<?php\n/**\n * Copyright (c) MWBM Partners Ltd.\n */\n\ndeclare(strict_types=1);\n\nnamespace A\\B;\n\nuse A\\C;\nuse A\\D;\n\nrequire_once __DIR__ . '/a.php';\ninclude 'b.php';\n"), 'Groups of declare, namespace, use and require lines need no comment.'); // Exempt.
    assert_same(1, _g2mlHouseStyleTestRun($phar, $g, $header . "\nrequire_once 'a.php';\n\$x = 1;\n"), 'A require mixed with a real statement still needs a comment.'); // Not exempt.
    assert_same(0, _g2mlHouseStyleTestRun($phar, $g, $header . "\n// Doc.\nfunction a(): int\n{\n    \$x = 1; // Set.\n\n    return \$x;\n}\n"), 'A lone return before the closing brace of a function needs no comment.'); // Exempt.
    assert_same(1, _g2mlHouseStyleTestRun($phar, $g, $header . "\n// Doc.\nfunction a(): int\n{\n    \$x = 1; // Set.\n\n    echo 1;\n    return \$x;\n}\n"), 'A return with another statement still needs a comment.'); // Not exempt.
    assert_same(0, _g2mlHouseStyleTestRun($phar, $g, $header . "\n// Doc.\n\$f = array_map(function (\$v) // Map.\n{\n    \$w = \$v; // Copy.\n\n    // Comment.\n    echo 1;\n\n});\n"), 'A lone closer such as }); needs no comment.'); // Exempt.
    assert_same(0, _g2mlHouseStyleTestRun($phar, $g, $header . "\n// Make one.\n\$o = new class\n{\n    public \$p = 1;\n    public function m(): void {}\n};\n"), 'Members of an anonymous class are not statements.'); // Not counted.

    // Inline HTML.
    $template = $header . "\n// Set up.\n\$a = 1;\n?>\n<div>\n    <?php echo \$a; // Shown. ?>\n</div>\n\n<p>text</p>\n\n<section>\n    <?php echo \$a; ?>\n</section>\n\n<?php // Another. ?>\n<footer><?php echo \$a; ?></footer>\n"; // Blocks separated by blank lines, one echo without a comment.
    assert_same(1, _g2mlHouseStyleTestRun($phar, $g, $template), 'An inline echo with no comment in its own HTML block must be found.'); // One finding.
    assert_same(0, _g2mlHouseStyleTestRun($phar, $g, $header . "\n// Set up.\n\$a = 1;\n?>\n\n\n<p>text</p>\n"), 'Blank lines inside plain HTML are blank lines, and HTML alone is not a statement.'); // Nothing.
});
