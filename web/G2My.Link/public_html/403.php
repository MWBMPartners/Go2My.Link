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
 * 🔒 Go2My.Link — 403 Forbidden Error Page (Component B)
 * ============================================================================
 *
 * Branded error page for requests Apache itself denies (e.g. a blocked
 * directory such as .auth/, _includes/, etc. — see the "Block Private
 * Directories" rules in .htaccess). Self-contained HTML — does not use the
 * shared header/nav/footer templates (Component B is performance-critical).
 *
 * Reached via the ErrorDocument 403 directive in .htaccess, which routes back
 * through index.php (?http_error=403) so G2ML_COMPONENT/page_init.php are
 * already defined before this file's Direct Access Guard runs — see index.php
 * Step 3b.
 *
 * Expected variables from the including file (index.php):
 *   - $errorTitle   (string) — Error heading text
 *   - $errorMessage (string) — Descriptive error message
 *
 * @package    Go2My.Link
 * @subpackage ComponentB
 * @author     MWBM Partners Ltd (MWservices)
 * @version    0.1.0
 * @since      Phase 6 (#114)
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
if (!defined('G2ML_COMPONENT'))
{
    header('Location: https://go2my.link', true, 302);
    exit;
}

// ============================================================================
// 📋 Set Default Values
// ============================================================================
if (!isset($errorTitle)) {
    $errorTitle = g2ml_shortlinkText('error.403_title', '403 — Forbidden');
}
if (!isset($errorMessage)) {
    $errorMessage = g2ml_shortlinkText('error.403_message', 'You do not have permission to access this resource.');
}
if (function_exists('getSetting')) {
    $siteName = getSetting('site.name', 'Go2My.Link');
} else {
    $siteName = 'Go2My.Link';
}
$goHomeLabel    = g2ml_shortlinkText('error.go_home', 'Go Home');
$poweredByLabel = g2ml_shortlinkText('error.powered_by', 'Powered by');
$mainSiteURL  = 'https://go2my.link';
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(g2ml_shortlinkLocale(), ENT_QUOTES, 'UTF-8'); ?>" dir="<?php echo htmlspecialchars(g2ml_shortlinkDirection(), ENT_QUOTES, 'UTF-8'); ?>" data-bs-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title><?php echo htmlspecialchars($errorTitle, ENT_QUOTES, 'UTF-8'); ?> — <?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8'); ?></title>

    <?php // Bootstrap 5.3 CSS: CDN first; a local copy in /vendor/ if the CDN fails. ?>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH"
          crossorigin="anonymous"
          onerror="var l=document.createElement('link');l.rel='stylesheet';l.href='/vendor/bootstrap/css/bootstrap.min.css';this.parentNode.insertBefore(l, this.nextSibling);">

    <?php // Font Awesome 6: CDN first; a local copy in /vendor/ if the CDN fails. ?>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css"
          integrity="sha512-DTOQO9RWCH3ppGqcWaEA1BIZOC6xxalwEsw9c2QQeAIftl+Vegovlnee1c9QX4TctnWMn13TZye+giMm8e2LwA=="
          crossorigin="anonymous"
          onerror="var l=document.createElement('link');l.rel='stylesheet';l.href='/vendor/fontawesome/css/all.min.css';this.parentNode.insertBefore(l, this.nextSibling);">

    <!-- 🌓 Light or dark follows the device, set before first paint (#354) -->
    <script>
        (function()
        {
            try
            {
                localStorage.removeItem('g2ml-theme'); // Older releases stored the theme here.
            }
            catch (e)
            {
                // Blocked storage holds nothing to delete.
            }
            if (!window.matchMedia)
            {
                return; // The page stays light.
            }
            var query = window.matchMedia('(prefers-color-scheme: dark)'); // The device's setting.
            function follow()
            {
                var theme = 'light'; // Unless the device asks for dark.
                if (query.matches)
                {
                    theme = 'dark'; // The device asks for dark.
                }
                document.documentElement.setAttribute('data-bs-theme', theme);
            }
            follow(); // Now.
            if (query.addEventListener)
            {
                query.addEventListener('change', follow); // And when the device changes.
            }
        })();
    </script>

    <style>
        /* 🎨 Minimal self-contained styles for error page */
        body {
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .error-container {
            box-sizing: border-box;
            width: 100%;
            overflow-wrap: anywhere;
            max-width: 500px;
            text-align: center;
            padding: 2rem;
        }
        .error-icon {
            font-size: 4rem;
            opacity: 0.6;
            margin-bottom: 1.5rem;
        }
    </style>
</head>
<body>

    <main class="error-container">
        <!-- 🔒 Error Icon -->
        <div class="error-icon text-danger" aria-hidden="true">
            <i class="fas fa-lock"></i>
        </div>

        <!-- 📋 Error Title -->
        <h1 class="h3 mb-3"><?php echo htmlspecialchars($errorTitle, ENT_QUOTES, 'UTF-8'); ?></h1>

        <!-- 📋 Error Message -->
        <p class="text-body-secondary mb-4"><?php echo htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8'); ?></p>

        <!-- 🔗 CTA Button -->
        <div class="mb-4">
            <a href="<?php echo htmlspecialchars($mainSiteURL, ENT_QUOTES, 'UTF-8'); ?>"
               class="btn btn-primary btn-lg">
                <i class="fas fa-home" aria-hidden="true"></i>
                <?php echo htmlspecialchars($goHomeLabel, ENT_QUOTES, 'UTF-8'); ?>
            </a>
        </div>

        <!-- 📋 Powered By -->
        <p class="text-body-secondary small">
            <?php echo htmlspecialchars($poweredByLabel, ENT_QUOTES, 'UTF-8'); ?>
            <a href="<?php echo htmlspecialchars($mainSiteURL, ENT_QUOTES, 'UTF-8'); ?>">
                <?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8'); ?>
            </a>
        </p>
    </main>

</body>
</html>
