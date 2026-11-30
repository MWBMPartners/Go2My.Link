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
 * 🎨 Go2My.Link — The display choice on the two API documentation pages
 * ============================================================================
 *
 * Used by /api/docs/ (Redoc, D-097) and /api/docs/swagger/. Neither page
 * starts the whole application. Require this at the top level of the page,
 * before anything is printed. It sends the "never store" header and sets
 * $g2mlThemeAttribute: the data-bs-theme and data-g2ml-* attributes for the
 * <html> element.
 *
 * @package    Go2My.Link
 * @subpackage Includes
 * @since      #354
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

/**
 * Whether there may be a stored session for this ID.
 *
 * False only when PHP keeps sessions as files, the folder can be seen, and the
 * file is not there. Whenever that cannot be told (another way of storing
 * sessions, or a folder this script may not look at), the answer is true and
 * the session is opened as before.
 *
 * @param  string $handler   PHP's session.save_handler setting.
 * @param  string $savePath  PHP's session.save_path: "folder", "depth;folder",
 *                           "depth;mode;folder", or empty for the system's
 *                           temporary folder.
 * @param  string $id        A session ID of letters, digits, commas and dashes.
 * @return bool
 */
function g2ml_apiDocsSessionMayExist(string $handler, string $savePath, string $id): bool
{
    if ($handler !== 'files') // Not stored as files.
    {
        return true; // Cannot be told.
    }

    $parts  = explode(';', $savePath); // Depth and mode come before the folder.
    $folder = $parts[count($parts) - 1]; // The folder is last.
    $depth  = 0; // Files directly in the folder.

    if (count($parts) > 1) // A depth was given.
    {
        $depth = (int) $parts[0]; // How many sub-folders deep.
    }

    if ($folder === '') // Not set.
    {
        $folder = sys_get_temp_dir(); // PHP then uses the temporary folder.
    }

    // "@": a folder outside the allowed paths gives a warning as well as false.
    if (!@is_dir($folder)) // The folder cannot be seen.
    {
        return true; // Cannot be told.
    }

    if (strlen($id) < $depth) // Too short to name its sub-folders.
    {
        return false; // PHP could not have stored it.
    }

    for ($level = 0; $level < $depth; $level++) // One sub-folder for each of the first characters.
    {
        $folder .= DIRECTORY_SEPARATOR . $id[$level]; // Go down one.
    }

    return @is_file($folder . DIRECTORY_SEPARATOR . 'sess_' . $id); // PHP's name for the file.
}

// ============================================================================
// 🎨 Theme preference — the shared display reading, server-side
// ============================================================================
// On the live copy this page does not start the whole application (no database connection and no
// settings lookup), so it stays renderable when the database is down. It loads
// only the functions needed to read the display choice, and reads the session
// without changing it. Without settings, a consent given under a newer policy
// version than "1.0" is not recognised, and the page then follows the device.
// ============================================================================
$g2mlThemePreference = 'auto'; // Follow the device.

// The other three choices, until a saved one is read.
$g2mlContrast = 'auto';     // Follow the device.
$g2mlPalette  = 'standard'; // The usual colours.
$g2mlMotion   = 'auto';     // Follow the device.

// The page's content depends on the visitor's choice, so it is never stored.
header('Cache-Control: no-store, private'); // No copy is kept.

// The folder of the shared functions.
$g2mlFunctions = dirname(__DIR__) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR; // web/_functions/.

// The files the shared display reading needs; none of them connects to anything.
$g2mlNeeded = ['environment.php', 'dnt.php', 'cookie_consent.php', 'display.php']; // Copy name, permission, reading.

// Whether every file is there.
$g2mlAllThere = true; // Until one is missing.

// Check each one before loading any.
foreach ($g2mlNeeded as $g2mlFile) // Each file.
{
    // A missing file stops the reading.
    if (!is_file($g2mlFunctions . $g2mlFile)) // Not on disk.
    {
        $g2mlAllThere = false; // Follow the device.
    }
}

// Without the files the page follows the device.
if ($g2mlAllThere) // Safe to load.
{
    // Load them.
    foreach ($g2mlNeeded as $g2mlFile) // Each file.
    {
        require_once $g2mlFunctions . $g2mlFile; // Functions only.
    }

    // The cookie names differ on test copies. page_init.php normally answers
    // which copy is running; this page does not load it, so it asks the same
    // question here, in the same way.
    if (!function_exists('g2ml_getEnvironment')) // Not already answered.
    {
        /**
         * The running copy: 'alpha', 'beta', 'rc', 'local' or 'production'.
         *
         * @return string
         */
        function g2ml_getEnvironment(): string // Which copy is running.
        {
            $hostname = 'localhost'; // When no address was sent.

            if (isset($_SERVER['HTTP_HOST']) && is_string($_SERVER['HTTP_HOST'])) // An address was sent.
            {
                $hostname = $_SERVER['HTTP_HOST']; // The address asked for.
            }

            return g2ml_resolveEnvironment(g2ml_currentCopyChannel(), $hostname); // Folder first, then address.
        }
    }

    // The sign-in cookie's name on this copy.
    $g2mlSessionName = g2ml_sessionCookieName(g2ml_getEnvironment()); // Differs on test copies.

    // Where the application keeps its sessions. A copy whose session.php moves
    // them to its own folder (g2ml_sessionStorageSetUp) must be asked the same
    // way here, as page_init.php asks it for the main site, or the visitor's
    // session would be looked for in the wrong place.
    $g2mlSessionLibrary = $g2mlFunctions . 'session.php'; // The session functions.

    if (is_file($g2mlSessionLibrary)) // Present.
    {
        require_once $g2mlSessionLibrary; // Functions only.
    }

    if (function_exists('g2ml_sessionStorageSetUp') && function_exists('g2ml_sessionIdleSeconds')) // This copy has its own session folder.
    {
        $g2mlWebFolder = dirname(__DIR__); // The copy's web/ folder.
        g2ml_sessionStorageSetUp($g2mlWebFolder . DIRECTORY_SEPARATOR . '_sessions', g2ml_sessionIdleSeconds()); // The same folder and times.
    }

    // A visitor who sent that cookie may have a choice held on the server. The
    // session is opened only when it exists: opening an ID that has no session
    // (an old or made-up cookie) would leave a new, empty session file behind.
    if (isset($_COOKIE[$g2mlSessionName]) && is_string($_COOKIE[$g2mlSessionName]) && preg_match('/\A[A-Za-z0-9,-]{1,128}\z/', $_COOKIE[$g2mlSessionName]) === 1 && session_status() === PHP_SESSION_NONE // A well-formed ID only.
        && g2ml_apiDocsSessionMayExist((string) ini_get('session.save_handler'), (string) session_save_path(), $_COOKIE[$g2mlSessionName])) // And a session to read.
    {
        session_name($g2mlSessionName); // The site's session, not PHP's default.
        session_id($_COOKIE[$g2mlSessionName]); // The visitor's own.
        session_start([ // Open it.
            'read_and_close'  => true, // Read only, and hold no lock.
            'use_cookies'     => 0,    // This page never sets or changes the cookie.
            'use_strict_mode' => 1,    // An unknown ID is not adopted.
            'cache_limiter'   => '',   // The cache header above stands.
        ]);
    }

    // Account, then an allowed cookie, then the session, then the device.
    $g2mlSettings        = g2ml_displayChoice()['settings']; // All four settings.
    $g2mlThemePreference = $g2mlSettings['scheme'];   // 'auto', 'light' or 'dark'.
    $g2mlContrast        = $g2mlSettings['contrast']; // 'auto' or 'more'.
    $g2mlPalette         = $g2mlSettings['colours'];  // 'standard' or 'cvd'.
    $g2mlMotion          = $g2mlSettings['motion'];   // 'auto' or 'reduce'.
}

// For an explicit 'light' or 'dark' choice we stamp the attribute so the
// choice wins outright. For 'auto' we deliberately stamp nothing, which lets
// the stylesheet's prefers-color-scheme rules decide.
$g2mlThemeAttribute = ''; // Nothing until built.

if ($g2mlThemePreference === 'light' || $g2mlThemePreference === 'dark') // An explicit choice.
{
    $g2mlThemeAttribute = ' data-bs-theme="' . htmlspecialchars($g2mlThemePreference, ENT_QUOTES, 'UTF-8') . '"'; // Light or dark.
}

// The other three are always printed; every value comes from a fixed list.
$g2mlThemeAttribute .= ' data-g2ml-contrast="' . htmlspecialchars($g2mlContrast, ENT_QUOTES, 'UTF-8') . '"' // Contrast.
    . ' data-g2ml-palette="' . htmlspecialchars($g2mlPalette, ENT_QUOTES, 'UTF-8') . '"' // Colours.
    . ' data-g2ml-motion="' . htmlspecialchars($g2mlMotion, ENT_QUOTES, 'UTF-8') . '"'; // Movement.
