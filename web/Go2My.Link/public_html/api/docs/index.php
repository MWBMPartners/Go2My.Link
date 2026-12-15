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
 * 📖 Go2My.Link — Public API Documentation (Redoc 3.3.0, #75, #421)
 * ============================================================================
 *
 * Self-hosted, unauthenticated static documentation page for the versioned
 * public API (/api/v1/*). Renders web/Go2My.Link/public_html/api/openapi.yaml
 * with a copy of Redoc 3.3.0 kept on this site — vendor/redoc.standalone.js,
 * loaded by init.js as a JavaScript module (D-151) — so this page has NO
 * dependency on any external CDN for its scripts, styles, pictures or data: it
 * makes no outside request at all (D-152).
 *
 * On the live copy this page uses no database. The one thing that differs from
 * visitor to visitor is the display choice (#354, D-097): the page reads it as
 * the Swagger page does (web/_includes/api_docs_display.php), reading the
 * session without changing it, and is never stored. Its colours are in
 * redoc-theme.css, which sets Redoc's own colour names directly. That sheet
 * also holds the accessibility fixes for the viewer (#337): the focus ring and
 * the 24 pixel expand buttons. init.js gives Redoc's drop-down buttons names
 * that include their visible words, lets the search box be reached with the
 * keyboard, keeps Redoc's saved settings in memory rather than in the browser
 * (the cookie policy promises nothing is stored there) and turns off Redoc's
 * usage reporting.
 *
 * CSP: the component's site-wide Content-Security-Policy (see the parent
 * public_html/.htaccess) does not permit the style-src 'unsafe-inline'
 * behaviour Redoc needs (it writes its styles into the page as it runs).
 * Rather than weaken the site-wide policy, .htaccess in THIS directory only
 * relaxes the policy for paths under /api/docs/ — every script, style and data
 * file it uses remains same-origin ('self'). Redoc 3 needs no background
 * worker, so the blob: worker allowance Redoc 2 needed is gone and workers are
 * refused outright. No outside host is named anywhere: Redoc's own logo, which
 * it would fetch from Redocly's server, is blocked (D-152).
 *
 * There is a second view of the very same specification file next door, at
 * /api/docs/swagger/. That one is Swagger UI: an interactive console where a
 * developer pastes in an API key and sends real requests. This page is the
 * reference manual — better for reading the API end to end and comparing
 * schemas side by side. Both load /api/openapi.yaml, so the two can never
 * disagree with each other. The slim bar at the top of the page links across.
 *
 * @package    Go2My.Link
 * @subpackage API
 * @author     MWBM Partners Ltd (MWservices)
 * @version    2.0.0
 * @since      v1.1.0 — Phase 7 (#75)
 *
 * 📖 References:
 *     - OpenAPI spec:  web/Go2My.Link/public_html/api/openapi.yaml
 *     - Redoc:         https://github.com/Redocly/redoc
 *     - Scoped CSP:    web/Go2My.Link/public_html/api/docs/.htaccess
 *     - Sister page:   web/Go2My.Link/public_html/api/docs/swagger/index.php
 * ============================================================================
 */

// ============================================================================
// 🚧 Only named people may use a test copy (#357, D-087)
// ============================================================================
// This page does not start the application. On a test copy this does, so
// that only someone allowed to use that copy gets the page: a removed person
// is refused at once. On the live copy it does nothing.
// ============================================================================
$g2mlGateSite = 'main'; // Which site this page belongs to.
require_once dirname(__DIR__, 4) . DIRECTORY_SEPARATOR . '_includes' . DIRECTORY_SEPARATOR . 'test_gate_standalone.php'; // The check.

// The visitor's display choice; sets $g2mlThemeAttribute (#354, D-097).
require_once dirname(__DIR__, 4) . DIRECTORY_SEPARATOR . '_includes' . DIRECTORY_SEPARATOR . 'api_docs_display.php'; // Reads the choice.

// The two files' ages, added to their addresses so a new upload is fetched at once.
$g2mlDocsStyleVersion  = (int) filemtime(__DIR__ . DIRECTORY_SEPARATOR . 'redoc-theme.css'); // The sheet.
$g2mlDocsScriptVersion = (int) filemtime(__DIR__ . DIRECTORY_SEPARATOR . 'init.js'); // The script.
?>
<!DOCTYPE html>
<html lang="en-GB"<?php echo $GLOBALS['g2mlThemeAttribute']; // Fixed values only; made by api_docs_display.php, read from the page's own variables because the checker cannot follow that include. ?>>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Go2My.Link — API Documentation</title>
    <meta name="description" content="Interactive OpenAPI 3.1 reference for the Go2My.Link public API (/api/v1/*).">
    <meta name="robots" content="index, follow">
    <link rel="icon" type="image/png" href="/favicon.png">
    <link rel="stylesheet" type="text/css" href="/api/docs/redoc-theme.css?v=<?php echo $g2mlDocsStyleVersion; // Changes with the file. ?>">
</head>
<body>
    <nav class="g2ml-docs-nav" aria-label="API documentation views">
        <a href="/api/docs/swagger/">⚙️ Try the API (Swagger UI console)</a>
        <a href="/api/openapi.yaml" download="go2my-link-openapi.yaml">⬇️ Download the specification</a>
    </nav>

    <div id="g2ml-api-docs-container">
        <p id="g2ml-api-docs-loading">Loading the Go2My.Link API documentation…</p>
    </div>

    <noscript>
        <p class="g2ml-docs-noscript">This reference manual needs JavaScript. You can read the <a href="/api/openapi.yaml">API specification (/api/openapi.yaml)</a> without it.</p>
    </noscript>

    <script type="module" src="/api/docs/init.js?v=<?php echo $g2mlDocsScriptVersion; // Changes with the file. ?>"></script>
</body>
</html>
