/**
 * Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * ============================================================================
 * 📖 Go2My.Link — API Docs Bootstrap (Redoc 3, #75, #421)
 * ============================================================================
 *
 * Starts the copy of Redoc 3.3.0 kept on this site (vendor/redoc.standalone.js)
 * on the published OpenAPI specification at /api/openapi.yaml.
 *
 * Redoc 3 is a JavaScript module: it has no "Redoc" global as version 2 had,
 * so this file is loaded as a module too (index.php) and asks for Redoc with
 * import(). It is its own file on this site, never a <script> block in the
 * page, so the page's policy never has to allow scripts written into the page
 * (see .htaccess in this folder).
 *
 * What this file does besides starting Redoc:
 *
 *   - Turns off Redoc's usage reports, which would otherwise be sent to
 *     Redocly's own server (otel.cloud.redocly.com) from every visitor.
 *   - Tells Redoc whether the page is light or dark. Redoc reads that from
 *     data-bs-theme or data-theme on <html>. index.php prints data-bs-theme
 *     only for a visitor who chose light or dark; for "same as my device"
 *     this file writes data-theme from the device, and again whenever the
 *     device changes, so Redoc and redoc-theme.css always agree.
 *   - Makes the name a screen reader hears for Redoc's drop-down buttons
 *     include the words shown on them (#337, WCAG 2.5.3).
 *   - Lets the search box be reached and opened with the keyboard (Tab, then
 *     Enter or Space); Redoc 3.3.0 only opens it with a click or Ctrl/⌘ K.
 *   - Keeps the settings Redoc saves (which panels are open and so on) in
 *     memory for this visit only. Redoc would otherwise write them to the
 *     browser's local and session storage on every visit, and the site's
 *     cookie policy promises that nothing is stored there.
 *   - Hides Redoc's Copy / "More actions" menu, which offered to open the page
 *     in outside AI services (D-152).
 *   - Says so when the viewer cannot be loaded or cannot draw, and adds a line
 *     of advice, in our own colours, under Redoc's message when the
 *     specification cannot be loaded.
 *
 * The colours themselves are all in redoc-theme.css: Redoc 3 reads CSS
 * custom properties, so no colours are handed to it from here.
 *
 * @package    Go2My.Link
 * @subpackage API
 * @author     MWBM Partners Ltd (MWservices)
 * @version    2.0.0
 * @since      v1.1.0 — Phase 7 (#75)
 *
 * 📖 References:
 *     - Redoc:      https://github.com/Redocly/redoc
 *     - Options:    https://redocly.com/docs/redoc/v3.x/config
 *     - Telemetry:  https://redocly.com/docs/redoc/v3.x/telemetry
 *     - import():   https://developer.mozilla.org/en-US/docs/Web/JavaScript/Reference/Operators/import
 * ============================================================================
 */

/**
 * Where Redoc is kept. The version is part of the address so that a browser
 * which kept the old copy (the folder's files are kept for a week) fetches
 * the new one at once after an upgrade.
 */
var g2mlRedocAddress = '/api/docs/vendor/redoc.standalone.js?v=3.3.0'; // The copy on this site.

/** What is said when the manual cannot be shown. */
var g2mlLoadProblem = 'The API documentation viewer failed to load. Please use an up-to-date web browser and refresh the page, or contact support@go2my.link. The API specification itself is at /api/openapi.yaml.'; // Plain words.

/**
 * The message shown in place of the manual when it cannot be drawn.
 *
 * @param  {Element} container  Where Redoc would have drawn.
 * @param  {string}  words      What to say.
 * @return {void}
 */
function g2mlShowProblem(container, words) // Say what went wrong.
{
    var message = document.createElement('p'); // A paragraph of its own.

    message.id = 'g2ml-api-docs-loading'; // Styled like the loading words.
    message.setAttribute('role', 'alert'); // Read out at once.
    message.textContent = words; // Plain words only.
    container.replaceChildren(message); // In place of anything else.
}

/**
 * A stand-in for the browser's local and session storage, kept in this page's
 * memory only and gone when the page is closed.
 *
 * @return {object}  The same methods as window.localStorage.
 */
function g2mlMemoryStorage() // Storage that is never written to the device.
{
    var items = new Map(); // The stored pairs.
    var store = {
        getItem: function (key) // Read one.
        {
            if (items.has(String(key))) // Stored earlier on this page.
            {
                return items.get(String(key)); // Its value.
            }

            return null; // As the real storage answers.
        },
        setItem: function (key, value) // Write one.
        {
            items.set(String(key), String(value)); // In memory only.
        },
        removeItem: function (key) // Remove one.
        {
            items.delete(String(key)); // From memory.
        },
        clear: function () // Remove all.
        {
            items.clear(); // From memory.
        },
        key: function (index) // The name at a position.
        {
            var keys = Array.from(items.keys()); // All names.

            if (index >= 0 && index < keys.length) // A real position.
            {
                return keys[index]; // Its name.
            }

            return null; // As the real storage answers.
        }
    };

    // How many are stored, worked out each time it is asked for.
    Object.defineProperty(store, 'length', {
        get: function () // When read.
        {
            return items.size; // The count.
        }
    });

    return store; // Ready.
}

/**
 * Keep Redoc from storing anything in the visitor's browser.
 *
 * Redoc 3 remembers its own settings (the chosen content type, the server,
 * light or dark) in the browser's local and session storage, and writes them
 * as soon as it starts. The site's cookie policy says that nothing is kept in
 * local storage, and anything kept on the visitor's device needs a reason the
 * policy gives. So, on this page only, both are replaced with storage held in
 * the page's memory: Redoc works the same while the page is open, and nothing
 * is left behind. No other script on this page uses either.
 *
 * Reference: https://developer.mozilla.org/en-US/docs/Web/API/Window/localStorage
 *
 * @return {void}
 */
function g2mlKeepStorageInMemory() // Nothing written to the device.
{
    ['localStorage', 'sessionStorage'].forEach(function (name) // Both kinds.
    {
        var stand = g2mlMemoryStorage(); // This kind's stand-in.

        try // A browser may refuse to let the name be replaced.
        {
            Object.defineProperty(window, name, {
                configurable: true, // Can be put back by the browser on the next page.
                get: function () // Whenever a script asks for it.
                {
                    return stand; // The stand-in.
                }
            });
        }
        catch (refused) // The browser refused.
        {
            return; // Redoc then uses the real storage, as it would on any other site.
        }
    });
}

/**
 * Keep Redoc's light or dark in step with the page.
 *
 * With an explicit choice, index.php has printed data-bs-theme and Redoc reads
 * it. Otherwise the device decides: data-theme is written from it now and
 * whenever it changes. redoc-theme.css uses the device setting itself, so the
 * two cannot disagree.
 *
 * @return {void}
 */
function g2mlFollowDeviceScheme() // Light or dark for Redoc.
{
    var root = document.documentElement; // The <html> element.

    if (root.hasAttribute('data-bs-theme')) // The visitor chose light or dark.
    {
        return; // Redoc reads that choice itself.
    }

    if (!window.matchMedia) // A browser that cannot tell.
    {
        root.setAttribute('data-theme', 'light'); // Light, as the sheet then is.
        return; // Nothing to follow.
    }

    var dark = window.matchMedia('(prefers-color-scheme: dark)'); // The device's setting.

    // Write the device's setting on the page element.
    function apply() // Now, and on every change.
    {
        if (dark.matches) // The device is dark.
        {
            root.setAttribute('data-theme', 'dark'); // Redoc draws dark.
        }
        else // The device is light.
        {
            root.setAttribute('data-theme', 'light'); // Redoc draws light.
        }
    }

    apply(); // Before Redoc starts.

    if (dark.addEventListener) // Changes can be watched.
    {
        dark.addEventListener('change', apply); // Follow the device from now on.
    }
}

/**
 * Redoc names some drop-down buttons by what they choose ("Example",
 * "Response media type") while showing the current choice on the button
 * ("application/json"). A person using voice control says what they see, so
 * the name must contain the words shown (#337, WCAG 2.5.3). Each such button
 * is named "<what it chooses>: <what is shown>", again whenever its words
 * change.
 *
 * @param  {Element} container  Where Redoc draws.
 * @return {void}
 */
function g2mlNameButtonsByTheirWords(container) // Label in name.
{
    // Name one button, if it needs it.
    function nameOne(button) // One button.
    {
        var shown = button.textContent.trim(); // The words on it.
        var name  = button.getAttribute('aria-label'); // The name it has.
        var what  = button.getAttribute('data-g2ml-label'); // What it chooses, once saved.

        if (shown === '' || name === null) // Nothing shown, or no name to mend.
        {
            return; // Its name is its words already, or it has none to mend.
        }

        if (what !== null && name.indexOf(what + ': ') !== 0) // Redoc has named it afresh since.
        {
            what = null; // Start again from Redoc's new name.
        }

        if (what === null) // Not seen before.
        {
            if (name.toLowerCase().indexOf(shown.toLowerCase()) !== -1) // The name already holds the words.
            {
                return; // Nothing to mend.
            }

            what = name; // Redoc's name says what it chooses.
            button.setAttribute('data-g2ml-label', what); // Kept, for when the words change.
        }

        if (name !== what + ': ' + shown) // Not already right.
        {
            button.setAttribute('aria-label', what + ': ' + shown); // Both parts.
        }
    }

    // Look at every named button in the viewer.
    function nameAll() // After every change.
    {
        container.querySelectorAll('button[aria-label]').forEach(nameOne); // Each named button.
    }

    if (!window.MutationObserver) // A very old browser.
    {
        return; // The buttons keep Redoc's names.
    }

    nameAll(); // Anything already drawn.

    // Redoc draws parts of the page late and changes the words on a button
    // when the reader picks another choice, so watch for both.
    // Reference: https://developer.mozilla.org/en-US/docs/Web/API/MutationObserver
    new window.MutationObserver(nameAll).observe(container, { childList: true, subtree: true, characterData: true }); // Every change inside the viewer.
}

/**
 * Redoc 3 draws its search box as a plain box that opens the search window
 * when clicked. It cannot be reached with the Tab key, and a screen reader is
 * not told what it is; only a key combination (Ctrl or Cmd with K) opens it
 * from the keyboard. Redoc 2's search box could be reached with Tab, so this
 * makes the new one a button that Tab reaches and Enter or Space opens
 * (#337, WCAG 2.1.1 and 4.1.2).
 *
 * @param  {Element} container  Where Redoc draws.
 * @return {void}
 */
function g2mlMakeSearchReachable(container) // Search from the keyboard.
{
    // Mend the search box once it is drawn.
    function mend() // After every change.
    {
        var box = container.querySelector('[data-testid="search-trigger"]:not([data-g2ml-search])'); // Not mended yet.

        if (box === null) // Not drawn yet, or already mended.
        {
            return; // Nothing to do.
        }

        box.setAttribute('data-g2ml-search', 'yes'); // Done once only.
        box.setAttribute('role', 'button'); // Said to be a button.
        box.setAttribute('tabindex', '0'); // Reached with Tab; its name is the words on it ("Search" and the key combination).
        box.setAttribute('aria-haspopup', 'dialog'); // It opens a window.
        box.addEventListener('keydown', function (event) // A key while it has the focus.
        {
            if (event.key === 'Enter' || event.key === ' ') // The keys that press a button.
            {
                event.preventDefault(); // Space would scroll the page otherwise.
                box.click(); // Open the search window, as a click does.
            }
        });
    }

    if (!window.MutationObserver) // A very old browser.
    {
        return; // The key combination still opens the search.
    }

    new window.MutationObserver(mend).observe(container, { childList: true, subtree: true }); // Redoc draws the box late.
}

/**
 * When the specification cannot be fetched, Redoc puts a short message of its
 * own in place of the manual ("Failed to load API description: ..."), in its
 * own fixed red. This adds what the visitor can do about it, as the page said
 * before; redoc-theme.css gives the message the page's colours.
 *
 * @param  {Element} container  Where Redoc draws.
 * @return {void}
 */
function g2mlExplainLoadFailure(container) // Redoc's own failure message.
{
    // Look at what Redoc has put in the container.
    function check() // After every change at the top level.
    {
        var first = container.firstElementChild; // Redoc's outermost element.

        if (first === null || first.getAttribute('role') !== 'alert' || first.hasAttribute('data-g2ml-explained') || first.id === 'g2ml-api-docs-loading') // Not Redoc's message, or already done.
        {
            return; // Nothing to add.
        }

        var advice = document.createElement('p'); // A sentence of our own.

        advice.textContent = 'Please refresh the page or contact support@go2my.link.'; // What to do.
        first.setAttribute('data-g2ml-explained', 'yes'); // Done once only.
        first.classList.add('g2ml-docs-problem'); // Coloured by the sheet.
        first.appendChild(advice); // Under Redoc's own words.
    }

    if (!window.MutationObserver) // A very old browser.
    {
        return; // Redoc's message stands alone.
    }

    new window.MutationObserver(check).observe(container, { childList: true }); // The top level only.
}

/**
 * Start the manual.
 *
 * @return {void}
 */
function g2mlStartManual() // Once the page is read.
{
    var container = document.getElementById('g2ml-api-docs-container'); // Where Redoc draws.

    if (container === null) // The page has changed.
    {
        return; // Nowhere to draw.
    }

    g2mlKeepStorageInMemory(); // Before Redoc can store anything.
    g2mlFollowDeviceScheme(); // Light or dark, before Redoc starts.

    import(g2mlRedocAddress).then(function (redoc) // Redoc arrived.
    {
        var options = {
            disableTelemetry:  true,      // Nothing is sent to Redocly.
            expandResponses:   '200,201', // The usual answers are open.
            pathInMiddlePanel: true,      // The address beside each operation's name.
            navigation: { actions: { hide: true } } // No Copy / "More actions" menu (D-152).
        };

        g2mlNameButtonsByTheirWords(container); // Started before Redoc draws.
        g2mlExplainLoadFailure(container); // Also started before Redoc draws.
        g2mlMakeSearchReachable(container); // And this.

        // Started inside a promise, so that an error thrown at once and a
        // promise that is refused later both end at the same message.
        Promise.resolve().then(function () // Next step.
        {
            return redoc.init('/api/openapi.yaml', options, container); // Draw the manual.
        }).catch(function () // Redoc could not draw it.
        {
            g2mlShowProblem(container, g2mlLoadProblem); // Say so, instead of "Loading…" for ever.
        });
    }, function () // Redoc could not be loaded.
    {
        g2mlShowProblem(container, g2mlLoadProblem); // Say so.
    });
}

if (document.readyState === 'loading') // Still being read.
{
    document.addEventListener('DOMContentLoaded', g2mlStartManual); // Start when it is.
}
else // A module runs after the page is read, so this is the usual case.
{
    g2mlStartManual(); // Start now.
}
