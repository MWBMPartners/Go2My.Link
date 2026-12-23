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
 * 🧪 Check — the scripts behind the quality checks (#341)
 * ============================================================================
 *
 * The copied-library list and its checks, the coverage report, and the parts of
 * the page builder that need no database. NOT covered here (they only run on
 * GitHub): recording with PCOV, building the pages, the page checking tools,
 * Semgrep, and the question to the vulnerability database.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #341
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/scripts/ci-check-libraries-lib.php';
require_once dirname(__DIR__, 2) . '/scripts/ci-coverage-lib.php';

// The real list of copied libraries must match the real files under web/.
test('copied libraries: the list matches the files under web/ (#341)', function (): void
{
    $root = dirname(__DIR__, 2);
    $list = json_decode((string) file_get_contents($root . '/.github/lint/copied-libraries.json'), true);

    // Enough library files must be found, and the check must report no problems.
    assert_true(count(g2mlLibraries_files($root)) > 10, 'Too few library files were found');
    assert_same('', implode(' | ', g2mlLibraries_problems($root, $list)));
});

// A changed, missing or unlisted library file must be reported.
test('copied libraries: a changed, missing or unlisted file is reported (#341)', function (): void
{
    $folder = sys_get_temp_dir() . '/g2ml-lib-' . bin2hex(random_bytes(8));
    mkdir($folder . '/web/site/vendor', 0700, true);
    file_put_contents($folder . '/web/site/vendor/a.js', 'one');
    file_put_contents($folder . '/web/site/vendor/new.js', 'new');
    file_put_contents($folder . '/web/site/vendor/GeoLite2-Country.mmdb', 'downloaded');
    $list = array('libraries' => array(array(
        'name'      => 'a',
        'ecosystem' => 'npm',
        'version'   => '1.0.0',
        'files'     => array('web/site/vendor/a.js' => hash('sha256', 'other'), 'web/site/vendor/gone.js' => 'x'),
    )));

    // Run the check on the made-up folder, then always remove the folder.
    try
    {
        $problems = implode(' | ', g2mlLibraries_problems($folder, $list));

        // Each kind of problem is named, a downloaded ignored file is skipped, and an empty list never passes.
        assert_contains('Changed since it was listed (update its version and fingerprint): web/site/vendor/a.js', $problems);
        assert_contains('Listed but not there: web/site/vendor/gone.js', $problems);
        assert_contains('Not listed: web/site/vendor/new.js', $problems);
        assert_false(str_contains($problems, '.mmdb'), 'A downloaded, ignored file is not a library');
        assert_same(1, count(g2mlLibraries_problems($folder, array('libraries' => array()))), 'An empty list never passes');
    }
    finally
    {
        unlink($folder . '/web/site/vendor/a.js');
        unlink($folder . '/web/site/vendor/new.js');
        unlink($folder . '/web/site/vendor/GeoLite2-Country.mmdb');
        rmdir($folder . '/web/site/vendor');
        rmdir($folder . '/web/site');
        rmdir($folder . '/web');
        rmdir($folder);
    }
});

// The licence check must accept good entries and report each kind of fault.
test('copied libraries: licences and the notices file are checked (#341)', function (): void
{
    $good = array('name' => 'a', 'ecosystem' => 'npm', 'version' => '1.2.3', 'licence' => 'MIT');
    $notices = "| `a` | 1.2.3 | MIT |\n";

    // A clean list passes.
    assert_same(array(), g2mlLibraries_licenceProblems(array('libraries' => array($good)), $notices), 'A clean list passes');

    // An entry with no licence is reported.
    $none = $good;
    unset($none['licence']);
    assert_contains('No licence is recorded for a 1.2.3', implode(' | ', g2mlLibraries_licenceProblems(array('libraries' => array($none)), $notices)));

    // A licence that is not approved and has no decision number is reported.
    $odd = $good;
    $odd['licence'] = 'GPL-3.0-only';
    assert_contains('is not approved and no decision number is recorded', implode(' | ', g2mlLibraries_licenceProblems(array('libraries' => array($odd)), $notices)));

    // Giving it a decision number makes it pass.
    $odd['decision'] = 'D-155';
    assert_same(array(), g2mlLibraries_licenceProblems(array('libraries' => array($odd)), $notices), 'A decision number accepts it');

    // Every part of a licence written as two joined licences is checked.
    $both = $good;
    $both['licence'] = 'CC-BY-4.0 AND OFL-1.1';
    assert_same(1, count(g2mlLibraries_licenceProblems(array('libraries' => array($both)), $notices)), 'Every part of a joined licence counts');

    // A notices file with the wrong version, an empty notices file and an empty list are each reported.
    assert_contains('does not name a 1.2.3', implode(' | ', g2mlLibraries_licenceProblems(array('libraries' => array($good)), "| `a` | 9.9.9 | MIT |\n")), 'The version must be on the same line');
    assert_contains('is missing or empty', implode(' | ', g2mlLibraries_licenceProblems(array('libraries' => array($good)), '')));
    assert_same(1, count(g2mlLibraries_licenceProblems(array('libraries' => array()), $notices)), 'An empty list never passes');
});

// The real list and the real notices file must agree.
test('copied libraries: the real list has licences and the real notices name every entry (#341)', function (): void
{
    $root = dirname(__DIR__, 2);
    $list = json_decode((string) file_get_contents($root . '/.github/lint/copied-libraries.json'), true);

    // No licence problem may be found.
    assert_same(array(), g2mlLibraries_licenceProblems($list, (string) file_get_contents($root . '/THIRD-PARTY-NOTICES.md')));
});

// A CDN link that is not on the list must be reported.
test('copied libraries: a CDN link that is not on the list is reported (#341)', function (): void
{
    $folder = sys_get_temp_dir() . '/g2ml-cdn-' . bin2hex(random_bytes(8));
    mkdir($folder . '/web', 0700, true);
    $file = $folder . '/web/page.php';
    $list = array('libraries' => array(
        array('name' => 'bootstrap', 'ecosystem' => 'npm', 'version' => '5.3.3'),
        array('name' => '@fortawesome/fontawesome-free', 'ecosystem' => 'npm', 'version' => '6.5.1', 'cdnNames' => array('font-awesome')),
    ));

    // Check listed links first, then links with the wrong version or not listed, and always remove the folder.
    try
    {
        file_put_contents($file, '<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"><link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">');
        assert_same(array(), g2mlLibraries_cdnProblems($folder, $list), 'Listed links pass');

        // Links with a different version and an unlisted library must be reported.
        file_put_contents($file, '<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/b.js"></script><script src="https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/l.js"></script>');
        $problems = implode(' | ', g2mlLibraries_cdnProblems($folder, $list));
        assert_contains('web/page.php loads bootstrap 5.3.2 from a CDN', $problems, 'A different version is not the listed one');
        assert_contains('loads leaflet 1.9.4 from a CDN', $problems);
    }
    finally
    {
        // Remove the made-up files and folders.
        unlink($file);
        rmdir($folder . '/web');
        rmdir($folder);
    }
});

// The real pages must load only listed libraries from a CDN.
test('copied libraries: the real pages load only listed libraries from a CDN (#341)', function (): void
{
    $root = dirname(__DIR__, 2);
    $list = json_decode((string) file_get_contents($root . '/.github/lint/copied-libraries.json'), true);

    // No CDN problem may be found.
    assert_same(array(), g2mlLibraries_cdnProblems($root, $list));
});

// A data entry must not be sent to the vulnerability database.
test('copied libraries: a data entry is not sent to the vulnerability database (#341)', function (): void
{
    $list = array('libraries' => array(
        array('name' => 'a', 'ecosystem' => 'npm', 'version' => '1.0.0'),
        array('name' => 'Data', 'ecosystem' => 'data', 'kind' => 'data', 'version' => '1'),
    ));

    // Only the real library is sent as a query, and an empty answer gives no findings.
    assert_same(1, count(g2mlLibraries_query($list)['queries']));
    assert_same(array(), g2mlLibraries_findings($list, array('results' => array(array()))));
});

// The vulnerability answer must be read correctly, and a broken answer must never count as a pass.
test('copied libraries: the vulnerability answer is read, and a broken one is never a pass (#341)', function (): void
{
    $list = array('libraries' => array(
        array('name' => 'a', 'ecosystem' => 'npm', 'version' => '1.0.0'),
        array('name' => 'b', 'ecosystem' => 'npm', 'version' => '2.0.0'),
    ));

    // The query must hold the second library with its name and version.
    $query = g2mlLibraries_query($list);
    assert_same('b', $query['queries'][1]['package']['name']);
    assert_same('2.0.0', $query['queries'][1]['version']);

    // A finding is reported against the right library; clean, short, error and non-JSON answers are not passes.
    $found = g2mlLibraries_findings($list, array('results' => array(array(), array('vulns' => array(array('id' => 'GHSA-x'))))));
    assert_same(array('b 2.0.0: GHSA-x'), $found);
    assert_same(array(), g2mlLibraries_findings($list, array('results' => array(array(), array()))));
    assert_same(null, g2mlLibraries_findings($list, array('results' => array(array()))), 'Too few results');
    assert_same(null, g2mlLibraries_findings($list, array('code' => 3)), 'An error answer');
    assert_same(null, g2mlLibraries_findings($list, null), 'Not JSON');
});

// Only added or changed lines of PHP files under web/ must be counted.
test('coverage: only added and altered lines of web/ PHP are counted (#341)', function (): void
{
    $diff = "diff --git a/web/x.php b/web/x.php\n--- a/web/x.php\n+++ b/web/x.php\n@@ -1 +1,2 @@\n-a\n+b\n+++ b/web/not-a-file.php\n@@ -9,3 +10,0 @@\n-c\n@@ -20 +21 @@\n+d\n"
        . "diff --git a/web/_libraries/y.php b/web/_libraries/y.php\n--- a/web/_libraries/y.php\n+++ b/web/_libraries/y.php\n@@ -1 +1 @@\n+e\n"
        . "diff --git a/web/z.js b/web/z.js\n--- a/web/z.js\n+++ b/web/z.js\n@@ -1 +1 @@\n+f\n";

    // Only web/x.php is kept, with lines 1, 2 and 21 counted.
    assert_same(array('web/x.php' => array(1, 2, 21)), g2mlCoverage_changedLines($diff));
});

// Comments, blank lines and braces are not code, and a copied file counts only when it is identical.
test('coverage: comments, blanks and braces are not code; a copy counts only when identical (#341)', function (): void
{
    $code = "<?php\n// note\n\nfunction f()\n{\n    return 'a\nb';\n}\n";
    assert_same(array(4, 6, 7), array_keys(g2mlCoverage_codeLines($code)));

    // Make a copy of the folder where one file is identical and one is altered.
    $root = dirname(__DIR__, 2);
    $copy = sys_get_temp_dir() . '/g2ml-cov-' . bin2hex(random_bytes(8));
    mkdir($copy . '/web/_functions', 0700, true);
    copy($root . '/web/_functions/security.php', $copy . '/web/_functions/security.php');
    file_put_contents($copy . '/web/_functions/auth.php', 'altered');

    // Map the coverage of the copy back to the real files, and always remove the copy afterwards.
    try
    {
        $kept = g2mlCoverage_mapToRepository(array(
            $copy . '/web/_functions/security.php' => array(10 => -1, 11 => 3),
            $copy . '/web/_functions/auth.php'     => array(1 => 1),
            $root . '/tests/bootstrap.php'         => array(1 => 1),
        ), $root);

        // Only the identical copy of the file is kept, under its real repository path.
        assert_same(array('web/_functions/security.php' => array(10 => 0, 11 => 1)), $kept);
    }
    finally
    {
        // Remove the files and folders made for this test.
        unlink($copy . '/web/_functions/security.php');
        unlink($copy . '/web/_functions/auth.php');
        rmdir($copy . '/web/_functions');
        rmdir($copy . '/web');
        rmdir($copy);
    }
});

// The coverage report passes at 80 percent, fails below it, and refuses to pass without data.
test('coverage report: passes at 80%, fails below it, and refuses to pass without data (#341)', function (): void
{
    $folder = _g2mlCiStandardsRepository();

    // Stop quietly when the test repository could not be made.
    if ($folder === '')
    {
        return;
    }

    // Run the report on a small test repository, and always remove it afterwards.
    try
    {
        mkdir($folder . '/web');
        mkdir($folder . '/data');
        file_put_contents($folder . '/web/a.php', "<?php\n\$a = 1;\n\$b = 2;\n\$c = 3;\n\$d = 4;\n\$e = 5;\n");
        _g2mlCiStandardsCommit($folder, 'code.txt', 'feat: code');

        // Build the command that runs the report script.
        $path    = dirname(__DIR__, 2) . '/scripts/ci-coverage.php';
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($path) . ' data HEAD~1 HEAD';

        // With no data files the report must exit with code 2.
        assert_same(2, _g2mlCiStandardsRun($folder, $command)[0], 'No data');

        // An unfinished file is counted, and not read.
        file_put_contents($folder . '/data/half.part', '{"web/a.php":');

        // With 3 of 5 lines run, the report fails and names the missing lines.
        file_put_contents($folder . '/data/1.json', json_encode(array('web/a.php' => array(2 => 1, 3 => 1, 4 => 1, 5 => 0, 6 => 0))));
        $result = _g2mlCiStandardsRun($folder, $command);
        assert_same(1, $result[0], $result[1]);
        assert_contains('3 of 5 lines (60.0%)', $result[1]);
        assert_contains('.part files found (not read): 1', $result[1]);
        assert_contains('web/a.php lines 5, 6', $result[1]);

        // A second process ran one of the missed lines.
        file_put_contents($folder . '/data/2.json', json_encode(array('web/a.php' => array(5 => 1))));
        $result = _g2mlCiStandardsRun($folder, $command);
        assert_same(0, $result[0], $result[1]);
        assert_contains('4 of 5 lines (80.0%)', $result[1]);

        // A changed file that no test loaded counts as not run.
        file_put_contents($folder . '/web/never.php', "<?php\n\$f = 6;\n");
        _g2mlCiStandardsCommit($folder, 'code.txt', 'feat: more code');
        $result = _g2mlCiStandardsRun($folder, $command);
        assert_same(1, $result[0], $result[1]);
        assert_contains('web/never.php lines 2', $result[1]);
    }
    finally
    {
        _g2mlCiStandardsRemove($folder);
    }
});

// Every address the page builder asks for must have a page, and without a database it must fail.
test('page builder: every address it asks for has a page, and without a database it fails (#341)', function (): void
{
    $root   = dirname(__DIR__, 2);
    $script = (string) file_get_contents($root . '/scripts/ci-rendered-pages.php');
    $found  = array();
    preg_match_all("/'(public|user|admin)' => array\\(.*?'routes' => array\\(([^)]*)\\)/s", $script, $found, PREG_SET_ORDER);

    // The three page lists must be found.
    assert_same(3, count($found), 'The three page lists were not found');

    // Check the pages of each list in turn.
    foreach ($found as $group)
    {
        $pages = $root . '/web/Go2My.Link/_admin/public_html/pages';

        // The public pages live in a different folder from the admin pages.
        if ($group[1] === 'public')
        {
            $pages = $root . '/web/Go2My.Link/public_html/pages';
        }

        // Read the list of addresses.
        preg_match_all("/'([^']*)'/", $group[2], $routes);

        // Each address must have a page file.
        foreach ($routes[1] as $route)
        {
            if ($route !== '')
            {
                assert_true(is_file($pages . '/' . $route . '/index.php') || is_file($pages . '/' . $route . '.php'), 'No page for ' . $route);
            }
        }
    }

    // Run the page builder with a database that cannot be reached.
    $output = sys_get_temp_dir() . '/g2ml-pages-' . bin2hex(random_bytes(8));
    $result = _g2mlCiStandardsRun(
        $root,
        'env G2ML_TEST_DB_SOCKET= G2ML_TEST_DB_HOST=127.0.0.1 G2ML_TEST_DB_PORT=1 ' . escapeshellarg(PHP_BINARY)
        . ' scripts/ci-rendered-pages.php ' . escapeshellarg($output)
    );

    // Remove the output folder if the builder made one.
    if (is_dir($output . '/html'))
    {
        rmdir($output . '/html');
        rmdir($output);
    }

    // It must exit with code 2 and say there is no test database.
    assert_same(2, $result[0], $result[1]);
    assert_contains('No test database', $result[1]);
});

// A process stopped while saving must not leave a file the report would read.
test('coverage data is saved whole, under a .json name only when finished (#341)', function (): void
{
    // A private folder for this test, and one made-up recording.
    $folder = sys_get_temp_dir() . '/g2ml-coverage-' . bin2hex(random_bytes(8));
    mkdir($folder, 0700, true);
    $lines = array('web/a.php' => array(3 => 1));

    // Save once, then look at what is in the folder, and always clean up.
    try
    {
        assert_true(g2mlCoverage_save($folder, $lines), 'The data was not saved');

        // One whole .json file, and no part file left behind.
        $saved = glob($folder . '/*.json');
        assert_same(1, count($saved));
        assert_same(0, count(glob($folder . '/*.part')));
        assert_same(json_encode($lines), file_get_contents($saved[0]));

        // Data that cannot be turned into JSON (a name that is not UTF-8) is
        // refused, and no file of either kind is written for it.
        assert_false(g2mlCoverage_save($folder, array("web/\xFF.php" => array(1 => 1))), 'Bad data was accepted');
        assert_same(1, count(glob($folder . '/*')));
    }
    finally
    {
        // Remove every file the test made, then the folder.
        foreach (glob($folder . '/*') as $file)
        {
            unlink($file);
        }

        // Removed even when a check above has failed, so nothing is left behind.
        rmdir($folder);
    }
});
