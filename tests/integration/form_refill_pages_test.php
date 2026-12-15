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
 * 🧪 Integration tests — real pages put typed values back, only for our own
 *    site and the same person (D-094, #337)
 * ============================================================================
 *
 * Each test runs a real dashboard page in a child process against the test
 * database, with a refused (stale) token, and checks what the page shows:
 * the typing when the form came from our own page, and nothing of it when
 * the same form came from another website, from our other address, with no
 * origin headers, or from a form shown to another account. It also checks
 * that nothing was saved in any case.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #337
 * ============================================================================
 */

declare(strict_types=1);

// The test world (organisation, accounts, links) of the staff link tests.
require_once __DIR__ . '/staff_link_switch_test.php';

/**
 * Run a dashboard page with a stale token, given headers and posted fields.
 *
 * @param  string               $page       Path under _admin/public_html/pages/
 * @param  int                  $userUID    The signed-in account
 * @param  string               $role       Its role
 * @param  array<string, mixed> $get        $_GET
 * @param  array<string, mixed> $post       $_POST, without token or owner mark
 * @param  array<string, string> $headers   Extra $_SERVER values (Origin and so on)
 * @param  int                  $markFor    The account the form was shown to
 * @return string                           The page's HTML
 */
function g2ml_refillpage_run(string $page, int $userUID, string $role, array $get, array $post, array $headers, int $markFor): string
{
    $root   = dirname(__DIR__, 2);
    $script = '<?php' . "\n" . 'declare(strict_types=1);' . "\n";

    // Put each database setting from the test run into the throwaway script as a constant.
    foreach (['DB_HOST', 'DB_PORT', 'DB_USER', 'DB_PASS', 'DB_NAME', 'DB_CHARSET'] as $constant)
    {
        $script .= 'define(' . var_export($constant, true) . ', ' . var_export(constant($constant), true) . ');' . "\n";
    }

    $script .= '$_SESSION = array(\'user_uid\' => ' . $userUID . ', \'user_role\' => ' . var_export($role, true) . ');' . "\n";
    $script .= 'function getCurrentUser(): array { return array(\'userUID\' => ' . $userUID . ', \'orgHandle\' => \'[default]\', \'role\' => ' . var_export($role, true) . '); }' . "\n";
    // The staff page's role check, answered from the role given (auth.php is not loaded, as in tests/unit/staff_links_test.php); the sign-in check itself is passed.
    $script .= 'function requireAuth(string $minRole = \'User\'): void {}' . "\n";
    $script .= 'function hasMinimumRole(string $actual, string $minimum): bool { return $actual === $minimum || $actual === \'GlobalAdmin\'; }' . "\n";

    // Load the site files the page needs, by absolute path, in the script.
    foreach (['_functions/db_connect.php', '_functions/db_query.php', '_functions/security.php', '_functions/user_time.php', '_functions/settings.php', '_functions/activity_logger.php', '_functions/pricing.php', '_functions/entitlements.php', '_functions/analytics.php', '_includes/accessibility.php', 'Go2My.Link/_functions/shorturl_create.php', 'Go2My.Link/_functions/info_display.php'] as $file)
    {
        $script .= 'require_once ' . var_export($root . '/web/' . $file, true) . ';' . "\n";
    }

    $server = array_merge(['REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'admin.go2my.link', 'HTTPS' => 'on', 'REQUEST_URI' => '/test'], $headers);
    $script .= '$_SERVER = array_merge($_SERVER, ' . var_export($server, true) . ');' . "\n";
    $script .= '$_GET = ' . var_export($get, true) . '; $_POST = ' . var_export($post, true) . ';' . "\n";
    // A token that was never issued, as after a lost or expired one.
    $script .= '$_POST[\'_csrf_token\'] = str_repeat(\'0\', 64);' . "\n";
    // The owner mark the form carried when it was shown.
    $script .= '$_POST[G2ML_FORM_OWNER_FIELD] = g2ml_formOwnerMark(' . $markFor . ');' . "\n";
    $script .= 'require ' . var_export($root . '/web/Go2My.Link/_admin/public_html/pages/' . $page, true) . ';' . "\n";

    // Write the script to a temporary file, run it with the same PHP, capture all its output, then delete the file.
    $tempFile = tempnam(sys_get_temp_dir(), 'g2ml_refillpage_');
    file_put_contents($tempFile, $script);
    $output = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tempFile) . ' 2>&1');
    unlink($tempFile);

    return (string) $output;
}

/**
 * The headers of each kind of request tried below.
 *
 * @return array<string, array<string, string>>
 */
function g2ml_refillpage_origins(): array
{
    return [
        'own'        => ['HTTP_ORIGIN' => 'https://admin.go2my.link', 'HTTP_SEC_FETCH_SITE' => 'same-origin'],
        'cross-site' => ['HTTP_ORIGIN' => 'https://evil.example', 'HTTP_SEC_FETCH_SITE' => 'cross-site'],
        'same-site'  => ['HTTP_ORIGIN' => 'https://go2my.link', 'HTTP_SEC_FETCH_SITE' => 'same-site'],
        'no-headers' => [],
    ];
}

// Check that the link edit page refills the typed values only for requests from its own site, and never saves them.
test('D-094: the link edit page puts typing back only for its own site, and saves nothing either way', function (): void
{
    $world = g2ml_stafflink_test_world();

    // Always clean up the test data, even when a check fails.
    try
    {
        $uid  = g2ml_stafflink_test_link($world, 'r');
        $code = $world['marker'] . 'r';
        $post = ['destination_url' => 'https://example.com/typed-' . $world['marker'], 'title' => 'Typed <title> ' . $world['marker'], 'notes' => 'typed notes'];

        // Try each kind of request in turn and check nothing was saved for any of them.
        foreach (g2ml_refillpage_origins() as $kind => $headers)
        {
            $html = g2ml_refillpage_run('links/edit/index.php', $world['owner'], 'User', ['id' => $code], $post, $headers, $world['owner']);
            $row  = g2ml_stafflink_test_row($uid);
            assert_true(!str_contains((string) $row['title'], 'Typed'), $kind . ': nothing is saved');

            // Only a request from our own site gets the typed text back, escaped.
            if ($kind === 'own')
            {
                assert_contains('Typed &lt;title&gt; ' . $world['marker'], $html, 'own: the typed title is back, escaped: ' . substr($html, 0, 400));
                assert_false(str_contains($html, 'Typed <title>'), 'own: never printed raw');
                assert_contains('put back what you typed', $html, 'own: the notice');
            }
            else
            {
                assert_false(str_contains($html, 'Typed &lt;title&gt;'), $kind . ': the planted title must not appear');
                assert_false(str_contains($html, 'typed-' . $world['marker']), $kind . ': the planted address must not appear');
                assert_contains('Your session has expired', $html, $kind . ': the usual refusal');
            }
        }

        // A form shown to another account, sent from our own site.
        $html = g2ml_refillpage_run('links/edit/index.php', $world['owner'], 'User', ['id' => $code], $post, g2ml_refillpage_origins()['own'], $world['staff']);
        assert_false(str_contains($html, 'Typed &lt;title&gt;'), 'Another account\'s form is not refilled');
    }
    finally
    {
        g2ml_stafflink_test_cleanup($world);
    }
});

// Check that the staff switch-off confirmation keeps its typed reason only for requests from our own site.
test('D-094: the staff switch-off confirmation comes back with its reason, only for our own site', function (): void
{
    $world = g2ml_stafflink_test_world();

    // Always clean up the test data, even when a check fails.
    try
    {
        $uid  = g2ml_stafflink_test_link($world, 's');
        $post = ['url_uid' => (string) $uid, 'change' => 'off', 'reason' => 'Phishing <report> ' . $world['marker']];

        // Try each kind of request in turn and check the link stays switched on for all of them.
        foreach (g2ml_refillpage_origins() as $kind => $headers)
        {
            $html = g2ml_refillpage_run('staff/links/index.php', $world['staff'], 'GlobalAdmin', [], $post, $headers, $world['staff']);
            assert_same(null, g2ml_stafflink_test_row($uid)['staffDisabledAt'], $kind . ': the link is not switched off');

            // Only a request from our own site gets the typed reason back, escaped.
            if ($kind === 'own')
            {
                assert_contains('Phishing &lt;report&gt; ' . $world['marker'], $html, 'own: the reason is back in the box: ' . substr($html, 0, 400));
                assert_contains('name="reason"', $html, 'own: the confirmation is open again');
            }
            else
            {
                assert_false(str_contains($html, 'Phishing &lt;report&gt;'), $kind . ': the planted reason must not appear');
                assert_false(str_contains($html, 'name="reason"'), $kind . ': no confirmation is opened');
            }
        }
    }
    finally
    {
        g2ml_stafflink_test_cleanup($world);
    }
});
