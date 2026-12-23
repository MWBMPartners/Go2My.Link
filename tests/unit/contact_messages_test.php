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
 * Check — saved contact-form messages (#352)
 * ============================================================================
 *
 * The staff page is run for real with stand-ins for the database, to check who
 * may use it, that visitor text is escaped, that a change needs a token and the
 * live copy, and that seed 099 holds the page's words.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #352
 * ============================================================================
 */

// Types are checked strictly.
declare(strict_types=1); // Types are checked strictly.

require_once dirname(__DIR__, 2) . '/web/_functions/contact_messages.php'; // The code under test.

/**
 * Run the staff page in a separate PHP process.
 *
 * @return array{html: string, writes: array<int, string>, status: int}
 */
function g2mlContactUnit_page(string $role, string $method, array $get = [], array $post = [], bool $live = true, bool $tokenValid = true): array // Declare the runner.
{
    $page   = dirname(__DIR__, 2) . '/web/Go2My.Link/_admin/public_html/pages/staff/contact-messages/index.php'; // The staff page.
    $row    = ['messageUID' => 7, 'senderName' => '<script>n</script>', 'senderEmail' => 'a@b.test', 'subject' => '"><img src=x>', 'messageText' => "<script>alert(1)</script> https://bad.example/", 'emailStatus' => 'failed', 'sourceCopy' => 'live', 'receivedAt' => '2026-01-02 03:04:05', 'handledAt' => null, 'handledByEmail' => null]; // A message full of markup.
    $script = '<?php' . "\n"; // The script to run, built line by line.
    $script .= '$GLOBALS["writes"] = []; $GLOBALS["status"] = 200;' . "\n"; // Where writes and the status are noted.
    $script .= '$_SESSION = ["user_role" => ' . var_export($role, true) . ', "user_uid" => 3];' . "\n"; // Who is signed in.
    $script .= '$_SERVER["REQUEST_METHOD"] = ' . var_export($method, true) . '; $_GET = ' . var_export($get, true) . '; $_POST = ' . var_export($post, true) . ';' . "\n"; // The request.
    $script .= 'function requireAuth($r) {} function logActivity(...$a): bool { return true; }' . "\n"; // Sign-in and logging stand-ins.
    $script .= 'function hasMinimumRole($have, $need): bool { return $have === $need; }' . "\n"; // Role check.
    $script .= 'function g2ml_renderAccessDenied($m): void { echo "DENIED"; }' . "\n"; // Refusal.
    $script .= 'function g2ml_cleanupAllowed(): bool { return ' . var_export($live, true) . '; }' . "\n"; // Which copy.
    $script .= 'function g2ml_postedText($n): string { if (isset($_POST[$n])) { return $_POST[$n]; } return ""; }' . "\n"; // Posted values.
    $script .= 'function getCurrentUser(): array { return ["userUID" => 3]; }' . "\n"; // The account.
    $script .= 'function g2ml_validateCSRFToken($t, $f): bool { return ' . var_export($tokenValid, true) . '; }' . "\n"; // Token check.
    $script .= 'function g2ml_csrfRememberResult(...$a): bool { return true; } function g2ml_csrfRecallResult(...$a): ?string { return null; }' . "\n"; // Remembered answers.
    $script .= 'function g2ml_csrfField($f): string { return "<input name=\"_csrf_token\" value=\"" . $f . "\">"; }' . "\n"; // Token field.
    $script .= 'function g2ml_sanitiseOutput($t): string { return htmlspecialchars((string) $t, ENT_QUOTES, "UTF-8"); }' . "\n"; // Escaping.
    $script .= 'function g2ml_userDateTime($t): string { return $t; }' . "\n"; // Dates.
    $script .= 'function dbSelectOne($s, $t = "", $p = []) { if (str_contains($s, "COUNT")) { return ["total" => 60]; } return ' . var_export($row, true) . '; }' . "\n"; // Single reads.
    $script .= 'function dbSelect($s, $t = "", $p = []) { $GLOBALS["writes"][] = "LIST " . implode(",", $p); return [' . var_export($row, true) . ']; }' . "\n"; // The list read.
    $script .= 'function dbUpdate($s, $t = "", $p = []) { $GLOBALS["writes"][] = "UPDATE"; return 1; }' . "\n"; // Updates.
    $script .= 'function dbDelete($s, $t = "", $p = []) { $GLOBALS["writes"][] = "DELETE"; return 1; }' . "\n"; // Deletes.
    $script .= 'ob_start(); require ' . var_export($page, true) . '; $html = ob_get_clean();' . "\n"; // Run the page.
    $script .= 'echo json_encode(["html" => $html, "writes" => $GLOBALS["writes"], "status" => http_response_code() ?: 200]);' . "\n"; // Report back.

    $file = tempnam(sys_get_temp_dir(), 'g2ml352'); // A temporary file.
    file_put_contents($file, $script); // Write the script.
    $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file)); // Run it.
    unlink($file); // Remove it.
    $answer = json_decode($output, true); // Read the answer.
    assert_true(is_array($answer), 'The page must run: ' . $output); // It must be readable.

    return $answer; // Hand it back.
}

test('contact messages (#352): only the exact address counts as the sender', function (): void // Matching.
{
    assert_true(g2ml_contactMessageIsFrom(' Ann@Example.com ', 'ann@example.com')); // Capitals and spaces are ignored.
    assert_false(g2ml_contactMessageIsFrom("jos\u{00e9}@example.com", 'jose@example.com')); // Accents are not.
    assert_false(g2ml_contactMessageIsFrom('joann@example.com', 'ann@example.com')); // Part of an address is not enough.
    assert_false(g2ml_contactMessageIsFrom('', '')); // Empty matches nothing.
});

test('contact messages (#352): length limits count characters, with a line break as one', function (): void // Limits.
{
    $e = "\u{00e9}"; // One character, two bytes.
    assert_same([], g2ml_contactMessageTooLong(str_repeat($e, 200), str_repeat('s', 200), str_repeat('m', 9998) . "\r\nm")); // Exactly at each limit.
    assert_same( // One over each.
        ['contact_name' => 200, 'contact_subject' => 200, 'contact_message' => 10000],
        g2ml_contactMessageTooLong(str_repeat($e, 201), str_repeat('s', 201), str_repeat('m', 10001))
    );
});

test('contact messages (#352): only error 1146 means the table is missing', function (): void // Fault numbers.
{
    assert_true(g2ml_contactMessageTableMissing(new mysqli_sql_exception('no table', 1146))); // The one.
    assert_false(g2ml_contactMessageTableMissing(new mysqli_sql_exception('bad column', 1054))); // Another database fault.
    assert_false(g2ml_contactMessageTableMissing(new mysqli_sql_exception('denied', 1142))); // No permission.
    assert_false(g2ml_contactMessageTableMissing(new RuntimeException('other', 1146))); // Not from the database.
});

test('contact messages (#352): the staff page is for a GlobalAdmin only', function (): void // Access.
{
    foreach (['User', 'Admin'] as $role) // Lower roles.
    {
        $page = g2mlContactUnit_page($role, 'POST', [], ['change' => 'delete', 'message_uid' => '7']); // Try to delete.
        assert_same('DENIED', $page['html']); // Refused.
        assert_same([], $page['writes']); // Nothing touched.
    }
});

test('contact messages (#352): visitor text is escaped and the list is paged', function (): void // Escaping and paging.
{
    foreach ([[], ['message' => '7']] as $get) // The list and one message.
    {
        $html = g2mlContactUnit_page('GlobalAdmin', 'GET', $get)['html']; // The page.
        assert_false(str_contains($html, '<script>')); // No script.
        assert_false(str_contains($html, '<img')); // No image.
        assert_contains('&lt;script&gt;', $html); // Shown as text.
        assert_false(str_contains($html, 'href="https://bad.example')); // No link made.
    }

    $list = g2mlContactUnit_page('GlobalAdmin', 'GET', ['page' => '2']); // The second page.
    assert_same(['LIST 25,25'], $list['writes']); // 25 rows after 25.
    assert_contains('Page 2 of 3', $list['html']); // 60 messages make 3 pages.
});

test('contact messages (#352): a change needs a POST, a token and the live copy', function (): void // Changes.
{
    $get = g2mlContactUnit_page('GlobalAdmin', 'GET', ['message' => '7', 'confirm' => 'delete']); // The confirmation step.
    assert_same([], $get['writes']); // A GET writes nothing.
    assert_contains('value="staff_message_delete_7"', $get['html']); // Its form has its own token.

    foreach (['handled' => 'UPDATE', 'delete' => 'DELETE'] as $change => $write) // Both changes.
    {
        $post = ['change' => $change, 'message_uid' => '7']; // The form sent.
        assert_same($write, g2mlContactUnit_page('GlobalAdmin', 'POST', [], $post)['writes'][0]); // With a token it writes.

        $bad = g2mlContactUnit_page('GlobalAdmin', 'POST', ['message' => '7'], $post, true, false); // A bad token.
        assert_same([], $bad['writes']); // Writes nothing.
        assert_contains('Your session has expired.', $bad['html']); // Says why.

        $test = g2mlContactUnit_page('GlobalAdmin', 'POST', ['message' => '7'], $post, false); // A test copy.
        assert_same([], $test['writes']); // Writes nothing.
        assert_same(403, $test['status']); // Refused.
        assert_false(str_contains($test['html'], '<form'), 'No buttons on a test copy'); // Offers no form.
    }

    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/web/Go2My.Link/_admin/public_html/pages/staff/contact-messages/index.php'); // The page source.
    assert_contains("header('Cache-Control: no-store, private');", $source); // Never cached.
});

test('contact messages (#352): seed 099 holds the page words, the menu entry and the 12 month default', function (): void // The seed.
{
    $root = dirname(__DIR__, 2) . '/web/'; // The web folder.
    $seed = (string) file_get_contents($root . '_sql/seeds/099_contact_messages.sql'); // Its text.
    preg_match_all("/\\('en-GB', '([^']+)', '((?:[^']|'')*)'/", $seed, $matches, PREG_SET_ORDER); // Each row.
    $rows = []; // Collected here.

    foreach ($matches as $match) // One at a time.
    {
        $rows[$match[1]] = str_replace("''", "'", $match[2]); // Unquoted.
    }

    $code = (string) file_get_contents($root . 'Go2My.Link/_admin/public_html/pages/staff/contact-messages/index.php'); // The page source.
    preg_match_all('/g2ml_staffMessagesText\(\s*\'(staff_messages\.[a-z0-9_]+)\',\s*\'((?:[^\'\\\\]|\\\\.)*)\'/', $code, $used, PREG_SET_ORDER); // Each wording call.
    assert_true(count($used) > 40); // They were found.

    foreach ($used as $use) // Each one.
    {
        assert_same(str_replace("\\'", "'", $use[2]), $rows[$use[1]], $use[1]); // Same English.
    }

    $contact = (string) file_get_contents($root . 'Go2My.Link/public_html/pages/contact/index.php'); // The contact page.

    foreach (['errors.contact_name_long', 'errors.contact_subject_long', 'errors.contact_message_long'] as $key) // The too-long notices.
    {
        assert_contains("g2ml_words('" . $key . "', '" . $rows[$key] . "', ", $contact); // Same English.
    }

    foreach (['', '_pending', '_kept'] as $ending) // All three privacy notes.
    {
        assert_contains('which copy of the site (live or test) took it', $rows['legal.privacy_retention_messages_notes' . $ending]); // The source is declared.
    }

    foreach (['contact.sent_not_saved', 'contact.saved_not_sent'] as $key) // Both new notices.
    {
        assert_contains("g2ml_words('" . $key . "', '" . $rows[$key] . "')", $contact); // Same English.
    }

    $nav = (string) file_get_contents($root . '_includes/nav.php'); // The menu.
    assert_true(preg_match('/hasMinimumRole\([^{]*\'GlobalAdmin\'\)\)\s*\{\s*\?>\s*<li><a class="dropdown-item" href="<\?php echo g2ml_currentSiteURL\(\'admin\', \'\/staff\/contact-messages\'\); \?>">/', $nav) === 1); // Inside the GlobalAdmin check.
    assert_contains("('retention.contact_message_months', 'System', NULL, '12', '12',", $seed); // The default period.
    assert_contains('INSERT IGNORE INTO `tblSettings`', $seed); // Safe to run again.
});
