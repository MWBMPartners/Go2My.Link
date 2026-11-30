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
 * 🖥️ Go2My.Link — Pages that follow the visitor's device (#354, D-079, D-080)
 * ============================================================================
 *
 * The pages on g2my.link and lnks.page do not use the shared page header and
 * have no Display settings page. They follow only what the visitor's own device
 * asks for: light or dark, more contrast, reduced motion and Windows
 * high-contrast themes ("forced colours"). Everything is done with CSS media
 * queries. Nothing here reads or writes a cookie, the session or browser
 * storage.
 *
 * Three kinds of page:
 *   - g2my.link's own pages, which use Bootstrap;
 *   - lnks.page's own pages (home, 403, 404, 500, the 18-or-older step);
 *   - an owner's LinksPage, which keeps the owner's colours (D-080) and
 *     honours only reduced motion and forced colours.
 *
 * The server fault page (error_page.php), the test-copy sign-in page
 * (test_gate.php), the holding pages and the offline pages carry their own
 * rules, because they must work with as few files as possible.
 *
 * This file needs nothing else and must never need the database.
 *
 * Functions:
 *   - g2ml_deviceStillCSS()          — reduced motion
 *   - g2ml_deviceBootstrapPageCSS()  — g2my.link pages
 *   - g2ml_devicePlatformPageCSS()   — lnks.page's own pages
 *   - g2ml_deviceOwnerPageCSS()      — an owner's LinksPage
 *   - g2ml_deviceOldThemeScript()    — removes what an older release stored
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @since      #354
 *
 * 📖 References:
 *     - Media features: https://developer.mozilla.org/en-US/docs/Web/CSS/@media
 *     - Forced colours: https://developer.mozilla.org/en-US/docs/Web/CSS/@media/forced-colors
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
$g2mlGuardScriptPath = ''; // The file the web server was asked to run.

if (isset($_SERVER['SCRIPT_FILENAME'])) // The server says which.
{
    $g2mlGuardScriptPath = (string) $_SERVER['SCRIPT_FILENAME']; // As text.
}

if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__)) // This file was opened by its own address.
{
    header('Location: https://go2my.link'); // Send them to the site.
    exit; // And stop.
}

unset($g2mlGuardScriptPath); // Not needed again.

/**
 * Reduced motion: when the device asks, nothing moves.
 *
 * Durations become almost zero rather than "none", so an animation still ends
 * in its final state. With "none", a page whose words fade in from invisible
 * would stay invisible.
 *
 * @return string  CSS rules.
 */
function g2ml_deviceStillCSS(): string
{
    return <<<'CSS'
/* The visitor's device asks for less movement. */
@media (prefers-reduced-motion: reduce) {
    *, *::before, *::after {
        animation-duration: 0.01ms !important; /* Over at once. */
        animation-delay: 0s !important; /* With no wait. */
        animation-iteration-count: 1 !important; /* Once only. */
        transition-duration: 0.01ms !important; /* Changes happen at once. */
        transition-delay: 0s !important; /* With no wait. */
        scroll-behavior: auto !important; /* No gliding. */
    }
}
CSS;
}

/**
 * The rules for g2my.link's own pages, which use Bootstrap. Print them AFTER
 * Bootstrap's style sheet.
 *
 * The pages do not set data-bs-theme, so Bootstrap draws its light colours and
 * these rules replace them when the device asks for dark or for more contrast.
 * Text is at least 4.5 to 1 normally and 7 to 1 with more contrast; edges and
 * the focus ring at least 3 to 1 and 4.5 to 1
 * (tests/unit/device_display_test.php measures them).
 *
 * @return string  CSS rules.
 */
function g2ml_deviceBootstrapPageCSS(): string
{
    $rules = <<<'CSS'
/* Light, which Bootstrap already draws: only the focus ring is added. */
html:root {
    color-scheme: light; /* The browser's own parts are light. */
    --g2ml-device-ring: #0a58ca; /* The focus ring. */
}
a:focus-visible, button:focus-visible, html .btn:focus-visible {
    outline: 3px solid var(--g2ml-device-ring); /* A ring that can be seen. */
    outline-offset: 2px; /* Clear of the edge. */
}
/* The device asks for dark. */
@media (prefers-color-scheme: dark) {
    html:root {
        color-scheme: dark; /* The browser's own parts are dark. */
        --bs-body-color: #dee2e6; /* Text. */
        --bs-body-color-rgb: 222, 226, 230; /* The same, as numbers. */
        --bs-body-bg: #212529; /* Page. */
        --bs-body-bg-rgb: 33, 37, 41; /* The same, as numbers. */
        --bs-emphasis-color: #ffffff; /* Strong text. */
        --bs-secondary-color: rgba(222, 226, 230, 0.75); /* Quieter text. */
        --bs-secondary-bg: #343a40; /* The countdown bar's track. */
        --bs-link-color: #6ea8fe; /* Links. */
        --bs-link-color-rgb: 110, 168, 254; /* The same, as numbers. */
        --bs-link-hover-color: #8bb9fe; /* A link under the pointer. */
        --bs-link-hover-color-rgb: 139, 185, 254; /* The same, as numbers. */
        --bs-border-color: #495057; /* Lines. */
        --bs-warning-text-emphasis: #ffda6a; /* Warning box words. */
        --bs-warning-bg-subtle: #332701; /* Warning box. */
        --bs-warning-border-subtle: #997404; /* Warning box edge. */
        --g2ml-device-ring: #90caf9; /* The focus ring. */
    }
}
/* The device asks for more contrast. */
@media (prefers-contrast: more) {
    html:root {
        --bs-body-color: #000000; /* Black words. */
        --bs-body-color-rgb: 0, 0, 0; /* The same, as numbers. */
        --bs-body-bg: #ffffff; /* White page. */
        --bs-body-bg-rgb: 255, 255, 255; /* The same, as numbers. */
        --bs-emphasis-color: #000000; /* Strong text. */
        --bs-secondary-color: #000000; /* No faint text. */
        --bs-secondary-bg: #ffffff; /* The countdown bar's track. */
        --bs-link-color: #0a3d7a; /* Dark blue links. */
        --bs-link-color-rgb: 10, 61, 122; /* The same, as numbers. */
        --bs-link-hover-color: #000000; /* Black under the pointer. */
        --bs-link-hover-color-rgb: 0, 0, 0; /* The same, as numbers. */
        --bs-border-color: #000000; /* Strong lines. */
        --bs-warning-text-emphasis: #000000; /* Warning box words. */
        --bs-warning-bg-subtle: #ffffff; /* Warning box. */
        --bs-warning-border-subtle: #000000; /* Warning box edge. */
        --g2ml-device-ring: #5b0099; /* The focus ring. */
    }
    html .btn-primary {
        --bs-btn-color: #ffffff; /* Words. */
        --bs-btn-bg: #0a3d7a; /* Fill. */
        --bs-btn-border-color: #0a3d7a; /* Edge. */
        --bs-btn-hover-color: #ffffff; /* Words under the pointer. */
        --bs-btn-hover-bg: #000000; /* Fill under the pointer. */
        --bs-btn-hover-border-color: #000000; /* Edge under the pointer. */
        --bs-btn-active-color: #ffffff; /* Words while pressed. */
        --bs-btn-active-bg: #000000; /* Fill while pressed. */
        --bs-btn-active-border-color: #000000; /* Edge while pressed. */
    }
    html .btn-secondary {
        --bs-btn-color: #ffffff; /* Words. */
        --bs-btn-bg: #1f1f1f; /* Fill. */
        --bs-btn-border-color: #000000; /* Edge. */
        --bs-btn-hover-color: #ffffff; /* Words under the pointer. */
        --bs-btn-hover-bg: #000000; /* Fill under the pointer. */
        --bs-btn-hover-border-color: #000000; /* Edge under the pointer. */
        --bs-btn-active-color: #ffffff; /* Words while pressed. */
        --bs-btn-active-bg: #000000; /* Fill while pressed. */
        --bs-btn-active-border-color: #000000; /* Edge while pressed. */
    }
    html .btn-warning {
        --bs-btn-border-color: #000000; /* The yellow needs an edge on white. */
        --bs-btn-hover-border-color: #000000; /* And under the pointer. */
        --bs-btn-active-border-color: #000000; /* And while pressed. */
    }
    .btn, .alert {
        border-width: 2px; /* Thicker edges. */
    }
    .error-icon {
        opacity: 1; /* The picture at full strength. */
    }
    .progress {
        border: 1px solid var(--bs-border-color); /* The track has an edge. */
    }
    html .progress-bar {
        background-color: var(--bs-body-color) !important; /* The bar stands out from its track. */
    }
    a:focus-visible, button:focus-visible, html .btn:focus-visible {
        outline-width: 5px; /* A thicker ring. */
    }
}
/* The device asks for both dark and more contrast. */
@media (prefers-contrast: more) and (prefers-color-scheme: dark) {
    html:root {
        --bs-body-color: #ffffff; /* White words. */
        --bs-body-color-rgb: 255, 255, 255; /* The same, as numbers. */
        --bs-body-bg: #000000; /* Black page. */
        --bs-body-bg-rgb: 0, 0, 0; /* The same, as numbers. */
        --bs-emphasis-color: #ffffff; /* Strong text. */
        --bs-secondary-color: #ffffff; /* No faint text. */
        --bs-secondary-bg: #000000; /* The countdown bar's track. */
        --bs-link-color: #9ecbff; /* Pale blue links. */
        --bs-link-color-rgb: 158, 203, 255; /* The same, as numbers. */
        --bs-link-hover-color: #ffffff; /* White under the pointer. */
        --bs-link-hover-color-rgb: 255, 255, 255; /* The same, as numbers. */
        --bs-border-color: #ffffff; /* Strong lines. */
        --bs-warning-text-emphasis: #ffffff; /* Warning box words. */
        --bs-warning-bg-subtle: #000000; /* Warning box. */
        --bs-warning-border-subtle: #ffffff; /* Warning box edge. */
        --g2ml-device-ring: #ffd54f; /* The focus ring. */
    }
    html .btn-primary {
        --bs-btn-color: #000000; /* Words. */
        --bs-btn-bg: #9ecbff; /* Fill. */
        --bs-btn-border-color: #9ecbff; /* Edge. */
        --bs-btn-hover-color: #000000; /* Words under the pointer. */
        --bs-btn-hover-bg: #ffffff; /* Fill under the pointer. */
        --bs-btn-hover-border-color: #ffffff; /* Edge under the pointer. */
        --bs-btn-active-color: #000000; /* Words while pressed. */
        --bs-btn-active-bg: #ffffff; /* Fill while pressed. */
        --bs-btn-active-border-color: #ffffff; /* Edge while pressed. */
    }
    html .btn-secondary {
        --bs-btn-color: #000000; /* Words. */
        --bs-btn-bg: #ffffff; /* Fill. */
        --bs-btn-border-color: #ffffff; /* Edge. */
        --bs-btn-hover-color: #000000; /* Words under the pointer. */
        --bs-btn-hover-bg: #e9ecef; /* Fill under the pointer. */
        --bs-btn-hover-border-color: #ffffff; /* Edge under the pointer. */
        --bs-btn-active-color: #000000; /* Words while pressed. */
        --bs-btn-active-bg: #e9ecef; /* Fill while pressed. */
        --bs-btn-active-border-color: #ffffff; /* Edge while pressed. */
    }
    html .btn-warning {
        --bs-btn-border-color: #ffffff; /* A white edge on black. */
        --bs-btn-hover-border-color: #ffffff; /* And under the pointer. */
        --bs-btn-active-border-color: #ffffff; /* And while pressed. */
    }
}
/* A Windows high-contrast theme replaces our colours with the visitor's. */
@media (forced-colors: active) {
    html .btn {
        border: 2px solid ButtonText; /* Without its fill a button still has an edge. */
    }
    a:focus-visible, button:focus-visible, html .btn:focus-visible {
        outline: 3px solid Highlight; /* The ring in the theme's highlight colour. */
    }
    .alert {
        border: 1px solid CanvasText; /* The warning box keeps an edge. */
    }
    .progress {
        border: 1px solid CanvasText; /* The track keeps an edge. */
    }
    html .progress-bar {
        forced-color-adjust: none; /* Otherwise the bar would be painted away. */
        background-color: Highlight !important; /* In the theme's highlight colour. */
    }
}
CSS;

    return $rules . "\n" . g2ml_deviceStillCSS(); // With the movement rules.
}

/**
 * The colours and rules for lnks.page's own pages. Print them BEFORE the page's
 * own rules, which use the colours by name (--g2ml-lp-…).
 *
 * Contrast limits are the same as for g2ml_deviceBootstrapPageCSS().
 *
 * @return string  CSS rules.
 */
function g2ml_devicePlatformPageCSS(): string
{
    $rules = <<<'CSS'
/* Light. */
:root {
    --g2ml-lp-background: #f8f9fa; /* Page. */
    --g2ml-lp-text: #212529; /* Text. */
    --g2ml-lp-muted: #495057; /* Quieter text. */
    --g2ml-lp-link: #0d47a1; /* Links. */
    --g2ml-lp-button: #1565c0; /* Button fill. */
    --g2ml-lp-button-hover: #0d47a1; /* Button fill under the pointer. */
    --g2ml-lp-button-text: #ffffff; /* Words on a button. */
    --g2ml-lp-number: #868e96; /* The big error number. */
    --g2ml-lp-panel: #ffffff; /* A card. */
    --g2ml-lp-panel-line: #dee2e6; /* The card's decorative edge. */
    --g2ml-lp-line: #6c757d; /* The edge of an outlined button. */
    --g2ml-lp-neutral-hover: #e9ecef; /* An outlined button under the pointer. */
    --g2ml-lp-ring: #0d47a1; /* The focus ring. */
}
/* The device asks for dark. */
@media (prefers-color-scheme: dark) {
    :root {
        --g2ml-lp-background: #121416; /* Page. */
        --g2ml-lp-text: #e9ecef; /* Text. */
        --g2ml-lp-muted: #ced4da; /* Quieter text. */
        --g2ml-lp-link: #90caf9; /* Links. */
        --g2ml-lp-number: #868e96; /* The big error number. */
        --g2ml-lp-panel: #1e2125; /* A card. */
        --g2ml-lp-panel-line: #495057; /* The card's decorative edge. */
        --g2ml-lp-line: #868e96; /* The edge of an outlined button. */
        --g2ml-lp-neutral-hover: #2b3035; /* An outlined button under the pointer. */
        --g2ml-lp-ring: #90caf9; /* The focus ring. */
    }
}
/* The device asks for more contrast. */
@media (prefers-contrast: more) {
    :root {
        --g2ml-lp-background: #ffffff; /* Page. */
        --g2ml-lp-text: #000000; /* Text. */
        --g2ml-lp-muted: #000000; /* No faint text. */
        --g2ml-lp-link: #0a3d7a; /* Links. */
        --g2ml-lp-button: #0a3d7a; /* Button fill. */
        --g2ml-lp-button-hover: #000000; /* Button fill under the pointer. */
        --g2ml-lp-button-text: #ffffff; /* Words on a button. */
        --g2ml-lp-number: #000000; /* The big error number. */
        --g2ml-lp-panel: #ffffff; /* A card. */
        --g2ml-lp-panel-line: #000000; /* The card's edge. */
        --g2ml-lp-line: #000000; /* The edge of an outlined button. */
        --g2ml-lp-neutral-hover: #ffffff; /* An outlined button under the pointer. */
        --g2ml-lp-ring: #5b0099; /* The focus ring. */
    }
    a:focus-visible, button:focus-visible {
        outline-width: 5px !important; /* A thicker ring. */
    }
}
/* The device asks for both dark and more contrast. */
@media (prefers-contrast: more) and (prefers-color-scheme: dark) {
    :root {
        --g2ml-lp-background: #000000; /* Page. */
        --g2ml-lp-text: #ffffff; /* Text. */
        --g2ml-lp-muted: #ffffff; /* No faint text. */
        --g2ml-lp-link: #9ecbff; /* Links. */
        --g2ml-lp-button: #9ecbff; /* Button fill. */
        --g2ml-lp-button-hover: #ffffff; /* Button fill under the pointer. */
        --g2ml-lp-button-text: #000000; /* Words on a button. */
        --g2ml-lp-number: #ffffff; /* The big error number. */
        --g2ml-lp-panel: #000000; /* A card. */
        --g2ml-lp-panel-line: #ffffff; /* The card's edge. */
        --g2ml-lp-line: #ffffff; /* The edge of an outlined button. */
        --g2ml-lp-neutral-hover: #000000; /* An outlined button under the pointer. */
        --g2ml-lp-ring: #ffd54f; /* The focus ring. */
    }
}
a:focus-visible, button:focus-visible {
    outline: 3px solid var(--g2ml-lp-ring); /* A ring that can be seen. */
    outline-offset: 3px; /* Clear of the edge. */
}
/* A Windows high-contrast theme replaces our colours with the visitor's. */
@media (forced-colors: active) {
    .lp-home-cta, .lp-404-cta, .lp-error-cta, .lp-agegate-confirm, .lp-agegate-leave {
        border: 2px solid LinkText; /* Without its fill a button still has an edge. */
    }
    a:focus-visible, button:focus-visible {
        outline-color: Highlight; /* The ring in the theme's highlight colour. */
    }
}
CSS;

    return $rules . "\n" . g2ml_deviceStillCSS(); // With the movement rules.
}

/**
 * The rules added to an owner's LinksPage. Print them AFTER the template's and
 * the owner's own rules.
 *
 * The owner's colours stay (D-080): no dark and no extra-contrast rules here.
 * Only reduced motion and Windows high-contrast themes are honoured.
 *
 * @return string  CSS rules.
 */
function g2ml_deviceOwnerPageCSS(): string
{
    $rules = <<<'CSS'
/* A link that grows or lifts under the pointer stays where it is. */
@media (prefers-reduced-motion: reduce) {
    .lp-link-item:hover {
        transform: none !important; /* No jump. */
    }
}
/* A Windows high-contrast theme replaces the colours with the visitor's. */
@media (forced-colors: active) {
    .lp-link-item {
        border: 1px solid LinkText !important; /* Each link keeps the edge of its box. */
    }
    .lp-container {
        background-image: none !important; /* No colour fade behind the theme's text. */
    }
    a:focus-visible {
        outline: 3px solid Highlight !important; /* The ring in the theme's highlight colour. */
        outline-offset: 2px; /* Clear of the edge. */
    }
}
CSS;

    return $rules . "\n" . g2ml_deviceStillCSS(); // With the movement rules.
}

/**
 * A short script for g2my.link's pages. Older releases saved the light or dark
 * choice in the browser's local storage; this deletes it. It saves nothing.
 *
 * @return string  A <script> element.
 */
function g2ml_deviceOldThemeScript(): string
{
    return <<<'HTML'
<script type="text/javascript">
    try
    {
        localStorage.removeItem('g2ml-theme'); // Older releases stored the theme here.
    }
    catch (e)
    {
        // Blocked storage holds nothing to delete.
    }
</script>
HTML;
}
