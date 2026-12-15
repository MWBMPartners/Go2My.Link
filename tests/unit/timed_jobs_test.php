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
 * 🧪 Timed jobs: the token, the record of runs, the staff screen and the
 *    GitHub scheduled task (#178, owner decision D-008)
 * ============================================================================
 *
 * No database. The pure helpers in web/_functions/timed_jobs.php are called
 * directly. The staff page is run in a clean child process with stand-ins for
 * the settings and database functions, which record every call, so the tests
 * can see exactly what a request wrote and logged. The workflow file, the
 * seed and the menu are read as text.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #178
 * ============================================================================
 */

declare(strict_types=1);

// Where the timed jobs library lives.
$g2mlTimedJobsFile = dirname(__DIR__, 2) . '/web/_functions/timed_jobs.php';

// Load the library when the file exists, so the tests below can call it.
if (is_file($g2mlTimedJobsFile))
{
    require_once $g2mlTimedJobsFile;
}

/**
 * Run the real staff page in a child process.
 *
 * @param  string               $role      The signed-in person's role.
 * @param  string               $method    GET or POST.
 * @param  array<string, mixed> $get
 * @param  array<string, mixed> $post      '_csrf_token' is added when $csrfName is given.
 * @param  array<string, mixed> $settings  The stand-in settings.
 * @param  array<string, mixed> $options   'runs' (rows), 'user' (the tblUsers row
 *                                         returned), 'csrfName', 'sendTwice',
 *                                         'failWrites' (setting names whose
 *                                         saving fails), 'channel' (which copy;
 *                                         'live' when left out), 'pending' (the
 *                                         row returned for a waiting erasure
 *                                         request).
 * @return array{html: string, status: mixed, writes: array, logs: array, queries: array}|null
 */
function _g2mlTimedJobsTestPage(string $role, string $method, array $get, array $post = [], array $settings = [], array $options = []): ?array
{
    $root = dirname(__DIR__, 2);

    // Read each option the test gave, or use its usual value.
    $runs      = []; // The usual case: no recorded runs.
    $user      = null; // The usual case: no stand-in user row.
    $csrfName  = ''; // The usual case: no form token is added.
    $sendTwice = false; // The usual case: the form is sent once.
    $failing   = []; // The usual case: every save works.
    $channel   = 'live'; // The usual case: the live copy.

    if (isset($options['runs'])) // A test gave recorded runs.
    {
        $runs = $options['runs']; // Use them.
    }

    if (isset($options['user'])) // A test gave a user row.
    {
        $user = $options['user']; // Use it.
    }

    if (isset($options['csrfName'])) // A test named a form token.
    {
        $csrfName = $options['csrfName']; // Use that name.
    }

    if (isset($options['sendTwice'])) // A test said whether to send twice.
    {
        $sendTwice = $options['sendTwice']; // Use its answer.
    }

    if (isset($options['failWrites'])) // A test named settings whose saving fails.
    {
        $failing = $options['failWrites']; // Use that list.
    }

    if (isset($options['channel'])) // A test asked for another copy.
    {
        $channel = $options['channel']; // For example 'alpha'.
    }


    $script  = '<?php' . "\n" . 'declare(strict_types=1);' . "\n";
    $script .= 'define(\'ENCRYPTION_SALT\', str_repeat(\'a1b2c3d4\', 8));' . "\n";
    // Lines the page writes to the error log would otherwise mix into the answer.
    $script .= 'ini_set(\'error_log\', \'/dev/null\');' . "\n";
    // The copy is whatever the test says (live unless told), whatever marker
    // file the checkout may hold (#158). Only a live copy takes changes (D-058).
    $script .= 'define(\'G2ML_COPY_CHANNEL\', ' . var_export($channel, true) . ');' . "\n";
    $script .= '$_SESSION = array(\'user_role\' => ' . var_export($role, true) . ', \'user_uid\' => 5);' . "\n";
    $script .= '$GLOBALS[\'settings\'] = ' . var_export($settings, true) . ';' . "\n";
    $script .= '$GLOBALS[\'runs\'] = ' . var_export($runs, true) . ';' . "\n";
    $script .= '$GLOBALS[\'user\'] = ' . var_export($user, true) . ';' . "\n";
    // The waiting erasure request of the recorded account, if a test gives one (#342).
    $pending = null;

    if (isset($options['pending'])) // A test gives one.
    {
        $pending = $options['pending']; // The stand-in row.
    }

    $script .= '$GLOBALS[\'pending\'] = ' . var_export($pending, true) . ';' . "\n";
    $script .= '$GLOBALS[\'writes\'] = array(); $GLOBALS[\'logs\'] = array(); $GLOBALS[\'queries\'] = array();' . "\n";
    $script .= '$GLOBALS[\'failing\'] = ' . var_export($failing, true) . ';' . "\n";
    $script .= 'function requireAuth(string $minRole = \'User\'): void {}' . "\n";
    $script .= 'function hasMinimumRole(string $userRole, string $requiredRole): bool { return $userRole === \'GlobalAdmin\' || $userRole === $requiredRole; }' . "\n";
    $script .= 'function getCurrentUser(): array { return array(\'userUID\' => 5); }' . "\n";
    $script .= 'function logActivity(string $action, ?string $status = null, ?int $code = null, array $context = array()): bool { $GLOBALS[\'logs\'][] = array($action, $context); return true; }' . "\n";
    $script .= 'function getSetting(string $id, mixed $default = null, ?string $org = null, ?int $uid = null): mixed { if (isset($GLOBALS[\'settings\'][$id])) { return $GLOBALS[\'settings\'][$id]; } return $default; }' . "\n";
    $script .= 'function setSetting(string $id, mixed $value, string $scope = \'System\', ?string $ref = null, ?bool $sensitive = null): bool { if (in_array($id, $GLOBALS[\'failing\'], true)) { return false; } $GLOBALS[\'writes\'][] = array($id, $value); $GLOBALS[\'settings\'][$id] = $value; return true; }' . "\n";
    $script .= 'function dbSelect(string $sql, string $types = \'\', array $params = array()): array|false { $GLOBALS[\'queries\'][] = $sql; if (str_contains($sql, \'tblScheduledJobRuns\')) { return $GLOBALS[\'runs\']; } return array(); }' . "\n";
    $script .= 'function dbSelectOne(string $sql, string $types = \'\', array $params = array()): array|null|false { $GLOBALS[\'queries\'][] = $sql; if (str_contains($sql, \'tblUsers\')) { return $GLOBALS[\'user\']; } if (str_contains($sql, \'tblDataDeletionRequests\')) { return $GLOBALS[\'pending\']; } return null; }' . "\n";
    $script .= 'function dbInsert(string $sql, string $types = \'\', array $params = array()): int|bool { $GLOBALS[\'writes\'][] = array($sql, $params); return 1; }' . "\n";
    $script .= 'function dbUpdate(string $sql, string $types = \'\', array $params = array()): int|false { $GLOBALS[\'writes\'][] = array($sql, $params); return 1; }' . "\n";
    $script .= 'function dbDelete(string $sql, string $types = \'\', array $params = array()): int|false { $GLOBALS[\'writes\'][] = array($sql, $params); return 1; }' . "\n";
    $script .= 'require_once ' . var_export($root . '/web/_functions/security.php', true) . ';' . "\n";
    // The page shows times in the person's zone (#353).
    $script .= 'require_once ' . var_export($root . '/web/_functions/user_time.php', true) . ';' . "\n";
    $script .= 'require_once ' . var_export($root . '/web/_functions/org.php', true) . ';' . "\n";
    $script .= '$_SERVER[\'REQUEST_METHOD\'] = ' . var_export($method, true) . ';' . "\n";
    $script .= '$_GET = ' . var_export($get, true) . ';' . "\n";
    $script .= '$_POST = ' . var_export($post, true) . ';' . "\n";

    // Add a real form token to the posted fields when the test asks for one.
    if ($csrfName !== '')
    {
        $script .= '$_POST[\'_csrf_token\'] = g2ml_generateCSRFToken(' . var_export($csrfName, true) . ');' . "\n";
    }

    // The page file that the test script will load.
    $page = var_export($root . '/web/Go2My.Link/_admin/public_html/pages/staff/timed-jobs/index.php', true);

    // Run the page and keep what it prints.
    $script .= 'ob_start();' . "\n";
    $script .= 'require ' . $page . ';' . "\n";
    $script .= '$html = ob_get_clean();' . "\n";

    if ($sendTwice)
    {
        // The browser shows the second answer.
        $script .= 'ob_start();' . "\n";
        $script .= 'require ' . $page . ';' . "\n";
        $script .= '$html = ob_get_clean();' . "\n";
    }

    // Print everything the page did as one line of JSON for the test to read.
    $script .= 'echo json_encode(array(\'html\' => $html, \'status\' => http_response_code(), \'writes\' => $GLOBALS[\'writes\'], \'logs\' => $GLOBALS[\'logs\'], \'queries\' => $GLOBALS[\'queries\']));' . "\n";

    // Make a temporary file to hold the script.
    $tempFile = tempnam(sys_get_temp_dir(), 'g2ml_timed_jobs_page_');

    // Give up when the temporary file cannot be made.
    if ($tempFile === false)
    {
        return null;
    }

    // Write the script, run it in a separate PHP process and delete it again.
    file_put_contents($tempFile, $script);
    $output = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tempFile) . ' 2>&1');
    unlink($tempFile);

    // Give up when the run gave no text at all.
    if (!is_string($output))
    {
        return null;
    }

    // Read the JSON the script printed.
    $decoded = json_decode(trim($output), true);

    // When it is not valid JSON, show what the page printed, so the cause can be found, and give up.
    if (!is_array($decoded))
    {
        echo 'Page output: ' . substr($output, 0, 2000) . PHP_EOL;
        return null;
    }

    return $decoded;
}

/**
 * The setting names a page run wrote, in order.
 *
 * @param  array $page
 * @return array<int, string>
 */
function _g2mlTimedJobsTestWrittenSettings(array $page): array
{
    $names = [];

    // Collect the name of each setting the page wrote.
    foreach ($page['writes'] as $write)
    {
        if (is_string($write[0]) && !str_contains($write[0], ' '))
        {
            $names[] = $write[0];
        }
    }

    return $names;
}

// ============================================================================
// 🔑 The token
// ============================================================================

// Check that a token made on the screen is checked only against its stored hash.
test('timed jobs: a token made on the screen is checked against its stored hash only (#178)', function (): void
{
    $token = bin2hex(random_bytes(32));
    $hash  = g2ml_timedJobsHashToken($token);

    // The right token must match, and every wrong or weak token must not.
    assert_same(64, strlen($hash));
    assert_true(g2ml_timedJobsTokenMatches($token, $hash, null), 'The right token must match its hash');
    assert_false(g2ml_timedJobsTokenMatches($token . 'x', $hash, null), 'A different token must not match');
    assert_false(g2ml_timedJobsTokenMatches($hash, $hash, null), 'Sending the hash itself must not work');
    assert_false(g2ml_timedJobsTokenMatches(null, $hash, null));
    assert_false(g2ml_timedJobsTokenMatches('', $hash, null));
    assert_false(g2ml_timedJobsTokenMatches('short', g2ml_timedJobsHashToken('short'), null), 'A token under 32 characters is refused');

    // While a hash is stored, the older hand-set token no longer works.
    $legacy = str_repeat('b', 64);
    assert_false(g2ml_timedJobsTokenMatches($legacy, $hash, $legacy), 'The older token must be ignored once a hash exists');
});

// Check that a broken stored hash refuses everyone instead of falling back to the old token.
test('timed jobs: a malformed stored hash refuses everyone rather than falling back (#178)', function (): void
{
    $legacy = str_repeat('c', 64);

    // Try several broken hashes; each must refuse every token.
    foreach (['abc', strtoupper(str_repeat('a', 64)), str_repeat('g', 64), str_repeat('a', 65)] as $badHash)
    {
        assert_false(g2ml_timedJobsTokenMatches($legacy, $badHash, $legacy), 'Must refuse for hash ' . $badHash);
        assert_false(g2ml_timedJobsTokenMatches($badHash, $badHash, $legacy));
    }
});

// Check that, with no hash stored, the older hand-set token still works.
test('timed jobs: without a hash, the older hand-set token still works as before (#178)', function (): void
{
    $legacy = bin2hex(random_bytes(32));

    // The old token must work only when it matches and is long enough.
    assert_true(g2ml_timedJobsTokenMatches($legacy, null, $legacy));
    assert_true(g2ml_timedJobsTokenMatches($legacy, '', $legacy));
    assert_false(g2ml_timedJobsTokenMatches('wrong', null, $legacy));
    assert_false(g2ml_timedJobsTokenMatches($legacy, null, null), 'No token at all refuses everyone');
    assert_false(g2ml_timedJobsTokenMatches(str_repeat('a', 31), null, str_repeat('a', 31)), 'A weak older token still fails closed');
    assert_false(g2ml_timedJobsTokenMatches($legacy, null, 12345), 'A token that is not text refuses');
});

// Check that the token state names which kind of token is in place.
test('timed jobs: the token state says which kind is in place (#178)', function (): void
{
    assert_same('screen', g2ml_timedJobsTokenState(str_repeat('a', 64), str_repeat('b', 64)));
    assert_same('legacy', g2ml_timedJobsTokenState(null, str_repeat('b', 64)));
    assert_same('none', g2ml_timedJobsTokenState(null, str_repeat('b', 31)));
    assert_same('none', g2ml_timedJobsTokenState('', null));
});

// Check the order in which the token is looked for: header, form field, web address.
test('timed jobs: the token is read from the header first, then a POST field, then the address (#178)', function (): void
{
    $server = ['HTTP_X_G2ML_CRON_TOKEN' => 'from-header'];

    // Each place must win only when the places before it are empty.
    assert_same('from-header', g2ml_cronReadPresentedToken($server, ['token' => 'from-query'], ['token' => 'from-post']));
    assert_same('from-post', g2ml_cronReadPresentedToken([], ['token' => 'from-query'], ['token' => 'from-post']));
    assert_same('from-query', g2ml_cronReadPresentedToken([], ['token' => 'from-query'], ['token' => '']));
    assert_same('from-query', g2ml_cronReadPresentedToken([], ['token' => 'from-query'], ['token' => ['a']]));
    assert_same(null, g2ml_cronReadPresentedToken([], [], []));
});

// Check that only the three known methods are recorded as what started a run.
test('timed jobs: only the three methods are recorded as what started a run (#178)', function (): void
{
    assert_same(['dreamhost', 'github', 'webcron'], G2ML_TIMED_JOBS_METHODS);

    // Each known method must be kept as it is.
    foreach (G2ML_TIMED_JOBS_METHODS as $method)
    {
        assert_same($method, g2ml_timedJobsNormaliseSource($method));
    }

    // Anything else must be recorded as unspecified.
    foreach ([null, '', 'GitHub', 'cron', ['github'], 1] as $other)
    {
        assert_same('unspecified', g2ml_timedJobsNormaliseSource($other), json_encode($other));
    }
});

// ============================================================================
// 📋 The record of runs
// ============================================================================

// Check how a run is called: ok, partial, error or skipped.
test('timed jobs: a run is ok, partial, error or skipped (#178)', function (): void
{
    $ok = ['status' => 'ok', 'partial' => false, 'jobs' => ['deletion' => ['enabled' => false], 'retention' => ['enabled' => false]]];
    assert_same('ok', g2ml_timedJobsRunResult($ok));

    // Running out of time must give partial.
    $partial = $ok;
    $partial['partial'] = true;
    assert_same('partial', g2ml_timedJobsRunResult($partial));

    // An error must outrank running out of time.
    $error = $partial;
    $error['jobs']['deletion'] = ['enabled' => true, 'mode' => 'live', 'error' => 'actor_not_configured'];
    assert_same('error', g2ml_timedJobsRunResult($error), 'An error outranks running out of time');

    // A request that could not be erased must count as an error.
    $failed = $ok;
    $failed['jobs']['deletion'] = ['enabled' => true, 'mode' => 'live', 'due' => 2, 'processed' => 1, 'failed' => 1];
    assert_same('error', g2ml_timedJobsRunResult($failed), 'A request that could not be erased is a problem');

    // A skipped run must be called skipped, and nonsense must be called an error.
    assert_same('skipped', g2ml_timedJobsRunResult(['status' => 'skipped', 'reason' => 'already_running']));
    assert_same('error', g2ml_timedJobsRunResult(['status' => 'ok', 'jobs' => 'nonsense']));
});

// Check that the record of a run keeps counts only and never the request numbers.
test('timed jobs: a run\'s record keeps counts only, never the request numbers (#178)', function (): void
{
    $jobs = [
        'deletion'  => ['enabled' => true, 'mode' => 'dry-run', 'due' => 3, 'wouldProcess' => [101, 202, 303]],
        'retention' => [
            'enabled' => true, 'partial' => false,
            'anonymise' => ['swept' => 40, 'batches' => 1, 'partial' => false],
            'purge'     => ['skipped' => 'disabled'],
            'sessions'  => ['swept' => 2],
        ],
    ];

    // Build the short record for these jobs.
    $summary = g2ml_timedJobsRunSummary($jobs);

    // The counts must be kept, with the number of waiting requests but not their numbers.
    assert_same(['enabled' => true, 'mode' => 'dry-run', 'due' => 3, 'wouldProcessCount' => 3], $summary['deletion']);
    assert_same(40, $summary['retention']['anonymise']['swept']);
    assert_same('disabled', $summary['retention']['purge']['skipped']);

    // Turn the record into text so we can search it.
    $encoded = (string) json_encode($summary);

    // None of the request numbers may appear anywhere in it.
    foreach (['101', '202', '303'] as $requestNumber)
    {
        assert_false(str_contains($encoded, $requestNumber), 'The record must not hold request ' . $requestNumber);
    }

    // Long words must be cut short and anything that is not simple must be left out.
    $long = g2ml_timedJobsRunSummary(['note' => str_repeat('x', 100), 'object' => new stdClass()]);
    assert_same(40, strlen($long['note']), 'Words are cut short');
    assert_false(isset($long['object']), 'Anything else is left out');
});

// Check that the health check warns when no run has been recorded for the set hours.
test('timed jobs: the health check warns when no run has been recorded for the set hours (#178)', function (): void
{
    $now = gmmktime(12, 0, 0, 11, 28, 2026);

    // Judge each case against a fixed time: off, never, ok, stale and error.
    assert_same('off', g2ml_timedJobsHealth(false, '2026-11-28 11:30:00', 'ok', 3, $now));
    assert_same('never', g2ml_timedJobsHealth(true, null, null, 3, $now));
    assert_same('ok', g2ml_timedJobsHealth(true, '2026-11-28 09:00:00', 'ok', 3, $now), 'Exactly 3 hours ago is still within 3 hours');
    assert_same('stale', g2ml_timedJobsHealth(true, '2026-11-28 08:59:59', 'ok', 3, $now));
    assert_same('stale', g2ml_timedJobsHealth(true, 'not a time', 'ok', 3, $now));
    assert_same('error', g2ml_timedJobsHealth(true, '2026-11-28 11:30:00', 'error', 3, $now));
    assert_same('ok', g2ml_timedJobsHealth(true, '2026-11-28 11:30:00', 'skipped', 3, $now));
});

// Check that a period must be a whole number inside its limits.
test('timed jobs: a period is a whole number within its limits (#178)', function (): void
{
    assert_same(5, g2ml_timedJobsParsePeriod(' 5 ', 1, 168));
    assert_same(168, g2ml_timedJobsParsePeriod('168', 1, 168));

    // Each of these bad values must be refused.
    foreach (['0', '169', '-1', '2.5', '1e2', '', 'five', '0x10'] as $bad)
    {
        assert_same(null, g2ml_timedJobsParsePeriod($bad, 1, 168), 'Must refuse ' . $bad);
    }

    // A list or a number that is not posted text must be refused.
    assert_same(null, g2ml_timedJobsParsePeriod(['5'], 1, 168));
    assert_same(null, g2ml_timedJobsParsePeriod(5, 1, 168), 'Only posted text is read');
});

// Check that the two periods added in #247 use the same limits as the code that reads them.
test('timed jobs: the #247 periods use the same limits as the code that reads them (#178)', function (): void
{
    assert_same([1, 365, 30], [G2ML_TIMED_JOBS_PERIODS['gdpr.org_choice_wait_days']['min'], G2ML_TIMED_JOBS_PERIODS['gdpr.org_choice_wait_days']['max'], G2ML_TIMED_JOBS_PERIODS['gdpr.org_choice_wait_days']['default']]);
    assert_same([1, 90, 7], [G2ML_TIMED_JOBS_PERIODS['gdpr.org_choice_send_retry_days']['min'], G2ML_TIMED_JOBS_PERIODS['gdpr.org_choice_send_retry_days']['max'], G2ML_TIMED_JOBS_PERIODS['gdpr.org_choice_send_retry_days']['default']]);
});

// ============================================================================
// 🚪 The address (cron.php)
// ============================================================================

// Check that the cron page checks the hash, reads a posted token and records each run.
test('timed jobs: the address checks the hash, reads a POST token, and records each run (#178)', function (): void
{
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/web/Go2My.Link/_admin/public_html/cron.php');

    // The page text must contain each of these pieces.
    assert_contains("require_once \$timedJobsLibrary;", $source);
    assert_contains('g2ml_cronReadPresentedToken($_SERVER, $_GET, $_POST)', $source);
    assert_contains("getSetting('cron.dispatch_token_hash', null)", $source);
    assert_contains('g2ml_timedJobsTokenMatches($providedToken, $storedHash, $storedToken)', $source);
    assert_false(str_contains($source, 'g2ml_cronVerifyToken($providedToken'), 'The older check alone must no longer decide');
    assert_true(substr_count($source, 'g2ml_timedJobsRecordRun(') === 3, 'A run, a call skipped because another runs, and one skipped for maintenance are recorded');

    // The refusal of other copies still comes before any cron setting is read.
    assert_true(strpos($source, 'if (!g2ml_cleanupAllowed())') < strpos($source, "getSetting('cron.enabled'"));
    // The token check comes before anything is run or recorded.
    assert_true(strpos($source, 'g2ml_timedJobsTokenMatches(') < strpos($source, 'g2ml_timedJobsRecordRun('));
});

// ============================================================================
// 🖥️ The staff page
// ============================================================================

// Check that nobody but a GlobalAdmin gets in, and that nothing is read or changed for them.
test('timed jobs page: anyone but a GlobalAdmin gets a 403 and nothing is read or changed (#178)', function (): void
{
    foreach (['User', 'Admin'] as $role)
    {
        $page = _g2mlTimedJobsTestPage($role, 'GET', ['confirm' => 'jobs_on']);
        assert_true($page !== null, 'The page must run');
        assert_same(403, $page['status']);
        assert_contains('Access Denied', $page['html']);
        assert_same([], $page['queries']);
        assert_same([], $page['writes']);

        // A token request from such a user must be refused and must write nothing.
        $post = _g2mlTimedJobsTestPage($role, 'POST', [], ['action' => 'change', 'change' => 'token_create'], [], ['csrfName' => 'timed_jobs_change_token_create']);
        assert_true($post !== null, 'The page must run');
        assert_same(403, $post['status']);
        assert_same([], $post['writes'], 'A ' . $role . ' must not be able to make a token');
        assert_false(str_contains($post['html'], 'Your new token'));
    }
});

// Check that the page shows everything off, with no runs and the three methods, and writes nothing.
test('timed jobs page: shows everything off, no runs and the three methods, without writing (#178)', function (): void
{
    $page = _g2mlTimedJobsTestPage('GlobalAdmin', 'GET', []);
    assert_true($page !== null, 'The page must run');
    assert_not_same(403, $page['status']);

    $html = $page['html'];
    assert_contains('Timed jobs are switched off.', $html);
    assert_contains('There is no token, so every timer call is refused.', $html);
    assert_contains('No method has been chosen yet.', $html);
    assert_contains('No run has been recorded in the last 180 days.', $html);
    assert_false(str_contains($html, 'This is not the live copy of the site'), 'The live copy has no such warning'); // D-058.
    assert_contains('id="timed-jobs-method-dreamhost"', $html);
    assert_contains('id="timed-jobs-method-github"', $html);
    assert_contains('id="timed-jobs-method-webcron"', $html);
    assert_contains('<label class="form-check-label" for="timed-jobs-method-github">', $html);
    assert_contains('https://admin.go2my.link/cron?job=all&amp;via=dreamhost', $html);
    assert_contains('https://admin.go2my.link/cron?job=all&amp;via=webcron', $html);
    assert_contains('G2ML_TIMED_JOBS_METHOD = github', $html);
    assert_contains('href="/staff/timed-jobs?confirm=jobs_on#confirm"', $html);
    assert_contains('href="/staff/timed-jobs?confirm=deletion_live#confirm"', $html);
    assert_false(str_contains($html, 'cron.php'), 'No address ends in .php');
    assert_false(str_contains($html, 'confirm=token_remove'), 'There is no token to remove');
    assert_same([], $page['writes'], 'Looking at the page changes nothing');
});

// Check that the chosen method's steps are open and that runs from another method are warned about.
test('timed jobs page: the chosen method\'s steps are open, and runs from another method are warned about (#178)', function (): void
{
    $runs = [[
        'runUID' => 9, 'startedAt' => gmdate('Y-m-d H:i:s'), 'elapsedMs' => 120, 'jobName' => 'all',
        'triggerSource' => 'webcron', 'runResult' => 'ok', 'summary' => '{"deletion":{"enabled":false}}',
    ]];

    // Show the page for the GitHub method with those runs.
    $page = _g2mlTimedJobsTestPage('GlobalAdmin', 'GET', [], [], ['cron.enabled' => true, 'cron.trigger_method' => 'github'], ['runs' => $runs]);
    assert_true($page !== null, 'The page must run');

    // The page must show the running notice, the open steps and the warning about the other method.
    $html = $page['html'];
    assert_contains('Running: a run has been recorded in the last 3 hours.', $html);
    assert_contains('<details class="mb-3" open="open">' . "\n" . '                    <summary class="fw-semibold">GitHub scheduled task</summary>', $html);
    assert_contains('The last run was started by: Outside web timer. The method chosen here is: GitHub scheduled task.', $html);
    assert_contains('Outside web timer</td>', $html);
    assert_contains('&quot;enabled&quot;: false', $html);
    assert_contains('checked="checked"', $html);
});

// Check that a stale or failed last run is warned about.
test('timed jobs page: a stale or failed last run is warned about (#178)', function (): void
{
    $stale = [[
        'runUID' => 1, 'startedAt' => gmdate('Y-m-d H:i:s', time() - 6 * 3600), 'elapsedMs' => 1, 'jobName' => 'all',
        'triggerSource' => 'dreamhost', 'runResult' => 'ok', 'summary' => null,
    ]];

    // A run older than the set hours must show the stale warning.
    $page = _g2mlTimedJobsTestPage('GlobalAdmin', 'GET', [], [], ['cron.enabled' => true, 'cron.stale_warning_hours' => 5], ['runs' => $stale]);
    assert_true($page !== null, 'The page must run');
    assert_contains('No run has been recorded for more than 5 hours.', $page['html']);

    // A recent run that failed must show the problem warning.
    $failed = $stale;
    $failed[0]['startedAt'] = gmdate('Y-m-d H:i:s');
    $failed[0]['runResult'] = 'error';

    // Show the page with the failed run.
    $page = _g2mlTimedJobsTestPage('GlobalAdmin', 'GET', [], [], ['cron.enabled' => true], ['runs' => $failed]);
    assert_true($page !== null, 'The page must run');
    assert_contains('The last run reported a problem.', $page['html']);
    assert_contains('Finished with a problem', $page['html']);

    // With no runs at all, the page must say none has been recorded.
    $never = _g2mlTimedJobsTestPage('GlobalAdmin', 'GET', [], [], ['cron.enabled' => true]);
    assert_true($never !== null, 'The page must run');
    assert_contains('no run has been recorded yet', $never['html']);
});

test('timed jobs page: the confirmation step changes nothing and carries its own form token (#178)', function (): void
{
    $page = _g2mlTimedJobsTestPage('GlobalAdmin', 'GET', ['confirm' => 'deletion_live'], [], ['compliance.data_deletion_grace_days' => 30, 'cron.enabled' => true, 'gdpr.deletion_job_enabled' => true]); // Both switches on.
    assert_true($page !== null, 'The page must run');
    assert_same([], $page['writes']);
    assert_contains('Start really erasing accounts?', $page['html']);
    assert_contains('waited its 30-day waiting period', $page['html']);
    assert_contains('name="_csrf_token"', $page['html']);
    assert_contains('<label class="form-check-label" for="timed-jobs-understood">', $page['html']);
    assert_contains('First set an active account', $page['html']);

    // A change that would do nothing is not offered.
    $none = _g2mlTimedJobsTestPage('GlobalAdmin', 'GET', ['confirm' => 'jobs_off']);
    assert_true($none !== null, 'The page must run');
    assert_contains('Nothing changed: it was already set that way.', $none['html']);
    assert_false(str_contains($none['html'], 'name="change"'), 'No confirmation form');

    // A change name nobody knows must not offer a confirmation form.
    $unknown = _g2mlTimedJobsTestPage('GlobalAdmin', 'GET', ['confirm' => 'drop_everything']);
    assert_true($unknown !== null, 'The page must run');
    assert_false(str_contains($unknown['html'], 'name="change"'));
});

// Check that a new token is shown once, only its hash is stored, and nothing logs it.
test('timed jobs page: a new token is shown once, only its hash is stored, and nothing logs it (#178)', function (): void
{
    $legacy = str_repeat('d', 64);
    $page   = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], ['action' => 'change', 'change' => 'token_create'], ['cron.dispatch_token' => $legacy], ['csrfName' => 'timed_jobs_change_token_create']);
    assert_true($page !== null, 'The page must run');

    // The old token, the hash and the creation time must be written, in that order.
    assert_same(['cron.dispatch_token', 'cron.dispatch_token_hash', 'cron.dispatch_token_created_at'], _g2mlTimedJobsTestWrittenSettings($page));

    // The stored value must be a 64-character hash, and the old token must be cleared.
    $hash = $page['writes'][1][1];
    assert_true(preg_match('/^[0-9a-f]{64}$/', (string) $hash) === 1, 'A hash is stored');
    assert_same(null, $page['writes'][0][1], 'The older hand-set token is cleared');

    // The page must show the token once, the hash must match it, and it must be in no write or log.
    assert_true(preg_match('/id="timed-jobs-new-token" readonly="readonly"[^>]*value="([0-9a-f]{64})"/s', $page['html'], $shown) === 1, 'The token is shown');
    assert_same($hash, g2ml_timedJobsHashToken($shown[1]), 'The token shown is the one whose hash was stored');
    assert_false(str_contains((string) json_encode($page['writes']), $shown[1]), 'The token itself is never stored');
    assert_false(str_contains((string) json_encode($page['logs']), $shown[1]), 'The token is never logged');
    assert_same('timed_jobs_token_created', $page['logs'][0][0]);
    assert_same(5, $page['logs'][0][1]['userUID']);
    assert_same('legacy', $page['logs'][0][1]['logData']['replaced']);
    assert_contains('A new token has been made.', $page['html']);
});

// Check that a token form sent twice makes one token and says it cannot be shown again.
test('timed jobs page: a token form sent twice makes one token and says it cannot be shown again (#178)', function (): void
{
    $page = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], ['action' => 'change', 'change' => 'token_create'], [], ['csrfName' => 'timed_jobs_change_token_create', 'sendTwice' => true]);
    assert_true($page !== null, 'The page must run');

    // Only one set of writes must have happened, and the page must say so.
    assert_same(['cron.dispatch_token', 'cron.dispatch_token_hash', 'cron.dispatch_token_created_at'], _g2mlTimedJobsTestWrittenSettings($page), 'One token only');
    assert_contains('This form was sent twice.', $page['html']);
    assert_false(str_contains($page['html'], 'id="timed-jobs-new-token"'), 'The token is not shown again');
    assert_false(str_contains($page['html'], 'Your session has expired.'), 'A double click is not an expired session');
});

test('timed jobs page: really erasing needs the tick and an account recorded as carrying it out (#178)', function (): void
{
    $settings = ['cron.enabled' => true, 'gdpr.deletion_job_enabled' => true, 'gdpr.deletion_job_dry_run' => true]; // Jobs and erasure on.
    $post     = ['action' => 'change', 'change' => 'deletion_live'];
    $options  = ['csrfName' => 'timed_jobs_change_deletion_live'];

    // Without the tick box, nothing must be written.
    $unticked = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], $post, $settings + ['gdpr.deletion_job_actor_uid' => 7], $options + ['user' => ['userUID' => 7, 'email' => 'robot@example.com', 'isActive' => 1]]);
    assert_true($unticked !== null, 'The page must run');
    assert_same([], _g2mlTimedJobsTestWrittenSettings($unticked));
    assert_contains('Tick the box to confirm', $unticked['html']);

    // Without a recorded account, nothing must be written.
    $noActor = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], $post + ['understood' => '1'], $settings, $options);
    assert_true($noActor !== null, 'The page must run');
    assert_same([], _g2mlTimedJobsTestWrittenSettings($noActor));
    assert_contains('First set an active account', $noActor['html']);

    // With the tick and an account, the mode setting must be written.
    $ready = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], $post + ['understood' => '1'], $settings + ['gdpr.deletion_job_actor_uid' => 7], $options + ['user' => ['userUID' => 7, 'email' => 'robot@example.com', 'isActive' => 1]]);
    assert_true($ready !== null, 'The page must run');
    assert_same(['gdpr.deletion_job_dry_run'], _g2mlTimedJobsTestWrittenSettings($ready));
    assert_same(false, $ready['writes'][0][1]);
    assert_contains('From the next run, account erasure really erases accounts.', $ready['html']);
    assert_contains('Really erases', $ready['html']);
    assert_same('timed_jobs_switch_changed', $ready['logs'][0][0]);
    assert_same('deletion_live', $ready['logs'][0][1]['logData']['change']);
});

// Check that removing the token clears both kinds.
test('timed jobs page: removing the token clears both kinds, so a left-over hand-set one cannot come back (#178)', function (): void
{
    $settings = ['cron.dispatch_token_hash' => str_repeat('a', 64), 'cron.dispatch_token' => str_repeat('b', 64)];
    $post     = ['action' => 'change', 'change' => 'token_remove'];

    // Send the removal and check which settings were written and cleared.
    $page = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], $post, $settings, ['csrfName' => 'timed_jobs_change_token_remove']);
    assert_true($page !== null, 'The page must run');
    assert_same(['cron.dispatch_token', 'cron.dispatch_token_hash', 'cron.dispatch_token_created_at'], _g2mlTimedJobsTestWrittenSettings($page));
    assert_same(null, $page['writes'][0][1]);
    assert_same(null, $page['writes'][1][1]);
    assert_contains('The token is removed.', $page['html']);
    assert_contains('There is no token, so every timer call is refused.', $page['html']);
});

// Check that a token that cannot be cleared is never reported as removed or replaced.
test('timed jobs page: a token that cannot be cleared is never reported as removed or replaced (#178)', function (): void
{
    $settings = ['cron.dispatch_token_hash' => str_repeat('a', 64), 'cron.dispatch_token' => str_repeat('b', 64)];

    // Make each of the two settings fail to save in turn.
    foreach (['cron.dispatch_token', 'cron.dispatch_token_hash'] as $failing)
    {
        $removed = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], ['action' => 'change', 'change' => 'token_remove'], $settings, ['csrfName' => 'timed_jobs_change_token_remove', 'failWrites' => [$failing]]);
        assert_true($removed !== null, 'The page must run');
        assert_contains('The token could not be removed', $removed['html']);
        assert_false(str_contains($removed['html'], 'The token is removed.'), 'No success when ' . $failing . ' stays');
        assert_false(in_array('cron.dispatch_token_hash', _g2mlTimedJobsTestWrittenSettings($removed), true), 'The screen token stays, so the older one stays ignored');

        // Try to make a token while saving fails; the page must say none could be made.
        $made = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], ['action' => 'change', 'change' => 'token_create'], $settings, ['csrfName' => 'timed_jobs_change_token_create', 'failWrites' => [$failing]]);
        assert_true($made !== null, 'The page must run');
        assert_contains('No new token could be made.', $made['html']);
        assert_false(str_contains($made['html'], 'id="timed-jobs-new-token"'), 'No token is shown');
        assert_false(in_array('cron.dispatch_token_hash', _g2mlTimedJobsTestWrittenSettings($made), true));
    }

    // A hand-set token that was cleared before the failure is a change, so it is logged.
    $partly = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], ['action' => 'change', 'change' => 'token_create'], ['cron.dispatch_token' => str_repeat('b', 64)], ['csrfName' => 'timed_jobs_change_token_create', 'failWrites' => ['cron.dispatch_token_hash']]);
    assert_true($partly !== null, 'The page must run');
    assert_same('timed_jobs_token_removed', $partly['logs'][0][0]);
});

test('timed jobs: which changes would let accounts really be erased (#178)', function (): void
{
    foreach ([false, true] as $enabled)
    {
        foreach ([false, true] as $live)
        {
            foreach ([false, true] as $jobsOn) // The main switch, both ways.
            {
                assert_true(g2ml_timedJobsAllowsRealErasure('deletion_live', $enabled, $live, $jobsOn)); // Always asks.
                assert_same($live, g2ml_timedJobsAllowsRealErasure('deletion_on', $enabled, $live, $jobsOn)); // When report-only is off.
                assert_same($enabled && $live, g2ml_timedJobsAllowsRealErasure('jobs_on', $enabled, $live, $jobsOn)); // When erasure is live.

                foreach (['token_create', 'actor_change'] as $restart) // Either can restart real erasure.
                {
                    assert_same($jobsOn && $enabled && $live, g2ml_timedJobsAllowsRealErasure($restart, $enabled, $live, $jobsOn), $restart); // Only when all three allow it.
                }

                foreach (['jobs_off', 'deletion_off', 'deletion_dry_run', 'retention_on', 'retention_off', 'token_remove'] as $other) // Never lead to erasure.
                {
                    assert_false(g2ml_timedJobsAllowsRealErasure($other, $enabled, $live, $jobsOn), $other); // No tick.
                }
            }
        }
    }
});

// Check that turning on erasure or the jobs while report-only is off needs the tick and an account.
test('timed jobs page: switching erasure or the jobs on while report-only is off shows the mode and needs the tick and the account (#178)', function (): void
{
    $cases = [
        'deletion_on' => ['gdpr.deletion_job_enabled' => false, 'gdpr.deletion_job_dry_run' => false],
        'jobs_on'     => ['gdpr.deletion_job_enabled' => true, 'gdpr.deletion_job_dry_run' => false],
    ];
    $user = ['userUID' => 7, 'email' => 'robot@example.com', 'isActive' => 1];

    // Try each kind of change in turn.
    foreach ($cases as $change => $settings)
    {
        $withActor = $settings + ['gdpr.deletion_job_actor_uid' => 7];
        $post      = ['action' => 'change', 'change' => $change];
        $options   = ['csrfName' => 'timed_jobs_change_' . $change];

        // The confirmation page must show the mode and warn that it cannot be undone.
        $confirm = _g2mlTimedJobsTestPage('GlobalAdmin', 'GET', ['confirm' => $change], [], $settings);
        assert_true($confirm !== null, 'The page must run');
        assert_contains('Erasure mode: Really erases.', $confirm['html'], $change);
        assert_contains('This cannot be undone.', $confirm['html'], $change);
        assert_contains('id="timed-jobs-understood"', $confirm['html'], $change);
        assert_contains('First set an active account', $confirm['html'], $change);
        assert_false(str_contains($confirm['html'], 'While it is set to report-only'), 'It must not read as report-only: ' . $change);

        // Without the tick box, nothing must be written.
        $unticked = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], $post, $withActor, $options + ['user' => $user]);
        assert_true($unticked !== null, 'The page must run');
        assert_same([], _g2mlTimedJobsTestWrittenSettings($unticked), $change);
        assert_contains('Tick the box to confirm', $unticked['html']);

        // Without an account, nothing must be written.
        $noActor = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], $post + ['understood' => '1'], $settings, $options);
        assert_true($noActor !== null, 'The page must run');
        assert_same([], _g2mlTimedJobsTestWrittenSettings($noActor), $change);

        // With both, exactly one setting must be written.
        $ready = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], $post + ['understood' => '1'], $withActor, $options + ['user' => $user]);
        assert_true($ready !== null, 'The page must run');
        assert_same(1, count(_g2mlTimedJobsTestWrittenSettings($ready)), $change);
    }

    // In report-only mode neither asks for the tick, and the mode is still shown.
    $dry = _g2mlTimedJobsTestPage('GlobalAdmin', 'GET', ['confirm' => 'deletion_on']);
    assert_true($dry !== null, 'The page must run');
    assert_contains('Erasure mode: Report-only.', $dry['html']);
    assert_false(str_contains($dry['html'], 'id="timed-jobs-understood"'));
});

// Check that a switch change needs a valid form token.
test('timed jobs page: a switch change needs a valid form token (#178)', function (): void
{
    $post = ['action' => 'change', 'change' => 'jobs_on'];

    // With a good token, the setting must be written.
    $good = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], $post, [], ['csrfName' => 'timed_jobs_change_jobs_on']);
    assert_true($good !== null, 'The page must run');
    assert_same(['cron.enabled'], _g2mlTimedJobsTestWrittenSettings($good));
    assert_same(true, $good['writes'][0][1]);
    assert_contains('Timed jobs are switched on.', $good['html']);

    // With a wrong token, nothing must be written and the page must say the session expired.
    $bad = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], $post + ['_csrf_token' => 'wrong']);
    assert_true($bad !== null, 'The page must run');
    assert_same([], $bad['writes']);
    assert_contains('Your session has expired.', $bad['html']);

    // A token for a different change does not work for this one.
    $other = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], $post, [], ['csrfName' => 'timed_jobs_change_jobs_off']);
    assert_true($other !== null, 'The page must run');
    assert_same([], $other['writes']);

    // A change name nobody knows must write nothing and be refused with a message.
    $unknown = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], ['action' => 'change', 'change' => 'drop'], [], ['csrfName' => 'timed_jobs_change_drop']);
    assert_true($unknown !== null, 'The page must run');
    assert_same([], $unknown['writes']);
    assert_contains('That change is not known.', $unknown['html']);
});

// Check that the method, the account and the periods are checked before saving.
test('timed jobs page: the method, the account and the periods are checked before saving (#178)', function (): void
{
    $method = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], ['action' => 'method', 'method' => 'dreamhost'], [], ['csrfName' => 'timed_jobs_method']);
    assert_true($method !== null, 'The page must run');
    assert_same(['cron.trigger_method'], _g2mlTimedJobsTestWrittenSettings($method));
    assert_same('timed_jobs_method_changed', $method['logs'][0][0]);
    assert_same(['from' => '', 'to' => 'dreamhost'], $method['logs'][0][1]['logData']);

    // An unknown method must write nothing.
    $badMethod = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], ['action' => 'method', 'method' => 'ftp'], [], ['csrfName' => 'timed_jobs_method']);
    assert_true($badMethod !== null, 'The page must run');
    assert_same([], $badMethod['writes']);

    // An e-mail address with no active account must write nothing and say so.
    $noUser = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], ['action' => 'actor', 'actor_email' => 'nobody@example.com'], [], ['csrfName' => 'timed_jobs_actor']);
    assert_true($noUser !== null, 'The page must run');
    assert_same([], $noUser['writes']);
    assert_contains('No active account has that e-mail address.', $noUser['html']);

    // A known account must be saved as the actor.
    $actor = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], ['action' => 'actor', 'actor_email' => 'robot@example.com'], [], ['csrfName' => 'timed_jobs_actor', 'user' => ['userUID' => 7, 'email' => 'robot@example.com', 'isActive' => 1]]);
    assert_true($actor !== null, 'The page must run');
    assert_same(['gdpr.deletion_job_actor_uid'], _g2mlTimedJobsTestWrittenSettings($actor));
    assert_same(7, $actor['writes'][0][1]);

    // The stand-in period setting.
    $periods = ['cron.stale_warning_hours' => 3];

    // A period outside the limits must write nothing and say what is allowed.
    $badPeriod = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], ['action' => 'periods', 'period' => ['cron.stale_warning_hours' => '500']], $periods, ['csrfName' => 'timed_jobs_periods']);
    assert_true($badPeriod !== null, 'The page must run');
    assert_same([], $badPeriod['writes']);
    assert_contains('Enter a whole number from 1 to 168 for: Warn when no run has been recorded for this many hours', $badPeriod['html']);

    // A period inside the limits must be saved as a number.
    $goodPeriod = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], ['action' => 'periods', 'period' => ['cron.stale_warning_hours' => '6']], $periods, ['csrfName' => 'timed_jobs_periods']);
    assert_true($goodPeriod !== null, 'The page must run');
    assert_same(['cron.stale_warning_hours'], _g2mlTimedJobsTestWrittenSettings($goodPeriod));
    assert_same(6, $goodPeriod['writes'][0][1]);
    assert_contains('value="6"', $goodPeriod['html']);
});

// Check that a period shows only when its setting exists.
test('timed jobs page: a period appears only when its setting exists, so #247\'s two need no change here (#178)', function (): void
{
    $without = _g2mlTimedJobsTestPage('GlobalAdmin', 'GET', []);
    assert_true($without !== null, 'The page must run');
    assert_false(str_contains($without['html'], 'name="period['), 'No period settings, no periods form');

    // With the settings present, the page must show their fields with the right limits.
    $with = _g2mlTimedJobsTestPage('GlobalAdmin', 'GET', [], [], ['cron.stale_warning_hours' => 3, 'gdpr.org_choice_wait_days' => 30, 'gdpr.org_choice_send_retry_days' => 7]);
    assert_true($with !== null, 'The page must run');
    assert_contains('name="period[cron.stale_warning_hours]"', $with['html']);
    assert_contains('name="period[gdpr.org_choice_wait_days]" min="1" max="365"', $with['html']);
    assert_contains('name="period[gdpr.org_choice_send_retry_days]" min="1" max="90"', $with['html']);
    assert_contains('<label for="timed-jobs-period-gdpr-org-choice-wait-days"', $with['html']);
});

test('timed jobs page: a test copy can be looked at, with no usable controls (D-058)', function (): void
{
    $settings = ['cron.dispatch_token_hash' => str_repeat('a', 64), 'cron.stale_warning_hours' => 3]; // A token and one period.

    foreach (['alpha', 'beta', 'rc', 'unknown'] as $channel) // Every copy that is not live.
    {
        $page = _g2mlTimedJobsTestPage('GlobalAdmin', 'GET', [], [], $settings, ['channel' => $channel]); // Just look.
        assert_true($page !== null, 'The page must run'); // It answers.
        assert_contains('this page can only be looked at here', $page['html'], $channel); // The warning.
        assert_contains('Secret token', $page['html'], $channel); // Still readable.
        assert_false(str_contains($page['html'], '?confirm='), 'No switch or token button: ' . $channel); // None offered.
        assert_false(str_contains($page['html'], 'type="submit"'), 'No save button: ' . $channel); // None offered.
        assert_same(3, substr_count($page['html'], 'name="method" id='), $channel); // The three choices show.
        assert_same(5, substr_count($page['html'], ' disabled="disabled"'), 'Three choices, the account and one period: ' . $channel); // All disabled.
        assert_same([], $page['writes'], $channel); // Nothing written.

        $confirm = _g2mlTimedJobsTestPage('GlobalAdmin', 'GET', ['confirm' => 'jobs_on'], [], $settings, ['channel' => $channel]); // Typed address.
        assert_true($confirm !== null, 'The page must run'); // It answers.
        assert_false(str_contains($confirm['html'], 'name="change"'), 'No confirmation form: ' . $channel); // Not offered.
        assert_contains('Nothing changed. This is not the live copy', $confirm['html'], $channel); // Says why.
    }
});

test('timed jobs page: a test copy refuses every change, even with a good form token (D-058)', function (): void
{
    $posts = [ // Every kind of form the page has, by its form-token name.
        'timed_jobs_method'  => ['action' => 'method', 'method' => 'dreamhost'], // The method.
        'timed_jobs_actor'   => ['action' => 'actor', 'actor_email' => 'robot@example.com'], // The account.
        'timed_jobs_periods' => ['action' => 'periods', 'period' => ['cron.stale_warning_hours' => '6']], // The periods.
    ];

    foreach (g2ml_timedJobsChangeNames() as $change) // Every switch and both token changes.
    {
        $posts['timed_jobs_change_' . $change] = ['action' => 'change', 'change' => $change, 'understood' => '1']; // Ticked, too.
    }

    $settings = ['cron.dispatch_token_hash' => str_repeat('a', 64), 'cron.stale_warning_hours' => 3]; // Something to change.
    $user     = ['userUID' => 7, 'email' => 'robot@example.com', 'isActive' => 1]; // A usable account.

    foreach ($posts as $csrfName => $post) // Send each one.
    {
        $page = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], $post, $settings, ['csrfName' => $csrfName, 'user' => $user, 'channel' => 'alpha']); // On alpha.
        assert_true($page !== null, 'The page must run'); // It answers.
        assert_same(403, $page['status'], $csrfName); // Refused.
        assert_same([], $page['writes'], $csrfName); // Nothing saved.
        assert_same([], $page['logs'], $csrfName); // No change to record.
        assert_contains('Nothing changed. This is not the live copy', $page['html'], $csrfName); // Plain message.
        assert_false(str_contains($page['html'], 'id="timed-jobs-new-token"'), $csrfName); // No token shown.
    }
});

test('timed jobs page: a new token or another account that restarts real erasure needs the tick (#178)', function (): void
{
    $live = ['cron.enabled' => true, 'gdpr.deletion_job_enabled' => true, 'gdpr.deletion_job_dry_run' => false]; // All three allow erasure.
    $user = ['userUID' => 7, 'email' => 'robot@example.com', 'isActive' => 1]; // A usable account.
    $post = ['action' => 'change', 'change' => 'token_create']; // Make a token.
    $make = ['csrfName' => 'timed_jobs_change_token_create']; // Its form token.

    $confirm = _g2mlTimedJobsTestPage('GlobalAdmin', 'GET', ['confirm' => 'token_create'], [], $live); // No account yet.
    assert_true($confirm !== null, 'The page must run'); // It answers.
    assert_contains('A timer that is given the new token will really erase accounts', $confirm['html']); // Says so.
    assert_contains('Erasure mode: Really erases.', $confirm['html']); // Shows the mode.
    assert_contains('id="timed-jobs-understood"', $confirm['html']); // Tick box.
    assert_contains('First set an active account', $confirm['html']); // Account needed.

    $unticked = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], $post, $live + ['gdpr.deletion_job_actor_uid' => 7], $make + ['user' => $user]); // No tick.
    assert_true($unticked !== null, 'The page must run'); // It answers.
    assert_same([], _g2mlTimedJobsTestWrittenSettings($unticked)); // Nothing cleared or saved.
    assert_contains('Tick the box to confirm', $unticked['html']); // Says why.

    $noActor = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], $post + ['understood' => '1'], $live, $make); // No account.
    assert_true($noActor !== null, 'The page must run'); // It answers.
    assert_same([], _g2mlTimedJobsTestWrittenSettings($noActor)); // Nothing changed.
    assert_contains('First set an active account', $noActor['html']); // Says why.

    $ready = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], $post + ['understood' => '1'], $live + ['gdpr.deletion_job_actor_uid' => 7], $make + ['user' => $user]); // Both given.
    assert_true($ready !== null, 'The page must run'); // It answers.
    assert_contains('id="timed-jobs-new-token"', $ready['html']); // Token made.

    $off = _g2mlTimedJobsTestPage('GlobalAdmin', 'GET', ['confirm' => 'token_create'], [], ['cron.enabled' => false] + $live); // Jobs off.
    assert_true($off !== null, 'The page must run'); // It answers.
    assert_false(str_contains($off['html'], 'id="timed-jobs-understood"'), 'No erasure can start, so no tick'); // Not asked.

    $actorPost = ['action' => 'actor', 'actor_email' => 'robot@example.com']; // Record an account.
    $actorForm = ['csrfName' => 'timed_jobs_actor', 'user' => $user]; // Its form token.

    $view = _g2mlTimedJobsTestPage('GlobalAdmin', 'GET', [], [], $live); // The account form.
    assert_true($view !== null, 'The page must run'); // It answers.
    assert_contains('id="timed-jobs-actor-understood"', $view['html']); // Tick box.
    assert_contains('and records it against that account', $view['html']); // Says so.

    $refused = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], $actorPost, $live, $actorForm); // No tick.
    assert_true($refused !== null, 'The page must run'); // It answers.
    assert_same([], _g2mlTimedJobsTestWrittenSettings($refused)); // Not saved.
    assert_contains('Tick the box to confirm', $refused['html']); // Says why.

    $saved = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], $actorPost + ['understood' => '1'], $live, $actorForm); // Ticked.
    assert_true($saved !== null, 'The page must run'); // It answers.
    assert_same(['gdpr.deletion_job_actor_uid'], _g2mlTimedJobsTestWrittenSettings($saved)); // Saved.

    $quiet = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], $actorPost, ['gdpr.deletion_job_dry_run' => true] + $live, $actorForm); // Report-only.
    assert_true($quiet !== null, 'The page must run'); // It answers.
    assert_same(['gdpr.deletion_job_actor_uid'], _g2mlTimedJobsTestWrittenSettings($quiet)); // No tick needed.
});

test('timed jobs page: a recorded account that is not active does not count (#178)', function (): void
{
    assert_false(g2ml_timedJobsActorUsable(null)); // None recorded.
    assert_false(g2ml_timedJobsActorUsable(['userUID' => 7, 'email' => 'robot@example.com', 'isActive' => 0])); // Switched off.
    assert_true(g2ml_timedJobsActorUsable(['userUID' => 7, 'email' => 'robot@example.com', 'isActive' => 1])); // Active.

    $settings = ['gdpr.deletion_job_actor_uid' => 7]; // Recorded.
    $inactive = ['userUID' => 7, 'email' => 'robot@example.com', 'isActive' => 0]; // But switched off.

    $page = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], ['action' => 'change', 'change' => 'deletion_live', 'understood' => '1'], $settings, ['csrfName' => 'timed_jobs_change_deletion_live', 'user' => $inactive]); // Ticked.
    assert_true($page !== null, 'The page must run'); // It answers.
    assert_same([], _g2mlTimedJobsTestWrittenSettings($page)); // Refused.
    assert_contains('First set an active account', $page['html']); // Says why.
    assert_contains('This account is not active, so real erasure cannot start.', $page['html']); // And on the form.
});

test('timed jobs page: switching report-only off says nothing is erased yet while a switch is off (#178)', function (): void
{
    $user = ['userUID' => 7, 'email' => 'robot@example.com', 'isActive' => 1]; // A usable account.

    foreach ([[false, false], [false, true], [true, false], [true, true]] as [$jobsOn, $enabled]) // Every combination.
    {
        $label    = var_export($jobsOn, true) . '/' . var_export($enabled, true); // For failures.
        $settings = ['cron.enabled' => $jobsOn, 'gdpr.deletion_job_enabled' => $enabled, 'gdpr.deletion_job_actor_uid' => 7]; // The switches.
        $confirm  = _g2mlTimedJobsTestPage('GlobalAdmin', 'GET', ['confirm' => 'deletion_live'], [], $settings, ['user' => $user]); // Ask.
        $done     = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], ['action' => 'change', 'change' => 'deletion_live', 'understood' => '1'], $settings, ['csrfName' => 'timed_jobs_change_deletion_live', 'user' => $user]); // Confirm.
        assert_true($confirm !== null && $done !== null, 'The page must run'); // Both answer.

        $bothOn = ($jobsOn && $enabled); // Only then does erasure start at once.
        assert_same($bothOn, str_contains($confirm['html'], 'From the next run, every erasure request'), $label); // Old wording.
        assert_same(!$bothOn, str_contains($confirm['html'], 'Nothing is erased yet'), $label); // New wording.
        assert_same($bothOn, str_contains($done['html'], 'From the next run, account erasure really erases accounts.'), $label); // Old success.
        assert_same(!$bothOn, str_contains($done['html'], 'Report-only is switched off. Nothing is erased yet'), $label); // New success.
        assert_same(!$bothOn, str_contains($confirm['html'], 'once timed jobs and account erasure are both on'), $label); // Tick box wording.
    }
});

// ============================================================================
// 🗄️ The seed, the menu, the activity log, the table
// ============================================================================

// Check that the seed file holds every translation key the page uses, with the same English.
test('timed jobs: seed 092 holds every key the page uses, with the same English (#178)', function (): void
{
    $root = dirname(__DIR__, 2) . '/web/';
    $seed = (string) file_get_contents($root . '_sql/seeds/092_timed_jobs_screen.sql');

    // The seed must add translations without overwriting any existing one wrongly.
    assert_contains('INSERT IGNORE INTO `tblTranslations`', $seed);
    assert_contains('ON DUPLICATE KEY UPDATE', $seed);

    // Read each key and its English text from the seed.
    preg_match_all("/\\('en-GB', '([^']+)', '((?:[^']|'')*)'/", $seed, $matches, PREG_SET_ORDER);

    // Start with no rows.
    $rows = [];

    // Remember each key and its text, turning doubled quotes back into single ones.
    foreach ($matches as $match)
    {
        $rows[$match[1]] = str_replace("''", "'", $match[2]);
    }

    // #346 added its rows in seed 098; no key may be in both.
    preg_match_all('/\(\'en-GB\', \'(timed_jobs\.[a-z0-9_]+)\', \'((?:[^\']|\'\')*)\',/', (string) file_get_contents($root . '_sql/seeds/098_old_record_periods.sql'), $later, PREG_SET_ORDER);

    // Take each row in turn.
    foreach ($later as $match)
    {
        // Only one seed holds it.
        assert_false(isset($rows[$match[1]]), 'In both seeds: ' . $match[1]);
        // Keep it.
        $rows[$match[1]] = str_replace("''", "'", $match[2]);
    }

    // #346 replaced these two rows of seed 092; they are left there, unused.
    unset($rows['timed_jobs.confirm_retention_on_check'], $rows['timed_jobs.error_cleanup_not_confirmed']);

    // Two sentences that no longer say "UTC" are replaced by rows in seed 100 (#353).
    $later = (string) file_get_contents($root . '_sql/seeds/100_user_time_zone_translations.sql');
    preg_match_all("/\\('en-GB', '(timed_jobs\\.[a-z0-9_]+)', '((?:[^']|'')*)'/", $later, $laterMatches, PREG_SET_ORDER);
    assert_same(2, count($laterMatches), 'Seed 100 replaces two timed jobs sentences');
    unset($rows['timed_jobs.runs_caption'], $rows['timed_jobs.token_screen_dated']);

    // Remember the later keys in the same way.
    foreach ($laterMatches as $match)
    {
        $rows[$match[1]] = str_replace("''", "'", $match[2]);
    }

    // #342 added its rows in seed 102; no key may be in two seeds.
    preg_match_all('/\(\'en-GB\', \'(timed_jobs\.[a-z0-9_]+)\', \'((?:[^\']|\'\')*)\',/', (string) file_get_contents($root . '_sql/seeds/102_timed_jobs_problem_notice.sql'), $newest, PREG_SET_ORDER);

    // Take each row in turn.
    foreach ($newest as $match)
    {
        // Only one seed holds it.
        assert_false(isset($rows[$match[1]]), 'In two seeds: ' . $match[1]);
        // Keep it.
        $rows[$match[1]] = str_replace("''", "'", $match[2]);
    }

    // #352 added its rows in seed 099; no key may be in two seeds.
    preg_match_all('/\(\'en-GB\', \'(timed_jobs\.[a-z0-9_]+)\', \'((?:[^\']|\'\')*)\',/', (string) file_get_contents($root . '_sql/seeds/099_contact_messages.sql'), $contact, PREG_SET_ORDER);

    // Take each row in turn.
    foreach ($contact as $match)
    {
        // Only one seed holds it.
        assert_false(isset($rows[$match[1]]), 'In two seeds: ' . $match[1]);
        // Keep it.
        $rows[$match[1]] = str_replace("''", "'", $match[2]);
    }

    // #371 added its row in seed 119; no key may be in two seeds.
    preg_match_all('/\(\'en-GB\', \'(timed_jobs\.[a-z0-9_]+)\', \'((?:[^\']|\'\')*)\',/', (string) file_get_contents($root . '_sql/seeds/119_data_download_copy_words.sql'), $stray, PREG_SET_ORDER);

    // Take each row in turn.
    foreach ($stray as $match)
    {
        // Only one seed holds it.
        assert_false(isset($rows[$match[1]]), 'In two seeds: ' . $match[1]);
        // Keep it.
        $rows[$match[1]] = str_replace("''", "'", $match[2]);
    }

    // The page and, for the problem e-mail, the library (#342).
    $page = (string) file_get_contents($root . 'Go2My.Link/_admin/public_html/pages/staff/timed-jobs/index.php')
        . (string) file_get_contents($root . '_functions/timed_jobs.php');
    preg_match_all('/g2ml_timedJobsText\(\s*\'(timed_jobs\.[a-z0-9_]+)\',\s*\'((?:[^\'\\\\]|\\\\.)*)\'/', $page, $used, PREG_SET_ORDER);
    assert_true(count($used) > 100, 'The page wording was not read');

    // The text each used key is expected to have.
    $expected = [];

    // Remember each key the page uses.
    foreach ($used as $use)
    {
        $expected[$use[1]] = str_replace("\\'", "'", $use[2]);
    }

    // Add the keys and texts of the periods.
    foreach (G2ML_TIMED_JOBS_PERIODS as $period)
    {
        $expected[$period['labelKey']] = $period['label'];
        $expected[$period['helpKey']]  = $period['help'];
    }

    // The menu must use its key and show the same English.
    $nav = (string) file_get_contents($root . '_includes/nav.php');
    assert_contains("__('nav.staff_timed_jobs')", $nav);
    $expected['nav.staff_timed_jobs'] = 'Staff: timed jobs';
    assert_contains("echo 'Staff: timed jobs';", $nav);

    // Every expected key must be in the seed with the same text.
    foreach ($expected as $key => $english)
    {
        $seedEnglish = null; // Assume the seed has no text for this key.

        if (isset($rows[$key])) // The seed holds this key.
        {
            $seedEnglish = $rows[$key]; // Use its text.
        }

        // The text in the seed must equal the expected English.
        assert_same($english, $seedEnglish, 'Seed 092 differs for ' . $key);
    }

    // The seed and the page must use exactly the same keys.
    $expectedKeys = array_keys($expected);
    $actualKeys   = array_keys($rows);
    sort($expectedKeys);
    sort($actualKeys);
    assert_same($expectedKeys, $actualKeys, 'Seed 092 must hold exactly the keys used');

    // The seed switches nothing on.
    foreach (['cron.enabled', 'gdpr.deletion_job_enabled', 'gdpr.deletion_job_dry_run', 'retention.enforcement_enabled'] as $switch)
    {
        assert_false(str_contains($seed, "('" . $switch . "'"), 'Seed 092 must not touch ' . $switch);
    }
});

// Check that the menu entry is only for a GlobalAdmin.
test('timed jobs: the menu entry is only for a GlobalAdmin (#178)', function (): void
{
    $nav = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_includes/nav.php');

    // The menu entry must sit inside the GlobalAdmin check.
    assert_true(
        preg_match('/hasMinimumRole\([^{]*\'GlobalAdmin\'\)\)\s*\{\s*\?>\s*<li><a class="dropdown-item" href="<\?php echo g2ml_currentSiteURL\(\'admin\', \'\/staff\/timed-jobs\'\); \?>">/', $nav) === 1,
        'The timed jobs menu entry must sit inside the GlobalAdmin check'
    );
});

// Check that every change on the screen is kept in the activity log whatever the settings.
test('timed jobs: every change on the screen is kept in the activity log whatever the settings (#178)', function (): void
{
    $logger = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/activity_logger.php');
    $library = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/timed_jobs.php');

    // Find every action name the library logs; there must be six.
    preg_match_all("/g2ml_timedJobsLog\\('([a-z_]+)'/", $library, $actions);
    assert_same(6, count(array_unique($actions[1])));

    // Each action must be on the logger's always-kept list.
    foreach (array_unique($actions[1]) as $action)
    {
        assert_contains("'" . $action . "'", $logger, $action . ' must be on the always-kept list');
    }
});

// Check that the schema file and the migration create the same table.
test('timed jobs: the schema file and migration 051 create the same table (#178)', function (): void
{
    $root      = dirname(__DIR__, 2) . '/web/_sql/';
    $schema    = (string) file_get_contents($root . 'schema/045_scheduled_job_runs.sql');
    $migration = (string) file_get_contents($root . 'migrations/051_scheduled_job_runs.sql');

    // Cut each file down to its table definition.
    $schemaTable    = substr($schema, (int) strpos($schema, 'CREATE TABLE IF NOT EXISTS `'));
    $migrationTable = substr($migration, (int) strpos($migration, 'CREATE TABLE IF NOT EXISTS `'));

    // The two definitions must match and use the standard collation.
    assert_contains('CREATE TABLE IF NOT EXISTS `tblScheduledJobRuns`', $schemaTable);
    assert_same($schemaTable, $migrationTable);
    assert_contains('COLLATE=utf8mb4_unicode_ci', $schemaTable);
});

// ============================================================================
// 🤖 The GitHub scheduled task
// ============================================================================

// Check the workflow: scheduled, acts only when chosen, from the main branch, with no permissions.
test('timed jobs workflow: scheduled, acts only when chosen, from main, with no actions and no permissions (#178)', function (): void
{
    $path = dirname(__DIR__, 2) . '/.github/workflows/timed-jobs.yml';
    assert_true(is_file($path), 'The workflow must exist');

    // Start with no lines.
    $lines = [];

    // Full-line comments are dropped, so a comment cannot satisfy a rule.
    foreach (explode("\n", (string) file_get_contents($path)) as $line)
    {
        if (preg_match('/^\s*#/', $line) !== 1)
        {
            $lines[] = $line;
        }
    }

    // Join the lines into one text.
    $yaml = implode("\n", $lines);

    // The workflow must hold the schedule, the manual trigger and the empty permissions, and only run for GitHub on main.
    assert_contains("  schedule:\n    - cron: '17 * * * *'", $yaml);
    assert_contains('  workflow_dispatch:', $yaml);
    assert_contains("permissions: {}", $yaml);
    assert_contains("if: \${{ vars.G2ML_TIMED_JOBS_METHOD == 'github' && github.ref == 'refs/heads/main' }}", $yaml);
    assert_contains('    environment: timed-jobs', $yaml);
    assert_contains('    runs-on: ubuntu-latest', $yaml);
    assert_contains('G2ML_CRON_TOKEN: ${{ secrets.G2ML_CRON_TOKEN }}', $yaml);
    assert_contains('--header @-', $yaml);
    assert_contains('via=github', $yaml);
    assert_same(1, substr_count($yaml, 'secrets.'), 'The token is the only secret, and it is used once');
    assert_true(preg_match('/^\s*-?\s*uses:/m', $yaml) !== 1, 'No action is used, so none can be unpinned');
    assert_true(preg_match('/set\s+-[a-z]*x/', $yaml) !== 1, 'Commands are never traced');
    assert_true(preg_match('/(echo|printf)[^\n]*\$\{?G2ML_CRON_TOKEN/', $yaml) === 1, 'The token is only given to curl through printf');
    assert_true(preg_match('/echo[^\n]*\$\{?G2ML_CRON_TOKEN\}?"?\s*$/m', $yaml) !== 1, 'The token is never echoed');
    assert_false(str_contains($yaml, 'cat "${answer_file}"'), 'The full answer is not printed');
});

test('timed jobs page: switching the clean-up on warns, and needs the tick when it would remove anything (#253)', function (): void
{
    // The form being sent, without the tick.
    $post = ['action' => 'change', 'change' => 'retention_on'];
    // Its own form token.
    $options = ['csrfName' => 'timed_jobs_change_retention_on'];

    // The default periods remove nothing: a warning about moved data, no tick.
    $plain = _g2mlTimedJobsTestPage('GlobalAdmin', 'GET', ['confirm' => 'retention_on']);
    // The page ran.
    assert_true($plain !== null, 'The page must run');
    // The D-064 warning.
    assert_contains('On a new installation, switch this on only after the data moved from the old system has been checked', $plain['html']);
    // What happens to activity records.
    assert_contains('nothing is removed from activity records because of their age', $plain['html']);
    // No tick box.
    assert_false(str_contains($plain['html'], 'id="timed-jobs-cleanup-understood"'));

    // With nothing to remove, it switches on without a tick.
    $saved = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], $post, [], $options);
    // The page ran.
    assert_true($saved !== null, 'The page must run');
    // Switched on.
    assert_same(['retention.enforcement_enabled'], _g2mlTimedJobsTestWrittenSettings($saved));

    // Either period above 0 needs the tick.
    foreach (['retention.activity_log_anonymise_days', 'retention.activity_log_purge_days'] as $period)
    {
        // Only this period is set.
        $settings = [$period => 30];

        // The confirmation.
        $confirm = _g2mlTimedJobsTestPage('GlobalAdmin', 'GET', ['confirm' => 'retention_on'], [], $settings);
        // The page ran.
        assert_true($confirm !== null, 'The page must run');
        // The warning.
        assert_contains('this cannot be undone', $confirm['html'], $period);
        // The tick box.
        assert_contains('id="timed-jobs-cleanup-understood"', $confirm['html'], $period);

        // Sent without the tick: refused on the server.
        $unticked = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], $post, $settings, $options);
        // The page ran.
        assert_true($unticked !== null, 'The page must run');
        // Nothing saved.
        assert_same([], _g2mlTimedJobsTestWrittenSettings($unticked), $period);
        // Says why.
        assert_contains('Nothing changed. Tick the box', $unticked['html'], $period);

        // Sent with the tick.
        $ticked = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], $post + ['understood' => '1'], $settings, $options);
        // The page ran.
        assert_true($ticked !== null, 'The page must run');
        // Switched on.
        assert_same(['retention.enforcement_enabled'], _g2mlTimedJobsTestWrittenSettings($ticked), $period);
    }

    // Switching it off never needs the tick.
    $off = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], ['action' => 'change', 'change' => 'retention_off'], ['retention.enforcement_enabled' => true, 'retention.activity_log_anonymise_days' => 30], ['csrfName' => 'timed_jobs_change_retention_off']);
    // The page ran.
    assert_true($off !== null, 'The page must run');
    // Switched off.
    assert_same(['retention.enforcement_enabled'], _g2mlTimedJobsTestWrittenSettings($off));
});

test('timed jobs (#346): switching the clean-up on needs the tick when any deletion period is above 0', function (): void
{
    // The form being sent, without the tick.
    $post = ['action' => 'change', 'change' => 'retention_on'];
    // Its own form token.
    $options = ['csrfName' => 'timed_jobs_change_retention_on'];

    // Each period on its own.
    foreach (['retention.error_log_days', 'retention.dead_invitation_days', 'retention.consent_record_years', 'retention.contact_message_months'] as $period)
    {
        // Only this period is set.
        $settings = [$period => 6];

        // The confirmation.
        $confirm = _g2mlTimedJobsTestPage('GlobalAdmin', 'GET', ['confirm' => 'retention_on'], [], $settings);
        // The page ran.
        assert_true($confirm !== null, 'The page must run');
        // The tick box, with wording about deleted records and moved data.
        assert_contains('id="timed-jobs-cleanup-understood"', $confirm['html'], $period);
        // The words.
        assert_contains('removes information or deletes old records for good, and that any data moved from the old system has been checked', $confirm['html'], $period);
        // The red button.
        assert_contains('class="btn btn-danger">Yes, switch the clean-up on', $confirm['html'], $period);
        // Activity records themselves are not changed.
        assert_contains('nothing is removed from activity records because of their age', $confirm['html'], $period);

        // Sent without the tick: refused on the server.
        $unticked = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], $post, $settings, $options);
        // The page ran.
        assert_true($unticked !== null, 'The page must run');
        // Nothing saved.
        assert_same([], _g2mlTimedJobsTestWrittenSettings($unticked), $period);
        // Says why.
        assert_contains('old records deleted for good', $unticked['html'], $period);

        // Sent with the tick.
        $ticked = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], $post + ['understood' => '1'], $settings, $options);
        // The page ran.
        assert_true($ticked !== null, 'The page must run');
        // Switched on.
        assert_same(['retention.enforcement_enabled'], _g2mlTimedJobsTestWrittenSettings($ticked), $period);
    }
});

test('timed jobs (#346): only a shorter period, or a number in place of never, deletes sooner', function (): void
{
    // Old, new, whether it is sooner.
    foreach ([[90, 30, true], [0, 90, true], [30, 90, false], [30, 30, false], [30, 0, false], [0, 0, false]] as $case)
    {
        // The answer.
        assert_same($case[2], g2ml_timedJobsPeriodShortens($case[0], $case[1]));
    }
});

test('timed jobs page (#346): shortening a deletion period while the clean-up is on needs a confirmation and tick', function (): void
{
    // Its own form token.
    $options = ['csrfName' => 'timed_jobs_periods'];

    // Each period, shortened from 60 and turned from never into a number.
    foreach (['retention.error_log_days', 'retention.dead_invitation_days', 'retention.consent_record_years', 'retention.contact_message_months'] as $period)
    {
        // The period now.
        foreach ([60, 0] as $old)
        {
            // The clean-up is on.
            $settings = ['retention.enforcement_enabled' => true, $period => $old];
            // A shorter period is sent.
            $post = ['action' => 'periods', 'period' => [$period => '5']];

            // Without the tick.
            $unticked = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], $post, $settings, $options);
            // The page ran.
            assert_true($unticked !== null, 'The page must run');
            // Nothing saved.
            assert_same([], _g2mlTimedJobsTestWrittenSettings($unticked), $period);
            // The tick box.
            assert_contains('id="timed-jobs-periods-understood"', $unticked['html'], $period);
            // The confirmation sends its own action.
            assert_contains('name="action" value="periods_confirm"', $unticked['html'], $period);
            // The value is sent again.
            assert_contains('type="hidden" name="period[' . $period . ']" value="5"', $unticked['html'], $period);
            // Old and new are shown.
            assert_contains(': now ' . $old . ', new 5.', $unticked['html'], $period);

            // The confirmation form, with the tick: its own action and token.
            $ticked = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], ['action' => 'periods_confirm', 'understood' => '1'] + $post, $settings, ['csrfName' => 'timed_jobs_periods_confirm']);
            // The page ran.
            assert_true($ticked !== null, 'The page must run');
            // Saved.
            assert_same([$period], _g2mlTimedJobsTestWrittenSettings($ticked), $period);

            // With the clean-up off, no tick is needed.
            $off = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], $post, [$period => $old], $options);
            // The page ran.
            assert_true($off !== null, 'The page must run');
            // Saved.
            assert_same([$period], _g2mlTimedJobsTestWrittenSettings($off), $period);
        }

        // Longer, or never, deletes nothing sooner.
        foreach (['90', '0'] as $later)
        {
            // Sent without a tick.
            $page = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], ['action' => 'periods', 'period' => [$period => $later]], ['retention.enforcement_enabled' => true, $period => 60], $options);
            // The page ran.
            assert_true($page !== null, 'The page must run');
            // Saved.
            assert_same([$period], _g2mlTimedJobsTestWrittenSettings($page), $period);
        }
    }
});

// The Privacy Policy's retention texts.
require_once dirname(__DIR__, 2) . '/web/_functions/legal_facts.php';

test('retention wording (#346): the fault and cookie choice rows name everything personal they hold', function (): void
{
    // Every wording of each row.
    foreach (['', '_pending', '_kept'] as $ending)
    {
        // The fault record row.
        $faults = g2ml_privacyRetentionTexts()['legal.privacy_retention_faults_notes' . $ending];
        // The cookie choice row.
        $consent = g2ml_privacyRetentionTexts()['legal.privacy_retention_consent_notes' . $ending];

        // Browser details and the referring page.
        foreach (['your browser details', 'the page that referred you'] as $words)
        {
            // Named.
            assert_contains($words, $faults);
        }

        // The other personal fields of a cookie choice.
        foreach (['a session ID', 'your account number', 'how you made the choice', 'the region detected for you'] as $words)
        {
            // Named.
            assert_contains($words, $consent);
        }
    }
});

// ============================================================================
// 🚨 A run with a problem (#342)
// ============================================================================

test('timed jobs (#342): the problem jobs are named, and the status is one every timer sees and curl does not repeat', function (): void
{
    // One job failed, one is fine.
    $report = ['status' => 'ok', 'partial' => false, 'jobs' => ['deletion' => ['enabled' => true, 'error' => 'actor_not_configured'], 'retention' => ['enabled' => false]]];
    // Only the failed one is named.
    assert_same(['deletion'], g2ml_timedJobsProblemJobs($report));
    // A counted failure is a problem too.
    $report['jobs'] = ['deletion' => ['enabled' => false], 'retention' => ['enabled' => true, 'failed' => 2]];
    assert_same(['retention'], g2ml_timedJobsProblemJobs($report));
    // Nothing wrong names nothing.
    $report['jobs'] = ['retention' => ['enabled' => true]];
    assert_same([], g2ml_timedJobsProblemJobs($report));
    // A failure status, and not one of those curl --retry repeats.
    assert_true(G2ML_TIMED_JOBS_PROBLEM_STATUS >= 400, 'curl -f must fail on it');
    assert_false(in_array(G2ML_TIMED_JOBS_PROBLEM_STATUS, [408, 429, 500, 502, 503, 504, 522, 524], true));
    // The GitHub task knows the same number.
    $workflow = (string) file_get_contents(dirname(__DIR__, 2) . '/.github/workflows/timed-jobs.yml');
    assert_contains('if [ "${http_status}" = "' . G2ML_TIMED_JOBS_PROBLEM_STATUS . '" ]; then', $workflow);
});

test('timed jobs (#342): a clean-up sweep that failed is counted', function (): void
{
    // No failure adds nothing.
    assert_same(['enabled' => true], g2ml_retentionAddFailureCount(['enabled' => true], [['swept' => 1], ['skipped' => 'disabled']]));
    // Each failed sweep counts once.
    $report = g2ml_retentionAddFailureCount(['enabled' => true], [['error' => 'delete_failed'], ['swept' => 0], ['error' => 'query_failed']]);
    assert_same(2, $report['failed']);
});

test('timed jobs (#342): only replacing an existing token, while the account cannot be used, is free of the tick', function (): void
{
    // Both kinds of existing token.
    foreach (['screen', 'legacy'] as $state)
    {
        assert_true(g2ml_timedJobsReplacementOnly('token_create', $state, false), $state);
        assert_false(g2ml_timedJobsReplacementOnly('token_create', $state, true), 'A usable account: erasure runs');
    }

    // A first token, and every other change, keep their checks.
    assert_false(g2ml_timedJobsReplacementOnly('token_create', 'none', false));
    assert_false(g2ml_timedJobsReplacementOnly('jobs_on', 'screen', false));
    assert_false(g2ml_timedJobsReplacementOnly('deletion_live', 'screen', false));
});

test('timed jobs page (#342): a leaked token can be replaced while the recorded account is missing or not active', function (): void
{
    // Everything on and really erasing, with a token in place.
    $settings = ['cron.enabled' => true, 'gdpr.deletion_job_enabled' => true, 'gdpr.deletion_job_dry_run' => false, 'gdpr.deletion_job_actor_uid' => 7, 'cron.dispatch_token_hash' => str_repeat('a', 64)];
    // The form, without the tick.
    $post    = ['action' => 'change', 'change' => 'token_create'];
    $options = ['csrfName' => 'timed_jobs_change_token_create'];

    // Erased (no row) and switched off.
    foreach ([null, ['userUID' => 7, 'email' => 'robot@example.com', 'isActive' => 0]] as $user)
    {
        // The confirmation asks for no tick and says why.
        $confirm = _g2mlTimedJobsTestPage('GlobalAdmin', 'GET', ['confirm' => 'token_create'], [], $settings, ['user' => $user]);
        assert_true($confirm !== null, 'The page must run');
        assert_contains('a new token does not change that', $confirm['html']);
        assert_false(str_contains($confirm['html'], 'id="timed-jobs-understood"'));

        // The replacement is made, and no switch or account is touched.
        $made = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], $post, $settings, $options + ['user' => $user]);
        assert_true($made !== null, 'The page must run');
        assert_same(['cron.dispatch_token', 'cron.dispatch_token_hash', 'cron.dispatch_token_created_at'], _g2mlTimedJobsTestWrittenSettings($made));
    }

    // With no token yet, a first one is still refused.
    unset($settings['cron.dispatch_token_hash']);
    $first = _g2mlTimedJobsTestPage('GlobalAdmin', 'POST', [], $post + ['understood' => '1'], $settings, $options);
    assert_true($first !== null, 'The page must run');
    assert_same([], _g2mlTimedJobsTestWrittenSettings($first));
    assert_contains('First set an active account', $first['html']);
});

// Check that the page warns when the recorded account is missing, not active or waiting to be erased.
test('timed jobs page (#342): warns when the recorded account is missing, not active or waiting to be erased', function (): void
{
    $settings = ['gdpr.deletion_job_enabled' => true, 'gdpr.deletion_job_dry_run' => false, 'gdpr.deletion_job_actor_uid' => 7];
    $active   = ['userUID' => 7, 'email' => 'robot@example.com', 'isActive' => 1];

    // A usable account with nothing waiting: no warning.
    $fine = _g2mlTimedJobsTestPage('GlobalAdmin', 'GET', [], [], $settings, ['user' => $active]);
    assert_true($fine !== null, 'The page must run');
    assert_false(str_contains($fine['html'], 'has itself asked to be erased'));
    assert_false(str_contains($fine['html'], 'is not active, so no account can really be erased'));
    assert_false(str_contains($fine['html'], 'no existing account is recorded'));

    // Waiting to be erased.
    $pending = _g2mlTimedJobsTestPage('GlobalAdmin', 'GET', [], [], $settings, ['user' => $active, 'pending' => ['requestUID' => 3]]);
    assert_true($pending !== null, 'The page must run');
    assert_contains('has itself asked to be erased', $pending['html']);

    // Switched off.
    $inactive = _g2mlTimedJobsTestPage('GlobalAdmin', 'GET', [], [], $settings, ['user' => ['isActive' => 0] + $active]);
    assert_true($inactive !== null, 'The page must run');
    assert_contains('is not active, so no account can really be erased', $inactive['html']);

    // Gone.
    $missing = _g2mlTimedJobsTestPage('GlobalAdmin', 'GET', [], [], $settings);
    assert_true($missing !== null, 'The page must run');
    assert_contains('no existing account is recorded', $missing['html']);
});
