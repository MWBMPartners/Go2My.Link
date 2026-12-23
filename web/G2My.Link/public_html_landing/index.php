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
$g2mlGateSite = 'short'; // Which site this page belongs to.
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_includes' . DIRECTORY_SEPARATOR . 'test_gate_standalone.php'; // The check.
?>
<!DOCTYPE html>
<html lang="en-GB" dir="ltr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>G2My.link — Coming Soon</title>
    <meta name="description" content="G2My.link — The shortlink redirect domain for Go2My.Link. Coming soon.">
    <meta name="robots" content="noindex, nofollow">

    <?php // Favicon ?>
    <link rel="icon" type="image/x-icon" href="/favicon.ico">

    <style>
        /* =================================================================
           G2My.Link — Coming Soon Landing Page
           Minimal branding — redirect domain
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
            --brand-grey: #555555;
            --text-primary: #333333;
            --text-secondary: #666666;
            /* Link and focus colour: at least 4.5:1 on every light background. */
            --link: #1565C0;
            /* Behind the white words of the skip link: at least 4.5:1. */
            --skip-background: #1565C0;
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
                --bg-primary: #1a1a2e;
                --bg-gradient-start: #16213e;
                --bg-gradient-end: #0f3460;
            }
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

        .skip-link {
            position: absolute;
            top: -100%;
            left: 0;
            background: var(--skip-background);
            color: #ffffff;
            padding: 0.5rem 1rem;
            z-index: 1000;
            text-decoration: none;
        }

        .skip-link:focus {
            top: 0;
        }

        .container {
            max-width: 500px;
            width: 100%;
            text-align: center;
            margin-top: auto;
            margin-bottom: auto;
        }

        /* Minimal logo — icon only for redirect domain */
        .logo {
            margin-bottom: 2rem;
        }

        .logo img {
            width: 120px;
            height: auto;
        }

        h1 {
            font-size: 2rem;
            font-weight: 700;
            margin-bottom: 0.5rem;
            /* Darker blue in light mode, lighter in dark mode. */
            color: var(--link);
        }

        .tagline {
            font-size: 1.1rem;
            color: var(--text-secondary);
            margin-bottom: 1.5rem;
        }

        .info {
            background: rgba(255, 255, 255, 0.8);
            border-radius: 8px;
            padding: 1.5rem;
            margin-bottom: 2rem;
            border: 1px solid rgba(30, 136, 229, 0.15);
        }

        @media (prefers-color-scheme: dark) {
            .info {
                background: rgba(255, 255, 255, 0.08);
                border-color: rgba(79, 195, 247, 0.2);
            }
        }

        .info p {
            color: var(--text-secondary);
            font-size: 0.95rem;
        }

        .info a {
            color: var(--link);
            /* Underlined, so a link inside a sentence does not rely on colour alone. */
            text-decoration: underline;
            font-weight: 600;
        }

        .info a:hover {
            text-decoration: underline;
        }

        .info a:focus-visible {
            outline: 2px solid var(--link);
            outline-offset: 2px;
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

        @media (max-width: 480px) {
            h1 {
                font-size: 1.5rem;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            * {
                transition: none !important;
            }
        }

        /* The device asks for more contrast (D-079). */
        @media (prefers-contrast: more) {
            :root {
                --text-primary: #000000; /* Main text. */
                --text-secondary: #000000; /* No faint text. */
                --link: #0a3d7a; /* Links. */
                --skip-background: #0a3d7a; /* Behind the skip link. */
                --bg-gradient-start: #ffffff; /* One end of the page colour. */
                --bg-gradient-end: #ffffff; /* The other end. */
            }

            .info {
                background: transparent; /* The fill. */
                border: 2px solid var(--text-primary); /* A visible edge. */
            }

            a:focus-visible,
            .info a:focus-visible {
                outline-style: solid; /* So the ring is drawn on every link. */
                outline-color: var(--link); /* In the link colour. */
                outline-width: 5px; /* A thicker ring. */
            }
        }

        @media (prefers-contrast: more) and (prefers-color-scheme: dark) {
            :root {
                --text-primary: #ffffff; /* Main text. */
                --text-secondary: #ffffff; /* No faint text. */
                --link: #9ecbff; /* Links. */
                --skip-background: #0a3d7a; /* Behind the skip link. */
                --bg-gradient-start: #000000; /* One end of the page colour. */
                --bg-gradient-end: #000000; /* The other end. */
            }
        }

        /* A Windows high-contrast theme: the ring in its highlight colour. */
        @media (forced-colors: active) {
            a:focus-visible,
            .info a:focus-visible {
                outline-style: solid; /* So the ring is drawn on every link. */
                outline-color: Highlight; /* In the theme's highlight colour. */
            }
        }
    </style>
</head>
<body>
    <a href="#main" class="skip-link">Skip to main content</a>

    <main id="main" class="container" role="main">
        <?php // Logo ?>
        <div class="logo" aria-label="G2My.link logo">
            <img src="https://go2my.link/img/logo-160.png"
                 srcset="https://go2my.link/img/logo-160.png 1x, https://go2my.link/img/logo-320.png 2x"
                 alt="Go2My.Link"
                 width="120"
                 height="27"
                 loading="eager">
        </div>

        <h1>G2My.link</h1>
        <p class="tagline">Shortlink Redirect Domain</p>

        <div class="info">
            <p>This domain serves as the redirect engine for <a href="https://go2my.link">Go2My.Link</a> shortened URLs.</p>
            <p style="margin-top: 0.75rem;">The full service is coming soon. Visit <a href="https://go2my.link">go2my.link</a> for more information.</p>
        </div>
    </main>

    <footer>
        <p>&copy; <?php echo date('Y'); // The current year, for the copyright line. ?> <a href="https://www.MWBMpartners.LTD">MWBM Partners Ltd</a> (MWservices)</p>
    </footer>

</body>
</html>
