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
 * 🧪 Unit tests — shared API responder: format negotiation + XML rendering (FG-004)
 * ============================================================================
 *
 * Pure, DB-free tests for the reusable API response layer defined in
 * web/_functions/api_response.php:
 *
 *   (1) g2ml_apiWantsXml()          — content negotiation (?format=xml or Accept).
 *   (2) g2ml_sanitiseXmlElementName — coerce array keys into valid XML names.
 *   (3) g2ml_scalarToXmlText        — escaped text for scalars/bools/null.
 *   (4) g2ml_arrayToXml             — recursive array → XML fragment.
 *   (5) g2ml_buildApiXmlDocument    — full, well-formed XML document.
 *
 * The file is safe to require here: its direct-access guard only fires when the
 * script itself is the entry point (SCRIPT_FILENAME), which under the test
 * runner is run.php, and the functions do no I/O and touch no database. The
 * impure emitter g2ml_apiRespond() is intentionally NOT exercised (it calls
 * exit()); its format decision is covered via the pure g2ml_apiWantsXml().
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      autopilot COMPLETE (FG-004)
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/web/_functions/api_response.php';

// ============================================================================
// 🔍 g2ml_apiWantsXml — content negotiation
// ============================================================================

// With no format and no Accept header, the answer must be JSON.
test('wantsXml: JSON is the default when nothing asks for XML', function (): void
{
    assert_false(g2ml_apiWantsXml([], ''), 'An empty request must default to JSON, not XML');
});

// Asking for format=xml in the web address must give XML.
test('wantsXml: an explicit ?format=xml selects XML', function (): void
{
    assert_true(g2ml_apiWantsXml(['format' => 'xml'], ''), 'format=xml must select XML');
});

// The format word is read without regard to capitals or spaces.
test('wantsXml: ?format is case-insensitive and trimmed', function (): void
{
    assert_true(g2ml_apiWantsXml(['format' => '  XML  '], ''), 'Padded/upper-case XML must still select XML');
});

// Asking for format=json must stay on JSON.
test('wantsXml: ?format=json stays on JSON', function (): void
{
    assert_false(g2ml_apiWantsXml(['format' => 'json'], ''), 'An explicit json format must not select XML');
});

// An Accept header of application/xml must give XML.
test('wantsXml: an Accept header naming application/xml selects XML', function (): void
{
    assert_true(g2ml_apiWantsXml([], 'application/xml'), 'application/xml in Accept must select XML');
});

// An Accept header of text/xml must give XML.
test('wantsXml: an Accept header naming text/xml selects XML', function (): void
{
    assert_true(g2ml_apiWantsXml([], 'text/xml'), 'text/xml in Accept must select XML');
});

// A browser-style Accept header that lists application/xml must still give XML.
test('wantsXml: a realistic browser Accept header with application/xml selects XML', function (): void
{
    $accept = 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8';
    assert_true(g2ml_apiWantsXml([], $accept), 'A browser Accept listing application/xml must select XML');
});

// The Accept header is read without regard to capitals.
test('wantsXml: the Accept header match is case-insensitive', function (): void
{
    assert_true(g2ml_apiWantsXml([], 'APPLICATION/XML'), 'Accept matching must ignore case');
});

// An Accept header that asks for JSON must not give XML.
test('wantsXml: an Accept header for JSON stays on JSON', function (): void
{
    assert_false(g2ml_apiWantsXml([], 'application/json'), 'A JSON Accept header must not select XML');
});

// ============================================================================
// 🌐 g2ml_apiAcceptNamesHtml — a browser asking for a page (#306)
// ============================================================================

// The Accept headers that real browsers send for a page must be seen as a browser.
test('acceptNamesHtml: the Accept headers Chrome, Firefox and Safari send for a page count as a browser', function (): void
{
    // Sample page-request headers as sent by Chrome, Firefox and Safari.
    $browserHeaders = array(
        'Chrome'  => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8,application/signed-exchange;v=b3;q=0.7',
        'Firefox' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        'Safari'  => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
    );

    // Check each browser's header in turn.
    foreach ($browserHeaders as $browserName => $acceptHeader)
    {
        assert_true(g2ml_apiAcceptNamesHtml($acceptHeader), $browserName . '\'s page request must count as a browser');
    }
});

// Headers that API tools send must not be seen as a browser.
test('acceptNamesHtml: API-style Accept headers do not count as a browser', function (): void
{
    foreach (array('', '*/*', 'application/xml', 'text/xml', 'application/json') as $acceptHeader)
    {
        assert_false(g2ml_apiAcceptNamesHtml($acceptHeader), '"' . $acceptHeader . '" must not count as a browser');
    }
});

// The text/html match must ignore capitals.
test('acceptNamesHtml: the match ignores case', function (): void
{
    assert_true(g2ml_apiAcceptNamesHtml('TEXT/HTML'), 'Accept matching must ignore case');
});

// A form sent from a browser must get the redirect and not an XML answer.
test('createWantsStructured: a browser form submit gets the redirect, not XML (#306)', function (): void
{
    // Sample page-request headers as sent by Chrome, Firefox and Safari.
    $browserHeaders = array(
        'Chrome'  => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8,application/signed-exchange;v=b3;q=0.7',
        'Firefox' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        'Safari'  => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
    );

    // Check each browser's header in turn.
    foreach ($browserHeaders as $browserName => $acceptHeader)
    {
        assert_false(g2ml_apiCreateWantsStructured(false, array(), $acceptHeader), $browserName . '\'s form submit must get the redirect');
    }

    // A request with no Accept header must also get the redirect.
    assert_false(g2ml_apiCreateWantsStructured(false, array(), ''), 'A request with no Accept header must get the redirect');
});

// API tools and the homepage script must still get a JSON or XML answer.
test('createWantsStructured: API clients and the homepage JavaScript still get JSON or XML', function (): void
{
    // A typical Firefox page-request header.
    $firefox = 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8';

    // These calls must all be given a structured answer, and a plain JSON Accept header must not.
    assert_true(g2ml_apiCreateWantsStructured(true, array(), '*/*'), 'The homepage JavaScript request must get a structured answer');
    assert_true(g2ml_apiCreateWantsStructured(true, array(), $firefox), 'A JavaScript request is structured whatever its Accept header');
    assert_true(g2ml_apiCreateWantsStructured(false, array(), 'application/xml'), 'An XML-only Accept header must get XML');
    assert_true(g2ml_apiCreateWantsStructured(false, array(), 'text/xml'), 'A text/xml Accept header must get XML');
    assert_true(g2ml_apiCreateWantsStructured(false, array('format' => 'xml'), $firefox), '?format=xml must still select XML from a browser');
    assert_false(g2ml_apiCreateWantsStructured(false, array(), 'application/json'), 'A JSON Accept header without X-Requested-With keeps the old redirect');
});

// The create endpoint must use the shared helper to decide, and not decide on its own.
test('api/create: the endpoint decides with g2ml_apiCreateWantsStructured() (#306)', function (): void
{
    // Read the endpoint's source code as text.
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/web/Go2My.Link/public_html/api/create/index.php');

    // The source must contain the helper call and must not go back to checking for XML itself.
    assert_contains('$isStructuredRequest = g2ml_apiCreateWantsStructured($isAjax, $_GET, $acceptHeaderValue);', $source, 'api/create no longer uses the shared decision');
    assert_false(strpos($source, 'g2ml_apiWantsXml(') !== false, 'api/create checks for XML on its own again, with the raw Accept header');
});

// ============================================================================
// 🏷️ g2ml_sanitiseXmlElementName — valid XML element names
// ============================================================================

// A valid element name must come back unchanged.
test('elementName: a plain key is returned unchanged', function (): void
{
    assert_same('success', g2ml_sanitiseXmlElementName('success'), 'A valid name passes through');
});

// Spaces and colons are not allowed in names, so they become underscores.
test('elementName: whitespace and colons become underscores', function (): void
{
    assert_same('short_URL', g2ml_sanitiseXmlElementName('short URL'), 'A space is not valid in a name');
    assert_same('foo_bar', g2ml_sanitiseXmlElementName('foo:bar'), 'A colon (namespace char) is neutralised');
});

// A name cannot start with a digit, so an underscore is put in front.
test('elementName: a leading digit is prefixed with an underscore', function (): void
{
    assert_same('_123abc', g2ml_sanitiseXmlElementName('123abc'), 'Names may not begin with a digit');
});

// Names starting with xml are reserved, so they are escaped.
test('elementName: a reserved xml-prefixed name is escaped', function (): void
{
    assert_same('_xmlNode', g2ml_sanitiseXmlElementName('xmlNode'), 'The xml prefix is reserved by the spec');
});

// An empty name must fall back to the word item.
test('elementName: an empty key falls back to item', function (): void
{
    assert_same('item', g2ml_sanitiseXmlElementName(''), 'An empty key has no usable name and uses the fallback');
});

test('elementName: invalid characters are each replaced with an underscore', function (): void
{
    // Each "!" is not a valid name character, so it becomes "_"; the result
    // ("___") is itself a syntactically valid XML element name.
    assert_same('___', g2ml_sanitiseXmlElementName('!!!'), 'Invalid characters map one-to-one to underscores');
});

// ============================================================================
// 🔤 g2ml_scalarToXmlText — escaped text nodes
// ============================================================================

// A null value must give empty text.
test('scalarText: null renders as an empty string', function (): void
{
    assert_same('', g2ml_scalarToXmlText(null), 'null carries no text content');
});

// True and false must be written as those words.
test('scalarText: booleans render as the words true/false', function (): void
{
    assert_same('true', g2ml_scalarToXmlText(true), 'Boolean true renders as the literal true');
    assert_same('false', g2ml_scalarToXmlText(false), 'Boolean false renders as the literal false');
});

// A whole number must be written as its digits.
test('scalarText: an integer renders as its decimal string', function (): void
{
    assert_same('42', g2ml_scalarToXmlText(42), 'Integers stringify directly');
});

// Characters that mean something in XML must be escaped.
test('scalarText: XML metacharacters are entity-escaped', function (): void
{
    // Escape a string that holds every special character.
    $escaped = g2ml_scalarToXmlText('<a href="x">&\'');
    assert_contains('&lt;a', $escaped, 'A less-than sign must be escaped');
    assert_contains('&amp;', $escaped, 'An ampersand must be escaped');
    assert_contains('&quot;', $escaped, 'A double quote must be escaped');
    assert_contains('&apos;', $escaped, 'A single quote must be escaped under ENT_XML1');
    assert_false(str_contains($escaped, '<a'), 'No raw markup may survive escaping');
});

// ============================================================================
// 🧱 g2ml_arrayToXml / g2ml_buildApiXmlDocument — well-formed, escaped documents
// ============================================================================

// The success-shaped answer must make a document that can be parsed.
test('document: the success-shape produces a well-formed, parseable document', function (): void
{
    // The answer we turn into XML.
    $data = [
        'success'   => true,
        'shortURL'  => 'https://g2my.link/abc123',
        'shortCode' => 'abc123',
    ];

    // Build the XML document.
    $document = g2ml_buildApiXmlDocument($data);

    // Well-formedness: SimpleXML returns false on a parse error.
    $parsed = simplexml_load_string($document);
    assert_true($parsed !== false, 'The success document must parse as well-formed XML');
    assert_same('response', $parsed->getName(), 'The root element must be <response>');
    assert_same('true', (string) $parsed->success, 'The success flag round-trips through XML');
    assert_same('https://g2my.link/abc123', (string) $parsed->shortURL, 'The short URL round-trips through XML');
    assert_same('abc123', (string) $parsed->shortCode, 'The short code round-trips through XML');
});

// The document must start with the XML declaration and the stylesheet instruction.
test('document: it carries the xml-stylesheet processing instruction and XML declaration', function (): void
{
    // Build a small document.
    $document = g2ml_buildApiXmlDocument(['success' => true]);

    // Both lines must be present.
    assert_contains('<?xml version="1.0" encoding="UTF-8"?>', $document, 'The XML declaration must be present');
    assert_contains('<?xml-stylesheet type="text/xsl" href="/api/create/response.xsl"?>', $document, 'The stylesheet PI must point at the XSLT');
});

// The document must also load in the stricter DOM parser.
test('document: it also loads under the stricter DOM parser', function (): void
{
    // Build a failure document.
    $document = g2ml_buildApiXmlDocument([
        'success' => false,
        'error'   => 'Please enter a URL to shorten.',
    ]);

    // Load the document into the DOM parser.
    $dom    = new DOMDocument();
    $loaded = $dom->loadXML($document);

    // The load must work and the root element must be named response.
    assert_true($loaded, 'The document must load cleanly under DOMDocument (strict well-formedness)');
    assert_same('response', $dom->documentElement->nodeName, 'DOM confirms the <response> root');
});

// The failure answer's message must survive being turned into XML and read back.
test('document: the error-shape round-trips its message through XML', function (): void
{
    // The failure answer we turn into XML.
    $data = [
        'success' => false,
        'error'   => 'Rate limit exceeded. Please try again later.',
    ];

    // Build the document and read it back, then compare each value.
    $parsed = simplexml_load_string(g2ml_buildApiXmlDocument($data));
    assert_true($parsed !== false, 'The error document must be well-formed');
    assert_same('false', (string) $parsed->success, 'The failure flag round-trips');
    assert_same('Rate limit exceeded. Please try again later.', (string) $parsed->error, 'The error message round-trips intact');
});

// Dangerous text must be escaped and never written out as raw markup.
test('document: a hostile value is entity-escaped, never emitted as raw markup', function (): void
{
    // A script tag with extra special characters, as an attacker might send.
    $payload = '<script>alert(1)</script>&"\'';
    $data    = [
        'success' => false,
        'error'   => $payload,
    ];

    // Build the XML document.
    $document = g2ml_buildApiXmlDocument($data);

    // 1) No raw markup leaks into the serialised document.
    assert_false(str_contains($document, '<script>'), 'A raw <script> tag must never appear in the output');
    assert_contains('&lt;script&gt;', $document, 'The angle brackets of the payload must be entity-escaped');

    // 2) It still parses, and the decoded text equals the original payload
    //    exactly — proving the escaping is lossless as well as safe.
    $parsed = simplexml_load_string($document);
    assert_true($parsed !== false, 'A document built from hostile input must remain well-formed');
    assert_same($payload, (string) $parsed->error, 'The escaped value must decode back to the exact original string');
});

// Nested lists and true/false values must become nested elements.
test('document: nested arrays and booleans render as nested elements', function (): void
{
    // The answer, with a nested group and a list.
    $data = [
        'success' => true,
        'meta'    => [
            'cached'    => false,
            'attempts'  => 3,
        ],
        'aliases' => ['first', 'second'],
    ];

    // Build the document and read it back, then compare the nested values.
    $parsed = simplexml_load_string(g2ml_buildApiXmlDocument($data));
    assert_true($parsed !== false, 'A nested document must be well-formed');
    assert_same('false', (string) $parsed->meta->cached, 'A nested boolean renders inside its parent element');
    assert_same('3', (string) $parsed->meta->attempts, 'A nested integer renders inside its parent element');

    // Indexed (list) values become repeated <item> elements.
    $items = $parsed->aliases->item;
    assert_same(2, $items->count(), 'A two-element list yields two <item> elements');
    assert_same('first', (string) $items[0], 'The first list value is preserved in order');
    assert_same('second', (string) $items[1], 'The second list value is preserved in order');
});
