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
 * 🧪 Unit test — what the data download holds, and what is said about it (#366)
 * ============================================================================
 *
 * Checks, without a database:
 *   - the file is written as correct JSON a piece at a time;
 *   - content that fails part way leaves no file behind;
 *   - no query behind the download asks for a secret or a staff column;
 *   - the Export page, the privacy dashboard and the "ready" e-mail no longer
 *     promise "all" personal data, the page names what is left out, and its
 *     English matches seed 115.
 *
 * What the file holds for a real account is checked against a database in
 * tests/integration/data_export_contents_test.php.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

require_once dirname(__DIR__, 2) . '/web/_functions/data_rights.php'; // The code under test.

/**
 * Read a file in the repository.
 */
function g2mlExportContents_read(string $path): string
{
    return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $path); // Its text.
}

/**
 * Join the pieces of an export into one text; null when a piece failed.
 */
function g2mlExportContents_join(iterable $pieces): ?string
{
    $text = ''; // Nothing yet.

    foreach ($pieces as $piece) // One at a time.
    {
        if ($piece === false) // It could not be built.
        {
            return null; // Say so.
        }

        $text .= $piece; // Add it.
    }

    return $text; // The whole text.
}

/**
 * A list that is only read as it is written.
 */
function g2mlExportContents_list(array $rows): Generator
{
    foreach ($rows as $row) // One at a time.
    {
        yield $row; // Hand it over.
    }
}

test('data download #366: written in pieces, it reads the same as encoding it all at once', function (): void // The case.
{
    // Lists that are empty, long and nested, and values with line breaks, quotes and accents.
    $rows  = [['code' => 'a', 'notes' => "line one\nline \"two\" é", 'tags' => ['x', 'y']], ['code' => 'b', 'notes' => null, 'tags' => []]]; // Set up for the check.
    $plain = ['export_version' => '1.1', 'user_uid' => 7, 'data' => ['profile' => ['name' => 'A'], 'short_urls' => $rows, 'linkspages' => [], 'organisation' => null]]; // Set up for the check.
    $lazy  = $plain; // The same, with two lists read as they are written.
    $lazy['data']['short_urls'] = g2mlExportContents_list($rows); // A long list.
    $lazy['data']['linkspages'] = g2mlExportContents_list([]); // An empty one.

    $text = g2mlExportContents_join(g2ml_exportJSONPieces($lazy)); // Write it.

    assert_same($plain, json_decode((string) $text, true), 'The same values come back'); // Correct JSON.
    assert_same(json_encode($plain, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), $text, 'And the same layout'); // Still readable.
});

test('data download #366: a bad byte in a value is replaced, and does not block the download', function (): void
{
    // A broken byte in the second row of a list, and in an ordinary value.
    $document = ['data' => ['profile' => ['n' => "a\xffb"], 'short_urls' => g2mlExportContents_list([['t' => 'ok'], ['t' => "c\xffd"]])]];
    $text     = g2mlExportContents_join(g2ml_exportJSONPieces($document)); // Write it.
    $data     = json_decode((string) $text, true); // Read it back.

    assert_same("a\u{FFFD}b", $data['data']['profile']['n']); // Marked, not lost.
    assert_same("c\u{FFFD}d", $data['data']['short_urls'][1]['t']); // In a list too.
});

test('data download #366: a name that cannot be written, or a value JSON has no form for, fails cleanly', function (): void
{
    // A broken byte in a name beside a list, and a number JSON cannot hold.
    foreach ([["bad\xffname" => g2mlExportContents_list([])], ['data' => ['short_urls' => g2mlExportContents_list([['n' => NAN]])]]] as $document)
    {
        assert_same(null, g2mlExportContents_join(g2ml_exportJSONPieces($document))); // A piece says false.
    }
});

test('data download #366: written under a part name, readable by its owner only, and never over another file', function (): void
{
    $path     = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'g2ml_export_part_' . bin2hex(random_bytes(6)) . '.json'; // A file to write.
    $part     = $path . G2ML_EXPORT_PART_ENDING; // Its part name.
    $previous = ini_set('error_log', '/dev/null'); // Keep log lines out of the output.
    $seen     = []; // What is on disk while writing.
    $mask     = umask(0022); // The usual setting, which would let others read.

    try
    {
        $pieces = (function () use ($path, $part, &$seen): Generator
        {
            yield '{'; // The first piece.
            clearstatcache(); // Look afresh.
            $seen = [is_file($path), is_file($part), fileperms($part) & 0777]; // Part way through.
            yield '}'; // The last piece.
        })();

        assert_true(g2ml_writeExportFile($path, $pieces)); // Saved.
        clearstatcache(); // Look afresh.
        assert_same([false, true, 0600], $seen, 'While writing: only the part file, private'); // Never half a file under the real name.
        assert_false(file_exists($part), 'No part file is left'); // Renamed.
        assert_same(0600, fileperms($path) & 0777, 'The finished file is private'); // Owner only.
        assert_same(0022, umask(), 'The process setting is put back'); // Unchanged.

        assert_false(g2ml_writeExportFile($path, 'other'), 'A finished file is not written over'); // Refused.
        assert_same('{}', file_get_contents($path)); // Untouched.
        unlink($path); // Make room.

        file_put_contents($part, 'somebody else'); // Another writer's part file.
        assert_false(g2ml_writeExportFile($path, 'mine'), 'A part file is not shared'); // Refused ('x' mode).
        assert_same('somebody else', file_get_contents($part), 'And is not removed'); // Untouched.
        assert_false(file_exists($path)); // Nothing saved.
    }
    finally
    {
        umask($mask); // Put the setting back.
        ini_set('error_log', (string) $previous); // Put logging back.

        foreach ([$path, $part] as $file) // Either may be left.
        {
            if (is_file($file)) // There.
            {
                unlink($file); // Remove it.
            }
        }
    }
});

test('data download #366: a fatal error while writing leaves no part file', function (): void
{
    $base   = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'g2ml_export_fatal_' . bin2hex(random_bytes(6)); // A name for both files.
    $script = $base . '.php'; // A small program of its own, because a fatal error ends the program.
    $path   = $base . '.json'; // The export it starts.
    $code   = '<?php require ' . var_export(dirname(__DIR__, 2) . '/web/_functions/data_rights.php', true) . ';' // The code under test.
        . ' ini_set("error_log", "/dev/null"); ini_set("display_errors", "0");' // Quiet.
        . ' $p = (function () { yield "{"; echo is_file(' . var_export($path . '.part', true) . ') ? "made " : "missing "; g2ml_no_such_function_366(); })();' // Fails part way.
        . ' g2ml_writeExportFile(' . var_export($path, true) . ', $p); echo "carried on";'; // Never gets here.

    // The generator's fault would be caught as a Throwable, so use a fault PHP cannot catch: too much memory.
    $code = str_replace('g2ml_no_such_function_366();', 'ini_set("memory_limit", "16M"); str_repeat("x", 100000000);', $code);

    try
    {
        file_put_contents($script, $code); // Save it.
        $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script)); // Run it.
        clearstatcache(); // Look afresh.

        assert_contains('made', $output); // The part file existed.
        assert_false(str_contains($output, 'carried on'), 'The program really stopped'); // A fatal error.
        assert_false(file_exists($path . '.part'), 'The shutdown function removed the part file'); // Gone.
        assert_false(file_exists($path), 'Nothing under the real name'); // Never made.
    }
    finally
    {
        foreach ([$script, $path, $path . '.part'] as $file) // Anything left.
        {
            if (is_file($file)) // There.
            {
                unlink($file); // Remove it.
            }
        }
    }
});

test('data download #366: text that cannot be turned into JSON, or a failed read, leaves no file', function (): void // The case.
{
    $path     = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'g2ml_export_pieces_' . bin2hex(random_bytes(6)) . '.json'; // A file to write.
    $previous = ini_set('error_log', '/dev/null'); // Keep log lines out of the output.

    try // Clean up whatever happens.
    {
        // A value JSON cannot hold in the second row of a list.
        $bad = ['data' => ['short_urls' => g2mlExportContents_list([['t' => 'ok'], ['t' => NAN]])]]; // Set up for the check.
        assert_false(g2ml_writeExportFile($path, g2ml_exportJSONPieces($bad)), 'It is not saved'); // Refused.
        assert_false(is_file($path) || is_file($path . '.part'), 'The part file is removed'); // Gone.

        // A list whose read fails after the first row.
        $failing = (function (): Generator // Set up for the check.
        {
            yield ['t' => 'ok']; // One row.
            throw new RuntimeException('read failed'); // Then the database fails.
        })();
        $thrown = false; // Whether the fault reached the caller.

        try // Clean up whatever happens.
        {
            g2ml_writeExportFile($path, g2ml_exportJSONPieces(['data' => ['short_urls' => $failing]])); // Write it.
        }
        catch (RuntimeException $fault) // The fault.
        {
            $thrown = true; // Seen.
        }

        assert_true($thrown, 'The caller is told'); // So the export reports failure.
        assert_false(is_file($path) || is_file($path . '.part'), 'The part file is removed'); // Gone.
    }
    finally // Always tidy up.
    {
        ini_set('error_log', (string) $previous); // Put logging back.

        if (is_file($path)) // Left behind by a failed assertion.
        {
            unlink($path); // Remove it.
        }
    }
});

test('data download #366: the queries behind it never ask for a secret, a staff note or a staff account number', function (): void // The case.
{
    $source = g2mlExportContents_read('web/_functions/data_export.php'); // The section queries.
    $main   = g2mlExportContents_read('web/_functions/data_rights.php'); // The main function.
    $start  = strpos($main, 'function g2ml_requestDataExport('); // Where it begins.
    $end    = strpos($main, 'function g2ml_writeExportFile('); // Where it ends.
    $source .= substr($main, $start, $end - $start); // Add it.
    // Comment lines name some of these to say they are left out, so only code is checked.
    $code   = preg_replace(['#/\*.*?\*/#s', '#(^|\s)//[^\n]*#'], ['', '$1'], $source); // Without comments.

    foreach ([ // Each word that must be absent.
        'passwordHash', 'emailVerifyToken', 'passwordResetToken', 'twoFactorSecret', 'twoFactorRecoveryCodes', 'failedLoginAttempts', 'lockedUntil', // Secrets and staff values.
        'userNotes', 'suspendedReason', 'sessionToken', 'sessionID', 'apiKeyPrefix', '`apiKey`', 'orgChoiceTokenHash', // Secrets and staff values.
        'adminNotes', 'processedByUserUID', 'staffDisableReason', 'staffDisabledByUserUID', 'grantedByUserUID', // Secrets and staff values.
        'handledByUserUID', 'invitationToken', 'invitedByUserUID', 'verificationToken', 'orgNotes', 'tokenHash', 'SELECT *', // Secrets and staff values.
    ] as $forbidden)
    {
        assert_false(stripos((string) $code, $forbidden) !== false, $forbidden . ' must not appear in the download queries'); // Never.
    }
});

test('data download #366: no place promises all personal data, and the page names what is left out', function (): void // The case.
{
    $page      = g2mlExportContents_read('web/Go2My.Link/_admin/public_html/pages/privacy/export/index.php'); // The Export page.
    $dashboard = g2mlExportContents_read('web/Go2My.Link/_admin/public_html/pages/privacy/index.php'); // The dashboard.
    $emails    = g2mlExportContents_read('web/_includes/email_templates/data_export_ready.php') // Set up for the check.
        . g2mlExportContents_read('web/_includes/email_templates/amp/data_export_ready.php'); // Both e-mails.
    $seed      = g2mlExportContents_read('web/_sql/seeds/115_data_export_contents_words.sql'); // The new words.

    foreach ([$page, $dashboard, $emails, $seed] as $text) // Each place.
    {
        assert_same(0, preg_match('/all (of )?(your )?(personal )?data|all personal/i', $text), 'No "all your data" promise'); // Gone.
    }

    // The old keys, whose stored words say "all", are no longer asked for.
    foreach (["'export.intro'", "'export.no_export_message'", "'privacy.export_desc'"] as $oldKey) // Each word that must be absent.
    {
        assert_false(str_contains($page . $dashboard, $oldKey), $oldKey . ' is no longer used'); // Replaced.
    }

    preg_match_all("/^\('en-GB', '([^']+)', '((?:[^']|'')*)',/m", $seed, $rows, PREG_SET_ORDER); // Every seed row.
    assert_same(25, count($rows), 'Unexpected number of rows in seed 115'); // All there.

    $used = str_replace("\\'", "'", $page . $dashboard . $emails); // The code, with quotes as read.

    foreach ($rows as $row) // Each sentence.
    {
        $key     = $row[1]; // Its key.
        $english = str_replace("''", "'", $row[2]); // Its words.
        assert_true(str_contains($used, "'" . $key . "'"), $key . ' is used'); // Asked for.
        assert_true(str_contains($used, $english), $key . ' has the same English in the code'); // Matching.
    }

    foreach (['secrets', 'security', 'logs', 'statistics', 'staff', 'others', 'organisation', 'unconfirmed', 'elsewhere'] as $group) // Each word that must be absent.
    {
        assert_contains("'export.left_out_" . $group . "'", $page); // Named on the page.
    }
});
