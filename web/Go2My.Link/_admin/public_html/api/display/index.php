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
 * 🎨 Go2My.Link — Save a Display Choice (Admin Dashboard, #354)
 * ============================================================================
 *
 * POST /api/display/ on admin.go2my.link
 *
 * The dashboard's Display settings page posts to its own address, so the
 * request carries the dashboard's session and security token. This file runs
 * the main site's endpoint, so there is one copy of the logic.
 *
 * Folder depth, counting up from this file: api/display -> api ->
 * public_html (dashboard) -> _admin -> Go2My.Link.
 *
 * @package    Go2My.Link
 * @subpackage ComponentA_Admin
 * @since      v1.0.0 — Launch Hardening (#354)
 * ============================================================================
 */

// Show no PHP errors on screen, even if this file stops before the application
// has started. A signed-in global administrator gets them back later (#319).
if (function_exists('ini_set'))
{
    ini_set('display_errors', '0'); // No errors on screen.
    ini_set('display_startup_errors', '0'); // Nor start-up errors.
}

// Do not name the PHP version in the response headers either.
if (function_exists('header_remove'))
{
    header_remove('X-Powered-By'); // Remove it.
}

// The answer comes from the dashboard: it must not be stored (#213).
$GLOBALS['g2mlAdminArea'] = true;

// The main site's endpoint.
$mainSiteDisplayEndpoint = dirname(__DIR__, 4)
    . DIRECTORY_SEPARATOR . 'public_html'
    . DIRECTORY_SEPARATOR . 'api'
    . DIRECTORY_SEPARATOR . 'display'
    . DIRECTORY_SEPARATOR . 'index.php';

// Both web roots deploy separately, so check it is there.
if (!file_exists($mainSiteDisplayEndpoint))
{
    // Plain error_log(): the application is not loaded yet, and the line holds no personal data (#347).
    error_log('[Go2My.Link] Display endpoint not found at: ' . $mainSiteDisplayEndpoint); // Record it.
    header('Cache-Control: no-store, private'); // Do not store the failure.
    header('Location: /display', true, 303); // Back to the page.
    exit; // Nothing was saved.
}

// Run it.
require $mainSiteDisplayEndpoint;
