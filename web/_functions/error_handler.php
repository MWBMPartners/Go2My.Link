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
 * ⚠️ Go2My.Link — Error & Exception Handlers
 * ============================================================================
 *
 * Custom error and exception handlers that log to tblErrorLog in the database.
 * Falls back to PHP's error_log() if the database is unavailable.
 *
 * This handler MUST NEVER throw exceptions itself — any failure within the
 * handler silently falls back to error_log().
 *
 * A stack trace written or shown by this file must never contain the values
 * that were passed to a function (passwords, tokens and so on). Traces are
 * rebuilt or cleaned so that only file, line and function names remain (#312).
 *
 * A request that cannot be finished throws away anything half-printed and
 * sends the 500 page (or 503 when the database connection was lost), from
 * error_page.php (#292).
 *
 * Dependencies: db_connect.php (getDB()), db_query.php (dbInsert())
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @version    0.3.0
 * @since      Phase 2
 *
 * 📖 References:
 *     - set_error_handler:     https://www.php.net/manual/en/function.set-error-handler.php
 *     - set_exception_handler: https://www.php.net/manual/en/function.set-exception-handler.php
 *     - error constants:       https://www.php.net/manual/en/errorfunc.constants.php
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
// Compares the real resolved paths, not just the file names. Comparing names
// wrongly fired when a different file with the same name (for example the
// admin cron.php endpoint loading the shared cron.php library) was the script
// being run, which redirected before the endpoint's jobs could run (#198).
// realpath('') returns the current folder, hence the empty check.
if (isset($_SERVER['SCRIPT_FILENAME'])) // The web server told us which script is running.
{
    $g2mlGuardRawScript = $_SERVER['SCRIPT_FILENAME']; // Use the reported path.
}
else // Not reported.
{
    $g2mlGuardRawScript = ''; // Treat it as empty so the guard does nothing.
}
$g2mlGuardScriptPath = (string) $g2mlGuardRawScript; // Always a string for the path comparison below.
unset($g2mlGuardRawScript); // Keep the global scope clean.
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__))
{
    header('Location: https://go2my.link');
    exit;
}
unset($g2mlGuardScriptPath);

// Removes secrets in web addresses from everything logged here (#323)
require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php';

// Makes values fit their database columns, so a row is never refused (#312)
require_once __DIR__ . DIRECTORY_SEPARATOR . 'text_fit.php';

// The 500 and 503 answers, and the buffer around each request (#292)
require_once __DIR__ . DIRECTORY_SEPARATOR . 'error_page.php';

// ============================================================================
// 📝 Error Severity Mapping
// ============================================================================
// Maps PHP error constants to our tblErrorLog severity ENUM values.
//
// 📖 Reference: https://www.php.net/manual/en/errorfunc.constants.php
// ============================================================================

/**
 * Map a PHP error code to a severity level string.
 *
 * @param  int    $errno  The PHP error code constant
 * @return string         One of: notice, warning, error, critical
 */
function _g2ml_mapErrorSeverity(int $errno): string
{
    if ($errno === E_NOTICE || $errno === E_USER_NOTICE || $errno === E_DEPRECATED || $errno === E_USER_DEPRECATED) // Harmless notes.
    {
        return 'notice'; // Lowest level.
    }
    elseif ($errno === E_WARNING || $errno === E_USER_WARNING || $errno === E_CORE_WARNING || $errno === E_COMPILE_WARNING) // Something looks wrong.
    {
        return 'warning'; // Middle level.
    }
    elseif ($errno === E_ERROR || $errno === E_USER_ERROR || $errno === E_PARSE || $errno === E_RECOVERABLE_ERROR) // Real failures.
    {
        return 'error'; // Error level.
    }
    elseif ($errno === E_CORE_ERROR || $errno === E_COMPILE_ERROR) // PHP itself failed.
    {
        return 'critical'; // Highest level.
    }
    else // A code we do not know.
    {
        return 'error'; // Treat it as an error.
    }
}

/**
 * Map a PHP error code to a human-readable type name.
 *
 * @param  int    $errno  The PHP error code constant
 * @return string         Human-readable error type
 */
function _g2ml_mapErrorType(int $errno): string
{
    if ($errno === E_ERROR) // The code for E_ERROR.
    {
        return 'E_ERROR'; // Its name.
    }
    elseif ($errno === E_WARNING) // The code for E_WARNING.
    {
        return 'E_WARNING'; // Its name.
    }
    elseif ($errno === E_PARSE) // The code for E_PARSE.
    {
        return 'E_PARSE'; // Its name.
    }
    elseif ($errno === E_NOTICE) // The code for E_NOTICE.
    {
        return 'E_NOTICE'; // Its name.
    }
    elseif ($errno === E_CORE_ERROR) // The code for E_CORE_ERROR.
    {
        return 'E_CORE_ERROR'; // Its name.
    }
    elseif ($errno === E_CORE_WARNING) // The code for E_CORE_WARNING.
    {
        return 'E_CORE_WARNING'; // Its name.
    }
    elseif ($errno === E_COMPILE_ERROR) // The code for E_COMPILE_ERROR.
    {
        return 'E_COMPILE_ERROR'; // Its name.
    }
    elseif ($errno === E_COMPILE_WARNING) // The code for E_COMPILE_WARNING.
    {
        return 'E_COMPILE_WARNING'; // Its name.
    }
    elseif ($errno === E_USER_ERROR) // The code for E_USER_ERROR.
    {
        return 'E_USER_ERROR'; // Its name.
    }
    elseif ($errno === E_USER_WARNING) // The code for E_USER_WARNING.
    {
        return 'E_USER_WARNING'; // Its name.
    }
    elseif ($errno === E_USER_NOTICE) // The code for E_USER_NOTICE.
    {
        return 'E_USER_NOTICE'; // Its name.
    }
    elseif ($errno === E_RECOVERABLE_ERROR) // The code for E_RECOVERABLE_ERROR.
    {
        return 'E_RECOVERABLE_ERROR'; // Its name.
    }
    elseif ($errno === E_DEPRECATED) // The code for E_DEPRECATED.
    {
        return 'E_DEPRECATED'; // Its name.
    }
    elseif ($errno === E_USER_DEPRECATED) // The code for E_USER_DEPRECATED.
    {
        return 'E_USER_DEPRECATED'; // Its name.
    }
    else // A code we do not know.
    {
        return 'UNKNOWN (' . $errno . ')'; // Show the number so it can be looked up.
    }
}

// ============================================================================
// 🙈 Remove Function Argument Values From Stack Traces (#312)
// ============================================================================
// PHP writes the values passed to each function into a stack trace, for example
// "#0 /srv/page.php(3): login('hunter2')". That text turns up in the message of
// an uncaught exception, and in any message built from an exception object. A
// password or token must never be stored or logged that way.
//
// page_init.php also tells PHP to leave the values out in the first place, but
// a host may not allow that, so this cleaning step does not rely on it.
// ============================================================================

/**
 * Remove the argument list from every stack trace line in a piece of text.
 *
 * A stack trace line looks like "#2 /path/file.php(12): Class->method(...)" or
 * "#3 [internal function]: name(...)". Everything from the opening bracket of
 * the argument list to the end of the line is replaced with "()". PHP writes a
 * new line inside a value as the two characters \n, so a value cannot carry on
 * onto the next line. All other text is returned unchanged.
 *
 * If a line cannot be checked, it is removed rather than risk keeping a value.
 *
 * @param  string $text  A message, detail or backtrace
 * @return string        The same text with no argument values in trace lines
 */
function g2ml_stripTraceArguments(string $text): string
{
    if (strpos($text, '#') === false)
    {
        return $text;
    }

    // Split the text into lines so each can be checked on its own.
    $lines = explode("\n", $text);

    // Look at each line for the start of a stack trace entry.
    foreach ($lines as $index => $line)
    {
        $found  = [];
        $result = preg_match(
            '/#\d+ (?:\[internal function\]|[^\r]*?\(\d+\)): /',
            $line,
            $found,
            PREG_OFFSET_CAPTURE
        );

        // If the pattern check itself failed, drop the line rather than risk keeping a secret value.
        if ($result === false)
        {
            $lines[$index] = '[line removed: it could not be checked for argument values]';
            continue;
        }

        // A trace line was found: keep the part before the call and cut the arguments from the call.
        if ($result === 1)
        {
            $callStart = $found[0][1] + strlen($found[0][0]);

            // Rebuild the line as the untouched start plus the call with its arguments removed.
            $lines[$index] = substr($line, 0, $callStart)
                . _g2ml_traceCallWithoutArguments((string) substr($line, $callStart));
        }
    }

    // Join the cleaned lines back into one text.
    return implode("\n", $lines);
}

/**
 * Turn the call part of a trace line, such as "Class->method('value')", into
 * "Class->method()".
 *
 * The argument list starts at the first "(" that is not inside curly brackets.
 * The curly brackets matter because PHP 8.4 and later name a closure like
 * "{closure:Class::method():12}", which has round brackets of its own.
 *
 * @param  string $call  The text after "file(line): "
 * @return string        The function name followed by "()", or a fixed note
 *                       when no argument list can be found
 */
function _g2ml_traceCallWithoutArguments(string $call): string
{
    $depth  = 0;
    $length = strlen($call);

    // Walk through the call text one character at a time.
    for ($position = 0; $position < $length; $position++)
    {
        $character = $call[$position];

        // Curly brackets mark a closure name, whose own round brackets are not the argument list.
        if ($character === '{')
        {
            $depth++;
        }
        elseif ($character === '}')
        {
            $depth--;
        }
        elseif ($character === '(' && $depth <= 0)
        {
            return substr($call, 0, $position) . '()';
        }
    }

    // Not a shape PHP produces. Keep none of it.
    return '[call removed]';
}

// ============================================================================
// 📥 Log Error to Database
// ============================================================================

/**
 * Insert an error record into tblErrorLog.
 *
 * If the database INSERT fails, falls back to PHP's error_log().
 * This function MUST NOT throw exceptions.
 *
 * Function argument values are removed from the title, detail and backtrace
 * before anything is written. Values too long for their column are cut to fit.
 * When the title or detail had to be cut, the full text is also written to
 * PHP's error log so nothing is lost.
 *
 * @param  string      $severity   One of: notice, warning, error, critical, exception
 * @param  int|null    $code       PHP error code or custom error code
 * @param  string      $title      Error message or exception class name
 * @param  string|null $detail     Detailed error message
 * @param  string|null $file       File where the error occurred
 * @param  int|null    $line       Line number
 * @param  string|null $backtrace  Stack trace string
 * @return void
 *
 * 📖 Reference: tblErrorLog schema in web/_sql/schema/030_analytics.sql
 */
function g2ml_logError(
    string  $severity,
    ?int    $code,
    string  $title,
    ?string $detail    = null,
    ?string $file      = null,
    ?int    $line      = null,
    ?string $backtrace = null
): void
{
    // Remove function argument values and secrets in web addresses first, so
    // that neither the database nor the log file can receive them
    $title = g2ml_redactLogText(g2ml_stripTraceArguments($title));

    // The detail text gets the same cleaning as the title.
    if ($detail !== null)
    {
        $detail = g2ml_redactLogText(g2ml_stripTraceArguments($detail));
    }

    // The backtrace text gets the same cleaning as the title.
    if ($backtrace !== null)
    {
        $backtrace = g2ml_redactLogText(g2ml_stripTraceArguments($backtrace));

        // Truncate backtrace to prevent excessively large inserts
        if (strlen($backtrace) > 10000)
        {
            $backtrace = g2ml_fitBytes($backtrace, 10000) . "\n... [truncated]";
        }
        else
        {
            $backtrace = g2ml_fitBytes($backtrace, 10000);
        }
    }

    // Build request context
    if (isset($_SERVER['REQUEST_URI'])) // The server reported the address asked for.
    {
        $rawRequestURI = $_SERVER['REQUEST_URI']; // Use it.
    }
    else // No address reported.
    {
        $rawRequestURI = null; // Nothing to redact.
    }

    $requestURL = g2ml_redactLogURL($rawRequestURI); // Remove tokens from the address before it is stored.

    if (isset($_SERVER['REQUEST_METHOD'])) // The server reported the HTTP method.
    {
        $requestMethod = $_SERVER['REQUEST_METHOD']; // Use it.
    }
    else // No method reported.
    {
        $requestMethod = null; // Leave it empty.
    }

    // Sanitise request headers (only include relevant, non-sensitive headers)
    $safeHeaders = [];
    $allowedHeaderKeys = [
        'HTTP_HOST', 'HTTP_USER_AGENT', 'HTTP_REFERER', 'HTTP_ACCEPT',
        'HTTP_ACCEPT_LANGUAGE', 'CONTENT_TYPE', 'CONTENT_LENGTH',
    ];

    // Copy only the headers on the allow-list into the safe list.
    foreach ($allowedHeaderKeys as $key)
    {
        if (isset($_SERVER[$key]))
        {
            $safeHeaders[$key] = $_SERVER[$key];
        }
    }

    // The referring page's address can carry a token too (#323)
    if (isset($safeHeaders['HTTP_REFERER']))
    {
        $safeHeaders['HTTP_REFERER'] = g2ml_redactLogURL((string) $safeHeaders['HTTP_REFERER']);
    }

    // Cut each header on its own, so that one or two very long headers cannot
    // push the whole list over the size limit and lose all of them (#331). At
    // 1,000 bytes each, all seven fit even when every byte has to be written
    // as six characters in JSON. This also replaces bytes that are not valid
    // UTF-8.
    foreach ($safeHeaders as $key => $value)
    {
        $safeHeaders[$key] = g2ml_fitBytes(g2ml_maskLogEmails((string) $value), 1000); // No full e-mail address (#347).
    }

    // Store the safe headers as JSON, or nothing when there are none.
    if (!empty($safeHeaders)) {
        $requestHeaders = g2ml_encodeJSONColumn($safeHeaders, 'request headers', 'error log');
    } else {
        $requestHeaders = null;
    }

    if (isset($_SERVER['REMOTE_ADDR'])) // The server reported the visitor's address.
    {
        $rawRemoteAddress = $_SERVER['REMOTE_ADDR']; // Use it.
    }
    else // No address reported.
    {
        $rawRemoteAddress = null; // On purpose: this replaces the helper's own '0.0.0.0' default, so if g2ml_getClientIP() is not loaded yet, null is stored as the address.
    }

    $ipAddress = g2ml_fitCharacters(g2ml_clientIpOrDefault($rawRemoteAddress), 45); // Uses the proxy-aware client address when that helper is loaded, else the value given; then cut to the column width.

    if (isset($_SESSION['user_uid'])) // Someone is signed in.
    {
        $userUID = $_SESSION['user_uid']; // Record who.
    }
    else // Nobody signed in.
    {
        $userUID = null; // No user to record.
    }

    // The full text for PHP's error log, built before anything is cut
    // 📖 Reference: https://www.php.net/manual/en/function.error-log.php
    if (isset($code)) // The caller gave an error code.
    {
        $fallbackCode = $code; // Show it.
    }
    else // No code given.
    {
        $fallbackCode = 0; // Show zero.
    }

    // Build the plain-text message used for PHP's error log.
    $fallbackMessage = '[Go2My.Link] ' . strtoupper($severity)
        . ' [' . $fallbackCode . ']: ' . $title;

    // Add the file name, and the line number if known.
    if ($file !== null)
    {
        $fallbackMessage .= ' in ' . $file;

        // Add the line number after the file name.
        if ($line !== null)
        {
            $fallbackMessage .= ':' . $line;
        }
    }

    // Add the detail text if there is any.
    if ($detail !== null)
    {
        $fallbackMessage .= ' | Detail: ' . $detail;
    }

    // Cut each value to fit its column (sizes: web/_sql/schema/030_analytics.sql)
    $columnTitle   = (string) g2ml_fitCharacters($title, 500);
    $columnDetail  = g2ml_fitBytes($detail, 65535);
    $columnFile    = g2ml_fitCharacters($file, 500);
    $requestURL    = g2ml_fitCharacters($requestURL, 500);
    $requestMethod = g2ml_fitCharacters($requestMethod, 10);

    // True when the stored title or detail is shorter than the real one
    $textWasCut = false;

    // Note whether fitting the title into its column cut some of it off.
    if ($columnTitle !== g2ml_fitCharacters($title, strlen($title)))
    {
        $textWasCut = true;
    }

    // Note whether fitting the detail into its column cut some of it off.
    if ($detail !== null && $columnDetail !== g2ml_fitBytes($detail, strlen($detail) * 4))
    {
        $textWasCut = true;
    }

    // An error code outside the INT column's range cannot be stored
    if ($code !== null && ($code > 2147483647 || $code < -2147483647 - 1))
    {
        $code = null;
    }

    // Attempt database insert
    try
    {
        $db = getDB();

        // Only try the database if a connection is available.
        if ($db !== null)
        {
            $sql = "INSERT INTO tblErrorLog (
                        errorSeverity, errorCode, errorTitle, errorDetail,
                        errorFile, errorLine, errorBacktrace,
                        requestURL, requestMethod, requestHeaders,
                        ipAddress, userUID, phpVersion
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";

            // Prepare the insert, so the values are sent separately from the SQL text.
            $stmt = $db->prepare($sql);

            if ($stmt !== false)
            {
                // Some Linux packages report a version longer than the column
                $phpVersion = g2ml_fitCharacters(PHP_VERSION, 20);

                // Attach the values to the question marks; the letters give each value's type.
                $stmt->bind_param(
                    'sisssisssssis',
                    $severity,
                    $code,
                    $columnTitle,
                    $columnDetail,
                    $columnFile,
                    $line,
                    $backtrace,
                    $requestURL,
                    $requestMethod,
                    $requestHeaders,
                    $ipAddress,
                    $userUID,
                    $phpVersion
                );

                // Run the insert and release the statement.
                $saved = $stmt->execute();
                $stmt->close();

                // If the row was saved, the file log is only needed when some text was cut.
                if ($saved !== false)
                {
                    if ($textWasCut)
                    {
                        g2ml_serverLog($fallbackMessage);
                    }

                    return; // Successfully logged to database
                }
            }
        }
    }
    catch (\Throwable $e)
    {
        // Silently fall through to error_log — NEVER re-throw from the error handler
    }

    // Fallback: log to PHP error_log
    g2ml_serverLog($fallbackMessage);
}

// ============================================================================
// 🎯 PHP Error Handler
// ============================================================================

/**
 * Custom PHP error handler.
 *
 * Captures PHP errors (warnings, notices, etc.) and logs them to tblErrorLog.
 * Respects the error_reporting level — errors suppressed with @ are skipped.
 *
 * @param  int    $errno    Error code (E_WARNING, E_NOTICE, etc.)
 * @param  string $errstr   Error message
 * @param  string $errfile  File where the error occurred
 * @param  int    $errline  Line number where the error occurred
 * @return bool             True to prevent PHP's default error handler from running
 *
 * 📖 Reference: https://www.php.net/manual/en/function.set-error-handler.php
 */
function g2ml_errorHandler(int $errno, string $errstr, string $errfile, int $errline): bool
{
    // Respect error suppression operator (@)
    // 📖 Reference: https://www.php.net/manual/en/language.operators.errorcontrol.php
    if (!(error_reporting() & $errno))
    {
        return false; // Let PHP handle suppressed errors
    }

    // Work out the severity level and the readable name of this PHP error code.
    $severity  = _g2ml_mapErrorSeverity($errno);
    $errorType = _g2ml_mapErrorType($errno);

    // Generate a backtrace for non-trivial errors
    $backtrace = null;

    if ($severity !== 'notice')
    {
        // 📖 Reference: https://www.php.net/manual/en/function.debug-backtrace.php
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 10);

        // Remove the first frame (this function itself)
        array_shift($trace);

        // Build a readable backtrace from the frames that remain.
        $backtrace = _g2ml_formatBacktrace($trace);
    }

    // Record the error in the database.
    g2ml_logError(
        $severity,
        $errno,
        '[' . $errorType . '] ' . $errstr,
        null,
        $errfile,
        $errline,
        $backtrace
    );

    // Return true to prevent PHP's default error handler
    // For fatal-level errors, this won't actually prevent termination
    return true;
}

// ============================================================================
// 🎯 PHP Exception Handler
// ============================================================================

/**
 * Custom uncaught exception handler.
 *
 * Captures uncaught exceptions and logs them to tblErrorLog with full backtrace.
 *
 * @param  \Throwable $exception  The uncaught exception or error
 * @return void
 *
 * 📖 Reference: https://www.php.net/manual/en/function.set-exception-handler.php
 */
function g2ml_exceptionHandler(\Throwable $exception): void
{
    $className = get_class($exception);
    $message   = $exception->getMessage();
    $code      = (int) $exception->getCode();
    $file      = $exception->getFile();
    $line      = $exception->getLine();
    // Built from file, line and function names only. getTraceAsString() is not
    // used because it includes the values passed to each function (#312).
    $trace     = $exception->getTrace();
    $backtrace = _g2ml_formatBacktrace($trace) . '#' . count($trace) . " {main}\n";

    // Check for previous exception chain
    $detail = null;
    $previous = $exception->getPrevious();

    // If this exception was caused by an earlier one, note that one in the detail.
    if ($previous !== null)
    {
        $detail = 'Previous: [' . get_class($previous) . '] '
            . $previous->getMessage()
            . ' in ' . $previous->getFile() . ':' . $previous->getLine();
    }

    // Throw away the half-built page first (#292)
    g2ml_discardOutput();

    // Record the exception in the database.
    g2ml_logError(
        'exception',
        $code,
        '[' . $className . '] ' . $message,
        $detail,
        $file,
        $line,
        $backtrace
    );

    // Everyone gets the 500 page (503 if the database connection was lost),
    // except a signed-in global administrator (#319). If that cannot be
    // established, for example because the error happened early in the
    // request, no details are shown.
    if (!function_exists('g2ml_debugOutputAllowed') || !g2ml_debugOutputAllowed())
    {
        g2ml_sendFailureResponse(g2ml_failureStatusFor($exception));
    }
    else
    {
        // Global administrator in debug mode: show the exception details.
        // The message can itself contain a stack trace or an address with a
        // secret in it, so it is cleaned first.
        g2ml_showErrorDetails(
            'Uncaught Exception',
            $className,
            g2ml_redactLogText(g2ml_stripTraceArguments($message)),
            $code,
            $file . ':' . $line,
            g2ml_redactLogText($backtrace)
        );
    }
}

/**
 * The status to answer an uncaught exception with: 503 when it says the
 * database connection is gone (so trying again later may work), otherwise 500.
 *
 * @param  \Throwable $exception
 * @return int
 */
function g2ml_failureStatusFor(\Throwable $exception): int
{
    // Cannot connect (2002), too many connections (1040), server shutting
    // down (1053), and the lost-connection numbers db_connect.php lists.
    $unreachableCodes = [1040, 1053, 2002, 2006, 2013, 2055, 4031];

    // Only a database exception with one of the codes above (cannot connect, lost connection, too many connections 1040, or server shutting down 1053) means "try again later".
    if ($exception instanceof \mysqli_sql_exception && in_array($exception->getCode(), $unreachableCodes, true))
    {
        return 503;
    }

    // Anything else is an ordinary server error.
    return 500;
}

/**
 * Replace the unfinished page with the error details. Only call this after
 * g2ml_debugOutputAllowed() has said yes.
 *
 * @param  string $heading   For example 'Uncaught Exception'
 * @param  string $type      The exception class or error type
 * @param  string $message   Already cleaned of arguments and secrets
 * @param  int    $code      The error code
 * @param  string $location  "file:line"
 * @param  string $trace     The stack trace, or '' when there is none
 * @return void
 */
function g2ml_showErrorDetails(string $heading, string $type, string $message, int $code, string $location, string $trace): void
{
    g2ml_discardOutput();

    // If the headers have already gone out, the page cannot be replaced, so stop.
    if (headers_sent())
    {
        return;
    }

    // Send a 500 status and clear headers that would stop the details showing as a page.
    http_response_code(500);
    header_remove('Location');
    header_remove('Content-Disposition');
    header_remove('Content-Length');
    header('Cache-Control: no-store, private');
    header('Content-Type: text/html; charset=UTF-8');

    // Print the details inside a preformatted block, escaping every value for HTML.
    echo '<pre style="background:#1a1a2e;color:#e94560;padding:20px;font-size:14px;">';
    echo '<strong>' . htmlspecialchars($heading, ENT_QUOTES, 'UTF-8') . ':</strong> '
        . htmlspecialchars($type, ENT_QUOTES, 'UTF-8') . "\n";
    echo '<strong>Message:</strong> ' . htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "\n";
    echo '<strong>Code:</strong> ' . $code . "\n";
    echo '<strong>File:</strong> ' . htmlspecialchars($location, ENT_QUOTES, 'UTF-8') . "\n\n";
    echo '<strong>Stack Trace:</strong>' . "\n";
    echo htmlspecialchars($trace, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    echo '</pre>';
}

// ============================================================================
// 🎯 Shutdown Handler (Fatal Errors)
// ============================================================================

/**
 * Shutdown handler for catching fatal errors that bypass set_error_handler().
 *
 * Registered via register_shutdown_function() in page_init.php.
 *
 * @return void
 *
 * 📖 Reference: https://www.php.net/manual/en/function.register-shutdown-function.php
 */
function g2ml_shutdownHandler(): void
{
    // Give back the memory set aside in page_init.php, so there is room to
    // report a request that ran out of memory (#292).
    unset($GLOBALS['_g2ml_reserved_memory']);

    // 📖 Reference: https://www.php.net/manual/en/function.error-get-last.php
    $error = error_get_last();

    if ($error !== null)
    {
        // Only handle fatal errors (these bypass set_error_handler)
        $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR];

        // Only fatal error types are handled here; others went through the error handler.
        if (in_array($error['type'], $fatalTypes, true))
        {
            $severity  = _g2ml_mapErrorSeverity($error['type']);
            $errorType = _g2ml_mapErrorType($error['type']);

            // An out-of-memory error leaves no room to build a reply, so
            // allow a little more for what follows.
            if (strpos($error['message'], 'Allowed memory size') === 0 && function_exists('ini_set'))
            {
                ini_set('memory_limit', (string) (memory_get_usage(true) + 16 * 1024 * 1024));
            }

            // Throw away the half-built page, and anything PHP itself printed
            // about the error (#292)
            g2ml_discardOutput();

            // PHP 8.5 and later can add a 'trace' entry to some fatal errors.
            // When it is missing, no backtrace is logged, as before.
            g2ml_logError(
                $severity,
                $error['type'],
                '[FATAL ' . $errorType . '] ' . $error['message'],
                null,
                $error['file'],
                $error['line'],
                _g2ml_fatalErrorBacktrace($error)
            );

            // Visitors get the plain failure page; only an allowed administrator sees the details.
            if (!function_exists('g2ml_debugOutputAllowed') || !g2ml_debugOutputAllowed())
            {
                g2ml_sendFailureResponse(500);
            }
            else
            {
                g2ml_showErrorDetails(
                    'Fatal Error',
                    $errorType,
                    g2ml_redactLogText(g2ml_stripTraceArguments($error['message'])),
                    $error['type'],
                    $error['file'] . ':' . $error['line'],
                    g2ml_redactLogText((string) _g2ml_fatalErrorBacktrace($error))
                );
            }
        }
    }
}

// ============================================================================
// 🔧 Backtrace Formatting Helper
// ============================================================================

/**
 * Format a debug_backtrace() array into a readable string.
 *
 * @param  array  $trace  The debug backtrace array
 * @return string         Formatted backtrace string
 */
function _g2ml_formatBacktrace(array $trace): string
{
    $output = '';
    $frameNum = 0;

    foreach ($trace as $frame)
    {
        $file     = '[internal function]'; // Frames inside PHP itself have no file.
        $line     = 0; // Or line number.
        $class    = ''; // Or class.
        $type     = ''; // Or call type (-> or ::).
        $function = ''; // Or function name.

        if (isset($frame['file'])) // The frame knows its file.
        {
            $file = $frame['file']; // Use it.
        }

        if (isset($frame['line'])) // The frame knows its line.
        {
            $line = $frame['line']; // Use it.
        }

        if (isset($frame['class'])) // The frame is inside a class.
        {
            $class = $frame['class']; // Use it.
        }

        if (isset($frame['type'])) // The frame records how it was called.
        {
            $type = $frame['type']; // Use it.
        }

        if (isset($frame['function'])) // The frame knows its function.
        {
            $function = $frame['function']; // Use it.
        }

        // Add one line for this frame: its number, place and call (without arguments).
        $output .= '#' . $frameNum . ' ' . $file . '(' . $line . '): '
            . $class . $type . $function . "()\n";

        // Count the line so the next one is numbered correctly.
        $frameNum++;
    }

    // Return the finished backtrace text.
    return $output;
}

/**
 * The most stack frames a fatal-error backtrace will list. A deep trace is
 * cut here so a runaway recursion cannot fill the log. Only the first frames
 * are kept because they show where the error happened.
 */
const G2ML_FATAL_BACKTRACE_MAX_FRAMES = 50;

/**
 * Turn the 'trace' entry of error_get_last() into a readable backtrace.
 *
 * Some PHP versions add a 'trace' entry to the fatal error data; others do
 * not, and out-of-memory errors never have one. The choice is made by whether
 * the entry is there, never by the PHP version number. When it is missing or
 * is not a usable list, this returns null, which is what the log received
 * before this function existed.
 *
 * Function arguments are NEVER copied. Each frame is rebuilt from only its
 * file, line, class, call type and function name, so a password passed to a
 * function cannot reach the log.
 *
 * @param  array<mixed> $error  The array from error_get_last()
 * @return string|null          The formatted backtrace, or null when there is none
 */
function _g2ml_fatalErrorBacktrace(array $error): ?string
{
    if (!array_key_exists('trace', $error) || !is_array($error['trace']) || count($error['trace']) === 0)
    {
        return null;
    }

    // Start with an empty list of safe frames and a count of every frame seen.
    $safeFrames = [];
    $totalFrames = 0;

    // Look at each frame in the trace.
    foreach ($error['trace'] as $frame)
    {
        if (!is_array($frame))
        {
            continue;
        }

        // Count the frame even if it is not kept, so we can say how many were left out.
        $totalFrames++;

        // Keep only the first frames, so a runaway recursion cannot fill the log.
        if (count($safeFrames) >= G2ML_FATAL_BACKTRACE_MAX_FRAMES)
        {
            continue;
        }

        // Copy only the text fields we know are strings; never the arguments.
        $safeFrame = [];

        // Each of these fields is copied only when it is a string.
        foreach (['file', 'class', 'type', 'function'] as $textKey)
        {
            if (isset($frame[$textKey]) && is_string($frame[$textKey]))
            {
                $safeFrame[$textKey] = $frame[$textKey];
            }
        }

        // The line number is copied only when it is a whole number.
        if (isset($frame['line']) && is_int($frame['line']))
        {
            $safeFrame['line'] = $frame['line'];
        }

        // Add the cleaned frame to the list.
        $safeFrames[] = $safeFrame;
    }

    // If no usable frame was found, there is no backtrace to log.
    if (count($safeFrames) === 0)
    {
        return null;
    }

    // Format the safe frames the same way as any other backtrace.
    $output = _g2ml_formatBacktrace($safeFrames);

    // Say how many frames were left out, if some were.
    if ($totalFrames > count($safeFrames))
    {
        $output .= '... [' . ($totalFrames - count($safeFrames)) . " more frames not shown]\n";
    }

    // Return the finished backtrace text.
    return $output;
}

// ============================================================================
// 📢 Convenience Error Triggers
// ============================================================================

/**
 * Trigger a user-level warning and log it.
 *
 * Use for non-fatal issues that should be logged but don't stop execution.
 *
 * @param  string $message  The warning message
 * @return void
 */
function g2ml_warning(string $message): void
{
    // 📖 Reference: https://www.php.net/manual/en/function.trigger-error.php
    trigger_error($message, E_USER_WARNING);
}

/**
 * Trigger a user-level notice and log it.
 *
 * Use for informational messages about potentially unexpected conditions.
 *
 * @param  string $message  The notice message
 * @return void
 */
function g2ml_notice(string $message): void
{
    trigger_error($message, E_USER_NOTICE);
}
