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
 * written today. If the route tables or $_GET reads are written some other
 * way, these tests fail and need updating. What replies really look like is
 * checked by tests/integration/zz_openapi_contract_429_test.php.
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
 * The routes of the front controller, as "METHOD path" => scope and status.
 *
 * @return array<string, array{scope: string|null, status: int}>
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

        $routes[$entry[1]] = ['scope' => $scope, 'status' => $status]; // Keep it.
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

test('#429: every scope a key can be given is described', function (): void // The test runner's case.
{
    $source = g2mlOasUnit_source('_functions/api_auth.php'); // Where the list is.

    assert_same(1, preg_match('/function g2ml_apiValidScopesList\(\): array\s*\{\s*return \[(.*?)\];/s', $source, $list), 'the scope list'); // The list was found in the code.
    preg_match_all("/'([a-z]+:[a-z]+)'/", $list[1], $scopes); // Each name.

    $description = (string) g2mlOas_spec()['info']['description']; // Where the table is.

    foreach ($scopes[1] as $scope) // Each one.
    {
        assert_contains('| `' . $scope . '` |', $description, 'scope table lacks ' . $scope); // The scope has a table row.
    }
});

test('#429: each operation describes the query parameters its handler reads, and "format"', function (): void // The test runner's case.
{
    $handlers = [ // Operation => the functions that read its query.
        'GET urls'             => [['urls.php', 'g2ml_apiHandleUrlsList']], // The list takes its filters itself.
        'GET analytics'        => [['analytics.php', 'g2ml_apiHandleAnalyticsSummary'], ['analytics.php', '_g2ml_apiAnalyticsResolveRange']], // The summary also reads the dates.
        'GET analytics/{code}' => [['analytics.php', 'g2ml_apiHandleAnalyticsGet'], ['analytics.php', '_g2ml_apiAnalyticsResolveRange']], // So does the one-link route.
    ];

    foreach (g2mlOas_operations() as $name => $operation) // Every operation.
    {
        $read = ['format']; // Every reply can be asked for as XML.

        if (isset($handlers[$name])) // It reads more.
        {
            foreach ($handlers[$name] as [$file, $function]) // Each function.
            {
                $source = g2mlOasUnit_source('Go2My.Link/public_html/api/v1/handlers/' . $file); // Its file.

                assert_same(1, preg_match('/^function ' . $function . '\(.*?^\}/ms', $source, $body), 'finding ' . $function); // Find that function's text.
                preg_match_all("/\\\$_GET\\['([a-z_]+)'\\]/", $body[0], $found); // What it reads.

                $read = array_merge($read, $found[1]); // Add them.
            }
        }

        $read      = array_values(array_unique($read)); // Once each.
        $described = []; // Query parameters in the description.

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
});

test('#429: optional query parameters have no example, so "Try it out" sends only what the visitor types', function (): void // The test runner's case.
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

test('#429: plain HTTP is redirected by the web server, and both documents say 301', function (): void // The test runner's case.
{
    assert_contains('[L,R=301]', g2mlOasUnit_source('Go2My.Link/public_html/.htaccess'), 'the redirect rule'); // The web server's rule.
    assert_contains('`301`', (string) g2mlOas_spec()['info']['description'], 'openapi.yaml does not say 301'); // The description says so.
    assert_contains('`301`', (string) file_get_contents(dirname(__DIR__, 2) . '/docs/API.md'), 'docs/API.md does not say 301'); // So does the overview.
});
