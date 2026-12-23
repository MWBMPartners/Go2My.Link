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
 * 🧪 Go2My.Link — Lightweight Pure-PHP Test Harness (bootstrap)
 * ============================================================================
 *
 * A dependency-free test micro-framework for Dreamhost shared hosting where
 * Composer / PHPUnit are unavailable. Provides:
 *
 *   - A test registrar:   test('name', function () { ... });
 *   - Assertion helpers:  assert_true, assert_false, assert_same,
 *                         assert_not_same, assert_throws, assert_contains,
 *                         assert_json_same (JSON read back from the
 *                         database, compared as data — #330).
 *   - A results collector accessed via g2ml_test_run_all().
 *
 * Each registered test is a closure. Assertions throw a G2mlAssertionError on
 * failure; the runner catches it, marks the test FAILED, and continues with
 * the next test so one failure never hides the others.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @author     MWBM Partners Ltd (MWservices)
 * @since      Phase v1.0.0 (autopilot STABILIZE)
 * ============================================================================
 */

declare(strict_types=1);

// ============================================================================
// 🕐 Force UTC Timezone
// ============================================================================
// Production sets this in web/_includes/page_init.php (and the installer
// sets it on its own too). Nothing in the test suites loads page_init.php,
// so the test run sets it here instead. Without this line the tests would
// run under whatever zone the CLI's php.ini happens to name, which would
// let a test pass here and fail against the real request path, or the
// other way round (#214).
// 📖 Reference: https://www.php.net/manual/en/function.date-default-timezone-set.php
// ============================================================================

// Set the clock to UTC for the whole test run.
date_default_timezone_set('UTC');

// ============================================================================
// ⚠️ Deprecation notices fail the run
// ============================================================================
// A newer PHP version marks more things as deprecated. Those notices never
// change the exit code on their own, so they are easy to miss. Here every
// deprecation notice is recorded, and g2ml_test_run_all() prints each one and
// counts it as a failure. A notice hidden with the @ operator is left alone.
// A recorded notice is NOT also printed by PHP itself (the handler returns
// true), so each one shows up exactly once, in the report at the end.
// The list is never cleared. A test may only save it and put it back.
// ============================================================================

// Report every error level, so nothing is hidden from the tests.
error_reporting(E_ALL);

// Start the list of recorded deprecation notices empty.
$GLOBALS['g2ml_test_deprecations'] = array();

/**
 * Record one deprecation notice. Installed as the PHP error handler for
 * deprecation notices only.
 *
 * @param  int    $errno    The PHP error level.
 * @param  string $errstr  The notice text.
 * @param  string $errfile The file the notice came from.
 * @param  int    $errline The line the notice came from.
 * @return bool  True when the notice was recorded, false when it was left to PHP.
 */
function g2ml_test_record_deprecation(int $errno, string $errstr, string $errfile = '', int $errline = 0): bool
{
    if ((error_reporting() & $errno) === 0)
    {
        return false;
    }

    // Record the notice's message, file and line for the report at the end.
    $GLOBALS['g2ml_test_deprecations'][] = array(
        'message' => $errstr,
        'file'    => $errfile,
        'line'    => $errline,
    );

    return true;
}

// Hand every deprecation notice, from PHP or from trigger_error(), to the recorder above.
set_error_handler('g2ml_test_record_deprecation', E_DEPRECATED | E_USER_DEPRECATED);

/**
 * Return the deprecation notices recorded so far.
 *
 * @return array<int, array{message: string, file: string, line: int}>
 */
function g2ml_test_get_deprecations(): array
{
    return $GLOBALS['g2ml_test_deprecations'];
}

/**
 * Put back a list of deprecation notices saved earlier with
 * g2ml_test_get_deprecations(). A test that checks the recording itself uses
 * this to leave the list as it found it.
 *
 * @param  array<int, array{message: string, file: string, line: int}> $saved
 * @return void
 */
function g2ml_test_restore_deprecations(array $saved): void
{
    $GLOBALS['g2ml_test_deprecations'] = $saved;
}

// ============================================================================
// 🧾 Assertion failure exception
// ============================================================================

/**
 * Thrown by an assertion helper when a check fails.
 *
 * Carrying its own type lets the runner distinguish a deliberate assertion
 * failure from an unexpected PHP exception bubbling out of a test body.
 */
class G2mlAssertionError extends Exception
{
}

// ============================================================================
// 🗂️ Global test registry
// ============================================================================

/**
 * The ordered list of registered tests. Each entry is an associative array
 * with keys 'name' (string) and 'callback' (callable).
 *
 * @var array<int, array{name: string, callback: callable}> $GLOBALS['g2ml_tests']
 */
if (!isset($GLOBALS['g2ml_tests']))
{
    $GLOBALS['g2ml_tests'] = array();
}

/**
 * Register a single test case.
 *
 * @param  string   $name      Human-readable test description.
 * @param  callable $callback  The test body. Should run assertions; may throw.
 * @return void
 */
function test(string $name, callable $callback): void
{
    $GLOBALS['g2ml_tests'][] = array(
        'name'     => $name,
        'callback' => $callback,
    );
}

// ============================================================================
// ✅ Assertion helpers
// ============================================================================

/**
 * Build a descriptive failure message, optionally prefixed by the caller's
 * own message.
 *
 * @param  string $detail   The auto-generated detail.
 * @param  string $message  Optional caller-supplied context.
 * @return string
 */
function g2ml_test_format_message(string $detail, string $message): string
{
    if ($message === '')
    {
        return $detail;
    }

    return $message . ' — ' . $detail;
}

/**
 * Render any value compactly for inclusion in a failure message.
 *
 * @param  mixed $value
 * @return string
 */
function g2ml_test_export(mixed $value): string
{
    if (is_string($value))
    {
        return "'" . $value . "'";
    }

    // A true or false value is shown as the word true or false.
    if (is_bool($value))
    {
        if ($value === true)
        {
            return 'true';
        }

        // Any other boolean is false.
        return 'false';
    }

    // A null is shown as the word null.
    if ($value === null)
    {
        return 'null';
    }

    // Any other plain value, such as a number, is shown as its text.
    if (is_scalar($value))
    {
        return (string) $value;
    }

    return gettype($value);
}

/**
 * Assert that a condition is strictly boolean true.
 *
 * @param  mixed  $condition
 * @param  string $message
 * @return void
 */
function assert_true(mixed $condition, string $message = ''): void
{
    if ($condition !== true)
    {
        $detail = 'Expected true, got ' . g2ml_test_export($condition);
        throw new G2mlAssertionError(g2ml_test_format_message($detail, $message));
    }
}

/**
 * Assert that a condition is strictly boolean false.
 *
 * @param  mixed  $condition
 * @param  string $message
 * @return void
 */
function assert_false(mixed $condition, string $message = ''): void
{
    if ($condition !== false)
    {
        $detail = 'Expected false, got ' . g2ml_test_export($condition);
        throw new G2mlAssertionError(g2ml_test_format_message($detail, $message));
    }
}

/**
 * Assert that two values are identical (=== comparison).
 *
 * @param  mixed  $expected
 * @param  mixed  $actual
 * @param  string $message
 * @return void
 */
function assert_same(mixed $expected, mixed $actual, string $message = ''): void
{
    if ($expected !== $actual)
    {
        $detail = 'Expected ' . g2ml_test_export($expected)
            . ', got ' . g2ml_test_export($actual);
        throw new G2mlAssertionError(g2ml_test_format_message($detail, $message));
    }
}

/**
 * Assert that two values are NOT identical (!== comparison).
 *
 * @param  mixed  $expected
 * @param  mixed  $actual
 * @param  string $message
 * @return void
 */
function assert_not_same(mixed $expected, mixed $actual, string $message = ''): void
{
    if ($expected === $actual)
    {
        $detail = 'Expected value to differ from ' . g2ml_test_export($expected)
            . ', but they were identical';
        throw new G2mlAssertionError(g2ml_test_format_message($detail, $message));
    }
}

/**
 * Assert that invoking the callback throws (any Throwable, or a specific
 * class when $expectedClass is supplied).
 *
 * @param  callable    $callback       The code expected to throw.
 * @param  string|null $expectedClass  Optional Throwable class name to require.
 * @param  string      $message
 * @return void
 */
function assert_throws(callable $callback, ?string $expectedClass = null, string $message = ''): void
{
    $threw  = false;
    $actual = null;

    // Run the callback and keep whatever it throws, if anything.
    try
    {
        $callback();
    }
    catch (Throwable $caught)
    {
        $threw  = true;
        $actual = $caught;
    }

    // Not throwing at all is a failure.
    if ($threw === false)
    {
        $detail = 'Expected callback to throw, but it returned normally';
        throw new G2mlAssertionError(g2ml_test_format_message($detail, $message));
    }

    // Throwing something of the wrong class is a failure too.
    if ($expectedClass !== null && !($actual instanceof $expectedClass))
    {
        $detail = 'Expected throwable of type ' . $expectedClass
            . ', got ' . get_class($actual);
        throw new G2mlAssertionError(g2ml_test_format_message($detail, $message));
    }
}

/**
 * Assert that a haystack string contains a needle substring.
 *
 * @param  string $needle
 * @param  string $haystack
 * @param  string $message
 * @return void
 */
function assert_contains(string $needle, string $haystack, string $message = ''): void
{
    if (!str_contains($haystack, $needle))
    {
        $detail = 'Expected to find ' . g2ml_test_export($needle)
            . ' within ' . g2ml_test_export($haystack);
        throw new G2mlAssertionError(g2ml_test_format_message($detail, $message));
    }
}

/**
 * Put the keys of every JSON object in a decoded value into alphabetical
 * order, at every depth. A JSON list (an array whose keys are 0, 1, 2 ...)
 * keeps its order, because the order of a list is part of its meaning.
 *
 * @param  mixed $value  A value returned by json_decode(..., true).
 * @return mixed
 */
function g2ml_test_sort_json_keys(mixed $value): mixed
{
    if (!is_array($value))
    {
        return $value;
    }

    // Sort the keys of every nested array first.
    foreach ($value as $key => $item)
    {
        $value[$key] = g2ml_test_sort_json_keys($item);
    }

    // Sort the keys at this level, but leave a plain list in its own order.
    if (!array_is_list($value))
    {
        ksort($value, SORT_STRING);
    }

    return $value;
}

/**
 * Assert that a JSON text read back from the database holds exactly the
 * expected keys and values, with the same types.
 *
 * Why not compare the text itself (#330): the two database engines give a
 * JSON column back differently. MySQL rewrites what it stores into its own
 * form (a space after each ':' and ',', and the keys of each object put in
 * order of length and then alphabet). MariaDB, which the live host runs,
 * stores the text exactly as PHP wrote it. Both hold the same data, so this
 * compares the decoded data instead: every key, every value and every type
 * must match, and nothing extra may be present. Only the order of an
 * object's keys, which JSON itself says carries no meaning, is ignored.
 *
 * @param  array<mixed>  $expected  The data that should be stored.
 * @param  mixed         $actual    The column value as read back (a string).
 * @param  string        $message
 * @return void
 */
function assert_json_same(array $expected, mixed $actual, string $message = ''): void
{
    if (!is_string($actual))
    {
        $detail = 'Expected a JSON text, got ' . g2ml_test_export($actual);
        throw new G2mlAssertionError(g2ml_test_format_message($detail, $message));
    }

    // Decode the text as JSON; text that is not valid JSON fails the check with the parser's message.
    try
    {
        $decoded = json_decode($actual, true, 512, JSON_THROW_ON_ERROR);
    }
    catch (JsonException $invalid)
    {
        $detail = 'Expected valid JSON, got ' . g2ml_test_export($actual) . ' (' . $invalid->getMessage() . ')';
        throw new G2mlAssertionError(g2ml_test_format_message($detail, $message));
    }

    // Sort the keys on both sides, so the order the database returns keys in does not matter.
    $sortedExpected = g2ml_test_sort_json_keys($expected);
    $sortedActual   = g2ml_test_sort_json_keys($decoded);

    // The two sorted structures must be identical.
    if ($sortedExpected !== $sortedActual)
    {
        $detail = 'Expected JSON holding ' . json_encode($sortedExpected)
            . ', got ' . g2ml_test_export($actual);
        throw new G2mlAssertionError(g2ml_test_format_message($detail, $message));
    }
}

// ============================================================================
// 🏃 Runner
// ============================================================================

/**
 * Execute every registered test in order, printing a per-test PASS/FAIL line
 * and a final summary. Every recorded deprecation notice is printed and counts
 * as one extra failure. Returns the number of failures so a caller can set the
 * process exit code.
 *
 * @return int  Count of failed tests (0 means everything passed).
 */
function g2ml_test_run_all(): int
{
    $tests  = $GLOBALS['g2ml_tests'];
    $passed = 0;
    $failed = 0;

    // Run each registered test in turn.
    foreach ($tests as $entry)
    {
        $name     = $entry['name'];
        $callback = $entry['callback'];

        // Count a pass, or a failure with its message; an unexpected error also counts as a failure.
        try
        {
            $callback();
            $passed = $passed + 1;
            echo 'PASS  ' . $name . PHP_EOL;
        }
        catch (G2mlAssertionError $assertionError)
        {
            $failed = $failed + 1;
            echo 'FAIL  ' . $name . PHP_EOL;
            echo '        ' . $assertionError->getMessage() . PHP_EOL;
        }
        catch (Throwable $unexpected)
        {
            $failed = $failed + 1;
            echo 'FAIL  ' . $name . ' (unexpected ' . get_class($unexpected) . ')' . PHP_EOL;
            echo '        ' . $unexpected->getMessage() . PHP_EOL;
        }
    }

    // Collect the deprecation notices recorded during the run.
    $deprecations = g2ml_test_get_deprecations();

    // Print each recorded deprecation notice and count it as one failure.
    foreach ($deprecations as $notice)
    {
        $failed = $failed + 1;
        echo 'DEPRECATED  ' . $notice['message'] . ' in ' . $notice['file'] . ':' . $notice['line'] . PHP_EOL;
    }

    // Print a blank line, a rule and the totals.
    echo PHP_EOL;
    echo str_repeat('-', 60) . PHP_EOL;
    echo $passed . ' passed, ' . $failed . ' failed' . PHP_EOL;

    return $failed;
}

// ============================================================================
// 🔓 No test contacts the leaked password service (#351, D-120)
// ============================================================================
// A stand-in answers for it: a list that holds no real password. A test of the
// check puts its own stand-in here and puts this one back afterwards.
// ============================================================================
$GLOBALS['g2ml_leaked_password_transport'] = static function (string $url): string
{
    return str_repeat('0', 35) . ':0'; // One padding line: nothing is listed.
};
