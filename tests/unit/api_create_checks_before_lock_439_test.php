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
 * 🧪 Unit test — destinations are checked before the key's create lock (#439)
 * ============================================================================
 *
 * Checking where an address points can take seconds (it asks the name
 * servers). Done while the key's lock was held, a 100-link bulk call kept the
 * same key's other creates waiting until they were refused.
 *
 * The real create handlers and createShortURL() run in a PHP process of their
 * own. Stand-ins record, in order, each destination looked up and each time
 * the lock is taken and let go. Every row asks for a custom code with the wrong
 * shape, so createShortURL() stops after the destination check and nothing
 * needs a database.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #439
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

/**
 * Run some code against the real create handlers, with stand-ins.
 *
 * @param  string $body  The code; it fills $out.
 * @return array{out: mixed, said: string}  $out, and anything else printed.
 */
function g2mlChecks439_run(string $body): array // A helper for this test.
{
    $script = <<<'PHP'
<?php
declare(strict_types=1); // Strict types.
ini_set('error_log', '/dev/null'); // The site's log lines are not part of the answer.
$GLOBALS['events'] = []; // What happened, in order.
$GLOBALS['failed'] = 0; // Failed reads.
$GLOBALS['gate']   = 'open'; // What the lock answers.
$GLOBALS['full']   = 0; // Seconds to wait when the hour is full.
$GLOBALS['noDomains'] = false; // True: our own short domains cannot be read.
const G2ML_API_CREATE_LOCK_WAIT_SECONDS = 5; // As the real library has it.
function getSetting($key, $default = null) { return $default; } // Every setting at its default.
function dbFailedReadCount() { return $GLOBALS['failed']; } // The count of failed reads.
function dbSelect($sql, $types = '', $params = []) { if ($GLOBALS['noDomains'] === true) { $GLOBALS['failed']++; return false; } return []; } // Our own short domains: none, or a failed read.
function g2ml_sanitiseURL($url) { return $url; } // Every address is well formed.
function g2ml_destinationProblem($url) { return null; } // And passes the stricter check.
function g2ml_destinationHostIsAllowed($url) { $GLOBALS['events'][] = 'check ' . $url; return !str_contains($url, 'private'); } // The slow lookup: record it.
function g2ml_apiCreateLimitWait($key, $wanted) { return $GLOBALS['full']; } // The count made with no lock.
function g2ml_apiCreateLimitOpen($key, $wanted) { $GLOBALS['events'][] = 'lock'; return ['state' => $GLOBALS['gate'], 'wait' => 0, 'locked' => 0]; } // Record the lock being taken.
function g2ml_apiCreateLimitClose($gate) { $GLOBALS['events'][] = 'unlock'; } // And let go.
function g2ml_testCopyLiveNote($setting) { return ''; } // Not a test copy.
$web = getenv('G2ML_WEB'); // The site's code.
require $web . '_functions/api_response.php'; // The real code.
require $web . 'Go2My.Link/_functions/shorturl_create.php'; // The real code.
require $web . 'Go2My.Link/public_html/api/v1/handlers/urls.php'; // The real code.
require $web . 'Go2My.Link/public_html/api/v1/handlers/urls_bulk.php'; // The real code.
$keyRow = ['userUID' => 1, 'orgHandle' => 'acme', 'apiKeyUID' => 1]; // The key calling.
function row($url) { return ['destination_url' => $url, 'custom_code' => '!!']; } // A row refused after the destination check.
function answer(callable $call) { try { return $call(); } catch (G2mlApiHandlerException $e) { return [$e->getHttpStatusCode(), $e->getErrorCode(), $e->getRetryAfter()]; } } // A reply, or a refusal's details.
$out = null; // What the case reports.

PHP; // End of the stand-ins.
    $script .= $body . "\n" . 'echo json_encode($out);'; // The case, then its answer.
    $file    = tempnam(sys_get_temp_dir(), 'g2ml439'); // The script.
    file_put_contents($file, $script); // Written out.
    $web  = dirname(__DIR__, 2) . '/web/'; // The site's code.
    $said = (string) shell_exec('G2ML_WEB=' . escapeshellarg($web) . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>&1'); // Run it.
    unlink($file); // Tidy up.

    return ['out' => json_decode($said, true), 'said' => $said]; // Only clean output decodes.
}

test('#439: a bulk create looks every destination up before it takes the key\'s lock, once each', function (): void // One case.
{
    $ran = g2mlChecks439_run(<<<'PHP'
$rows = answer(function () use ($keyRow) { return g2ml_apiHandleUrlsBulkCreate($keyRow, ['body' => ['items' => [row(' https://a.example/ '), row('https://private.example/'), ['destination_url' => '']]]]); }); // Three rows, one with no address.
$out  = [$GLOBALS['events'], array_column($rows['results'], 'error_code')]; // Order, then each row.
PHP); // End of the case.

    assert_same([['check https://a.example/', 'check https://private.example/', 'lock', 'unlock'], ['alias_invalid', 'destination_blocked', 'validation_failed']], $ran['out'], $ran['said']); // Checks first; each row keeps its own answer.
});

test('#439: a single create looks its destination up before it takes the key\'s lock', function (): void // One case.
{
    $ran = g2mlChecks439_run(<<<'PHP'
$got = answer(function () use ($keyRow) { return g2ml_apiHandleUrlsCreate($keyRow, ['body' => row('https://a.example/')]); }); // One link.
$out = [$GLOBALS['events'], $got[1]]; // Order, then the refusal.
PHP); // End of the case.

    assert_same([['check https://a.example/', 'lock', 'unlock'], 'alias_invalid'], $ran['out'], $ran['said']); // Checked once, before the lock.
});

test('#439: a busy key lock says to try again in 5 seconds', function (): void // One case.
{
    $ran = g2mlChecks439_run(<<<'PHP'
$GLOBALS['gate'] = 'busy'; // Another call holds the lock.
$out = answer(function () use ($keyRow) { return g2ml_apiHandleUrlsCreate($keyRow, ['body' => row('https://a.example/')]); }); // The refusal.
PHP); // End of the case.

    assert_same([503, 'create_limit_busy', 5], $ran['out'], $ran['said']); // With Retry-After.
});

test('#439: a key with no room is refused before anything is looked up', function (): void // One case.
{
    $ran = g2mlChecks439_run(<<<'PHP'
$GLOBALS['full'] = 90; // No room for 90 seconds.
$got = answer(function () use ($keyRow) { return g2ml_apiHandleUrlsBulkCreate($keyRow, ['body' => ['items' => [row('https://a.example/')]]]); }); // A bulk call.
$out = [$GLOBALS['events'], $got]; // Order, then the refusal.
PHP); // End of the case.

    assert_same([[], [429, 'create_limit_hourly', 90]], $ran['out'], $ran['said']); // No lookups, no lock.
});

test('#439: a failed read during the early check still answers "try again", for both routes', function (): void // One case.
{
    $ran = g2mlChecks439_run(<<<'PHP'
$GLOBALS['noDomains'] = true; // The read fails.
$one  = answer(function () use ($keyRow) { return g2ml_apiHandleUrlsCreate($keyRow, ['body' => row('https://a.example/')]); }); // A single create.
$many = answer(function () use ($keyRow) { return g2ml_apiHandleUrlsBulkCreate($keyRow, ['body' => ['items' => [row('https://a.example/'), row('https://private.example/')]]]); }); // A bulk create.
$out  = [$one[0], $one[1], array_column($many['results'], 'error_code')]; // What each said.
PHP); // End of the case.

    assert_same([503, 'service_unavailable', ['service_unavailable', 'service_unavailable']], $ran['out'], $ran['said']); // As before the check moved.
});

test('#439: createShortURL() accepts an earlier check only for exactly the address it was made for', function (): void // One case.
{
    $ran = g2mlChecks439_run(<<<'PHP'
$good = G2mlCheckedDestination::check('https://a.example/'); // A real check of one address.
$GLOBALS['events'] = []; // Forget that lookup.
$other = createShortURL('https://private.example/', ['checkedDestination' => $good, 'customCode' => '!!']); // Another address: checked again.
$faked = createShortURL('https://private.example/', ['checkedDestination' => ['ok' => true, 'url' => 'https://private.example/'], 'customCode' => '!!']); // Not the real thing: checked again.
$same  = createShortURL('https://a.example/', ['checkedDestination' => $good, 'customCode' => '!!']); // The same address: used.
$out   = [$GLOBALS['events'], $other['errorCode'], $faked['errorCode'], $same['apiCode']]; // Lookups, then answers.
PHP); // End of the case.

    assert_same([['check https://private.example/', 'check https://private.example/'], 'blocked_destination', 'blocked_destination', 'alias_invalid'], $ran['out'], $ran['said']); // Never weaker.
});
