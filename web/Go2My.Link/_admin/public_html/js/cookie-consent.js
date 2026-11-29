/**
 * Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * ============================================================================
 * 🍪 Go2My.Link — Cookie Consent JavaScript
 * ============================================================================
 *
 * Handles cookie banner interactions and sends consent preferences to the
 * server via AJAX (POST /api/consent/).
 *
 * The banner's "Accept All" and "Essential Only" buttons are real submit
 * buttons in a real form, so they also work without JavaScript (#291). This
 * script stops that form and sends the same choice in the background, so
 * the page does not reload. If the background request cannot be made, it
 * sends a form instead (submitViaForm), carrying the same security token.
 *
 * @package    Go2My.Link
 * @subpackage JavaScript
 * @version    0.7.0
 * @since      Phase 6
 * ============================================================================
 */

(function () {
    'use strict';

    var banner = document.getElementById('g2ml-cookie-banner');

    if (!banner) {
        return;
    }

    var csrfInput = document.getElementById('g2ml-consent-csrf');
    var csrfToken;

    if (csrfInput) {
        csrfToken = csrfInput.value;
    } else {
        csrfToken = '';
    }

    var acceptAllBtn  = document.getElementById('g2ml-cookie-accept-all');
    var rejectBtn     = document.getElementById('g2ml-cookie-reject');
    var savePrefsBtn  = document.getElementById('g2ml-cookie-save-preferences');

    // The "Customise" dialog needs JavaScript, so its button starts hidden.
    var customiseBtn  = document.getElementById('g2ml-cookie-customise');

    // Show the button now that the script is running.
    if (customiseBtn) {
        customiseBtn.removeAttribute('hidden'); // Reveal the button.
    }

    // ========================================================================
    // Space for the banner
    // ========================================================================
    // The banner is fixed to the bottom of the screen and covers part of the
    // page. While it is showing, its height is published as the CSS variable
    // --g2ml-cookie-banner-height. style.css uses it to keep that much space
    // free at the bottom of the page, and to stop keyboard focus scrolling to
    // a spot underneath the banner (WCAG 2.4.11).
    var bannerSizeWatcher = null;

    function publishBannerHeight() {
        document.documentElement.style.setProperty('--g2ml-cookie-banner-height', banner.offsetHeight + 'px');
    }

    publishBannerHeight();

    if (typeof ResizeObserver !== 'undefined') {
        bannerSizeWatcher = new ResizeObserver(function () {
            publishBannerHeight();
        });
        bannerSizeWatcher.observe(banner);
    } else {
        window.addEventListener('resize', publishBannerHeight);
    }

    /**
     * Send consent choices to the server.
     *
     * @param {Object} choices — { analytics: bool, functional: bool, marketing: bool }
     */
    function submitConsent(choices) {
        var data = {
            csrf_token: csrfToken,
            essential: true,
            analytics: !!choices.analytics,
            functional: !!choices.functional,
            marketing: !!choices.marketing
        };

        // Try AJAX first, fall back to form POST
        if (typeof fetch !== 'undefined') {
            fetch('/api/consent/', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: JSON.stringify(data)
            })
            .then(function (response) { return response.json(); })
            .then(function (result) {
                if (result.success) {
                    // Tell the theme script what it may now store or must remove.
                    applyStorageAnswer(result.optional_allowed);
                    // Take the "show the choices" request off the address.
                    forgetPreferencesRequest();
                    // The choice is in effect, so the banner can go.
                    hideBanner();
                } else {
                    // Refused (an old security token, say): send a real form, so
                    // the page reloads with a fresh banner instead of hiding it
                    // as though the choice had been saved (#345).
                    submitViaForm(data);
                }
            })
            .catch(function () {
                // Fallback: submit via form POST
                submitViaForm(data);
            });
        } else {
            submitViaForm(data);
        }
    }

    /**
     * Pass the server's answer on to the page and the theme script.
     *
     * @param {boolean} allowed — whether preferences may now be stored
     */
    function applyStorageAnswer(allowed) {
        // The word the page uses for "may store preferences".
        var word = 'refused';
        // Only an exact yes allows storing.
        if (allowed === true) {
            word = 'allowed'; // Storing is allowed.
        }
        // The theme script reads this mark on the page.
        document.documentElement.setAttribute('data-g2ml-optional', word);
        // Not every page loads the theme script.
        if (typeof G2ML_Theme !== 'undefined') {
            // Store the current theme, or remove the stored one.
            G2ML_Theme.applyStorageChoice();
        }
    }

    /**
     * Remove ?cookie_preferences=1 from the address, so that a reload does not
     * open the choices again.
     */
    function forgetPreferencesRequest() {
        // The address shown in the browser.
        var address = new URL(window.location.href);
        // Nothing to do unless the request is there.
        if (!address.searchParams.has('cookie_preferences')) {
            return; // Leave the address as it is.
        }
        // Take the request off.
        address.searchParams.delete('cookie_preferences');
        // Show the shorter address without loading the page again.
        window.history.replaceState(null, '', address.pathname + address.search + address.hash);
    }

    /**
     * Fallback: submit consent via a hidden form POST.
     *
     * The security token (csrf_token) is sent exactly as the page gave it.
     * Until #291 this loop turned every value into "1" or "0", the token
     * included, so the server refused every fallback form.
     */
    function submitViaForm(data) {
        var form = document.createElement('form');
        form.method = 'POST';
        form.action = '/api/consent/';
        form.style.display = 'none';

        for (var key in data) {
            if (data.hasOwnProperty(key)) {
                var input = document.createElement('input');
                input.type = 'hidden';
                input.name = key;
                if (key === 'csrf_token') {
                    input.value = data[key];
                } else if (data[key]) {
                    input.value = '1';
                } else {
                    input.value = '0';
                }
                form.appendChild(input);
            }
        }

        document.body.appendChild(form);
        form.submit();
    }

    /**
     * Hide the cookie banner with a fade transition.
     */
    function hideBanner() {
        banner.style.transition = 'opacity 0.3s ease, transform 0.3s ease';
        banner.style.opacity = '0';
        banner.style.transform = 'translateY(100%)';
        setTimeout(function () {
            banner.style.display = 'none';
            // The banner is gone, so the page no longer needs to keep space for it.
            if (bannerSizeWatcher !== null) {
                bannerSizeWatcher.disconnect();
            } else {
                window.removeEventListener('resize', publishBannerHeight);
            }
            document.documentElement.style.removeProperty('--g2ml-cookie-banner-height');
            // Return focus to main content after dismissal (WCAG 2.4.3)
            var mainContent = document.getElementById('main-content');
            if (mainContent) { mainContent.focus(); }
        }, 300);
    }

    // ========================================================================
    // Event Listeners
    // ========================================================================

    // Accept All. The button is a submit button (it works without this
    // script, #291), so the normal form send is stopped here first.
    if (acceptAllBtn) {
        acceptAllBtn.addEventListener('click', function (event) {
            event.preventDefault();
            submitConsent({ analytics: true, functional: true, marketing: true });
        });
    }

    // Reject Non-Essential (also a submit button, as above)
    if (rejectBtn) {
        rejectBtn.addEventListener('click', function (event) {
            event.preventDefault();
            submitConsent({ analytics: false, functional: false, marketing: false });
        });
    }

    // Save Custom Preferences (from modal)
    if (savePrefsBtn) {
        savePrefsBtn.addEventListener('click', function () {
            var analytics  = document.getElementById('g2ml-consent-analytics');
            var functional = document.getElementById('g2ml-consent-functional');
            var marketing  = document.getElementById('g2ml-consent-marketing');

            var analyticsChecked;
            if (analytics) {
                analyticsChecked = analytics.checked;
            } else {
                analyticsChecked = false;
            }

            var functionalChecked;
            if (functional) {
                functionalChecked = functional.checked;
            } else {
                functionalChecked = false;
            }

            var marketingChecked;
            if (marketing) {
                marketingChecked = marketing.checked;
            } else {
                marketingChecked = false;
            }

            submitConsent({
                analytics:  analyticsChecked,
                functional: functionalChecked,
                marketing:  marketingChecked
            });

            // Close the modal
            var modalEl = document.getElementById('g2ml-cookie-modal');
            if (modalEl && typeof bootstrap !== 'undefined') {
                var modal = bootstrap.Modal.getInstance(modalEl);

                if (modal) {
                    modal.hide();
                }
            }
        });
    }
})();
