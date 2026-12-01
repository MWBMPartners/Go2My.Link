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
 * 🧪 Unit test — data download files on test copies, and files left behind (#371)
 * ============================================================================
 *
 * Which copies may make data downloads, that a refusal happens before anything
 * is done, that an expired file is only forgotten once it is gone, and what the
 * seed holds. The clean-up against a database is in
 * tests/integration/cron_retention_test.php.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

// The functions under test.
require_once dirname(__DIR__, 2) . '/web/_functions/environment.php'; // Load it.
require_once dirname(__DIR__, 2) . '/web/_functions/data_rights.php'; // Load it.
require_once dirname(__DIR__, 2) . '/web/_functions/cron.php'; // Load it.

test('#371: only the live copy, and local development, may make data downloads', function (): void // One case.
{
    // The live copy at its own address.
    assert_true(g2ml_dataDownloadsAllowedFor('live', 'production', 'fpm-fcgi')); // Allowed.
    // Local development under PHP's own server.
    assert_true(g2ml_dataDownloadsAllowedFor('unknown', 'local', 'cli-server')); // Must hold.

    // Every test copy, however it is reached or run.
    foreach (['alpha', 'beta', 'rc'] as $test) // Each in turn.
    {
        assert_false(g2ml_dataDownloadsAllowedFor($test, 'production', 'fpm-fcgi'), $test); // Must not hold.
        assert_false(g2ml_dataDownloadsAllowedFor($test, 'local', 'cli-server'), $test); // Must not hold.
        assert_false(g2ml_dataDownloadsAllowedFor('live', $test, 'fpm-fcgi'), $test); // Must not hold.
    }

    // A copy nothing identifies runs no clean-up, so it makes no files either.
    assert_false(g2ml_dataDownloadsAllowedFor('unknown', 'production', 'fpm-fcgi')); // Must not hold.
});

test('#371: only a test copy or test address is sent to the live site', function (): void
{
    assert_true(g2ml_dataDownloadsOnTestCopy('beta', 'beta')); // A test copy.
    assert_true(g2ml_dataDownloadsOnTestCopy('live', 'alpha')); // A test address.
    assert_false(g2ml_dataDownloadsOnTestCopy('unknown', 'production')); // May be the live site.
    assert_false(g2ml_dataDownloadsOnTestCopy('unknown', 'local')); // A local set-up.
});

test('#371: a refused request does nothing at all', function (): void // One case.
{
    // A separate PHP process: the copy's name is a constant. No database is
    // loaded, so any attempt to read or write one would stop the script.
    foreach (['alpha', 'beta', 'rc', 'unknown'] as $channel) // Each in turn.
    {
        // The script to run.
        $script = '<?php define("G2ML_COPY_CHANNEL", ' . var_export($channel, true) . ');' // The PHP to run.
            . ' require ' . var_export(dirname(__DIR__, 2) . '/web/_functions/data_rights.php', true) . ';'
            . ' echo json_encode(g2ml_requestDataExport(1));';
        // Where it is kept while it runs.
        $file = tempnam(sys_get_temp_dir(), 'g2ml371');
        file_put_contents($file, $script); // Write it.
        // Run it and read the answer.
        $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>&1');
        unlink($file); // Remove it.
        // The answer.
        $result = json_decode($output, true);

        assert_true(is_array($result) && isset($result['success'], $result['error']), $channel . ': ' . $output); // An answer came back.
        assert_same(false, $result['success']); // Refused.
        // A copy nothing identifies may be the live site, so it is not sent there.
        $expected = 'live site';

        if ($channel === 'unknown') // The unidentified copy.
        {
            $expected = 'contact us'; // Its own sentence.
            assert_false(str_contains((string) $result['error'], 'live site'), $channel); // Not sent elsewhere.
        }

        assert_contains($expected, (string) $result['error']); // The right sentence.
        assert_false(str_contains((string) $result['error'], 'nothing was done'), $channel); // The notice stands alone.
    }
});

test('#371: the download handler refuses before it reads the request number', function (): void // One case.
{
    // The source of the handler.
    $source  = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/data_rights.php');
    $handler = substr($source, (int) strpos($source, 'function g2ml_handleDataExportDownloadRequest(): void'));
    // Where the check and the first use of the address are.
    $checkAt = strpos($handler, 'if (!g2ml_dataDownloadsAllowed())');
    $readAt  = strpos($handler, '$_GET[\'download\']');

    assert_true($checkAt !== false && $readAt !== false && $checkAt < $readAt); // Must hold.
});

test('#371: an expired file counts as gone only when it is', function (): void // One case.
{
    // A throwaway folder holding an exports folder and one file outside it.
    $base    = sys_get_temp_dir() . '/g2ml371_' . bin2hex(random_bytes(6));
    $exports = $base . '/exports'; // The exports folder.
    mkdir($exports, 0700, true); // Make the folder.
    $inside  = $exports . '/export_1_a.json'; // A file in the folder.
    $outside = $base . '/export_1_b.json'; // A file outside it.
    file_put_contents($inside, '{}'); // Write it.
    file_put_contents($outside, '{}'); // Write it.
    $real = (string) realpath($exports); // Its real path.

    try // Whatever happens, tidy up.
    {
        // Outside this copy's folder: kept.
        assert_same('outside', g2ml_retentionRemoveExpiredExportFile($real, $outside)); // Left alone.
        assert_true(is_file($outside)); // Must hold.
        // No exports folder at all: kept.
        assert_same('outside', g2ml_retentionRemoveExpiredExportFile(false, $outside)); // Left alone.
        // A folder cannot be deleted as a file: kept.
        mkdir($exports . '/export_1_c.json', 0700); // Make the folder.
        assert_same('failed', g2ml_retentionRemoveExpiredExportFile($real, $exports . '/export_1_c.json')); // Could not be deleted.
        // Inside: deleted.
        assert_same('gone', g2ml_retentionRemoveExpiredExportFile($real, $inside)); // No file left.
        clearstatcache(); // Look afresh.
        assert_false(is_file($inside)); // Must not hold.
        // Already gone, wherever it was.
        assert_same('gone', g2ml_retentionRemoveExpiredExportFile($real, $inside)); // No file left.
        assert_same('gone', g2ml_retentionRemoveExpiredExportFile(false, $base . '/nothing.json')); // No file left.
    }
    finally // Always runs.
    {
        // Tidy up.
        foreach ([$inside, $outside] as $path) // Each in turn.
        {
            if (is_file($path)) // Only if still there.
            {
                unlink($path); // Remove it.
            }
        }

        if (is_dir($exports . '/export_1_c.json')) // Only if still there.
        {
            rmdir($exports . '/export_1_c.json'); // Remove the folder.
        }

        rmdir($exports); // Remove the folder.
        rmdir($base); // Remove the folder.
    }
});

test('#371: seed 119 holds the English the code uses', function (): void // One case.
{
    // The seed and the places that use it.
    $root = dirname(__DIR__, 2) . '/web/';
    $seed = (string) file_get_contents($root . '_sql/seeds/119_data_download_copy_words.sql');

    preg_match_all('/\(\'en-GB\', \'([^\']+)\', \'((?:[^\']|\'\')*)\',/', $seed, $matches, PREG_SET_ORDER); // Read the rows.
    assert_same(4, count($matches)); // Must match.
    assert_contains('INSERT IGNORE INTO `tblTranslations`', $seed); // Must be there.

    $sources = (string) file_get_contents($root . '_functions/data_rights.php') // The code that uses them.
        . (string) file_get_contents($root . 'Go2My.Link/_admin/public_html/pages/staff/timed-jobs/index.php')
        . (string) file_get_contents($root . 'Go2My.Link/_admin/public_html/pages/privacy/export/index.php'); // The form's answer.

    foreach ($matches as $match) // Each in turn.
    {
        assert_contains("'" . $match[1] . "'", $sources); // Must be there.
        assert_contains(str_replace("''", "'", $match[2]), $sources); // Must be there.
    }

    // The Export page shows no button and no link where downloads are refused.
    $page = (string) file_get_contents($root . 'Go2My.Link/_admin/public_html/pages/privacy/export/index.php'); // The page's source.
    assert_contains('<?php if (!$downloadsAllowed) {', $page); // Must be there.
    assert_contains('<?php } elseif ($pendingExport !== null) { ?>', $page);
    // A form sent there gets the short answer, not the notice a second time.
    assert_true(strpos($page, 'if (!$downloadsAllowed) // A form sent again') < strpos($page, 'g2ml_requestDataExport($userUID)')); // Checked first. // Must be there.
});
