/**
 * Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * ============================================================================
 * 🎨 Go2My.Link — Theme Follower
 * ============================================================================
 *
 * The server prints the visitor's display choice on the <html> element (#354).
 * This script has two jobs left:
 *   - when the colour scheme is "auto", follow the device as it changes;
 *   - delete the theme that older releases stored in local storage.
 * It stores nothing. The choice is made on the Display settings page, which
 * works without JavaScript.
 *
 * @package    Go2My.Link
 * @subpackage JavaScript
 * @author     MWBM Partners Ltd (MWservices)
 * @since      Phase 3 (storage removed #354)
 *
 * Reference: https://getbootstrap.com/docs/5.3/customize/color-modes/
 * ============================================================================
 */

'use strict'; // Strict mode.

(function ()
{
    var page = document.documentElement; // The element holding the choice.

    try
    {
        localStorage.removeItem('g2ml-theme'); // Older releases stored the theme here.
    }
    catch (e) // Reached when storage is blocked.
    {
        // Blocked storage holds nothing to delete.
    }

    // A chosen light or dark does not follow the device.
    if (page.getAttribute('data-g2ml-theme-pref') !== 'auto')
    {
        return; // Nothing to follow.
    }

    // A very old browser cannot say what the device asks for.
    if (!window.matchMedia)
    {
        return; // The page stays as drawn.
    }

    var query = window.matchMedia('(prefers-color-scheme: dark)'); // The device's setting.

    /**
     * Draw the page in the device's colour scheme.
     */
    function follow()
    {
        var theme = 'light'; // Unless the device asks for dark.

        if (query.matches) // The device asks for dark.
        {
            theme = 'dark'; // Dark.
        }

        page.setAttribute('data-bs-theme', theme); // Bootstrap redraws.
    }

    follow(); // Now.

    if (query.addEventListener) // Older browsers cannot report changes.
    {
        query.addEventListener('change', follow); // When the device changes.
    }
})();
