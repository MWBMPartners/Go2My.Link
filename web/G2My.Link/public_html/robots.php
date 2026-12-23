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
 * 🤖 Go2My.Link — Dynamic robots.txt Handler (Component B)
 * ============================================================================
 *
 * Generates robots.txt dynamically based on system settings. Short URL
 * domains should generally block crawlers (short codes are not content)
 * while allowing the homepage.
 *
 * Settings:
 *   - indexer.allow_robots_txt  — Whether to serve robots.txt (else 404)
 *   - indexer.block_suspicious  — Whether to explicitly block bad bots
 *
 * 📖 Reference: https://www.robotstxt.org/robotstxt.html
 *
 * @package    Go2My.Link
 * @subpackage ComponentB
 * @author     MWBM Partners Ltd (MWservices)
 * @version    0.4.0
 * @since      Phase 3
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

// ============================================================================
// 📦 Bootstrap — Minimal application loading
// ============================================================================

// Where this component's shared database settings file would be.
$componentAuthPath = dirname(__DIR__)
    . DIRECTORY_SEPARATOR . '.auth'
    . DIRECTORY_SEPARATOR . 'auth_creds.php';

// Load the settings file only when it exists, so a missing file does not stop the page.
if (file_exists($componentAuthPath))
{
    require_once $componentAuthPath;
}

define('G2ML_COMPONENT',        'B');
define('G2ML_COMPONENT_NAME',   'Shortlink Redirect');
define('G2ML_COMPONENT_DOMAIN', 'g2my.link');
// Has its own defaults, so it answers without a database too. A 503 on
// robots.txt can make search engines stop visiting altogether (#292).
define('G2ML_ALLOW_NO_DATABASE', true);
define('G2ML_ROOT', dirname(__DIR__, 2));

// 🩹 If the update button's swap of the site's folders was cut off part-way,
// it is put right before anything from the shared folders is loaded (#384, U7).
if (is_file(G2ML_ROOT . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'switch.json') && is_file(G2ML_ROOT . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'escape' . DIRECTORY_SEPARATOR . 'guard.php')) // Rare: a swap's journal is there.
{
    require_once G2ML_ROOT . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'escape' . DIRECTORY_SEPARATOR . 'guard.php'; // Kept outside the release folders by the switch; stops this request if the shared folders are not in place.
}

require_once G2ML_ROOT
    . DIRECTORY_SEPARATOR . '_includes'
    . DIRECTORY_SEPARATOR . 'page_init.php';

// ============================================================================
// 🤖 Generate robots.txt
// ============================================================================

// Check if robots.txt serving is enabled
$allowRobots = getSetting('indexer.allow_robots_txt', true);

// When the setting switches robots.txt off, answer as if the file does not exist.
if (!$allowRobots)
{
    http_response_code(404);
    exit;
}

// Set content type for plain text
// 📖 Reference: https://www.php.net/manual/en/function.header.php
header('Content-Type: text/plain; charset=UTF-8');
header('Cache-Control: public, max-age=86400'); // Cache for 24 hours

// ============================================================================
// 📋 Default rules — block crawling of short code paths
// ============================================================================
// Short codes are redirect endpoints, not crawlable content.
// Allow the homepage only.
// ============================================================================

// Print the rules for every crawler: keep out of every path except the homepage.
echo 'User-agent: *' . PHP_EOL;
echo 'Disallow: /' . PHP_EOL;
echo 'Allow: /$' . PHP_EOL;
echo PHP_EOL;

// ============================================================================
// 🚫 Block suspicious bots (if enabled)
// ============================================================================
// Known aggressive crawlers that can generate excessive load on redirect
// engines. These bots typically ignore Disallow rules, but explicit blocking
// provides an additional signal and may help with log analysis.
//
// 📖 Reference: https://www.robotstxt.org/db.html
// ============================================================================

// Read the setting that switches the extra block list on or off.
$blockSuspicious = getSetting('indexer.block_suspicious', false);

// Only when the setting is on, print one block rule for each crawler in the list.
if ($blockSuspicious)
{
    // The names of the crawlers to block.
    $suspiciousBots = [
        'AhrefsBot',
        'SemrushBot',
        'MJ12bot',
        'DotBot',
        'BLEXBot',
        'PetalBot',
        'YandexBot',
        'Bytespider',
    ];

    // A heading line so a person reading the file knows why the rules follow.
    echo '# Block suspicious/aggressive bots' . PHP_EOL;

    // One rule per crawler: its name, a ban on every path, then a blank line.
    foreach ($suspiciousBots as $bot)
    {
        echo 'User-agent: ' . $bot . PHP_EOL;
        echo 'Disallow: /' . PHP_EOL;
        echo PHP_EOL;
    }
}

// ============================================================================
// 🗺️ Sitemap reference (Component A, not B)
// ============================================================================
// Point crawlers at the sitemap, which is kept on the main website.
echo '# Sitemap on the main website' . PHP_EOL;
echo 'Sitemap: https://go2my.link/sitemap.xml' . PHP_EOL;

// Stop here so nothing else is added to the file.
exit;
