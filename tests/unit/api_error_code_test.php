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
 * Go2My.Link — Unit tests: every API refusal has a stable name (#360)
 * ============================================================================
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #360
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/web/_functions/api_response.php'; // The code under test.

test('error_code (#360): a refusal with no name of its own gets the one for its status', function (): void
{
    $names = [400 => 'bad_request', 401 => 'unauthorised', 403 => 'forbidden', 404 => 'not_found', 409 => 'conflict', 422 => 'validation_failed', 429 => 'rate_limited', 500 => 'internal_error', 503 => 'service_unavailable', 418 => 'error']; // Status => name.

    foreach ($names as $status => $name) // Each one.
    {
        assert_same($name, g2ml_apiErrorBody($status, 'Invented.')['error']['error_code'], 'status ' . $status); // The name.
    }
});

test('error_code (#360): a given name is used, and details never replace the four fields', function (): void
{
    $error = g2ml_apiErrorBody(409, 'Invented.', 'qr_external_uuid', 'qr_uuid_already_linked', ['code' => 1, 'extra' => 'kept'])['error']; // Try to replace "code".

    assert_same('qr_uuid_already_linked', $error['error_code'], 'the given name'); // Used.
    assert_same(409, $error['code'], 'error.code stays the HTTP status'); // Not replaced.
    assert_same('kept', $error['extra'], 'a new detail is added'); // Added.
});

test('error_code (#360): every name the code uses is listed in the API description', function (): void
{
    $root  = dirname(__DIR__, 2); // The repository.
    $yaml  = (string) file_get_contents($root . '/web/Go2My.Link/public_html/api/openapi.yaml'); // The description.
    $files = glob($root . '/web/Go2My.Link/public_html/api/v1/handlers/*.php'); // The handlers.
    $files[] = $root . '/web/Go2My.Link/public_html/api/v1/index.php'; // The front controller.
    $files[] = $root . '/web/Go2My.Link/_functions/shorturl_create.php'; // Custom code names.
    $found = []; // Names seen in the code.

    foreach ($files as $file) // Each source file.
    {
        $source = (string) file_get_contents($file); // Its text.

        // The names are lower-case words with underscores, at the end of a
        // refusal or set into a variable or array named for the code.
        preg_match_all("/(?:ErrorCode|RateCode|PlanCode|RefusalCode|errorCode)\\s*=\\s*'([a-z_]+)'/", $source, $assigned); // Set into a variable.
        preg_match_all("/(?:'apiCode'|'error_code')\\s*=>\\s*'([a-z_]+)'/", $source, $inArrays); // Set into an array.
        preg_match_all("/(?:HandlerException|ErrorBody)\\([^;]*?,\\s*(?:null|'[a-z_]+'),\\s*'([a-z_]+)'/", $source, $inCalls); // Passed to a refusal.
        preg_match_all("/=>\\s*'([a-z]+_[a-z_]+)',\\s*\\/\\/ [A-Z]/", $source, $inMaps); // The destination name map.
        $found = array_merge($found, $assigned[1], $inArrays[1], $inCalls[1], $inMaps[1]); // All of them.
    }

    $found = array_unique($found); // Once each.
    assert_true(count($found) >= 20, 'the search found too few names: ' . count($found)); // The search works.

    foreach ($found as $name) // Each name.
    {
        assert_contains('| `' . $name . '` |', $yaml, 'openapi.yaml does not list ' . $name); // Listed.
    }
});

test('API description (#358): a link read back carries its short address and QR id', function (): void
{
    $yaml = (string) file_get_contents(dirname(__DIR__, 2) . '/web/Go2My.Link/public_html/api/openapi.yaml'); // The description.

    foreach (['short_url:', 'qr_code_external_uuid:', 'existing_short_code:', 'existing_short_url:'] as $field) // Each new field.
    {
        assert_contains($field, $yaml, $field); // Described.
    }
});
