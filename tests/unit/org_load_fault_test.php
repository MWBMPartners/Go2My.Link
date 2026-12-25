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
 * 🧪 An organisation that cannot be read is not "not found" (#451)
 * ============================================================================
 *
 * The three dashboard pages that load the organisation are run, each in its own
 * PHP process with a stand-in database, once with the read failing and once
 * with no such organisation.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #451
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

/**
 * Run one organisation page with a stand-in database.
 *
 * @param  string $page       The page, from pages/org/.
 * @param  bool   $readFails  True: the read fails. False: there is no such row.
 * @return array{status: mixed, html: string, errors: string}
 */
function g2mlOrgFault_page(string $page, bool $readFails): array // A helper for this test.
{
    $root   = dirname(__DIR__, 2); // The repository.
    $script = '<?php' . "\n" . 'declare(strict_types=1);' . "\n"; // The child's program.
    $script .= '$GLOBALS["failed"] = 0; $_SERVER["REQUEST_METHOD"] = "GET"; $_SESSION = [];' . "\n"; // A plain visit.
    $script .= 'function getCurrentUser(): array { return ["userUID" => 5, "orgHandle" => "acme", "role" => "Admin"]; }' . "\n"; // Who is signed in.
    $script .= 'function hasMinimumRole(string $userRole, string $requiredRole): bool { return $userRole === $requiredRole; }' . "\n"; // Their role.
    $script .= 'function dbFailedReadCount(): int { return $GLOBALS["failed"]; }' . "\n"; // The real counter's job.

    if ($readFails === true) // A database fault.
    {
        $script .= 'function dbSelectOne(): array|false|null { $GLOBALS["failed"]++; return false; }' . "\n"; // The read fails.
    }
    else // No such organisation.
    {
        $script .= 'function dbSelectOne(): array|false|null { return null; }' . "\n"; // No row.
    }

    foreach (['security', 'org'] as $library) // The real libraries.
    {
        $script .= 'require_once ' . var_export($root . '/web/_functions/' . $library . '.php', true) . ';' . "\n"; // Load it.
    }

    $script .= 'ob_start();' . "\n"; // Keep the page's words.
    $script .= 'require ' . var_export($root . '/web/Go2My.Link/_admin/public_html/pages/org/' . $page, true) . ';' . "\n"; // The page.
    $script .= 'echo json_encode(["status" => http_response_code(), "html" => ob_get_clean()]);' . "\n"; // What happened.

    $file = tempnam(sys_get_temp_dir(), 'g2ml_org_fault_'); // A file for it.
    file_put_contents($file, $script); // Written.
    $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr ' . escapeshellarg($file) . ' 2>&1'); // Run it.
    unlink($file); // Tidy up.

    $answer = json_decode($output, true); // Only clean output decodes.

    if (!is_array($answer)) // Warnings or a crash.
    {
        return ['status' => null, 'html' => '', 'errors' => $output]; // Show what was printed.
    }

    return ['status' => $answer['status'], 'html' => (string) $answer['html'], 'errors' => '']; // The page.
}

foreach (['index.php', 'settings/index.php', 'members/invite/index.php'] as $g2mlOrgFaultPage) // Each page.
{
    test('#451: org/' . $g2mlOrgFaultPage . ' says "try again" on a database fault, not "not found"', function () use ($g2mlOrgFaultPage): void // One case.
    {
        $fault = g2mlOrgFault_page($g2mlOrgFaultPage, true); // The read fails.

        assert_same('', $fault['errors'], 'the page printed errors'); // Ran cleanly.
        assert_same(503, $fault['status']); // Temporary.
        assert_contains('could not be read just now', $fault['html']); // Says so.
        assert_true(!str_contains($fault['html'], 'Organisation not found'), 'it still says not found'); // Not the wrong words.

        $missing = g2mlOrgFault_page($g2mlOrgFaultPage, false); // No such organisation.

        assert_same('', $missing['errors'], 'the page printed errors'); // Ran cleanly.
        assert_contains('Organisation not found.', $missing['html']); // As before.
        assert_true($missing['status'] !== 503, 'not a fault'); // Not "try again".
    });
}
