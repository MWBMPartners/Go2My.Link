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
 * 🧪 Check — the standing rules for workflows, and the two pull request checks
 * ============================================================================
 *
 * Reads every file in .github/workflows as plain text (no YAML library), and
 * runs scripts/ci-check-changelog.sh and scripts/ci-check-commits.sh against a
 * throwaway git repository. The script tests print SKIPPED where git is not
 * installed (some PHP test images do not have it).
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #341
 * ============================================================================
 */

declare(strict_types=1);

/**
 * Every workflow file, as file name => text.
 *
 * @return array<string, string>
 */
function _g2mlCiStandardsWorkflows(): array
{
    $root  = dirname(__DIR__, 2) . '/.github/workflows/';
    $files = array_merge((array) glob($root . '*.yml'), (array) glob($root . '*.yaml'));
    $texts = array();

    // Read each workflow file into the list, keyed by its file name.
    foreach ($files as $file)
    {
        $texts[basename($file)] = (string) file_get_contents($file);
    }

    return $texts;
}

/**
 * Run a shell command in a folder. Returns the exit status and the output.
 *
 * @param  string $folder
 * @param  string $command
 * @return array{0: int, 1: string}
 */
function _g2mlCiStandardsRun(string $folder, string $command): array
{
    $output = array();
    $status = 0;

    // Run the command in the folder, keeping its output and exit status.
    exec('cd ' . escapeshellarg($folder) . ' && ' . $command . ' 2>&1', $output, $status);

    return array($status, implode("\n", $output));
}

/**
 * A new git repository with one commit, or '' when git is not installed.
 *
 * @return string
 */
function _g2mlCiStandardsRepository(): string
{
    $found = _g2mlCiStandardsRun(sys_get_temp_dir(), 'command -v git');

    // Skip the whole test, with a message, when git is not installed.
    if ($found[0] !== 0)
    {
        echo 'SKIPPED: git is not installed' . PHP_EOL;

        // Tell the caller there is no repository.
        return '';
    }

    // Make a new folder with a random name, start a git repository there and make a first commit.
    $folder = sys_get_temp_dir() . '/g2ml-ci-' . bin2hex(random_bytes(8));
    mkdir($folder);
    _g2mlCiStandardsRun($folder, 'git init -q');
    _g2mlCiStandardsCommit($folder, 'readme.txt', 'chore: start');

    return $folder;
}

/**
 * Add a line to a file and commit it with the given first line.
 *
 * @param  string $folder
 * @param  string $file
 * @param  string $subject
 * @return void
 */
function _g2mlCiStandardsCommit(string $folder, string $file, string $subject): void
{
    file_put_contents($folder . '/' . $file, $subject . PHP_EOL, FILE_APPEND);

    // Build the git command with a fixed name, address and no signing, then add everything and commit with the subject.
    $git    = 'git -c user.name=test -c user.email=test@example.com -c commit.gpgsign=false -c core.hooksPath=/dev/null';
    $result = _g2mlCiStandardsRun($folder, 'git add -A && ' . $git . ' commit -q -m ' . escapeshellarg($subject));

    // Check the commit worked.
    assert_same(0, $result[0], 'The test commit failed: ' . $result[1]);
}

/**
 * Delete a test repository made by _g2mlCiStandardsRepository().
 *
 * @param  string $folder
 * @return void
 */
function _g2mlCiStandardsRemove(string $folder): void
{
    _g2mlCiStandardsRun(sys_get_temp_dir(), 'rm -rf -- ' . escapeshellarg($folder));
}

/**
 * Run one of the check scripts over the last commit of a test repository.
 *
 * @param  string $folder
 * @param  string $script
 * @param  string $branch
 * @param  string $author
 * @return int
 */
function _g2mlCiStandardsCheck(string $folder, string $script, string $branch, string $author = 'someone'): int
{
    $path   = dirname(__DIR__, 2) . '/scripts/' . $script;
    $result = _g2mlCiStandardsRun($folder, 'sh ' . escapeshellarg($path) . ' HEAD~1 HEAD ' . escapeshellarg($branch) . ' ' . escapeshellarg($author));

    return $result[0];
}

// Test: every action in every workflow is pinned to a full commit SHA (#341)
test('every action in every workflow is pinned to a full commit SHA (#341)', function (): void
{
    $problems = array();
    $seen     = 0;

    // Find every workflow's "uses" line.
    foreach (_g2mlCiStandardsWorkflows() as $name => $text)
    {
        $matches = array();
        preg_match_all('/^\s*(?:-\s+)?uses:\s*(\S+)/m', $text, $matches);

        // Count each action that is used.
        foreach ($matches[1] as $used)
        {
            $seen = $seen + 1;

            // Record a problem when an action is not pinned to a full 40-character commit.
            if (preg_match('/^[^@\'"]+@[0-9a-f]{40}$/', $used) !== 1)
            {
                $problems[] = $name . ': ' . $used;
            }
        }
    }

    // Check at least one action was found and that none are unpinned.
    assert_true($seen > 0, 'No "uses:" lines were found');
    assert_same(0, count($problems), implode(' | ', $problems));
});

// Test: every workflow states its permissions (#341)
test('every workflow states its permissions (#341)', function (): void
{
    foreach (_g2mlCiStandardsWorkflows() as $name => $text)
    {
        assert_true(preg_match('/^permissions:/m', $text) === 1, $name . ' has no top-level permissions:');
    }
});

// Test: changelog check: passes only when CHANGELOG.md changed or a bot opened an automatic branch (#341)
test('changelog check: passes only when CHANGELOG.md changed or a bot opened an automatic branch (#341)', function (): void
{
    $folder = _g2mlCiStandardsRepository();

    // Stop the test when there is no repository.
    if ($folder === '')
    {
        return;
    }

    // Check the changelog script: code only fails, a dependency update passes when made by the update robot, and a plain one fails.
    try
    {
        _g2mlCiStandardsCommit($folder, 'code.txt', 'feat: something');
        assert_same(1, _g2mlCiStandardsCheck($folder, 'ci-check-changelog.sh', 'wip/x'));
        assert_same(0, _g2mlCiStandardsCheck($folder, 'ci-check-changelog.sh', 'dependabot/github_actions/x', 'dependabot[bot]'));
        assert_same(1, _g2mlCiStandardsCheck($folder, 'ci-check-changelog.sh', 'dependabot/github_actions/x'));
        assert_same(1, _g2mlCiStandardsCheck($folder, 'ci-check-changelog.sh', 'wip/x', 'dependabot[bot]'));
        assert_same(0, _g2mlCiStandardsCheck($folder, 'ci-check-changelog.sh', 'backport/pr-1/alpha', 'github-actions[bot]'));
        assert_same(1, _g2mlCiStandardsCheck($folder, 'ci-check-changelog.sh', 'backport/pr-1/alpha'));

        // Add a changelog change and check the script now passes.
        _g2mlCiStandardsCommit($folder, 'CHANGELOG.md', 'docs: note it');
        assert_same(0, _g2mlCiStandardsCheck($folder, 'ci-check-changelog.sh', 'wip/x'));

        // Check a bad starting commit gives exit code 2, then always remove the temporary folder.
        $path = dirname(__DIR__, 2) . '/scripts/ci-check-changelog.sh';
        assert_same(2, _g2mlCiStandardsRun($folder, 'sh ' . escapeshellarg($path) . ' nosuchcommit HEAD')[0], 'A bad commit is an error, not a pass');
    }
    finally
    {
        _g2mlCiStandardsRemove($folder);
    }
});

test('changelog check: a backport opened with BACKPORT_TOKEN passes only when it just moves action pins', function (): void
{
    $folder = _g2mlCiStandardsRepository(); // A throwaway repository.

    if ($folder === '') // No git here.
    {
        return; // Already reported as skipped.
    }

    $script = dirname(__DIR__, 2) . '/scripts/ci-check-changelog.sh'; // The check.
    $bot    = '41898282+github-actions[bot]@users.noreply.github.com'; // Who the backport workflow commits as.
    $branch = 'backport/security/alpha-pr-12'; // A name the workflow makes.
    $old    = str_repeat('a', 40); // The pin before.
    $new    = str_repeat('b', 40); // The pin after.
    $before = "steps:\n  - name: Checkout\n    uses: actions/checkout@" . $old . "  # v1.0.0\n"; // The starting workflow.
    $pinned = str_replace($old . '  # v1.0.0', $new . '  # v1.0.1', $before); // Only the pin moved.

    // Commit whatever is in the folder, under the given committer address.
    $commit = function (string $email) use ($folder): void
    {
        $git    = 'git -c user.name=test -c user.email=' . escapeshellarg($email) . ' -c commit.gpgsign=false -c core.hooksPath=/dev/null'; // No hooks, no signing.
        $result = _g2mlCiStandardsRun($folder, 'git add -A && ' . $git . ' commit -q --allow-empty -m "ci: change"'); // Commit.
        assert_same(0, $result[0], 'The test commit failed: ' . $result[1]); // It must work.
    };

    // Run the check over the last commit with the given facts about the pull request.
    $check = function (string $head, string $headRepository, string $base) use ($folder, $script): int
    {
        $words = array('HEAD~1', 'HEAD', $head, 'a-person', $headRepository, 'owner/repo', $base); // As the workflow passes them.
        return _g2mlCiStandardsRun($folder, 'sh ' . escapeshellarg($script) . ' ' . implode(' ', array_map('escapeshellarg', $words)))[0]; // Exit status.
    };

    try
    {
        mkdir($folder . '/.github/workflows', 0777, true); // Where workflows live.
        $file = $folder . '/.github/workflows/ci.yml'; // One workflow.
        file_put_contents($file, $before); // As it was.
        $commit($bot); // The starting point.
        file_put_contents($file, $pinned); // Move the pin.
        $commit($bot); // As the workflow would.

        assert_same(0, $check($branch, 'owner/repo', 'alpha'), 'A genuine backport'); // Let through.
        assert_same(1, $check('wip/x', 'owner/repo', 'alpha'), 'An ordinary branch'); // Checked.
        assert_same(1, $check('backport/security/alpha-pr-12-more', 'owner/repo', 'alpha'), 'A name the workflow does not make'); // Checked.
        assert_same(1, $check($branch, 'someone/repo', 'alpha'), 'A copy of the repository'); // Checked.
        assert_same(1, $check($branch, '', 'alpha'), 'An unknown repository'); // Checked.
        assert_same(1, $check($branch, 'owner/repo', 'beta'), 'A different target'); // Checked.
        assert_same(1, $check('backport/security/main-pr-12', 'owner/repo', 'main'), 'main is never a backport target'); // Checked.

        // Each of these changes something a backport never does.
        $refused = array(
            'another line changed' => str_replace('name: Checkout', 'name: Other', $pinned),
            'a different action'   => str_replace('actions/checkout', 'someone/checkout', $before),
            'an added action'      => $pinned . '    uses: someone/else@' . $new . "\n",
            'a tag, not a pin'     => str_replace($new, 'v2', $pinned),
        );

        foreach ($refused as $why => $text) // Each bad change.
        {
            file_put_contents($file, $before); // Back to the start.
            $commit($bot); // Recorded.
            file_put_contents($file, $text); // The bad change.
            $commit($bot); // Recorded.
            assert_same(1, $check($branch, 'owner/repo', 'alpha'), $why); // Checked.
        }

        file_put_contents($file, $before); // Back to the start.
        $commit($bot); // Recorded.
        file_put_contents($file, $pinned); // A good change.
        $commit('person@example.com'); // But committed by a person.
        assert_same(1, $check($branch, 'owner/repo', 'alpha'), 'A commit by a person'); // Checked.

        file_put_contents($file, $before); // Back to the start.
        $commit($bot); // Recorded.
        file_put_contents($file, $pinned); // A good change.
        file_put_contents($folder . '/code.txt', "more\n"); // Plus another file.
        $commit($bot); // Recorded.
        assert_same(1, $check($branch, 'owner/repo', 'alpha'), 'A file outside the workflows'); // Checked.

        file_put_contents($folder . '/.github/workflows/new.yml', $pinned); // A whole new workflow.
        $commit($bot); // Recorded.
        assert_same(1, $check($branch, 'owner/repo', 'alpha'), 'A new workflow file'); // Checked.
    }
    finally
    {
        _g2mlCiStandardsRemove($folder); // Tidy up.
    }
});

// Test: commit message check: accepts the project form and refuses the rest (#341)
test('commit message check: accepts the project form and refuses the rest (#341)', function (): void
{
    $folder = _g2mlCiStandardsRepository();

    // Stop the test when there is no repository.
    if ($folder === '')
    {
        return;
    }

    // List good and bad commit subjects.
    try
    {
        $good = array('feat: add a thing', 'fix(login): stop a double sign-in', 'feat(api)!: change an answer');
        $bad  = array('merge: bring changes in', 'Fix the thing', 'feat:no space', 'feature: wrong type', 'docs+ci: two types');

        // Check every good subject is accepted.
        foreach ($good as $subject)
        {
            _g2mlCiStandardsCommit($folder, 'code.txt', $subject);
            assert_same(0, _g2mlCiStandardsCheck($folder, 'ci-check-commits.sh', 'wip/x'), 'Refused: ' . $subject);
        }

        // Check every bad subject is refused, and that a robot backport branch passes only when made by the robot.
        foreach ($bad as $subject)
        {
            _g2mlCiStandardsCommit($folder, 'code.txt', $subject);
            assert_same(1, _g2mlCiStandardsCheck($folder, 'ci-check-commits.sh', 'wip/x'), 'Accepted: ' . $subject);
            assert_same(0, _g2mlCiStandardsCheck($folder, 'ci-check-commits.sh', 'backport/pr-1/alpha', 'github-actions[bot]'));
            assert_same(1, _g2mlCiStandardsCheck($folder, 'ci-check-commits.sh', 'backport/pr-1/alpha'));
        }

        // Check a bad starting commit gives exit code 2, then always remove the temporary folder.
        $path = dirname(__DIR__, 2) . '/scripts/ci-check-commits.sh';
        assert_same(2, _g2mlCiStandardsRun($folder, 'sh ' . escapeshellarg($path) . ' nosuchcommit HEAD')[0], 'A bad commit is an error, not a pass');
    }
    finally
    {
        _g2mlCiStandardsRemove($folder);
    }
});

test('commit message check: a listed old commit is skipped and nothing else is (#341)', function (): void
{
    $folder = _g2mlCiStandardsRepository(); // A throw-away repository.

    if ($folder === '') // Git is not available here.
    {
        return; // Nothing to test.
    }

    try
    {
        _g2mlCiStandardsCommit($folder, 'code.txt', 'wip(setup): an old commit'); // A subject that breaks the form.
        $hash = trim(_g2mlCiStandardsRun($folder, 'git rev-parse HEAD')[1]); // Its full hash.
        assert_same(1, _g2mlCiStandardsCheck($folder, 'ci-check-commits.sh', 'wip/x'), 'Not listed yet'); // Refused without the list.

        mkdir($folder . '/.github/lint', 0777, true); // Where the list lives.
        file_put_contents($folder . '/.github/lint/commit-message-exceptions.txt', "# a comment\n" . $hash . " reason\n"); // List it.
        assert_same(0, _g2mlCiStandardsCheck($folder, 'ci-check-commits.sh', 'wip/x'), 'Listed commit skipped'); // Now skipped.

        _g2mlCiStandardsCommit($folder, 'code.txt', 'Another bad subject'); // A second bad commit, not listed.
        assert_same(1, _g2mlCiStandardsCheck($folder, 'ci-check-commits.sh', 'wip/x'), 'A different bad commit still fails'); // Still refused.
    }
    finally
    {
        _g2mlCiStandardsRemove($folder); // Tidy up.
    }
});

test('no workflow starts on pull_request_target, which GitHub blocks by default', function (): void
{
    $folder = dirname(__DIR__, 2) . '/.github/workflows'; // Where the workflows are.
    $files  = glob($folder . '/*.yml'); // Every one.
    assert_true(count($files) > 5, 'the workflows were not found'); // Really read.

    foreach ($files as $file) // Each workflow.
    {
        $text = (string) file_get_contents($file); // Its text.
        assert_same(0, preg_match('/^\s*pull_request_target\s*:/m', $text), basename($file)); // Never used as a trigger.
    }
});

test('ci, standards and quality run on a push to every branch, with the documents-only filter on push only (#341)', function (): void
{
    $folder = dirname(__DIR__, 2) . '/.github/workflows'; // Where the workflows are.

    foreach (array('ci', 'standards', 'quality') as $name) // The three that must reach the working branch.
    {
        $text = (string) file_get_contents($folder . '/' . $name . '.yml'); // Its text.
        $text = preg_replace('/^\s*#.*$/m', '', $text); // Comments cannot satisfy a rule.
        $head = substr($text, (int) strpos($text, "\non:"), (int) strpos($text, "\npermissions:") - (int) strpos($text, "\non:")); // Only the "on:" block.

        assert_same(1, preg_match("/^  push:\\s*\n\\s+branches:\\s*\n\\s+- '\\*\\*'/m", $head), $name . ': push must run on every branch'); // All branches.
        assert_same(0, preg_match('/^\s+- (main|alpha|beta|release-candidate)\s*$/m', $head), $name . ': no fixed branch list on push'); // Old list gone.
        assert_same(1, preg_match('/^    paths-ignore:/m', $head), $name . ': the documents-only filter is on the push trigger'); // Filter present.
        assert_same(0, preg_match('/^  pull_request:[ \t]*\n    /m', $head), $name . ': pull_request must have no paths or branches filter'); // Required checks would wait for ever.
        assert_contains('cancel-in-progress: true', $text, $name . ': the per-branch cancel setting stays'); // Kept.
        foreach (array('\*\*\.md', 'docs/\*\*', '\.claude/\*\*', '\.OpenAI/\*\*') as $pattern) // The four ignored paths.
        {
            assert_same(1, preg_match('#- \'' . $pattern . '\'#', $head), $name . ': ignores ' . $pattern); // Each present.
        }
    }
});

test('commit messages and changed code coverage also run on a push, from the merge base with origin/alpha (#341)', function (): void
{
    $folder = dirname(__DIR__, 2) . '/.github/workflows'; // Where the workflows are.
    $standards = (string) file_get_contents($folder . '/standards.yml'); // Its text.
    $quality   = (string) file_get_contents($folder . '/quality.yml'); // Its text.

    foreach (array('commit-messages' => $standards, 'changed-code-coverage' => $quality) as $job => $text) // The two jobs.
    {
        $start = strpos($text, "\n  " . $job . ':'); // Where the job begins.
        assert_true($start !== false, $job . ' exists'); // Found.
        $end  = strpos($text, "\n\n  # ", $start + 1); // Next commented job.
        // The job ends at the next commented job, or at the end of the text when there is none.
        if ($end === false)
        {
            $blockEnd = strlen($text); // No next job, so take the rest.
        }
        else
        {
            $blockEnd = $end; // Stop where the next job begins.
        }

        $block = substr($text, (int) $start, $blockEnd - (int) $start); // Just this job.
        assert_same(0, preg_match('/^    if:/m', $block), $job . ' has no pull-request-only condition'); // Runs on both.
        assert_contains('git merge-base origin/alpha HEAD', $block, $job . ' starts from the merge base'); // Push starting point.
        assert_contains('fetch-depth: 0', $block, $job . ' fetches the whole history'); // Needed for the merge base.
    }

    $changelog = substr($standards, (int) strpos($standards, "\n  changelog:"), 400); // The changelog job's top.
    assert_contains("if: github.event_name == 'pull_request'", $changelog, 'Changelog updated stays pull-request only'); // Unchanged.
});

test('HTML and CSS validity uses the W3C Nu checker, pinned, and blocks after its clean run (#341, D-117)', function (): void
{
    $folder    = dirname(__DIR__, 2) . '/.github/workflows'; // Where the workflows are.
    $standards = (string) file_get_contents($folder . '/standards.yml'); // Its text.
    $quality   = (string) file_get_contents($folder . '/quality.yml'); // Its text.
    $pages     = (string) file_get_contents(dirname(__DIR__, 2) . '/scripts/ci-page-checks.sh'); // The rendered-page checks.
    $ci        = (string) file_get_contents($folder . '/ci.yml'); // The main workflow.

    foreach (array($standards, $quality, $pages) as $text) // Every place that used to run html-validate.
    {
        $code = preg_replace('/^\s*#.*$/m', '', $text); // Comments cannot satisfy a rule.
        assert_same(0, preg_match('/html-validate|HTML_VALIDATE/i', (string) $code), 'html-validate is no longer used'); // Gone.
    }

    assert_same(1, preg_match('/VNU_JAR_VERSION: "\d+\.\d+\.\d+"/', $standards), 'vnu-jar is pinned to an exact version in standards.yml'); // Exact.
    assert_same(1, preg_match('/VNU_JAR_VERSION: "\d+\.\d+\.\d+"/', $quality), 'vnu-jar is pinned to an exact version in quality.yml'); // Exact.
    assert_contains('--ignore-scripts', $standards, 'install scripts stay switched off'); // Safety.
    assert_contains('--errors-only --filterfile .github/lint/vnu-filter.txt', $standards, 'standards.yml runs the Nu checker with the filter file'); // Command.
    assert_contains('--css', $standards, 'the own CSS files are checked in CSS mode'); // CSS.
    assert_contains('--errors-only --filterfile .github/lint/vnu-filter.txt', $pages, 'the rendered pages use the same command'); // Command.
    assert_true(is_file(dirname(__DIR__, 2) . '/.github/lint/vnu-filter.txt'), 'the filter file exists'); // Present.

    $start = strpos($standards, "\n  html-validity:"); // The job.
    assert_true($start !== false, 'the job exists'); // Found.
    $block = substr($standards, (int) $start, 700); // Top of the job.
    assert_contains('name: HTML and CSS validity', $block, 'the job has its new name'); // Renamed.
    assert_false(str_contains($block, 'continue-on-error'), 'the job fails the run on a finding (D-117)'); // Blocking.

    $config = (string) file_get_contents(dirname(__DIR__, 2) . '/.github/lint/stylelintrc.json'); // The rules file.
    assert_contains('stylelint-config-recommended', $config, 'Stylelint uses the recommended set'); // Switched.
    assert_same(0, preg_match('/config-standard/', $config . $standards), 'the standard set is gone'); // Gone.
    assert_contains('STYLELINT_CONFIG_VERSION: "14.0.1"', $standards, 'the Stylelint config is pinned'); // Pinned.
    assert_same(0, preg_match('/CSS lint \(advisory\)/', $ci), 'the rule-less advisory CSS step is gone from ci.yml'); // Removed.
});
