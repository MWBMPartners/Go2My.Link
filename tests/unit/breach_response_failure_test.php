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
 * 🧪 Unit tests — the breach screen shows failed steps as failed (#344)
 * ============================================================================
 *
 * Runs the real page in a child process with a stand-in for the response, so
 * no database is used.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #344
 * ============================================================================
 */

// Check types strictly.
declare(strict_types=1);

/**
 * Post the breach form and return the page's HTML.
 *
 * @param  array<int, string> $failedSteps  The steps the stand-in says failed.
 * @param  bool               $waitLifted   What the stand-in says about the waiting time.
 * @param  string             $salt         The salt sent with the form.
 * @return string                           The HTML.
 */
function g2mlBreachScreenTest_html(array $failedSteps, bool $waitLifted = false, string $salt = ''): string
{
    // A well-shaped salt unless one was given.
    if ($salt === '')
    {
        // Sixty-four characters.
        $salt = str_repeat('ab', 32);
    }

    // An empty field is asked for with this word.
    if ($salt === 'none')
    {
        // Nothing in the field.
        $salt = '';
    }

    // The repository.
    $root = dirname(__DIR__, 2);
    // What the stand-in answers; the salt change did not happen.
    $answer = [
        'success'      => false,
        'error'        => 'stand-in',
        'failed_steps' => $failedSteps,
        'wait_lifted'  => $waitLifted,
        'stats'        => [
            'passwords_invalidated' => 0, 'sessions_revoked' => 0, 'emails_sent' => 0, 'emails_failed' => 0,
            'salt_rotated' => false, 'started_at' => 'a', 'completed_at' => 'b',
        ],
    ];
    // The child's code: stand-ins, then a valid form post, then the page.
    $script = '<?php declare(strict_types=1);'
        . '$_SESSION = array(\'user_role\' => \'GlobalAdmin\', \'user_uid\' => 5);'
        . 'function requireAuth(string $r = \'User\'): void {}'
        . 'function hasMinimumRole(string $a, string $b): bool { return true; }'
        . 'function getCurrentUser(): array { return array(\'userUID\' => 5); }'
        . 'function g2ml_breachResponse(int $u, string $r, ?string $s = null): array { return ' . var_export($answer, true) . '; }'
        . 'require_once ' . var_export($root . '/web/_functions/security.php', true) . ';'
        . 'require_once ' . var_export($root . '/web/_functions/user_time.php', true) . ';'
        . '$_SERVER[\'REQUEST_METHOD\'] = \'POST\';'
        . '$_POST = array(\'form_type\' => \'breach_response\', \'_csrf_token\' => g2ml_generateCSRFToken(\'breach_response_form\'), \'confirm_breach\' => \'1\', \'breach_reason\' => \'test\', \'rotate_salt\' => \'1\', \'new_salt\' => ' . var_export($salt, true) . ');'
        . 'require ' . var_export($root . '/web/Go2My.Link/_admin/public_html/pages/security/breach-response.php', true) . ';';
    // A temporary file for it.
    $file = tempnam(sys_get_temp_dir(), 'g2ml_breach_screen_');
    // Write it.
    file_put_contents($file, $script);
    // Run it.
    $html = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>/dev/null');
    // Remove it.
    unlink($file);

    // The page.
    return $html;
}

test('#344: failed password and session steps are shown as failed, never as success', function (): void
{
    // Both steps failed.
    $html = g2mlBreachScreenTest_html(['passwords', 'sessions', 'salt', 'emails_not_sent']);

    // The failure heading and each step.
    assert_contains('Breach Response FAILED', $html);
    // Passwords.
    assert_contains('Cancelling passwords FAILED.', $html);
    // Sessions.
    assert_contains('Ending signed-in sessions FAILED.', $html);
    // Salt.
    assert_contains('Changing the ENCRYPTION_SALT FAILED.', $html);
    // E-mails.
    assert_contains('No notification e-mails were sent', $html);
    // Nothing reads as success.
    assert_false(str_contains($html, 'Breach Response Completed'));
    // No green panel.
    assert_false(str_contains($html, 'alert-success'));
    // No claim that the session ended.
    assert_false(str_contains($html, 'Your own session has been invalidated'));
    // No unused salt is offered.
    assert_false(str_contains($html, 'New ENCRYPTION_SALT:'));
});

test('#344: advice for a failed password cancel warns about your own password before the command', function (): void
{
    // Passwords failed and the wait was removed.
    $html = g2mlBreachScreenTest_html(['passwords', 'emails_not_sent'], true);
    // The warning.
    $warning = strpos($html, 'check that e-mail sending works');
    // The command.
    $command = strpos($html, 'UPDATE `tblUsers`');
    // Both are there.
    assert_true($warning !== false && $command !== false);
    // The warning comes first.
    assert_true($warning < $command);
    // Your own password is named.
    assert_contains('also cancels your own password', $html);
    // A second run is offered.
    assert_contains('the waiting time has been removed', $html);
    // No refusal is claimed.
    assert_false(str_contains($html, 'refuses a second run'));
    // Sessions ended, so the note shows, without claiming a new password.
    assert_contains('Your own session has been invalidated', $html);
    // The old password is still good.
    assert_contains('your old password still works', $html);
});

test('#344: the session note shows when another step failed, and the wait is stated', function (): void
{
    // Only e-mails failed.
    $html = g2mlBreachScreenTest_html(['emails']);
    // The note.
    assert_contains('Your own session has been invalidated', $html);
    // No promise that the e-mail arrived.
    assert_contains('If no reset e-mail reaches you', $html);
    // The wait stays.
    assert_contains('refuses a second run', $html);
});

test('#344: changing the salt with an empty field runs nothing and offers a salt to keep', function (): void
{
    // No salt sent.
    $html = g2mlBreachScreenTest_html([], false, 'none');
    // Refused.
    assert_contains('Nothing was run.', $html);
    // The field already holds a value to copy.
    assert_same(1, preg_match('/value="[0-9a-f]{64}"/', $html));
});

test('#344: the new salt is saved only after every e-mail has been tried', function (): void
{
    // The repository.
    $root = dirname(__DIR__, 2);
    // An empty folder for the audit file.
    $logRoot = sys_get_temp_dir() . '/g2ml_breach_order_' . bin2hex(random_bytes(6));
    // The child's code: a stand-in database that writes down what happens, in order.
    $script = '<?php declare(strict_types=1);'
        . 'define(\'G2ML_ROOT\', ' . var_export($logRoot, true) . ');'
        . 'define(\'ENCRYPTION_SALT\', str_repeat(\'1\', 64));'
        . 'require_once ' . var_export($root . '/web/_functions/security.php', true) . ';'
        . 'require_once ' . var_export($root . '/web/_functions/user_time.php', true) . ';'
        . '$GLOBALS[\'order\'] = array();'
        . 'function hasMinimumRole(string $a, string $b): bool { return true; }'
        . 'function getSetting(string $k, mixed $d = null): mixed { return $d; }'
        . 'function setSetting(string $k, mixed $v, string $s = \'System\'): bool { return true; }'
        . 'function logActivity(mixed ...$a): void {}'
        . 'function dbSelectOne(mixed ...$a): array { return array(\'role\' => \'GlobalAdmin\'); }'
        . 'function dbSelect(string $q, string $t = \'\', array $p = array()): array {'
        . ' if (str_contains($q, \'tblSettings\')) { return array(array(\'settingUID\' => 1, \'settingID\' => \'x\', \'settingValue\' => g2ml_encrypt(\'secret\', ENCRYPTION_SALT))); }'
        . ' if ($p[1] === 0) { return array(array(\'userUID\' => 1, \'email\' => \'a@example.com\', \'firstName\' => \'A\', \'displayName\' => \'A\')); }'
        . ' return array(); }'
        . 'function dbUpdate(string $q, string $t = \'\', array $p = array()): int { if (str_contains($q, \'tblSettings\')) { $GLOBALS[\'order\'][] = \'salt\'; } return 1; }'
        . 'function dbBeginTransaction(): void {}'
        . 'function dbCommit(): bool { return true; }'
        . 'function dbRollback(): void {}'
        . 'function g2ml_sendEmail(mixed ...$a): bool { $GLOBALS[\'order\'][] = \'email\'; return true; }'
        . 'require_once ' . var_export($root . '/web/_functions/breach_response.php', true) . ';'
        . '$r = g2ml_breachResponse(1, \'test\', str_repeat(\'2\', 64));'
        . 'echo json_encode(array(\'order\' => $GLOBALS[\'order\'], \'success\' => $r[\'success\']));';
    // A temporary file for it.
    $file = tempnam(sys_get_temp_dir(), 'g2ml_breach_order_');
    // Write it.
    file_put_contents($file, $script);
    // Run it.
    $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>/dev/null');
    // The audit file it wrote.
    $audit = (string) file_get_contents($logRoot . '/_logs/breach_response.log');
    // Tidy the script.
    unlink($file);
    // Tidy the audit file.
    unlink($logRoot . '/_logs/breach_response.log');
    // Its folder.
    rmdir($logRoot . '/_logs');
    // And the parent.
    rmdir($logRoot);

    // E-mail first, salt last, and all worked.
    assert_same(['order' => ['email', 'salt'], 'success' => true], json_decode($output, true));
    // The change was written to the audit file.
    assert_contains('"action":"salt_rotated"', $audit);
});
