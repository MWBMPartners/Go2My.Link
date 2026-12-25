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
 * 🧪 Integration tests — the integration guide's PHP example works (#442)
 * ============================================================================
 *
 * Runs docs/examples/go2mylink_api_example.php against the test copy of the
 * site, through a router that does what .htaccess does. It borrows helpers
 * from zz_api_pipeline_437_test.php and debug_access_test.php.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #442
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

// Do nothing when the test runner has not given a database connection.
if (!isset($db) || !($db instanceof mysqli)) // Nothing to test against.
{
    return; // Stop reading this file.
}

/**
 * Run the example and give back what it printed and how it ended.
 *
 * @param  array<int, string>    $arguments
 * @param  array<string, string> $settings  Environment variables to add.
 * @return array{code: int, out: string, err: string}
 */
function g2mlExample442_run(array $arguments, array $settings): array // A helper for this test.
{
    $file    = dirname(__DIR__, 2) . '/docs/examples/go2mylink_api_example.php'; // The example.
    $pipes   = []; // Filled below.
    $process = proc_open(array_merge([PHP_BINARY, $file], $arguments), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, array_merge(getenv(), $settings)); // Run it.
    $out     = (string) stream_get_contents($pipes[1]); // What it printed.
    $err     = (string) stream_get_contents($pipes[2]); // What it complained about.
    fclose($pipes[1]); // Finished reading.
    fclose($pipes[2]); // Finished reading.

    return ['code' => proc_close($process), 'out' => $out, 'err' => $err]; // How it ended.
}

test('#442: the example makes one link however often it is run, changes it and finds a QR link', function () use ($db): void // One case.
{
    $f     = g2mlPipe_key($db); // Owner and key.
    $root  = g2mlDebugTest_site()['web'] . '/Go2My.Link/public_html'; // The test copy.
    $probe = stream_socket_server('tcp://127.0.0.1:0'); // Find a free port.
    $port  = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1); // Its number.
    fclose($probe); // Free it again.

    $pipes  = []; // Filled below.
    $server = proc_open([PHP_BINARY, '-d', 'opcache.enable=0', '-S', '127.0.0.1:' . $port, '-t', $root, dirname(__DIR__) . '/fixtures/api_rewrite_router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes); // A server with the rewrite.

    try // Stop the server whatever happens.
    {
        for ($i = 0; $i < 100 && @fsockopen('127.0.0.1', $port) === false; $i++) // Wait for it.
        {
            usleep(50000); // A moment.
        }

        $settings = ['G2ML_API_BASE' => 'http://localhost:' . $port . '/api/v1', 'G2ML_API_KEY' => $f['key']]; // What an app would set.
        $uuid     = sprintf('5b0e6f10-1111-4222-8333-%012d', $f['uid']); // A QR id.

        g2ml_apiurls_test_exec($db, "INSERT INTO `tblShortURLs` (`orgHandle`, `shortCode`, `destinationURL`, `createdByUserUID`, `qrCodeExternalUUID`) VALUES ('[default]', 'qr442-" . $f['uid'] . "', 'https://example.com/q', " . $f['user'] . ", '" . $uuid . "')"); // Its link.

        $first  = g2mlExample442_run(['record-1'], $settings); // Run it.
        $second = g2mlExample442_run(['record-1', $uuid], $settings); // Again, asking for the QR link too.

        assert_same(0, $first['code'], $first['err'] . $first['out']); // It worked.
        assert_same(0, $second['code'], $second['err'] . $second['out']); // So did the repeat.
        assert_same(1, g2mlPipe_count($db, $f['uid'])); // One link made.
        assert_contains('destination=https://example.com/new-page', $first['out']); // Changed.
        assert_same(strtok($first['out'], "\n"), strtok($second['out'], "\n")); // The same code both times.
        assert_contains('qr_link=qr442-' . $f['uid'], $second['out']); // The QR link was found.

        $refused = g2mlExample442_run(['record-2'], ['G2ML_API_BASE' => $settings['G2ML_API_BASE'], 'G2ML_API_KEY' => 'g2ml_wrong']); // A bad key.
        assert_same(1, $refused['code']); // Failed.
        assert_contains('key_invalid', $refused['err']); // Saying why.

        // A switched-off API also answers 503, and asking again at once cannot help.
        $counted = 'SELECT COUNT(*) FROM `tblAPIRequestLog` WHERE `responseCode` = 503'; // Refusals logged.
        $before  = (int) g2mlReview_value($db, $counted); // So far.
        g2ml_apiurls_test_exec($db, "UPDATE `tblSettings` SET `settingValue` = '0' WHERE `settingID` = 'api.public_enabled' AND `settingScope` = 'System'"); // Switch it off.

        try // Put it back.
        {
            $off = g2mlExample442_run(['record-4'], $settings); // Run it.
        }
        finally // Always.
        {
            g2ml_apiurls_test_exec($db, "UPDATE `tblSettings` SET `settingValue` = '1' WHERE `settingID` = 'api.public_enabled' AND `settingScope` = 'System'"); // Back on.
        }

        assert_same(1, $off['code']); // Failed.
        assert_contains('api_disabled', $off['err']); // Saying why.
        assert_same($before + 1, (int) g2mlReview_value($db, $counted)); // One call, not four.

        $unsafe = g2mlExample442_run(['record-3'], ['G2ML_API_BASE' => 'http://go2my.link/api/v1', 'G2ML_API_KEY' => $f['key']]); // Plain HTTP.
        assert_same(1, $unsafe['code']); // Nothing is sent.
        assert_contains('https://', $unsafe['err']); // Saying why.
    }
    finally // Always.
    {
        proc_terminate($server); // Stop the server.
        proc_close($server); // Wait for it.
    }
});
