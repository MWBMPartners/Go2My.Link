/**
 * Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * ============================================================================
 * 📖 Go2My.Link — API Docs Bootstrap (Redoc, #75)
 * ============================================================================
 *
 * Initialises the vendored Redoc standalone bundle (vendor/redoc.standalone.js)
 * against the published OpenAPI 3.1 spec at /api/openapi.yaml.
 *
 * Kept as its own same-origin file (rather than an inline <script> block in
 * index.php) so the component's strict script-src CSP never needs
 * 'unsafe-inline' for this page — see .htaccess in this directory for the
 * scoped CSP relaxation that this page otherwise still requires (worker-src
 * blob: for Redoc's search-index Web Worker, style-src 'unsafe-inline' for
 * its CSS-in-JS theming).
 *
 * @package    Go2My.Link
 * @subpackage API
 * @author     MWBM Partners Ltd (MWservices)
 * @version    1.0.0
 * @since      v1.1.0 — Phase 7 (#75)
 *
 * 📖 References:
 *     - Redoc:     https://github.com/Redocly/redoc
 *     - Redoc.init: https://github.com/Redocly/redoc#redocinit
 * ============================================================================
 */

'use strict';

document.addEventListener('DOMContentLoaded', function ()
{
    var specUrl       = '/api/openapi.yaml';
    var containerNode = document.getElementById('g2ml-api-docs-container');

    if (containerNode === null)
    {
        return;
    }

    if (typeof Redoc === 'undefined')
    {
        containerNode.textContent = 'The API documentation viewer failed to load. Please refresh the page or contact support@go2my.link.';

        return;
    }

    var redocOptions = {
        hideDownloadButton:  false,
        expandResponses:     '200,201',
        pathInMiddlePanel:   true,
        theme: {
            colors: {
                primary: {
                    main: '#0a58ca' // A blue that stays readable on tinted boxes (#337).
                }
            },
            typography: { // How text is drawn.
                code: { // Computer text inside sentences.
                    color: '#a31515' // Computer text at 4.5 to 1 or better on its grey boxes (#337).
                }
            }
        }
    };

    /**
     * Gives the viewer's drop-down lists a name, which it leaves out, so that
     * a screen reader says what each list is for (#337, WCAG 4.1.2). The box
     * round each list also gets a class, for its edge and focus ring.
     *
     * @returns {void}
     */
    function nameDropdowns() // Called after each change to the page.
    {
        var lists = containerNode.querySelectorAll('select.dropdown-select:not([aria-label])'); // Lists with no name yet.

        lists.forEach(function (list) // Each of them in turn.
        {
            var name = 'Choose an example'; // Most lists pick which example is shown.

            if (list.options.length > 0 && list.options[0].value.indexOf('/') !== -1) // A value such as "application/json".
            {
                name = 'Choose a content type'; // This list picks the format.
            }

            list.setAttribute('aria-label', name); // The name that is read out.
            list.parentElement.classList.add('g2ml-dropdown-box'); // Lets the style block find the box.
        });
    }

    // The viewer draws parts of the page late, so watch for new lists.
    // Reference: https://developer.mozilla.org/en-US/docs/Web/API/MutationObserver
    var watcher = new MutationObserver(nameDropdowns); // Runs the function after changes.
    watcher.observe(containerNode, { childList: true, subtree: true }); // Watches everything inside the viewer.

    Redoc.init(specUrl, redocOptions, containerNode, function (errors)
    {
        if (errors)
        {
            containerNode.textContent = 'Failed to load the API specification. Please refresh the page or contact support@go2my.link.';
        }
    });
});
