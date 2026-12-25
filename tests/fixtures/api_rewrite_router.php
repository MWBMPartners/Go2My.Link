<?php
/**
 * Copyright (c) 2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * Router for PHP's built-in server: does what .htaccess does for /api/v1/..., so
 * that tests/integration/zz_api_example_442_test.php can run the example
 * against addresses of the real shape. The document root is the site's
 * public_html.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #442
 */

declare(strict_types=1); // Strict types.

$g2mlRouterPath = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH); // The address without the query.

if (preg_match('#^/api/v1/(.*)$#', $g2mlRouterPath, $g2mlRouterRoute) !== 1) // Not an API call.
{
    return false; // Serve it as usual.
}

$_GET['_apiroute'] = $g2mlRouterRoute[1]; // As the rewrite rule passes it.
$_SERVER['HTTPS']  = 'on'; // The built-in server has no HTTPS; say it has, as the real web server would.

require $_SERVER['DOCUMENT_ROOT'] . '/api/v1/index.php'; // The front controller.
