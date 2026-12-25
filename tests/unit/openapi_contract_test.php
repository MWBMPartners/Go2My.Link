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
 * Go2My.Link — Unit tests: the API description matches the source code (#429)
 * ============================================================================
 *
 * Needs no database. It compares openapi.yaml (and the route table of
 * docs/API.md) with the text of the source code: routes, scopes, success
 * statuses, query parameters, fixed lists and limits.
 *
 * It reads the source as text, so it only understands the way the code is
 * written today. If the route tables, $_GET reads or refusals are written some
 * other way, these tests fail and need updating. What replies really look like
 * is checked by tests/integration/zz_openapi_contract_429_test.php.
 *
 * What it does NOT cover:
 *   - Status codes given by the front controller are a list written here; a new
 *     one added there is not noticed. A handler that throws something other
 *     than G2mlApiHandlerException is not seen either.
 *   - Request field types, lengths and rules, beyond the title and the limits.
 *   - A body read through a variable not called $body or $item.
 *   - Error names per operation, and which statuses a plan makes reachable.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #429
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/openapi_helpers.php'; // Reading the description.
require_once dirname(__DIR__, 2) . '/web/_functions/api_response.php'; // The error shape.

/**
 * The text of one source file under web/.
 *
 * @param  string $path  From web/.
 * @return string
 */
function g2mlOasUnit_source(string $path): string
{
    return (string) file_get_contents(dirname(__DIR__, 2) . '/web/' . $path); // As written.
}

/**
 * A source file's code with the comments taken out.
 *
 * @param  string $path  From web/.
 * @return string
 */
function g2mlOasUnit_code(string $path): string
{
    $code = ''; // What is kept.

    foreach (token_get_all(g2mlOasUnit_source($path)) as $token) // Each piece of PHP.
    {
        if (!is_array($token)) // A single character.
        {
            $code .= $token; // Keep it.
        }
        elseif ($token[0] !== T_COMMENT && $token[0] !== T_DOC_COMMENT) // Not a comment.
        {
            $code .= $token[1]; // Keep it.
        }
    }

    return $code; // Code only.
}

/**
 * Every function of the API's handler files, as name => its code.
 *
 * @return array<string, string>
 */
function g2mlOasUnit_handlerFunctions(): array
{
    $functions = []; // What is found.

    foreach (g2mlOasUnit_handlerFiles() as $file) // Each file.
    {
        preg_match_all('/^function (\w+)\(.*?^\}/ms', g2mlOasUnit_code($file), $found, PREG_SET_ORDER); // Each function.

        foreach ($found as $function) // Each one.
        {
            $functions[$function[1]] = $function[0]; // Keep its text.
        }
    }

    return $functions; // All of them.
}

/**
 * The handler files, from web/.
 *
 * @return array<int, string>
 */
function g2mlOasUnit_handlerFiles(): array
{
    $folder = 'Go2My.Link/public_html/api/v1/handlers/'; // Where they are.
    $files  = []; // What is found.

    foreach (glob(dirname(__DIR__, 2) . '/web/' . $folder . '*.php') as $file) // Each file.
    {
        $files[] = $folder . basename($file); // From web/.
    }

    return $files; // All of them.
}

/**
 * The code of an operation's handler and of every handler function it calls.
 *
 * @param  string $name  The handler's name.
 * @return string
 */
function g2mlOasUnit_reachable(string $name): string
{
    $functions = g2mlOasUnit_handlerFunctions(); // All there are.
    $waiting   = [$name]; // Still to read.
    $done      = []; // Already read.

    while ($waiting !== []) // Until nothing new turns up.
    {
        $next = array_pop($waiting); // One of them.

        if (isset($done[$next])) // Seen before.
        {
            continue; // Skip.
        }

        assert_true(isset($functions[$next]), 'finding ' . $next); // It must exist.

        $done[$next] = $functions[$next]; // Keep its code.

        preg_match_all('/\b(\w+)\(/', $functions[$next], $calls); // Everything it calls.

        foreach ($calls[1] as $called) // Each call.
        {
            if (isset($functions[$called])) // Another handler function.
            {
                $waiting[] = $called; // Read it too.
            }
        }
    }

    return implode("\n", $done); // All that can run.
}

/**
 * Each route's handler, as "METHOD path" => function name.
 *
 * @return array<string, string>
 */
function g2mlOasUnit_handlers(): array
{
    preg_match_all("/'((?:GET|POST|PUT|DELETE|PATCH) [^']+)' => \\[[^\\]]*?'handler'\\s*=>\\s*'(\\w+)'/s", g2mlOasUnit_code('Go2My.Link/public_html/api/v1/index.php'), $found, PREG_SET_ORDER); // Each table entry.

    $handlers = []; // What is found.

    foreach ($found as $entry) // Each route.
    {
        $handlers[$entry[1]] = $entry[2]; // Its function.
    }

    return $handlers; // All of them.
}

/**
 * The names in the first column of a Markdown table of scopes.
 *
 * @param  string $text
 * @return array<int, string>  Sorted.
 */
function g2mlOasUnit_scopeRows(string $text): array
{
    preg_match_all('/^\s*\| `([a-z0-9_-]+:[a-z0-9_-]+)` \|/m', $text, $found); // Rows that start with a scope.
    sort($found[1]); // Same order everywhere.

    return $found[1]; // The names.
}

/**
 * The routes of the front controller, as "METHOD path" => scope and status.
 *
 * @return array<string, array{scope: string|null, status: int, idempotent: bool}>
 */
function g2mlOasUnit_routes(): array
{
    $source = g2mlOasUnit_source('Go2My.Link/public_html/api/v1/index.php'); // The front controller.
    $routes = []; // What is found.

    preg_match_all("/'((?:GET|POST|PUT|DELETE|PATCH) [^']+)' => \\[(.*?)\\]/s", $source, $found, PREG_SET_ORDER); // Each table entry.

    foreach ($found as $entry) // Each route.
    {
        $scope  = null; // Needs none.
        $status = 200; // The usual success.

        if (preg_match("/'scope'\\s*=>\\s*'([^']+)'/", $entry[2], $match) === 1) // It names one.
        {
            $scope = $match[1]; // That scope.
        }

        if (preg_match("/'successStatus'\\s*=>\\s*(\\d+)/", $entry[2], $match) === 1) // It names a status.
        {
            $status = (int) $match[1]; // That status.
        }

        $routes[$entry[1]] = ['scope' => $scope, 'status' => $status, 'idempotent' => preg_match("/'idempotent'\\s*=>\\s*true/", $entry[2]) === 1]; // Keep it.
    }

    return $routes; // Every route.
}

test('#429: the description lists exactly the routes, scopes and success statuses of the code', function (): void // The test runner's case.
{
    $routes     = g2mlOasUnit_routes(); // From the code.
    $operations = g2mlOas_operations(); // From the description.

    assert_true(count($routes) >= 11, 'the search for routes found ' . count($routes)); // Enough routes were found.

    $inCode        = array_keys($routes); // Names.
    $inDescription = array_keys($operations); // Names.
    sort($inCode); // Same order.
    sort($inDescription); // Same order.

    assert_same($inCode, $inDescription, 'routes'); // Neither has one the other lacks.

    foreach ($routes as $name => $route) // Each route.
    {
        assert_same($route['scope'], $operations[$name]['x-required-scope'], $name . ' scope'); // Same permission.
        assert_true(isset($operations[$name]['responses'][(string) $route['status']]), $name . ' success status ' . $route['status']); // The success status is listed.
    }
});

test('#429: docs/API.md lists exactly the routes of the code', function (): void // The test runner's case.
{
    $guide = (string) file_get_contents(dirname(__DIR__, 2) . '/docs/API.md'); // The overview.

    preg_match_all('~^\| `(GET|POST|PUT|DELETE) /api/v1/([^`]+)` \|~m', $guide, $found, PREG_SET_ORDER); // Its table rows.

    $listed = []; // "METHOD path".

    foreach ($found as $row) // Each row.
    {
        $listed[] = $row[1] . ' ' . $row[2]; // As the code writes it.
    }

    $inCode = array_keys(g2mlOasUnit_routes()); // From the code.
    sort($inCode); // Same order.
    sort($listed); // Same order.

    assert_same($inCode, $listed, 'routes in docs/API.md'); // The two lists are the same.
});

test('#429: the scope tables list exactly the scopes a key can be given', function (): void // The test runner's case.
{
    $source = g2mlOasUnit_code('_functions/api_auth.php'); // Where the list is.

    assert_same(1, preg_match('/function g2ml_apiValidScopesList\(\): array\s*\{\s*return \[(.*?)\];/s', $source, $list), 'the scope list'); // The list was found in the code.
    preg_match_all("/'([^']+)'/", $list[1], $scopes); // Each name.

    $inCode = $scopes[1]; // The names.
    sort($inCode); // Same order.

    assert_same($inCode, g2mlOasUnit_scopeRows((string) g2mlOas_spec()['info']['description']), 'openapi.yaml scope table'); // Neither has one the other lacks.
    assert_same($inCode, g2mlOasUnit_scopeRows((string) file_get_contents(dirname(__DIR__, 2) . '/docs/API.md')), 'docs/API.md permission table'); // Nor the overview.
});

test('#429: docs/API.md gives the right number of routes', function (): void // The test runner's case.
{
    $guide = (string) file_get_contents(dirname(__DIR__, 2) . '/docs/API.md'); // The overview.
    $count = count(g2mlOasUnit_routes()); // From the code.

    assert_contains('| **📊 How many routes** | ' . $count . ' |', $guide, 'the table at the top'); // The first place.
    assert_contains('All ' . $count . ', exactly as the code defines them.', $guide, 'above the route tables'); // The second.
});

test('#429: each operation describes the query parameters the handler code reads, and "format"', function (): void // The test runner's case.
{
    // Every read of the query in every handler file must be of a plain, named value.
    foreach (g2mlOasUnit_handlerFiles() as $file) // Each file.
    {
        $code = g2mlOasUnit_code($file); // Without comments.

        assert_same(substr_count($code, '$_GET'), preg_match_all("/\\\$_GET\\['[A-Za-z0-9_]+'\\]/", $code), $file . ' reads $_GET in a way this test cannot follow'); // No computed names.
        assert_same(0, preg_match('/\$_REQUEST|INPUT_GET|QUERY_STRING/', $code), $file . ' reads the query another way'); // No side door.
    }

    $used = []; // Handler functions that some route reaches.

    foreach (g2mlOas_operations() as $name => $operation) // Every operation.
    {
        $handlers = g2mlOasUnit_handlers(); // From the route tables.

        assert_true(isset($handlers[$name]), 'no handler for ' . $name); // It has one.

        $code = g2mlOasUnit_reachable($handlers[$name]); // All that can run for it.

        preg_match_all("/\\\$_GET\\['([A-Za-z0-9_]+)'\\]/", $code, $found); // What it reads.

        $read      = array_values(array_unique(array_merge(['format'], $found[1]))); // Every reply can be asked for as XML.
        $described = []; // Query parameters in the description.
        $used[]    = $code; // Remember what has been looked at.

        foreach ($operation['parameters'] as $parameter) // Each parameter.
        {
            if ($parameter['in'] === 'query') // Only these.
            {
                $described[] = $parameter['name']; // Its name.
            }
        }

        sort($read); // Same order.
        sort($described); // Same order.

        assert_same($read, $described, $name . ' query parameters'); // Same names, nothing more or less.
    }

    $looked = implode("\n", $used); // Everything the routes reach.

    foreach (g2mlOasUnit_handlerFunctions() as $function => $code) // Every handler function.
    {
        if (str_contains($code, '$_GET')) // It reads the query.
        {
            assert_contains('function ' . $function . '(', $looked, $function . ' reads $_GET but no route was seen to use it'); // It is mapped to a route.
        }
    }
});

test('#429: each operation lists the status codes its code can give, and no others', function (): void // The test runner's case.
{
    $routes     = g2mlOasUnit_routes(); // Success statuses.
    $handlers   = g2mlOasUnit_handlers(); // Functions.
    $operations = g2mlOas_operations(); // The description.

    foreach ($routes as $name => $route) // Each route.
    {
        $code = g2mlOasUnit_reachable($handlers[$name]); // All that can run for it.

        // The front controller can give these to any call.
        $expected = [$route['status'], 401, 403, 429, 500, 503]; // Success and the common refusals.

        if (str_starts_with($name, 'POST ') || str_starts_with($name, 'PUT ')) // A body is read.
        {
            $expected[] = 400; // It may not be JSON.
            $expected[] = 413; // It may be over 1 MB (#439).
        }

        if ($route['idempotent']) // It takes an Idempotency-Key (#440).
        {
            $expected[] = 409; // The value can be refused.
        }

        preg_match_all('/new G2mlApiHandlerException\(\s*([^,]+),/', $code, $thrown); // What the handler refuses with.

        foreach ($thrown[1] as $status) // Each refusal.
        {
            assert_same(1, preg_match('/^[0-9]{3}$/', $status), $name . ': a status this test cannot read: ' . $status); // Written as a number.
            $expected[] = (int) $status; // It can happen.
        }

        $expected = array_values(array_unique($expected)); // Once each.
        $listed   = array_map('intval', array_keys($operations[$name]['responses'])); // What is described.
        sort($expected); // Same order.
        sort($listed); // Same order.

        assert_same($expected, $listed, $name . ' status codes'); // Both directions.
    }
});

test('#429: each request body lists exactly the fields the code reads', function (): void // The test runner's case.
{
    $schemas = g2mlOas_spec()['components']['schemas']; // The described bodies.
    $bodies  = [ // Schema => the handler and the variable holding the object.
        'ShortUrlCreateRequest'     => ['g2ml_apiHandleUrlsCreate', 'body'], // A new link.
        'ShortUrlUpdateRequest'     => ['g2ml_apiHandleUrlsUpdate', 'body'], // A change.
        'ShortUrlBulkCreateRequest' => ['g2ml_apiHandleUrlsBulkCreate', 'body'], // The bulk body.
        'ShortUrlBulkCreateItem'    => ['g2ml_apiHandleUrlsBulkCreate', 'item'], // One bulk row.
        'LinkEraseRequest'          => ['g2ml_apiHandleLinkErase', 'body'], // Erasing a link (#447).
    ];

    foreach ($bodies as $schema => [$handler, $variable]) // Each body.
    {
        preg_match_all('/\$' . $variable . "\\['([A-Za-z0-9_]+)'\\]/", g2mlOasUnit_reachable($handler), $found); // What is read from it.

        $read      = array_values(array_unique($found[1])); // Once each.
        $described = array_keys($schemas[$schema]['properties']); // What is described.
        sort($read); // Same order.
        sort($described); // Same order.

        assert_same($read, $described, $schema . ' fields'); // Both directions.
    }
});

test('#440: the operations that take an Idempotency-Key, and only those, describe the header and the replay', function (): void // The test runner's case.
{
    $operations = g2mlOas_operations(); // The description.

    foreach (g2mlOasUnit_routes() as $name => $route) // Each route.
    {
        assert_same($route['idempotent'], isset($operations[$name]['parameters']['Idempotency-Key']), $name . ' Idempotency-Key parameter'); // Described where taken.
        assert_same($route['idempotent'], isset($operations[$name]['responses'][(string) $route['status']]['headers']['Idempotency-Replayed']), $name . ' replay header'); // And the reply header.

        if ($route['idempotent']) // One of them.
        {
            assert_same('header', $operations[$name]['parameters']['Idempotency-Key']['in'], $name); // A header.
        }
    }

    assert_true(g2mlOasUnit_routes()['POST urls']['idempotent'] && g2mlOasUnit_routes()['POST urls/bulk']['idempotent'], 'the two creates'); // Both creates.
});

test('#429: the default "limit" values match the code', function (): void // The test runner's case.
{
    $operations = g2mlOas_operations(); // The description.

    assert_same(1, preg_match('/\$limit = ([0-9]+);/', g2mlOasUnit_reachable('g2ml_apiHandleUrlsList'), $list), 'the list default'); // Found in the code.
    assert_same((int) $list[1], $operations['GET urls']['parameters']['limit']['schema']['default'], 'GET urls limit default'); // The same number.

    foreach (['GET analytics' => 'g2ml_apiHandleAnalyticsSummary', 'GET analytics/{code}' => 'g2ml_apiHandleAnalyticsGet'] as $name => $handler) // Both figure routes.
    {
        assert_same(1, preg_match('/_g2ml_apiAnalyticsValidateLimit\(\$rawLimit, ([0-9]+), ([0-9]+)\)/', g2mlOasUnit_reachable($handler), $numbers), $name . ' default'); // Found in the code.
        assert_same((int) $numbers[1], $operations[$name]['parameters']['limit']['schema']['default'], $name . ' limit default'); // The same number.
        assert_contains('above ' . $numbers[2], $operations[$name]['parameters']['limit']['description'], $name . ' limit cap'); // The cap is written out.
    }
});

test('#429: every stored date in a reply has the date shape, and the single link always carries its dates', function (): void // The test runner's case.
{
    $schemas = g2mlOas_spec()['components']['schemas']; // Every named schema.
    $shape   = '^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$'; // "YYYY-MM-DD HH:MM:SS".
    $names   = ['created_at', 'updated_at', 'start_date', 'end_date', 'click_count_since', 'from', 'to', 'earliestAllowed']; // Fields holding one.
    $count   = 0; // How many were looked at.

    foreach ($schemas as $schema => $rules) // Each schema.
    {
        if (!isset($rules['properties'])) // No fields.
        {
            continue; // Skip.
        }

        if (in_array($schema, ['ShortUrlCreateRequest', 'ShortUrlUpdateRequest', 'ShortUrlBulkCreateItem'], true)) // Sent by a caller, who may write a date in more than one way (#441).
        {
            continue; // Not a reply.
        }

        foreach ($rules['properties'] as $field => $property) // Each field.
        {
            if (in_array($field, $names, true)) // A date.
            {
                assert_true(isset($property['pattern']), $schema . '.' . $field . ' has no pattern'); // A shape is given.
                assert_same($shape, $property['pattern'], $schema . '.' . $field); // The right one.
                $count++; // One more.
            }
        }
    }

    assert_true($count >= 14, 'only ' . $count . ' date fields found'); // None went missing.

    foreach (['start_date', 'end_date'] as $field) // The single link's own two.
    {
        assert_true(in_array($field, $schemas['ShortUrl']['required'], true), 'ShortUrl.' . $field . ' is not listed as always sent'); // The query selects them.
    }
});

test('#429: optional query parameters have no example, so "Try it out" fills in only the stated defaults', function (): void // The test runner's case.
{
    foreach (g2mlOas_operations() as $name => $operation) // Every operation.
    {
        foreach ($operation['parameters'] as $parameter) // Each parameter.
        {
            if ($parameter['in'] !== 'query') // Path values must be filled in anyway.
            {
                continue; // Skip.
            }

            assert_true(!isset($parameter['example']) && !isset($parameter['examples']), $name . ' ?' . $parameter['name'] . ' has an example, which the console would send'); // The console fills a box from an example.
        }

        assert_true(isset($operation['parameters']['format']['schema']['default']), $name . ': format has no default'); // The default is given.
        assert_same('json', $operation['parameters']['format']['schema']['default'], $name . ': format must default to json'); // And it is JSON.
    }
});

test('#429: POST and PUT describe 400 for a body that is not JSON; every operation the common refusals', function (): void // The test runner's case.
{
    foreach (g2mlOas_operations() as $name => $operation) // Every operation.
    {
        $hasBody = str_starts_with($name, 'POST ') || str_starts_with($name, 'PUT '); // The code reads a body for these.

        assert_same($hasBody, isset($operation['responses']['400']), $name . ' 400'); // 400 is listed only where a body is read.

        foreach (['401', '403', '429', '500', '503'] as $status) // Any call can get these.
        {
            assert_true(isset($operation['responses'][$status]), $name . ' ' . $status); // The refusal is listed.
        }
    }
});

test('#429: fixed lists and limits match the code', function (): void // The test runner's case.
{
    $spec    = g2mlOas_spec(); // The description.
    $schemas = $spec['components']['schemas']; // Its schemas.

    assert_same(1, preg_match("/define\\('G2ML_API_BULK_MAX_ITEMS', (\\d+)\\)/", g2mlOasUnit_source('Go2My.Link/public_html/api/v1/handlers/urls_bulk.php'), $bulk), 'the bulk cap'); // The cap as the code defines it.
    assert_same((int) $bulk[1], $schemas['ShortUrlBulkCreateRequest']['properties']['items']['maxItems'], 'bulk cap'); // The same cap is described.

    assert_same(1, preg_match('/\$validBuckets = \[(.*?)\];/', g2mlOasUnit_source('Go2My.Link/public_html/api/v1/handlers/analytics.php'), $buckets), 'the bucket list'); // The list as the code writes it.
    preg_match_all("/'([a-z]+)'/", $buckets[1], $names); // Each bucket.
    assert_same($names[1], $spec['components']['parameters']['AnalyticsBucketParam']['schema']['enum'], 'bucket list'); // The same list is described.

    assert_same(1, preg_match('/function g2ml_analyticsValidDimensions\(\): array\s*\{\s*return \[(.*?)\];/s', g2mlOasUnit_source('_functions/analytics.php'), $dimensions), 'the dimension list'); // The list as the code writes it.
    preg_match_all("/'([A-Za-z]+)'/", $dimensions[1], $names); // Each dimension.
    assert_same($names[1], $spec['components']['parameters']['AnalyticsDimensionParam']['schema']['enum'], 'dimension list'); // The same list is described.

    // The one title column: 255 characters, on a single create, a change and a bulk row.
    foreach (['ShortUrlCreateRequest', 'ShortUrlUpdateRequest', 'ShortUrlBulkCreateItem'] as $name) // Each body.
    {
        assert_true(isset($schemas[$name]['properties']['title']['maxLength']), $name . '.title has no maxLength'); // A limit is given.
        assert_same(255, $schemas[$name]['properties']['title']['maxLength'], $name . '.title maxLength'); // And it is the column's width.
    }
});

test('#429: the description writes out the error shape the code sends', function (): void // The test runner's case.
{
    $fields = array_keys(g2ml_apiErrorBody(400, 'x')['error']); // What an error carries.

    assert_same(1, preg_match('/- \*\*Error:\*\* `([^`]+)`/', (string) g2mlOas_spec()['info']['description'], $line), 'the "Error:" line'); // The line was found.

    foreach ($fields as $field) // Each field.
    {
        assert_contains('"' . $field . '"', $line[1], 'the Error line lacks ' . $field); // The field is written there.
    }
});

test('#439: plain HTTP to the API is refused, not redirected, and both documents say 403 https_required', function (): void // The test runner's case.
{
    // The API exception, the condition and the rule together, none commented out.
    assert_same(1, preg_match('#^RewriteCond %\{REQUEST_URI\} !\^/api/v1\(/\|\$\)\s*\nRewriteCond %\{HTTPS\} off\s*\nRewriteRule [^\n]*https://[^\n]*\[L,R=301\]#m', g2mlOasUnit_source('Go2My.Link/public_html/.htaccess')), 'the redirect rule'); // Everything but the API is redirected.

    foreach (['openapi.yaml' => (string) g2mlOas_spec()['info']['description'], 'docs/API.md' => (string) file_get_contents(dirname(__DIR__, 2) . '/docs/API.md')] as $name => $text) // Both documents.
    {
        assert_contains('`403` `https_required`', $text, $name . ' does not say what plain HTTP gets'); // The refusal.
        assert_true(strpos($text, '`301`') === false, $name . ' still says 301'); // The old answer is gone.
    }

    // The whole file, not only the opening description: replies and schemas too.
    $whole = g2mlOasUnit_source('Go2My.Link/public_html/api/openapi.yaml'); // Every line.
    assert_same(0, preg_match('/\b301\b/', $whole), 'openapi.yaml still says 301'); // No mention of the old answer.
    assert_same(0, preg_match('/web\s+server\s+(redirects|answers\s+itself)/', $whole), 'openapi.yaml still says the web server answers plain HTTP'); // Nor in other words.
});

test('the YAML reader refuses what it would misread: tabs, stray quote marks and odd keys or values', function (): void // The test runner's case.
{
    $bad = [ // Each of these a real YAML reader refuses or reads differently.
        'a line less indented than the block' => "a: |\n    first\n  second\n",
        'a tab in the indent of a later line' => "a: |\n    first\n  \tsecond\n",
        'a tab where the block would end'     => "b:\n  a: |\n    first\n  \tc: 1\n",
        'a stray quote at the end of a key'   => "a': 1\n",
        'a stray quote inside a list entry'   => "a:\n  - b': 1\n",
        'a stray double quote in a key'       => "a\": 1\n",
        'a double quote in a list entry key'  => "a:\n  - b\": 1\n",
        'a tab indenting the first line'      => "\ta: 1\n",
        'a tab indenting a nested key'        => "a:\n  \tb: 1\n",
        'a tab indenting a later key'         => "a: 1\n\tb: 2\n",
        'a tab indenting a list entry'        => "a:\n\t- b\n",
        'a tab indenting a carried-on value'  => "a: one\n  \ttwo\n",
        'a tab-only line in a text block'     => "a: |\n  first\n\t\n  second\n",
        'a list started on the key\'s line'   => "a: - b\n",
        'a one-line map at the top'           => "{a: 1}\n",
        'a space before the colon'            => "a : 1\n",
    ];

    foreach ($bad as $what => $yaml) // Each one.
    {
        $refused = false; // Not yet.

        try // Reading it should fail.
        {
            g2mlOas_parse($yaml); // Read it.
        }
        catch (RuntimeException $error) // As wanted.
        {
            $refused = true; // It was refused.
        }

        assert_true($refused, $what . ' was accepted'); // It must be.
    }

    // YAML allows a tab on a blank line or before a comment outside a text block.
    assert_same(['a' => 1, 'b' => 2], g2mlOas_parse("a: 1\n\t\n\t# note\nb: 2\n")); // Read as written.

    // Blank lines, deeper lines and tabs after the block's indent are all part of the text.
    assert_same(['a' => "first\n\n  \tdeeper\n", "b'c" => 1], g2mlOas_parse("a: |\n  first\n\n    \tdeeper\n\"b'c\": 1\n")); // Read as written.
});
