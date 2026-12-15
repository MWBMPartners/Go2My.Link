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
 * ❌ Go2My.Link — LinksPage 404 (Component C)
 * ============================================================================
 *
 * Branded error page for a slug that does not resolve to a publicly visible
 * LinksPage (missing, unpublished, inactive, malformed, or the service is
 * administratively disabled). Self-contained — no external CDN
 * scripts/stylesheets — so it renders correctly under this component's strict
 * Content-Security-Policy (default-src 'self'; script-src 'self'; no
 * third-party origins).
 *
 * Expected to be `require`-d from index.php AFTER http_response_code(404) has
 * already been set and the bootstrap (page_init.php, i18n) has already run.
 *
 * @package    Go2My.Link
 * @subpackage ComponentC
 * @author     MWBM Partners Ltd (MWservices)
 * @version    0.1.0
 * @since      Phase 8 (#45)
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
if (!defined('G2ML_COMPONENT'))
{
    header('Location: https://lnks.page', true, 302);
    exit;
}

// The colours that follow the visitor's device (#354, D-079).
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'device_display.php'; // Shared rules.

// The site name comes from the settings once the page set-up has loaded them; before that a fixed name is used.
if (function_exists('getSetting'))
{
    $siteName = getSetting('site.name', 'Lnks.Page');
}
else
{
    $siteName = 'Lnks.Page';
}

// The wording comes from the translation function once it exists; before that fixed English wording is used.
if (function_exists('__'))
{
    $notFoundMessage = __('linkspage.not_found');
    $backHomeLabel   = __('error.back_home');
}
else
{
    $notFoundMessage = 'This LinksPage does not exist or has not been set up yet.';
    $backHomeLabel   = 'Back to Home';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <meta name="color-scheme" content="light dark">
    <title>404 — <?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8'); ?></title>
    <style>
<?php echo g2ml_devicePlatformPageCSS(); // Light, dark, contrast, movement and forced colours (D-079). ?>

        body {
            margin: 0;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            background: var(--g2ml-lp-background); /* From the shared colours, which follow the device. */
            color: var(--g2ml-lp-text); /* From the shared colours, which follow the device. */
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
        }
        .lp-404-container {
            max-width: 480px;
            text-align: center;
            padding: 2rem 1.5rem;
        }
        .lp-404-code {
            font-size: 3.5rem;
            font-weight: 800;
            color: var(--g2ml-lp-number); /* From the shared colours, which follow the device. */
            margin: 0 0 0.5rem;
        }
        .lp-404-message {
            font-size: 1.05rem;
            font-weight: 400;
            color: var(--g2ml-lp-muted); /* From the shared colours, which follow the device. */
            margin: 0 0 1.75rem;
        }
        .lp-404-cta {
            display: inline-block;
            padding: 0.65rem 1.5rem;
            /* The shared colours keep at least 4.5:1, also under the pointer. */
            background: var(--g2ml-lp-button); /* From the shared colours, which follow the device. */
            color: var(--g2ml-lp-button-text); /* From the shared colours, which follow the device. */
            text-decoration: none;
            border-radius: 8px;
            font-weight: 600;
        }
        .lp-404-cta:hover,
        .lp-404-cta:focus {
            background: var(--g2ml-lp-button-hover); /* From the shared colours, which follow the device. */
        }
    </style>
</head>
<body>
    <main class="lp-404-container">
        <p class="lp-404-code" aria-hidden="true">404</p>
        <h1 class="lp-404-message"><?php echo htmlspecialchars($notFoundMessage, ENT_QUOTES, 'UTF-8'); // The message is escaped so it is safe inside HTML. ?></h1>
        <a class="lp-404-cta" href="https://go2my.link">
            <?php echo htmlspecialchars($backHomeLabel, ENT_QUOTES, 'UTF-8'); // The link text is escaped so it is safe inside HTML. ?>
        </a>
    </main>
</body>
</html>
