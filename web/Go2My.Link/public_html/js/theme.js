/**
 * Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * ============================================================================
 * 🎨 Go2My.Link — Theme Controller (Dark/Light Mode)
 * ============================================================================
 *
 * Manages dark/light mode switching using Bootstrap 5.3 colour modes.
 * Three states: auto (follow system), light (forced), dark (forced).
 *
 * Persistence:
 *   - localStorage key 'g2ml-theme' (for instant client-side reads)
 *   - Cookie 'g2ml_theme' (for server-side FOUC prevention in header.php)
 *
 * Both are optional (#345, D-061). They are written only when the page says the
 * visitor allows it, and removed otherwise. Without them the chosen theme
 * lasts only as long as the page.
 *
 * Cycle order: auto → light → dark → auto
 *
 * Dependencies: Font Awesome 6 (for toggle button icons)
 *
 * @package    Go2My.Link
 * @subpackage JavaScript
 * @author     MWBM Partners Ltd (MWservices)
 * @version    0.4.0
 * @since      Phase 3
 *
 * 📖 References:
 *     - Bootstrap Color Modes: https://getbootstrap.com/docs/5.3/customize/color-modes/
 *     - prefers-color-scheme:  https://developer.mozilla.org/en-US/docs/Web/CSS/@media/prefers-color-scheme
 *     - localStorage:          https://developer.mozilla.org/en-US/docs/Web/API/Window/localStorage
 * ============================================================================
 */

'use strict';

var G2ML_Theme = (function() {

    // ========================================================================
    // Configuration
    // ========================================================================
    var STORAGE_KEY  = 'g2ml-theme';
    var COOKIE_NAME  = 'g2ml_theme';
    var COOKIE_DAYS  = 365;
    var TOGGLE_ID    = 'g2ml-theme-toggle';
    var ICON_ID      = 'g2ml-theme-icon';
    var LABEL_ID     = 'g2ml-theme-label';
    var LIVE_REGION  = 'global-status';

    // Icon classes for each state
    // 📖 Reference: https://fontawesome.com/icons
    var ICONS = {
        auto:  'fas fa-circle-half-stroke',
        light: 'fas fa-sun',
        dark:  'fas fa-moon'
    };

    // Display labels for each state (used for ARIA and screen reader)
    var LABELS = {
        auto:  'Auto (system)',
        light: 'Light',
        dark:  'Dark'
    };

    // Cycle order
    var CYCLE = ['auto', 'light', 'dark'];

    // The theme chosen on this page, kept in memory only. null = none chosen.
    var pagePreference = null;

    // ========================================================================
    // Core Functions
    // ========================================================================

    /**
     * Whether the visitor lets the site store preferences.
     *
     * @return {boolean}
     */
    function storageAllowed()
    {
        // The page element carries what the server decided.
        var page = document.documentElement;

        // Anything but an exact "allowed" means no.
        if (page.getAttribute('data-g2ml-optional') !== 'allowed')
        {
            return false; // Nothing may be stored.
        }

        // The visitor may have refused in another tab since this page loaded.
        var name  = page.getAttribute('data-g2ml-consent-cookie');
        var parts = String(document.cookie).split('; '); // Every cookie the page can see.

        // Look at each cookie in turn for the consent cookie.
        for (var index = 0; index < parts.length; index++)
        {
            if (parts[index].indexOf(name + '=') === 0) // This one is the consent cookie.
            {
                // ":f0:" in its value means preferences were refused.
                if (decodeURIComponent(parts[index]).indexOf(':f0:') !== -1)
                {
                    return false; // Refused elsewhere.
                }
            }
        }

        // Nothing says no.
        return true;
    }

    /**
     * Delete the stored theme from localStorage and the cookie.
     */
    function removeStoredTheme()
    {
        try
        {
            // Remove the local storage item.
            localStorage.removeItem(STORAGE_KEY);
        }
        catch (e) // Reached when storage is blocked.
        {
            // Blocked storage holds nothing to remove.
        }

        // A date in the past deletes the cookie.
        document.cookie = COOKIE_NAME + '=;expires=Thu, 01 Jan 1970 00:00:00 GMT;path=/;SameSite=Lax;Secure';
    }

    /**
     * Follow a choice just made on this page: save the current theme, or
     * remove the saved one while keeping it for this page.
     */
    function applyStorageChoice()
    {
        if (storageAllowed()) // The visitor now allows storing.
        {
            // Save only a theme the visitor actually chose.
            if (pagePreference !== null)
            {
                setStoredTheme(pagePreference); // Save it.
            }
        }
        else
        {
            // Forget the saved copy; the memory copy stays for this page.
            removeStoredTheme();
        }
    }

    /**
     * Get the stored theme preference.
     *
     * @return {string} 'auto', 'light', or 'dark'
     */
    function getStoredTheme()
    {
        // Read the saved copy only when the visitor allows it.
        if (storageAllowed())
        {
            // Blocked storage throws, so try it.
            try
            {
                // The saved theme, or null.
                var storedValue = localStorage.getItem(STORAGE_KEY);

                // Something was saved.
                if (storedValue)
                {
                    // Keep a copy in case storing is refused later on this page.
                    pagePreference = storedValue;

                    return storedValue; // The saved theme wins.
                }
            }
            catch (e) // Reached when storage is blocked.
            {
                // localStorage may be blocked (private browsing, etc.)
            }
        }

        // Otherwise use what was chosen on this page, if anything.
        if (pagePreference !== null)
        {
            return pagePreference; // The choice made on this page.
        }

        // Nothing chosen: follow the system.
        return 'auto';
    }

    /**
     * Get the system's preferred colour scheme.
     *
     * @return {string} 'dark' or 'light'
     */
    function getSystemTheme()
    {
        if (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches)
        {
            return 'dark';
        }

        return 'light';
    }

    /**
     * Resolve a preference into an actual theme to apply.
     *
     * @param  {string} preference  'auto', 'light', or 'dark'
     * @return {string}             'light' or 'dark'
     */
    function resolveTheme(preference)
    {
        if (preference === 'auto')
        {
            return getSystemTheme();
        }

        return preference;
    }

    /**
     * Apply a resolved theme to the document.
     *
     * @param {string} resolvedTheme  'light' or 'dark'
     */
    function applyTheme(resolvedTheme)
    {
        document.documentElement.setAttribute('data-bs-theme', resolvedTheme);
    }

    /**
     * Store the theme preference in localStorage and cookie.
     *
     * @param {string} preference  'auto', 'light', or 'dark'
     */
    function setStoredTheme(preference)
    {
        // Always keep the choice in memory, so it works on this page.
        pagePreference = preference;

        // Without permission nothing is stored, and old copies are removed.
        if (!storageAllowed())
        {
            removeStoredTheme(); // Delete the saved copy.

            return; // Nothing is saved.
        }

        // localStorage
        try
        {
            localStorage.setItem(STORAGE_KEY, preference);
        }
        catch (e)
        {
            // Silently fail if localStorage unavailable
        }

        // Cookie (for server-side reading in header.php)
        // 📖 Reference: https://developer.mozilla.org/en-US/docs/Web/API/Document/cookie
        var expires = new Date(Date.now() + COOKIE_DAYS * 86400000).toUTCString();

        document.cookie = COOKIE_NAME + '=' + encodeURIComponent(preference)
            + ';expires=' + expires
            + ';path=/;SameSite=Lax;Secure';
    }

    /**
     * Update the toggle button icon and ARIA label.
     *
     * @param {string} preference  'auto', 'light', or 'dark'
     */
    function updateToggleButton(preference)
    {
        var icon  = document.getElementById(ICON_ID);
        var label = document.getElementById(LABEL_ID);
        var btn   = document.getElementById(TOGGLE_ID);

        if (icon)
        {
            var iconClass = ICONS[preference];

            if (!iconClass)
            {
                iconClass = ICONS.auto;
            }

            icon.className = iconClass;
        }

        if (label)
        {
            var labelText = LABELS[preference];

            if (!labelText)
            {
                labelText = LABELS.auto;
            }

            label.textContent = labelText;
        }

        if (btn)
        {
            // ARIA label announces what will happen on next click
            var nextIndex = (CYCLE.indexOf(preference) + 1) % CYCLE.length;
            var nextLabel = LABELS[CYCLE[nextIndex]];

            var currentLabel = LABELS[preference];

            if (!currentLabel)
            {
                currentLabel = 'Auto';
            }

            btn.setAttribute('aria-label', 'Theme: ' + currentLabel + '. Click for ' + nextLabel);
        }
    }

    /**
     * Announce theme change to screen readers via ARIA live region.
     *
     * @param {string} resolvedTheme  'light' or 'dark'
     */
    function announceTheme(resolvedTheme)
    {
        var liveRegion = document.getElementById(LIVE_REGION);

        if (liveRegion)
        {
            liveRegion.textContent = 'Theme changed to ' + resolvedTheme + ' mode';

            // Clear after a delay so the same message can be announced again
            setTimeout(function() {
                liveRegion.textContent = '';
            }, 3000);
        }
    }

    /**
     * Cycle to the next theme in the sequence: auto → light → dark → auto.
     */
    function cycleTheme()
    {
        var current   = getStoredTheme();
        var nextIndex = (CYCLE.indexOf(current) + 1) % CYCLE.length;
        var next      = CYCLE[nextIndex];

        setStoredTheme(next);

        var resolved = resolveTheme(next);

        applyTheme(resolved);
        updateToggleButton(next);
        announceTheme(resolved);
    }

    // ========================================================================
    // Initialisation
    // ========================================================================

    /**
     * Initialise the theme system.
     * Called on DOMContentLoaded.
     */
    function init()
    {
        // Without permission, remove anything stored earlier.
        if (!storageAllowed())
        {
            removeStoredTheme(); // Delete old copies.
        }

        // 1. Apply the stored preference
        var preference = getStoredTheme();
        var resolved   = resolveTheme(preference);

        applyTheme(resolved);
        updateToggleButton(preference);

        // 2. Bind the toggle button click
        var toggleBtn = document.getElementById(TOGGLE_ID);

        if (toggleBtn)
        {
            toggleBtn.addEventListener('click', function(e) {
                e.preventDefault();
                cycleTheme();
            });
        }

        // 3. Listen for system preference changes
        //    If the user is in 'auto' mode, automatically switch when system changes.
        // 📖 Reference: https://developer.mozilla.org/en-US/docs/Web/API/MediaQueryList/change_event
        if (window.matchMedia)
        {
            window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', function() {
                if (getStoredTheme() === 'auto')
                {
                    var newResolved = getSystemTheme();

                    applyTheme(newResolved);
                    announceTheme(newResolved);
                }
            });
        }
    }

    // ========================================================================
    // Auto-initialise on DOMContentLoaded
    // ========================================================================
    if (document.readyState === 'loading')
    {
        document.addEventListener('DOMContentLoaded', init);
    }
    else
    {
        // DOM already loaded (e.g., script loaded with defer after DOM ready)
        init();
    }

    // ========================================================================
    // Public API
    // ========================================================================
    return {
        init:           init,
        getStoredTheme: getStoredTheme,
        getSystemTheme: getSystemTheme,
        resolveTheme:   resolveTheme,
        applyTheme:     applyTheme,
        cycleTheme:     cycleTheme, // The existing toggle action.
        applyStorageChoice: applyStorageChoice // Used by cookie-consent.js.
    };

})();
