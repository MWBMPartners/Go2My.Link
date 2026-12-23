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
 * 🎨 Go2My.Link — Save a Display Choice (#354)
 * ============================================================================
 *
 * POST /api/display/
 *
 * The Display settings page's form: _csrf_token, and any of scheme, contrast,
 * colours and motion. A setting that is not sent, or has an unknown value,
 * stays as it is. Every answer is a 303 back to a page on the same host (the
 * Display settings page when the browser names none). No sign-in is needed.
 *
 * @package    Go2My.Link
 * @subpackage API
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

// This file belongs to the main site.
define('G2ML_COMPONENT', 'A');
define('G2ML_COMPONENT_NAME', 'Main Website');
define('G2ML_COMPONENT_DOMAIN', 'go2my.link');

// This entry point stays usable for someone who has not yet accepted the Terms
// (#365, D-095). The Terms check (terms.php) reads this rather than the web
// server's SCRIPT_NAME, which differs between hosts.
define('G2ML_TERMS_GATE_OPEN', true);

// api/display/index.php -> public_html -> Go2My.Link -> web
define('G2ML_ROOT', dirname(__DIR__, 4));

// 🩹 If the update button's swap of the site's folders was cut off part-way,
// it is put right before anything from the shared folders is loaded (#384, U7).
if (is_file(G2ML_ROOT . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'switch.json') && is_file(G2ML_ROOT . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'escape' . DIRECTORY_SEPARATOR . 'guard.php')) // Rare: a swap's journal is there.
{
    require_once G2ML_ROOT . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'escape' . DIRECTORY_SEPARATOR . 'guard.php'; // Kept outside the release folders by the switch; stops this request if the shared folders are not in place.
}

// The database details.
$authCredsPath = G2ML_ROOT . DIRECTORY_SEPARATOR . '_auth_keys' . DIRECTORY_SEPARATOR . 'auth_creds.php';

// Load them when the file is there.
if (file_exists($authCredsPath))
{
    require_once $authCredsPath; // Constants only.
}

// Functions, session and settings.
require_once G2ML_ROOT . DIRECTORY_SEPARATOR . '_includes' . DIRECTORY_SEPARATOR . 'page_init.php';

// The answer must never be stored: it sets a personal choice.
header('Cache-Control: no-store, private');

// Where to go back to when the browser does not say.
$returnTo = '/display';

// A page address was sent with the request.
if (isset($_SERVER['HTTP_REFERER'], $_SERVER['HTTP_HOST']) && is_string($_SERVER['HTTP_REFERER']) && is_string($_SERVER['HTTP_HOST']))
{
    $safePath = g2ml_safeSameHostReturnPath($_SERVER['HTTP_REFERER'], $_SERVER['HTTP_HOST']); // A path on this host, or "/".

    // "/" is also the refusal answer, so the Display page is kept instead.
    if ($safePath !== '/')
    {
        $returnTo = $safePath; // Back to that page.
    }
}

// Only a posted form saves anything.
if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST')
{
    header('Location: /display', true, 303); // Show the page with the form.
    exit; // Nothing else to do.
}

// The form's security token.
$csrfToken = '';

// A token that is not text counts as no token.
if (isset($_POST['_csrf_token']) && is_string($_POST['_csrf_token']))
{
    $csrfToken = $_POST['_csrf_token']; // As sent.
}

// A wrong or old token saves nothing.
if (!g2ml_validateCSRFToken($csrfToken, 'display_choice'))
{
    logActivity('csrf_failure', 'error', 403, [
        'logData' => ['endpoint' => 'api/display'], // Which address refused it.
    ]);
    g2ml_flashSet('display', 'expired'); // Say so on the page.
    header('Location: ' . $returnTo, true, 303); // Back again.
    exit; // Nothing is saved.
}

// Start from what is shown now, so a setting without a control is kept.
$settings = g2ml_displayChoice()['settings'];

// Take each setting that was sent with an allowed value.
foreach (g2ml_displayOptions() as $setting => $values)
{
    // Unknown values and lists are ignored.
    if (isset($_POST[$setting]) && in_array($_POST[$setting], $values, true))
    {
        $settings[$setting] = $_POST[$setting]; // The new value.
    }
}

// Save it and leave a message for the page.
g2ml_flashSet('display', g2ml_displaySave($settings));

// Back to the page.
header('Location: ' . $returnTo, true, 303);
exit;
