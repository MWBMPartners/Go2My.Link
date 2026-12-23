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
 * 📴 Go2My.Link — Offline Page (Admin Dashboard)
 * ============================================================================
 *
 * Served at /offline on the dashboard, for its own service worker (#283). It sets up
 * this site like its front controller does (credentials, component
 * constants, page_init.php), then prints the shared page in
 * web/_includes/offline_page.php.
 *
 * @package    Go2My.Link
 * @subpackage PWA
 * @version    1.0.0
 * @since      v1.0.0 — Launch Hardening (#283)
 * ============================================================================
 */

// Show no PHP errors on screen, even if this file stops before the application
// has started. A signed-in global administrator gets them back later (#319).
if (function_exists('ini_set'))
{
    ini_set('display_errors', '0');
    ini_set('display_startup_errors', '0');
}

// Do not name the PHP version in the response headers either.
if (function_exists('header_remove'))
{
    header_remove('X-Powered-By');
}

// Work out where this component's own credentials file is (two folders up, in .auth).
$componentAuthPath = dirname(__DIR__, 2)
    . DIRECTORY_SEPARATOR . '.auth'
    . DIRECTORY_SEPARATOR . 'auth_creds.php';

// Load the credentials file only when it exists, so a missing file does not stop the page.
if (file_exists($componentAuthPath))
{
    require_once $componentAuthPath;
}

// Say which part of the site this is, for the shared code that follows.
define('G2ML_COMPONENT',        'Admin');
define('G2ML_COMPONENT_NAME',   'Admin Dashboard');
define('G2ML_COMPONENT_DOMAIN', 'admin.go2my.link');

// This entry point stays usable for someone who has not yet accepted the Terms
// (#365, D-095). The Terms check (terms.php) reads this rather than the web
// server's SCRIPT_NAME, which differs between hosts.
define('G2ML_TERMS_GATE_OPEN', true);
// This page exists for when things cannot be reached, and has its own
// fallback words, so it answers without a database too (#292).
define('G2ML_ALLOW_NO_DATABASE', true);
define('G2ML_ROOT', dirname(__DIR__, 3));

// 🩹 If the update button's swap of the site's folders was cut off part-way,
// it is put right before anything from the shared folders is loaded (#384, U7).
if (is_file(G2ML_ROOT . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'switch.json') && is_file(G2ML_ROOT . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'escape' . DIRECTORY_SEPARATOR . 'guard.php')) // Rare: a swap's journal is there.
{
    require_once G2ML_ROOT . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'escape' . DIRECTORY_SEPARATOR . 'guard.php'; // Kept outside the release folders by the switch; stops this request if the shared folders are not in place.
}

require_once G2ML_ROOT . DIRECTORY_SEPARATOR . '_includes' . DIRECTORY_SEPARATOR . 'page_init.php';
require G2ML_ROOT . DIRECTORY_SEPARATOR . '_includes' . DIRECTORY_SEPARATOR . 'offline_page.php';
