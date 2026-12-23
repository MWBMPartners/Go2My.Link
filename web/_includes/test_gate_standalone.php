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
 * 🚧 Go2My.Link — The test-site gate for pages that do not start the
 *    application (#357, D-087, D-091)
 * ============================================================================
 *
 * The API reference pages and the holding pages do not load page_init.php. On a
 * test copy only, this file loads it, so that the full check runs: a person who
 * has been removed gets the gate, not the page, even while their browser still
 * holds the hidden pass. If the database cannot be reached the page is refused.
 * On the live copy, a custom address and local development this file loads the
 * rule, finds nothing to gate, and does nothing else.
 *
 * Required at the top level of the page (not inside a function), after setting
 * $g2mlGateSite to 'main', 'short' or 'links'.
 *
 * @package    Go2My.Link
 * @subpackage Includes
 * @since      #357
 * ============================================================================
 */

// Direct access guard: compares the real resolved paths (#198).
$g2mlGuardScriptPath = ''; // Empty until read.

if (isset($_SERVER['SCRIPT_FILENAME']) && is_string($_SERVER['SCRIPT_FILENAME'])) // The script being run is known.
{
    $g2mlGuardScriptPath = $_SERVER['SCRIPT_FILENAME']; // Its path.
}

if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__)) // This file was asked for directly.
{
    header('Location: https://go2my.link'); // Send the visitor away.
    exit; // Nothing else runs.
}

unset($g2mlGuardScriptPath); // Tidy up.

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'test_gate.php'; // The rule.

// g2ml_serverLog(): the server's log, with e-mail addresses masked (#347).
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'log_redaction.php'; // Logging.

$g2mlGateHost = ''; // The address asked for, once read.

if (isset($_SERVER['HTTP_HOST']) && is_string($_SERVER['HTTP_HOST'])) // An address was sent.
{
    $g2mlGateHost = $_SERVER['HTTP_HOST']; // Read it.
}

if (g2ml_testGateCopyFor(g2ml_copyChannel(dirname(__DIR__)), $g2mlGateHost, PHP_SAPI) !== null) // A gated test copy.
{
    // Which site this page belongs to, for the application's start-up.
    $g2mlGateSites = [ // site => component, name, domain.
        'main'  => ['A', 'Main Website', 'go2my.link'],  // go2my.link.
        'short' => ['B', 'Short Links', 'g2my.link'],    // g2my.link.
        'links' => ['C', 'LinksPage', 'lnks.page'],      // lnks.page.
    ];

    if (!isset($g2mlGateSite) || !isset($g2mlGateSites[$g2mlGateSite])) // Not said.
    {
        $g2mlGateSite = 'main'; // The main site.
    }

    define('G2ML_COMPONENT', $g2mlGateSites[$g2mlGateSite][0]); // The component.
    define('G2ML_COMPONENT_NAME', $g2mlGateSites[$g2mlGateSite][1]); // Its name.
    define('G2ML_COMPONENT_DOMAIN', $g2mlGateSites[$g2mlGateSite][2]); // Its domain.
    define('G2ML_ROOT', dirname(__DIR__)); // The web folder.

    $g2mlGateCredentials = G2ML_ROOT . DIRECTORY_SEPARATOR . '_auth_keys' . DIRECTORY_SEPARATOR . 'auth_creds.php'; // The database sign-in.

    if (is_file($g2mlGateCredentials)) // Present.
    {
        require_once $g2mlGateCredentials; // Load it.
    }
    else
    {
        // Without it nothing can be checked, so nothing is shown.
        g2ml_serverLog('[Go2My.Link] CRITICAL: auth_creds.php not found, so a test-site page was refused (#357).'); // Say so.
        http_response_code(503); // Try again later.
        header('Content-Type: text/plain; charset=UTF-8'); // A line of text.
        header('Cache-Control: no-store, private'); // Never stored.
        header('X-Robots-Tag: noindex, nofollow'); // Never indexed.
        echo 'Service Unavailable'; // The line.
        exit; // Nothing else runs.
    }

    // These pages only inform and act for nobody, so someone who has not yet
    // accepted the Terms is not held back from them (#365). A copy may have no
    // acceptance page at the address they are served from.
    if (!defined('G2ML_TERMS_GATE_OPEN')) // Not already said.
    {
        define('G2ML_TERMS_GATE_OPEN', true); // Open to every signed-in person.
    }

    require_once __DIR__ . DIRECTORY_SEPARATOR . 'page_init.php'; // The start-up; the gate runs at its end.
}

unset($g2mlGateHost); // Tidy up.
