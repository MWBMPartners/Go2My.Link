<?php
/**
 * Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

// ============================================================================
// 🚧 Only named people may use a test copy (#357, D-087)
// ============================================================================
// This holding page does not start the application. On a test copy this does, so
// that only someone allowed to use that copy gets the page: a removed person
// is refused at once. On the live copy it does nothing.
// ============================================================================
$g2mlGateSite = 'main'; // Which site this page belongs to.
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_includes' . DIRECTORY_SEPARATOR . 'test_gate_standalone.php'; // The check.

// On the live copy this static "coming soon" page has no app bootstrap (no
// page_init.php, no i18n) — $siteName is the logo's accessible alt text, matching the
// brand name used elsewhere on this page (<title>, og:title, tagline).
$siteName = 'Go2My.link';
?>
<!DOCTYPE html>
<html lang="en-GB" dir="ltr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Go2My.link — Coming Soon</title>
    <meta name="description" content="Go2My.link — A powerful URL shortening service by MWservices. Coming soon.">
    <meta name="robots" content="index, follow">

    <?php // Open Graph ?>
    <meta property="og:title" content="Go2My.link — Coming Soon">
    <meta property="og:description" content="A powerful URL shortening service. Shorten, track, and manage your links.">
    <meta property="og:type" content="website">
    <meta property="og:url" content="https://go2my.link">

    <?php // Favicon ?>
    <link rel="icon" type="image/x-icon" href="/favicon.ico">

    <style>
        /* =================================================================
           Go2My.Link — Coming Soon Landing Page Styles
           Brand colours: Blue #1E88E5, Green #43A047, Grey #555555
           ================================================================= */

        *,
        *::before,
        *::after {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        :root {
            --brand-blue: #1E88E5;
            --brand-blue-dark: #1565C0;
            --brand-blue-light: #4FC3F7;
            --brand-green: #43A047;
            --brand-green-dark: #2E7D32;
            --brand-green-light: #66BB6A;
            --brand-grey: #555555;
            --brand-grey-light: #5A5F6A;
            --text-primary: #333333;
            --text-secondary: #666666;
            /* Link and focus colour: at least 4.5:1 on every light background. */
            --link: #1565C0;
            /* Behind the white words of the skip link: at least 4.5:1. */
            --skip-background: #1565C0;
            /* The two ends of the main heading's gradient. */
            --heading-start: #1565C0;
            --heading-end: #2E7D32;
            --bg-primary: #ffffff;
            --bg-gradient-start: #f8f9fa;
            --bg-gradient-end: #e8f4fd;
        }

        @media (prefers-color-scheme: dark) {
            :root {
                --text-primary: #e0e0e0;
                --text-secondary: #b0b0b0;
                /* A lighter blue that reads on the dark backgrounds. */
                --link: #90CAF9;
                /* Lighter heading gradient for the dark backgrounds. */
                --heading-start: #4FC3F7;
                --heading-end: #81C784;
                --bg-primary: #1a1a2e;
                --bg-gradient-start: #16213e;
                --bg-gradient-end: #0f3460;
            }
        }

        html {
            font-size: 16px;
            scroll-behavior: smooth;
        }

        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;
            color: var(--text-primary);
            background: linear-gradient(135deg, var(--bg-gradient-start) 0%, var(--bg-gradient-end) 100%);
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            padding: 2rem;
            line-height: 1.6;
        }

        /* Skip to content link for accessibility */
        .skip-link {
            position: absolute;
            top: -100%;
            left: 0;
            background: var(--skip-background);
            color: #ffffff;
            padding: 0.5rem 1rem;
            z-index: 1000;
            font-size: 0.875rem;
            text-decoration: none;
            border-radius: 0 0 4px 0;
        }

        .skip-link:focus {
            top: 0;
        }

        .container {
            max-width: 600px;
            width: 100%;
            text-align: center;
            margin-top: auto;
            margin-bottom: auto;
        }

        /* Logo */
        .logo {
            margin-bottom: 2rem;
        }

        .logo img {
            max-width: 300px;
            width: 100%;
            height: auto;
        }

        /* Heading */
        h1 {
            font-size: 2.5rem;
            font-weight: 700;
            margin-bottom: 0.5rem;
            /* Both ends of the gradient are at least 3:1 (large text). */
            background: linear-gradient(135deg, var(--heading-start) 0%, var(--heading-end) 100%);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
            background-clip: text;
        }

        .tagline {
            font-size: 1.25rem;
            color: var(--text-secondary);
            margin-bottom: 2rem;
        }

        /* Features */
        .features {
            display: flex;
            flex-wrap: wrap;
            gap: 1rem;
            justify-content: center;
            margin-bottom: 2.5rem;
        }

        .feature {
            background: rgba(255, 255, 255, 0.8);
            border-radius: 8px;
            padding: 0.75rem 1.25rem;
            font-size: 0.9rem;
            color: var(--text-primary);
            border: 1px solid rgba(30, 136, 229, 0.15);
            flex: 0 1 auto;
        }

        @media (prefers-color-scheme: dark) {
            .feature {
                background: rgba(255, 255, 255, 0.08);
                border-color: rgba(79, 195, 247, 0.2);
            }
        }

        /* Email form */
        .notify-section {
            margin-bottom: 2rem;
        }

        .notify-section p {
            font-size: 1rem;
            color: var(--text-secondary);
            margin-bottom: 1rem;
        }

        .email-form {
            display: flex;
            gap: 0.5rem;
            max-width: 420px;
            margin: 0 auto;
        }

        .email-form input[type="email"] {
            flex: 1;
            padding: 0.75rem 1rem;
            font-size: 1rem;
            border: 2px solid #ddd;
            border-radius: 8px;
            outline: none;
            transition: border-color 0.2s;
            font-family: inherit;
        }

        .email-form input[type="email"]:focus {
            border-color: var(--brand-blue);
            box-shadow: 0 0 0 3px rgba(30, 136, 229, 0.15);
        }

        .email-form button {
            padding: 0.75rem 1.5rem;
            font-size: 1rem;
            font-weight: 600;
            color: #ffffff;
            background: linear-gradient(135deg, var(--brand-blue) 0%, var(--brand-blue-dark) 100%);
            border: none;
            border-radius: 8px;
            cursor: pointer;
            transition: transform 0.15s, box-shadow 0.15s;
            font-family: inherit;
            white-space: nowrap;
        }

        .email-form button:hover {
            transform: translateY(-1px);
            box-shadow: 0 4px 12px rgba(30, 136, 229, 0.3);
        }

        .email-form button:focus-visible {
            outline: 3px solid var(--brand-blue-light);
            outline-offset: 2px;
        }

        .email-form button:active {
            transform: translateY(0);
        }

        /* Footer — pinned to bottom */
        footer {
            margin-top: auto;
            padding-top: 2rem;
            font-size: 0.8rem;
            color: var(--text-secondary);
        }

        footer a {
            color: var(--link);
            /* Underlined, so a link inside a sentence does not rely on colour alone. */
            text-decoration: underline;
        }

        footer a:hover {
            text-decoration: underline;
        }

        footer a:focus-visible {
            outline: 2px solid var(--link);
            outline-offset: 2px;
        }

        /* Responsive */
        @media (max-width: 480px) {
            h1 {
                font-size: 1.8rem;
            }

            .tagline {
                font-size: 1rem;
            }

            .email-form {
                flex-direction: column;
            }

            .email-form button {
                width: 100%;
            }
        }

        /* Visually hidden — accessible label for screen readers */
        .visually-hidden {
            position: absolute;
            width: 1px;
            height: 1px;
            padding: 0;
            margin: -1px;
            overflow: hidden;
            clip-path: inset(50%);
            white-space: nowrap;
            border: 0;
        }

        /* Reduced motion */
        @media (prefers-reduced-motion: reduce) {
            * {
                transition: none !important;
                animation: none !important;
            }
        }

        @media (forced-colors: active) {
            h1 {
                -webkit-text-fill-color: currentColor;
                background: none;
                color: CanvasText;
            }
        }
    </style>
</head>
<body>
    <a href="#main" class="skip-link">Skip to main content</a>

    <main id="main" class="container" role="main">
        <?php // Logo ?>
        <div class="logo" aria-label="Go2My.link logo">
            <img src="https://go2my.link/img/logo-320.png"
                 srcset="https://go2my.link/img/logo-320.png 1x, https://go2my.link/img/logo-640.png 2x"
                 alt="<?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8'); ?>"
                 height="72"
                 width="320"
                 class="mb-2"
                 loading="lazy">
        </div>

        <?php // Heading ?>
        <h1>Coming Soon</h1>
        <p class="tagline">A powerful URL shortening platform by MWservices</p>

        <?php // Features preview ?>
        <?php
            echo "<div class=\"features\" aria-label=\"Upcoming features\">";
            echo "<span class=\"feature\">URL Shortening</span>";
            echo "<span class=\"feature\">Custom Domains</span>";
            echo "<span class=\"feature\">Click Analytics</span>";
            echo "</div>";
        ?>

        <?php // A sign-up form used to be here. It posted to "#" and every address typed in was lost (#211). Add it back only with a real handler that stores the address with consent wording, CSRF protection and a rate limit. ?>
    </main>

    <footer>
        <p>&copy; <?php echo date('Y'); ?> <a href="https://www.MWBMPartners.ltd">MWBM Partners Ltd</a> (t/a MWservices). All rights reserved.</p>
    </footer>
</body>
</html>
