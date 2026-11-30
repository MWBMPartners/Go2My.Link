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

/**
 * One colour from redoc-theme.css, for the visitor's display choice.
 *
 * @param  {string} name  The part of the name after "--g2ml-redoc-".
 * @return {string}       A colour such as "#ffffff".
 */
function g2mlRedocColour(name) // Read one colour.
{
    var styles = window.getComputedStyle(document.documentElement); // The page element's styles.

    return styles.getPropertyValue('--g2ml-redoc-' + name).trim(); // The colour.
}

/**
 * Redoc's theme, built from redoc-theme.css (#354, D-097). Redoc works out
 * lighter and darker shades itself, so it needs real colours, not CSS names.
 *
 * @return {object|undefined}  Undefined when the style sheet did not load, so
 *                             Redoc then draws its own light colours.
 */
function g2mlRedocTheme() // Build the theme.
{
    var c = g2mlRedocColour; // A short name for the reader above.

    if (c('page') === '') // The sheet did not load.
    {
        return undefined; // No colours to give.
    }

    // One answer kind: its words, the fill behind them, and its tab in the examples column.
    function answer(name, back) // Used for the four answer kinds.
    {
        return {
            color:           c(name),
            backgroundColor: c(back),
            tabTextColor:    c('panel-' + name) // Its words in the examples column.
        };
    }

    // One accent colour, as Redoc wants it.
    function accent(name) // Used for the four accents.
    {
        return {
            main:         c(name),
            light:        c(name),
            dark:         c(name),
            contrastText: c('on-link') // Words on a fill of this colour.
        };
    }

    return {
        colors: {
            primary: accent('link'),
            success: accent('success'),
            warning: accent('warning'),
            error:   accent('error'),
            gray:    { 50: c('nested'), 100: c('code-back') },
            text:    { primary: c('text'), secondary: c('text-muted') },
            border:  { dark: c('border'), light: c('border') },
            responses: {
                success:  answer('success', 'success-back'),
                error:    answer('error', 'error-back'),
                redirect: answer('warning', 'warning-back'),
                info:     answer('info', 'info-back') // Information answers.
            },
            http: {
                get:     c('get'),
                post:    c('post'),
                put:     c('put'),
                options: c('options'),
                patch:   c('patch'),
                delete:  c('delete'),
                basic:   c('basic'),
                link:    c('post'),
                head:    c('head') // HEAD.
            }
        },
        schema: {
            linesColor:        c('line'),
            typeNameColor:     c('text-muted'),
            typeTitleColor:    c('text-muted'),
            requireLabelColor: c('error'),
            nestedBackground:  c('nested'),
            arrow:             { color: c('text-muted') } // The open and close arrows.
        },
        typography: {
            code:  { color: c('code'), backgroundColor: c('code-back') },
            links: { color: c('link'), visited: c('link'), hover: c('link-hover') } // Links.
        },
        sidebar: {
            backgroundColor: c('menu'),
            textColor:       c('menu-text'),
            activeTextColor: c('menu-accent'),
            groupItems:      { activeBackgroundColor: c('menu-active'), activeTextColor: c('menu-accent') },
            level1Items:     { activeBackgroundColor: c('menu-active'), activeTextColor: c('menu-accent') },
            arrow:           { color: c('menu-text') } // The menu's arrows.
        },
        rightPanel: {
            backgroundColor: c('panel'),
            textColor:       c('panel-text'),
            servers: {
                overlay: { backgroundColor: c('menu'), textColor: c('menu-text') },
                url:     { backgroundColor: c('page') } // Behind each server address.
            }
        },
        codeBlock: { backgroundColor: c('block') },
        fab:       { backgroundColor: c('menu'), color: c('link') } // The small-screen menu button.
    };
}

/**
 * Load the page again when one of the device's settings changes.
 *
 * @param  {string} query  A media query.
 * @return {void}
 */
function g2mlReloadWhenDeviceChanges(query) // Watch one setting.
{
    if (!window.matchMedia) // Media queries are not available.
    {
        return; // An old browser: nothing to listen to.
    }

    var setting = window.matchMedia(query); // The device's setting.
    var before  = g2mlRedocColour('page') + g2mlRedocColour('text'); // The colours in use.

    if (!setting.addEventListener) // Changes cannot be watched.
    {
        return; // An old browser: nothing to listen to.
    }

    setting.addEventListener('change', function () // When it changes.
    {
        // A saved choice can override the device: reload only if the colours really changed.
        if (g2mlRedocColour('page') + g2mlRedocColour('text') !== before) // Our colours changed.
        {
            window.location.reload(); // Draw the page with the new ones.
        }
    });
}

/**
 * Mark the two kinds of thing Redoc colours with fixed values and gives no name
 * that stays the same, so redoc-theme.css can colour them:
 *
 *   - the pattern a value must match, written in a fixed dark teal;
 *   - the name of anything no longer to be used, in the menu too, in a fixed
 *     grey;
 *   - the "one of" buttons: the one not chosen has a fixed white fill, the
 *     chosen one fixed white words. Redoc changes only their classes when the
 *     reader switches, so they are looked at again after each change.
 *
 * @param  {Element} container  Where Redoc draws.
 * @return {void}
 */
function g2mlMarkFixedColours(container)
{
    var teal  = 'rgb(14, 124, 134)';  // The pattern colour written in Redoc's code.
    var grey  = 'rgb(112, 112, 112)'; // The colour of things no longer to be used.
    var white = 'rgb(255, 255, 255)'; // The fixed white.

    function markSpan(span)
    {
        span.removeAttribute('data-g2ml-fixed'); // Look at Redoc's own colour, not ours.

        var colour = window.getComputedStyle(span).color; // As Redoc draws it.

        if (colour === teal)
        {
            span.setAttribute('data-g2ml-fixed', 'pattern'); // Coloured by our sheet.
        }
        else if (colour === grey)
        {
            span.setAttribute('data-g2ml-fixed', 'deprecated'); // Coloured by our sheet.
        }
    }

    function markSwitch(button)
    {
        button.removeAttribute('data-g2ml-switch'); // Look at Redoc's own colours, not ours.

        if (!button.parentElement || button.parentElement.querySelectorAll(':scope > button').length < 2)
        {
            return; // Not one of a set of buttons.
        }

        // With a Windows high-contrast theme the browser replaces every colour,
        // so ask for Redoc's own while looking.
        button.style.setProperty('forced-color-adjust', 'none'); // For a moment.

        var style = window.getComputedStyle(button); // As Redoc draws it.
        var state = ''; // Not a "one of" button until shown to be.

        if (style.borderTopWidth === '1px' && style.backgroundColor === white)
        {
            state = 'off'; // Not chosen.
        }
        else if (style.borderTopWidth === '1px' && style.color === white && style.backgroundColor === style.borderTopColor)
        {
            state = 'on'; // Chosen: filled with its edge colour.
        }

        button.style.removeProperty('forced-color-adjust'); // The theme's colours again.

        if (state === 'off')
        {
            button.setAttribute('data-g2ml-switch', 'off'); // Marked for the sheet.
        }
        else if (state === 'on')
        {
            button.setAttribute('data-g2ml-switch', 'on'); // Marked for the sheet.
        }
    }

    // Look at one element and everything inside it.
    function mark(root)
    {
        if (root.matches('span'))
        {
            markSpan(root); // The element itself.
        }

        if (root.matches('button'))
        {
            markSwitch(root); // The element itself.
        }

        root.querySelectorAll('span').forEach(markSpan); // Every run of words inside.
        root.querySelectorAll('button').forEach(markSwitch); // Every button inside.
    }

    if (!window.MutationObserver)
    {
        return; // An old browser keeps the fixed colours.
    }

    // Redoc adds parts of the page, and changes classes, as the reader opens them.
    new window.MutationObserver(function (changes)
    {
        changes.forEach(function (change)
        {
            if (change.type === 'attributes')
            {
                if (change.target.matches('button'))
                {
                    markSwitch(change.target); // Its state may have changed.
                }
                else if (change.target.matches('span'))
                {
                    markSpan(change.target); // Its colour may have changed.
                }

                return; // Nothing was added.
            }

            change.addedNodes.forEach(function (node)
            {
                if (node.nodeType !== 1 || !node.isConnected)
                {
                    return; // Bare text, or already taken away again.
                }

                // A button added on its own is judged beside its neighbours.
                if (node.matches('button') && node.parentElement !== null)
                {
                    mark(node.parentElement); // The whole set.
                    return; // Done.
                }

                mark(node); // The new part.
            });
        });
    }).observe(container, { childList: true, subtree: true, attributes: true, attributeFilter: ['class'] });
}

/**
 * Give Redoc's drop-down lists a name, which it leaves out, so that a screen
 * reader says what each list is for (#337, WCAG 4.1.2). The box round each
 * list also gets a class, so redoc-theme.css can give it an edge and the
 * focus ring (the list itself is invisible; the box is what is seen), and so
 * does the caption Redoc draws across the top of some boxes.
 *
 * @param  {Element} container  Where Redoc draws.
 * @return {void}
 */
function g2mlNameDropdowns(container)
{
    // Name the lists that have no name yet.
    function nameAll()
    {
        var lists = container.querySelectorAll('select.dropdown-select:not([aria-label])'); // Lists with no name yet.

        lists.forEach(function (list) // Each of them in turn.
        {
            var name = 'Choose an example'; // Most lists pick which example is shown.

            if (list.options.length > 0 && list.options[0].value.indexOf('/') !== -1) // A value such as "application/json".
            {
                name = 'Choose a content type'; // This list picks the format.
            }

            list.setAttribute('aria-label', name); // The name that is read out.

            if (list.parentElement !== null) // The box round it.
            {
                var box     = list.parentElement; // The box that is seen.
                var caption = box.previousElementSibling; // Redoc's caption, such as "Content type", when there is one.

                box.classList.add('g2ml-dropdown-box'); // Lets the style sheet find the box.

                if (caption !== null && caption.tagName === 'SPAN') // A caption drawn across the box's top edge.
                {
                    caption.classList.add('g2ml-dropdown-label'); // So the edge does not run through its words.
                }
            }
        });
    }

    if (!window.MutationObserver)
    {
        return; // An old browser: the lists keep no name.
    }

    // Redoc draws parts of the page late, so watch for new lists.
    // Reference: https://developer.mozilla.org/en-US/docs/Web/API/MutationObserver
    new window.MutationObserver(nameAll).observe(container, { childList: true, subtree: true }); // Every change inside the viewer.
}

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
        theme:               g2mlRedocTheme() // Colours from redoc-theme.css.
    };

    // Redoc takes its colours once, when it starts. If the device changes
    // between light and dark, or asks for more contrast, start the page again.
    g2mlReloadWhenDeviceChanges('(prefers-color-scheme: dark)'); // Light or dark.
    g2mlReloadWhenDeviceChanges('(prefers-contrast: more)'); // Contrast.

    g2mlMarkFixedColours(containerNode); // Started before Redoc draws.
    g2mlNameDropdowns(containerNode); // Names for the lists (#337), also started before Redoc draws.

    Redoc.init(specUrl, redocOptions, containerNode, function (errors)
    {
        if (errors)
        {
            containerNode.textContent = 'Failed to load the API specification. Please refresh the page or contact support@go2my.link.';
        }
    });
});
