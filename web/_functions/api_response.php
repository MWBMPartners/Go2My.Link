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
 * 📤 Go2My.Link — Shared API Response Emitter (JSON + optional XML/XSLT)
 * ============================================================================
 *
 * A single, reusable place for API endpoints to emit a structured response.
 * Centralises what used to be a dozen near-identical
 *   http_response_code(X); header('Content-Type: application/json…'); echo …
 * blocks scattered through the create endpoint (FG-004 dedup).
 *
 * Content negotiation:
 *   - JSON is the DEFAULT (and the format used by the existing AJAX path).
 *   - XML is emitted only when the caller explicitly asks for it, either via
 *     the "?format=xml" query parameter or an "Accept" header that names
 *     "application/xml" or "text/xml". The XML document carries an
 *     xml-stylesheet processing instruction so a browser renders it via the
 *     accompanying XSLT stylesheet (api/create/response.xsl).
 *
 * Every value placed into the XML document is escaped with htmlspecialchars()
 * using the ENT_XML1 flag, and every element name is sanitised to a valid XML
 * name, so untrusted content can never break well-formedness or inject markup.
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @version    1.0.0
 * @since      autopilot COMPLETE (FG-004)
 *
 * 📖 References:
 *     - ENT_XML1:      https://www.php.net/manual/en/function.htmlspecialchars.php
 *     - Accept header: https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Accept
 *     - xml-stylesheet: https://www.w3.org/TR/xml-stylesheet/
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
// This file only defines functions; it must never be requested directly.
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

// ============================================================================
// 🔍 Format negotiation (pure, testable)
// ============================================================================

/**
 * Decide whether the caller has asked for an XML response.
 *
 * Kept deliberately pure (no superglobals, no side effects) so it can be
 * exercised directly by unit tests. XML is opt-in: JSON remains the default
 * for every request that does not explicitly request XML.
 *
 * @param  array<string, mixed> $get           The query parameters (usually $_GET).
 * @param  string               $acceptHeader  The raw Accept request header value.
 * @return bool                                 True when XML should be emitted.
 */
function g2ml_apiWantsXml(array $get, string $acceptHeader): bool
{
    // 1) An explicit "?format=xml" wins outright.
    $formatParameter = '';

    // Take the format value only when it was given as text.
    if (isset($get['format']) && is_string($get['format']))
    {
        $formatParameter = strtolower(trim($get['format']));
    }

    // An explicit request for XML is answered with XML.
    if ($formatParameter === 'xml')
    {
        return true;
    }

    // 2) Otherwise honour an Accept header that names an XML media type.
    $normalisedAccept = strtolower($acceptHeader);

    // An Accept header that names application/xml asks for XML.
    if (str_contains($normalisedAccept, 'application/xml'))
    {
        return true;
    }

    // An Accept header that names text/xml asks for XML.
    if (str_contains($normalisedAccept, 'text/xml'))
    {
        return true;
    }

    return false;
}

/**
 * Whether an Accept header is a browser asking for a web page.
 *
 * Every browser sends an Accept header naming text/html when it loads a page
 * or submits a form, and Chrome, Firefox and Safari also name
 * application/xml in it ("text/html,application/xhtml+xml,application/xml;
 * q=0.9,..."). g2ml_apiWantsXml() alone would read that as a request for
 * XML. An endpoint that also serves plain HTML forms uses this to tell the
 * two apart (#306).
 *
 * @param  string $acceptHeader  The raw Accept header ('' when absent).
 * @return bool                  True when the header names text/html.
 */
function g2ml_apiAcceptNamesHtml(string $acceptHeader): bool
{
    return str_contains(strtolower($acceptHeader), 'text/html');
}

/**
 * Whether the short-link create endpoint (/api/create/) should answer with
 * JSON or XML, rather than send the visitor back to the homepage.
 *
 * Yes for the homepage's JavaScript request (X-Requested-With) and for an
 * API client that asks for XML ("?format=xml", or an Accept header naming
 * XML). No for a browser's own form submit with JavaScript off: its Accept
 * header names text/html as well as application/xml, and it wants the page
 * back (#306). "?format=xml" still selects XML from a browser.
 *
 * @param  bool                 $isAjax        True when X-Requested-With is XMLHttpRequest.
 * @param  array<string, mixed> $get           The query-string values ($_GET).
 * @param  string               $acceptHeader  The raw Accept header ('' when absent).
 * @return bool                                True for a JSON or XML answer.
 */
function g2ml_apiCreateWantsStructured(bool $isAjax, array $get, string $acceptHeader): bool
{
    if ($isAjax)
    {
        return true;
    }

    // Start from the Accept header as given.
    $acceptForXmlCheck = $acceptHeader;

    // A browser-style Accept header that names HTML is ignored when looking for XML.
    if (g2ml_apiAcceptNamesHtml($acceptHeader))
    {
        $acceptForXmlCheck = '';
    }

    return g2ml_apiWantsXml($get, $acceptForXmlCheck);
}

// ============================================================================
// 🧱 XML construction (pure, testable)
// ============================================================================

/**
 * Coerce an arbitrary array key into a valid XML element name.
 *
 * XML element names must begin with a letter or underscore and may then
 * contain letters, digits, hyphens, full stops and underscores. Anything
 * else is replaced with an underscore. Integer (list) keys have no meaningful
 * name, so callers pass a fallback such as "item" instead.
 *
 * @param  string $key  The raw associative-array key.
 * @return string       A syntactically valid XML element name.
 */
function g2ml_sanitiseXmlElementName(string $key): string
{
    $sanitised = preg_replace('/[^A-Za-z0-9_.\-]/', '_', $key);

    // A name that is empty after the replacement, or whose replacement failed, becomes a plain "item".
    if ($sanitised === null || $sanitised === '')
    {
        return 'item';
    }

    // The name must not start with a digit, hyphen or full stop.
    $firstCharacter = substr($sanitised, 0, 1);

    // Put an underscore in front when the first character is not a letter or an underscore.
    if (preg_match('/[A-Za-z_]/', $firstCharacter) !== 1)
    {
        $sanitised = '_' . $sanitised;
    }

    // Names beginning with "xml" (any case) are reserved by the spec.
    if (strtolower(substr($sanitised, 0, 3)) === 'xml')
    {
        $sanitised = '_' . $sanitised;
    }

    return $sanitised;
}

/**
 * Render a single scalar (or null) value as escaped XML text content.
 *
 * @param  mixed $value  A string, int, float, bool or null.
 * @return string        The XML-escaped text (empty string for null).
 */
function g2ml_scalarToXmlText(mixed $value): string
{
    if ($value === null)
    {
        return '';
    }

    // True and false are written as the words "true" and "false".
    if (is_bool($value))
    {
        if ($value === true)
        {
            return 'true';
        }

        // Any boolean that is not true is false.
        return 'false';
    }

    // Text is escaped so it cannot add markup.
    if (is_string($value))
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    // int or float — cast, then escape defensively (no markup, but consistent).
    return htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

/**
 * Recursively render an associative/indexed array into XML element markup.
 *
 * Nested arrays become nested elements; scalars/bools/null become escaped
 * text nodes. Integer keys (list items) are emitted as <item> elements.
 *
 * @param  array<int|string, mixed> $data         The data to render.
 * @param  int                      $indentLevel  Indentation depth (for readability).
 * @return string                                 The XML fragment (no root element).
 */
function g2ml_arrayToXml(array $data, int $indentLevel = 1): string
{
    $xml    = '';
    $indent = str_repeat('    ', $indentLevel);

    // Write one element for every entry of the data.
    foreach ($data as $key => $value)
    {
        if (is_int($key))
        {
            $elementName = 'item';
        }
        else
        {
            $elementName = g2ml_sanitiseXmlElementName((string) $key);
        }

        // A nested list becomes a nested element; anything else becomes a text element.
        if (is_array($value))
        {
            $xml = $xml . $indent . '<' . $elementName . '>' . "\n";
            $xml = $xml . g2ml_arrayToXml($value, $indentLevel + 1);
            $xml = $xml . $indent . '</' . $elementName . '>' . "\n";
        }
        else
        {
            $xml = $xml . $indent . '<' . $elementName . '>'
                . g2ml_scalarToXmlText($value)
                . '</' . $elementName . '>' . "\n";
        }
    }

    return $xml;
}

/**
 * Build a complete, well-formed XML document for an API response payload.
 *
 * The document carries an xml-stylesheet processing instruction pointing at
 * the create endpoint's XSLT so browsers render a friendly HTML view, while
 * programmatic clients can consume the raw XML.
 *
 * @param  array<int|string, mixed> $data  The response payload.
 * @return string                          A UTF-8 XML document string.
 */
function g2ml_buildApiXmlDocument(array $data): string
{
    $document  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    $document .= '<?xml-stylesheet type="text/xsl" href="/api/create/response.xsl"?>' . "\n";
    $document .= '<response>' . "\n";
    $document .= g2ml_arrayToXml($data, 1);
    $document .= '</response>' . "\n";

    return $document;
}

// ============================================================================
// 📮 Emitter (impure — sets status, headers, echoes, and exits)
// ============================================================================

/**
 * Emit a structured API response and terminate the request.
 *
 * Chooses XML or JSON via g2ml_apiWantsXml() (JSON is the default), sets the
 * status code and matching Content-Type, writes the body, then exits — mirroring
 * the historical behaviour of the create endpoint's inline response blocks.
 *
 * Endpoint-specific headers (for example "Allow" or "Retry-After") should be
 * set by the caller BEFORE calling this function; they will still be sent.
 *
 * @param  array<int|string, mixed> $data        The response payload.
 * @param  int                      $statusCode  The HTTP status code to send.
 * @return never                                 This function never returns (it exits).
 */
function g2ml_apiRespond(array $data, int $statusCode = 200): never
{
    $acceptHeader = '';

    // Take the Accept header only when the server gave it as text.
    if (isset($_SERVER['HTTP_ACCEPT']) && is_string($_SERVER['HTTP_ACCEPT']))
    {
        $acceptHeader = $_SERVER['HTTP_ACCEPT'];
    }

    // Answer in XML when it was asked for, otherwise in JSON.
    if (g2ml_apiWantsXml($_GET, $acceptHeader))
    {
        http_response_code($statusCode);
        header('Content-Type: application/xml; charset=UTF-8');
        echo g2ml_buildApiXmlDocument($data);
    }
    else
    {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode($data);
    }

    // Nothing more is sent after the answer.
    exit;
}

// ============================================================================
// 📦 /api/v1 envelope — {status, data, meta} / {status, error} (#38)
// ============================================================================
//
// The versioned public API (/api/v1/*) publishes a documented envelope shape
// that differs from the website's own internal flat {success:...} responses
// (which api/create and api/consent keep using unchanged, so existing callers
// never break). These builders sit ON TOP of g2ml_apiRespond() — they never
// re-implement JSON/XML negotiation, so /api/v1 gets XML parity for free.
// ============================================================================

/**
 * Build a success envelope for the /api/v1 response shape.
 *
 * @param  mixed                 $data  The success payload (endpoint-specific).
 * @param  array<string, mixed>  $meta  Extra meta fields (e.g. 'rateLimit' => [...]).
 *                                       Overrides the auto-generated 'timestamp'
 *                                       and 'requestId' defaults if supplied.
 * @return array<string, mixed>          {"status":"success","data":...,"meta":{...}}
 *
 * Usage example:
 *   g2ml_apiRespond(g2ml_apiEnvelope(['pong' => true], ['requestId' => $requestId]), 200);
 */
function g2ml_apiEnvelope(mixed $data, array $meta = []): array
{
    $baseMeta = [
        'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
        'requestId' => g2ml_generateToken(8),
    ];

    // The caller's meta values are added to, and can replace, the two standard ones.
    $mergedMeta = array_merge($baseMeta, $meta);

    return [
        'status' => 'success',
        'data'   => $data,
        'meta'   => $mergedMeta,
    ];
}

/**
 * Build an error envelope for the /api/v1 response shape.
 *
 * @param  int         $httpCode  The HTTP status code being returned (echoed into error.code).
 * @param  string      $message   A generic, non-leaking human-readable message.
 * @param  string|null $field     Optional offending field name, for validation errors.
 * @param  string|null $errorCode A stable name for the refusal (#360). Programs compare this, never the
 *                                 message. Without one, the name for the HTTP status is used.
 * @param  array<string, mixed> $details  Extra fields added to "error" (#358). They never replace the four above.
 * @return array<string, mixed>    {"status":"error","error":{"code":...,"message":...,"field":...,"error_code":...}}
 *
 * Usage example:
 *   g2ml_apiRespond(g2ml_apiErrorBody(401, 'Invalid or expired API key.'), 401);
 */
function g2ml_apiErrorBody(int $httpCode, string $message, ?string $field = null, ?string $errorCode = null, array $details = []): array
{
    if ($errorCode === null) // The caller gave no name of its own.
    {
        $errorCode = g2ml_apiDefaultErrorCode($httpCode); // Every refusal still carries one.
    }

    $error = [
        'code'       => $httpCode,  // The HTTP status, as before.
        'message'    => $message,   // For people to read; the wording may change.
        'field'      => $field,     // The field at fault, or null.
        'error_code' => $errorCode, // For programs to compare; it does not change (#360).
    ];

    return [
        'status' => 'error',           // Always 'error' here.
        'error'  => $error + $details, // "+" keeps the four above if a detail has the same name.
    ];
}

/**
 * The stable name used when a refusal has no more exact one (#360). Pure.
 *
 * @param  int    $httpCode  The HTTP status.
 * @return string            A lower-case name with underscores.
 */
function g2ml_apiDefaultErrorCode(int $httpCode): string
{
    $codes = [
        400 => 'bad_request',         // The request could not be read.
        401 => 'unauthorised',        // No usable key.
        403 => 'forbidden',           // Not allowed.
        404 => 'not_found',           // Nothing there.
        409 => 'conflict',            // Already in use.
        413 => 'body_too_large',      // The request body is over 1 MB.
        422 => 'validation_failed',   // A field is missing or wrong.
        429 => 'rate_limited',        // Too many requests.
        500 => 'internal_error',      // A fault on our side.
        503 => 'service_unavailable', // Try again later.
    ];

    if (isset($codes[$httpCode])) // A status in the list.
    {
        return $codes[$httpCode]; // Its name.
    }

    return 'error'; // Any other status.
}

// ============================================================================
// 🚦 /api/v1 handler-thrown client errors (#39)
// ============================================================================
//
// #38 shipped two scope-free/always-succeed exerciser endpoints, so the front
// controller's try/catch only ever needed one outcome: success, or an
// unexpected Throwable mapped generically to 500 (never leaking the cause).
// #39 adds real CRUD endpoints whose handlers legitimately need to signal an
// EXPECTED client-facing outcome — 404 not found, 409 alias-taken, 422
// validation — with a specific message and optional field name, while still
// leaving every UNEXPECTED failure (a DB error, a null-pointer bug, etc.) to
// fall through to the existing generic 500 path untouched. This exception
// type is the single, minimal seam that makes that possible without handlers
// ever calling g2ml_apiRespond()/http_response_code() themselves.
// ============================================================================

/**
 * Thrown by an /api/v1 handler to signal a specific, expected client-facing
 * error (400/404/409/422/etc.) — never for an unexpected failure, which
 * handlers should simply let escape as a generic Throwable (or explicitly
 * throw RuntimeException for) so the front controller's existing 500 path
 * keeps hiding the underlying cause.
 *
 * Usage example:
 *   throw new G2mlApiHandlerException(404, 'No such short URL in this account.');
 *   throw new G2mlApiHandlerException(422, 'destination_url is required.', 'destination_url');
 */
class G2mlApiHandlerException extends RuntimeException
{
    private int $httpStatusCode;
    private ?string $field;
    private ?string $errorCode; // The stable name (#360), or null for the status's own.
    /** @var array<string, mixed> */
    private array $details; // Extra fields for the error body (#358).
    private ?int $retryAfter; // Seconds to wait before trying again (#447), or null.

    /**
     * @param int         $httpStatusCode  The HTTP status code to send (e.g. 404, 409, 422).
     * @param string      $message         A generic, non-leaking human-readable message.
     * @param string|null $field           Optional offending field name, for validation errors.
     * @param string|null $errorCode       Optional stable name for the refusal (#360).
     * @param array<string, mixed> $details  Optional extra fields for the error body (#358).
     * @param int|null    $retryAfter      Optional Retry-After, in seconds (#447).
     */
    public function __construct(int $httpStatusCode, string $message, ?string $field = null, ?string $errorCode = null, array $details = [], ?int $retryAfter = null)
    {
        parent::__construct($message);

        $this->httpStatusCode = $httpStatusCode;
        $this->field           = $field;
        $this->errorCode       = $errorCode; // Kept for the front controller.
        $this->details         = $details;   // Kept for the front controller.
        $this->retryAfter      = $retryAfter; // Kept for the front controller.
    }

    /**
     * @return int|null  Seconds to wait before trying again, or null when not said.
     */
    public function getRetryAfter(): ?int
    {
        return $this->retryAfter; // As given.
    }

    /**
     * @return string|null  The stable name, or null for the status's own.
     */
    public function getErrorCode(): ?string
    {
        return $this->errorCode; // As given.
    }

    /**
     * @return array<string, mixed>  Extra fields for the error body.
     */
    public function getDetails(): array
    {
        return $this->details; // As given.
    }

    /**
     * @return int  The HTTP status code this error should be sent with.
     */
    public function getHttpStatusCode(): int
    {
        return $this->httpStatusCode;
    }

    /**
     * @return string|null  The offending field name, or null when not field-specific.
     */
    public function getField(): ?string
    {
        return $this->field;
    }
}

// ============================================================================
// 🗺️ /api/v1 parameterised route matching — "METHOD <prefix>/{code}" (#39, extended #41)
// ============================================================================

/**
 * The whitelist of first-path-segment prefixes this matcher will even
 * consider for a two-segment "<prefix>/<code>" shape. This is NOT the thing
 * that decides whether a route actually exists — $paramRouteTable membership
 * still governs that — it only bounds which prefixes are worth building a
 * paramRouteKey for at all, so an arbitrary "foo/bar"-shaped path can never
 * accidentally probe an unrelated table entry.
 *
 * @return array<int, string>
 */
function g2ml_apiParamRoutePrefixes(): array
{
    return [
        'urls',
        'analytics',
        'erasures', // Erasing a link for good (#447).
    ];
}

/**
 * Attempt to match a parameterised "METHOD <prefix>/{code}" route, where
 * <prefix> is one of g2ml_apiParamRoutePrefixes() (currently 'urls',
 * 'analytics' and 'erasures').
 *
 * Pure and DB-free (no superglobals, no side effects) so it is directly
 * unit-testable. The front controller's route table stays a tiny, explicit
 * map of EXACT "METHOD path" strings (see web/Go2My.Link/public_html/api/v1/index.php)
 * for every literal route (ping, account, org, urls, urls/bulk, analytics);
 * this function is the single, narrow extension that additionally recognises
 * a two-segment "<prefix>/<code>" path whose second segment looks like a
 * short code, WITHOUT turning the dispatcher into a general-purpose router —
 * only prefixes on the fixed whitelist above are ever considered, and even
 * then only when the resulting "METHOD <prefix>/{code}" key actually exists
 * in the caller-supplied $paramRouteTable.
 *
 * A candidate code is re-validated here against the same charset used for
 * both generated (sp_generateShortCode — alphanumeric) and custom
 * (G2ML_CUSTOM_CODE_PATTERN — alphanumeric + hyphen/underscore) short codes,
 * bounded to the tblShortURLs.shortCode VARCHAR(50) column width, even though
 * g2ml_apiSanitiseRoute() already constrained the wider route string — this
 * function must never trust an unvalidated segment even if reused elsewhere.
 *
 * @param  string $httpMethod       The HTTP method, e.g. 'GET', 'PUT', 'DELETE'.
 * @param  string $sanitisedRoute   The route AFTER g2ml_apiSanitiseRoute() has
 *                                   already accepted it (never null here — a
 *                                   null/rejected route never reaches this call).
 * @param  array  $paramRouteTable  Table keyed 'METHOD <prefix>/{code}' => ['scope'=>..., 'handler'=>...].
 * @return array{route: array, code: string}|null  The matched route + extracted
 *                                                   code, or null when this is
 *                                                   not a recognised parameterised route.
 *
 * Usage example:
 *   $match = g2ml_apiMatchParamRoute('GET', 'urls/abc123', $paramRouteTable);
 *   if ($match !== null) { $code = $match['code']; $route = $match['route']; }
 *   $match = g2ml_apiMatchParamRoute('GET', 'analytics/abc123', $paramRouteTable);
 */
function g2ml_apiMatchParamRoute(string $httpMethod, string $sanitisedRoute, array $paramRouteTable): ?array
{
    $segments = explode('/', $sanitisedRoute);

    // A route of this kind has exactly two parts: the prefix and the code.
    if (count($segments) !== 2)
    {
        return null;
    }

    // The first part is the route prefix.
    $routePrefix = $segments[0];

    // Only the listed prefixes have routes with a code.
    if (!in_array($routePrefix, g2ml_apiParamRoutePrefixes(), true))
    {
        return null;
    }

    // The second part is the code the visitor gave.
    $candidateCode = $segments[1];

    // A code is 1 to 50 letters, digits, underscores or hyphens.
    if (preg_match('/^[A-Za-z0-9_-]{1,50}$/', $candidateCode) !== 1)
    {
        return null;
    }

    // The key a route with a code is registered under.
    $paramRouteKey = $httpMethod . ' ' . $routePrefix . '/{code}';

    // A route that is not registered is no match.
    if (!isset($paramRouteTable[$paramRouteKey]))
    {
        return null;
    }

    return [
        'route' => $paramRouteTable[$paramRouteKey],
        'code'  => $candidateCode,
    ];
}

/**
 * Sanitise a raw "_apiroute" value to a safe, traversal-free route string.
 *
 * Whitelists letters, digits, forward slash, underscore and hyphen — matching
 * the .htaccess rewrite contract for /api/v1/*. No '.' is permitted at all,
 * so a directory-traversal segment ("..") can never survive this filter.
 * Leading/trailing slashes are trimmed so 'ping', '/ping' and 'ping/' all
 * normalise to the same route key.
 *
 * @param  string $rawRoute  The raw, attacker-controlled route segment.
 * @return string|null        The normalised route (possibly ''), or null if
 *                             it contains any character outside the whitelist.
 */
function g2ml_apiSanitiseRoute(string $rawRoute): ?string
{
    $trimmedRoute = trim($rawRoute, '/');

    // A route with nothing left after trimming is the empty route, which is allowed.
    if ($trimmedRoute === '')
    {
        return '';
    }

    // Only letters, digits, slashes, underscores and hyphens are allowed; anything else is refused with null.
    if (preg_match('/^[A-Za-z0-9\/_-]+$/', $trimmedRoute) !== 1)
    {
        return null;
    }

    return $trimmedRoute;
}

// How long a caller is told to wait before trying again after a 503 (#434).
const G2ML_API_UNAVAILABLE_RETRY_SECONDS = 60;

/**
 * Read a date, or a date and time, sent by a caller. Pure.
 *
 * Accepts "YYYY-MM-DD", "YYYY-MM-DD HH:MM:SS", the same with a "T" between, and
 * a date and time ending in "Z" (all times are UTC). A date alone is widened to
 * the start or the end of that day.
 *
 * @param  string|null $raw                   What was sent.
 * @param  string      $fieldName             The field, for the refusal.
 * @param  bool        $endOfDayWhenDateOnly  Widen a date alone to 23:59:59.
 * @return string|null                        "YYYY-MM-DD HH:MM:SS", or null when nothing was sent.
 *
 * @throws G2mlApiHandlerException  422 on the wrong shape, or a date that does not exist.
 */
function g2ml_apiParseDateTime(?string $raw, string $fieldName, bool $endOfDayWhenDateOnly): ?string // The one reader of dates.
{
    if ($raw === null) // Nothing sent.
    {
        return null; // None.
    }

    $value = trim($raw); // Without blank characters round it.

    if ($value === '') // Empty counts as absent.
    {
        return null; // None.
    }

    // A date, with or without a time; "Z" (UTC) only after a time.
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}):(\d{2})Z?)?$/', $value, $parts) !== 1) // Not that shape.
    {
        throw new G2mlApiHandlerException(422, $fieldName . ' must be a date (YYYY-MM-DD) or datetime (YYYY-MM-DD HH:MM:SS).', $fieldName); // Name the field.
    }

    $isRealDate = checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]); // Month, day, year.
    $isRealTime = true; // No time given.

    if (isset($parts[4])) // A time was given.
    {
        $isRealTime = ((int) $parts[4] <= 23 && (int) $parts[5] <= 59 && (int) $parts[6] <= 59); // Within a day.
    }

    if (!$isRealDate || !$isRealTime) // It cannot happen, such as 31 February (#454).
    {
        throw new G2mlApiHandlerException(422, $fieldName . ' is a date or time that does not exist.', $fieldName); // Name the field.
    }

    if (!isset($parts[4])) // A date alone.
    {
        if ($endOfDayWhenDateOnly) // The end of the day was asked for.
        {
            return $value . ' 23:59:59'; // Its last second.
        }

        return $value . ' 00:00:00'; // Its first.
    }

    return $parts[1] . '-' . $parts[2] . '-' . $parts[3] . ' ' . $parts[4] . ':' . $parts[5] . ':' . $parts[6]; // Written one way.
}

/**
 * The answer for data that could not be read (#434): 503, so that a caller
 * tries again instead of believing there is no data.
 *
 * @return G2mlApiHandlerException
 */
function g2ml_apiUnreadableError(): G2mlApiHandlerException
{
    return new G2mlApiHandlerException(503, 'The data could not be read just now. Please try again shortly.', null, 'service_unavailable'); // Never says why.
}
