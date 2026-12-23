<?php
/**
 * A forced password reset keeps its token out of the page address (#351).
 * Runs the real page in a child process with stand-ins, so no database is used.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #351
 */

// Check types strictly.
declare(strict_types=1);

/**
 * Run the reset page once.
 *
 * @param  array<string, string> $query    The address's values.
 * @param  array<string, string> $session  The session before.
 * @param  bool                  $post     Whether the form is being sent.
 * @return string                          The HTML, then "KEPT:" yes or no, and "USED:" the token given to resetPassword().
 */
function g2mlForcedResetTest_page(array $query, array $session, bool $post = false): string
{
    // The page under test.
    $page = dirname(__DIR__, 2) . '/web/Go2My.Link/public_html/pages/reset-password/index.php';
    // The request method.
    $method = 'GET';

    // The form being sent.
    if ($post)
    {
        $method = 'POST'; // The method.
    }

    // The child's code: stand-ins, the request, then the page.
    $script = '<?php declare(strict_types=1);'
        . 'function validatePasswordResetToken(string $t): array { return array(\'valid\' => true, \'error\' => \'\'); }'
        . 'function resetPassword(string $t, string $p): array { $GLOBALS[\'used\'] = $t; return array(\'success\' => true, \'error\' => \'\'); }'
        . 'function g2ml_validateCSRFToken(string $t, string $f): bool { return true; }'
        . 'function g2ml_csrfField(string $f): string { return \'\'; }'
        . 'function formField(array $f): string { return \'\'; }'
        . 'function g2ml_sanitiseOutput(string $v): string { return htmlspecialchars($v, ENT_QUOTES); }'
        . '$_GET = ' . var_export($query, true) . ';'
        . '$_SESSION = ' . var_export($session, true) . ';'
        . '$_SERVER[\'REQUEST_METHOD\'] = \'' . $method . '\';'
        . '$_POST = array(\'password\' => \'x\', \'confirm_password\' => \'x\');'
        . 'require ' . var_export($page, true) . ';'
        . 'echo \'KEPT:\' . var_export(isset($_SESSION[\'forced_reset_token\']), true) . \' USED:\' . ($GLOBALS[\'used\'] ?? \'none\');';
    // A temporary file for it.
    $file = tempnam(sys_get_temp_dir(), 'g2ml_forced_reset_');
    // Write it.
    file_put_contents($file, $script);
    // Run it.
    $html = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>/dev/null');
    // Remove it.
    unlink($file);

    // The page.
    return $html;
}

test('#351: a forced reset form never puts the session token in its address', function (): void
{
    // The page the sign-in page sends the person to.
    $html = g2mlForcedResetTest_page(['forced' => '1'], ['forced_reset_token' => 'sessionsecret']);
    // The form goes to the marker only.
    assert_contains('action="/reset-password?forced=1"', $html);
    // The token appears nowhere.
    assert_false(str_contains($html, 'sessionsecret'));
    // It is kept for the form's return.
    assert_contains('KEPT:true', $html);
});

test('#351: sending that form uses the session token, then forgets it', function (): void
{
    // The form comes back.
    $html = g2mlForcedResetTest_page(['forced' => '1'], ['forced_reset_token' => 'sessionsecret'], true);
    // The reset used it and the session dropped it.
    assert_contains('KEPT:false USED:sessionsecret', $html);
});

test('#351: an e-mailed link still sends its form to its own address', function (): void
{
    // A token from the address.
    $html = g2mlForcedResetTest_page(['token' => 'mailed'], []);
    // As before.
    assert_contains('action="/reset-password?token=mailed"', $html);
});
