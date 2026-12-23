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
 * 🔍 Go2My.Link — Destination Validation Page (Component B)
 * ============================================================================
 *
 * Shown when the destination URL fails the validateDestination() check.
 * Displays a safety warning and countdown before redirecting to the
 * original destination (with a manual fallback link to the org fallback URL).
 * The countdown is long (30 seconds unless the setting says otherwise) and a
 * button stops it (WCAG 2.2.1, owner decision D-074). Without JavaScript the
 * page never moves by itself.
 *
 * Expected variables from the including file (index.php):
 *   - $destination  (string) — The original destination URL
 *   - $orgHandle    (string|null) — Organisation handle for fallback
 *   - $shortCode    (string) — The short code that was resolved
 *
 * @package    Go2My.Link
 * @subpackage ComponentB
 * @author     MWBM Partners Ltd (MWservices)
 * @version    0.4.0
 * @since      Phase 3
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

// The rules that make this page follow the visitor's device (#354, D-079).
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'device_display.php'; // Shared rules.

// ============================================================================
// 📋 Set Default Values
// ============================================================================
// The address the visitor was heading for; empty when the including page set none.
if (!isset($destination)) {
    $destination = '';
}
if (function_exists('getSetting')) {
    $siteName = getSetting('site.name', 'Go2My.Link');
} else {
    $siteName = 'Go2My.Link';
}
$mainSiteURL  = 'https://go2my.link';

// The page's words (#290). {seconds} is left in place here and filled in where
// it is printed, so the visible number can sit in its own element.
$pageTitle         = g2ml_shortlinkText('shortlink.checking_title', 'Checking Link Safety');
$pageMessage       = g2ml_shortlinkText('shortlink.checking_message', 'We could not verify the safety of the destination for this short link.');
$destinationLabel  = g2ml_shortlinkText('shortlink.checking_destination', 'Destination:');
$cautionLabel      = g2ml_shortlinkText('shortlink.checking_caution', 'Proceed with caution.');
$cautionText       = g2ml_shortlinkText('shortlink.checking_advice', 'The destination may be temporarily unavailable or may have moved. If you do not trust this link, use the safe alternative below.');
$proceedingText    = g2ml_shortlinkText('shortlink.checking_proceeding', 'Proceeding in {seconds} seconds...');
$announceManyText  = g2ml_shortlinkText('shortlink.checking_announce_many', 'Proceeding in {seconds} seconds');
$countdownLabel    = g2ml_shortlinkText('shortlink.checking_countdown_label', 'Redirect countdown');
$proceedLabel      = g2ml_shortlinkText('shortlink.checking_proceed', 'Proceed Anyway');
$safeLabel         = g2ml_shortlinkText('shortlink.checking_safe', 'Go Somewhere Safe');
// The button that stops the countdown, and what it says afterwards (D-074).
$stopLabel         = g2ml_shortlinkText('shortlink.checking_stop', 'Stop the countdown');
// The button's own words once the countdown has stopped.
$stoppedLabel      = g2ml_shortlinkText('shortlink.checking_stopped_label', 'Countdown stopped');
// The sentence shown and read out once the countdown has stopped.
$stoppedText       = g2ml_shortlinkText('shortlink.checking_stopped', 'The countdown is stopped. This page stays here until you choose a button.');
// What a visitor without JavaScript reads instead of a countdown.
$noScriptText      = g2ml_shortlinkText('shortlink.checking_noscript', 'This page does not move on by itself.');
// The words of the plain link to the safe page, for the same visitor.
$noScriptLinkLabel = g2ml_shortlinkText('shortlink.checking_noscript_link', 'Go to a safe page');
$poweredByLabel    = g2ml_shortlinkText('error.powered_by', 'Powered by');

// Fallback URL goes to the org fallback (NOT the unverified destination)
if (function_exists('getDomainFallbackURL')) {
    // The organisation the short domain belongs to; the default organisation when the including page set none.
    if (isset($orgHandle)) {
        $fallbackOrgHandle = $orgHandle;
    } else {
        $fallbackOrgHandle = '[default]';
    }
    // Ask for that organisation's fallback address.
    $fallbackURL = getDomainFallbackURL($fallbackOrgHandle);
} else {
    $fallbackURL = $mainSiteURL;
}

// Countdown delay from settings (default: 30 seconds, owner decision D-074)
if (function_exists('getSetting')) {
    // Read the number of seconds somebody set, or 30 when there is none.
    $countdownDelay = (int) getSetting('redirect.fallback_delay', 30);
} else {
    // The settings cannot be read, so use the default.
    $countdownDelay = 30;
}

// Zero or text would move the visitor on at once, and a few seconds is not long
// enough to read the warning or to hear the one reminder at ten seconds (D-074).
if ($countdownDelay < 1) {
    // Use the default instead.
    $countdownDelay = 30;
} elseif ($countdownDelay < 20) {
    // Never shorter than twenty seconds.
    $countdownDelay = 20;
}

// ============================================================================
// 🛡️ Scheme-guard every URL before it reaches an href / JS sink (F-003 / #99)
// ============================================================================
// A migrated legacy URL with a javascript:/data:/vbscript: scheme would become
// a live XSS / open-redirect vector once emitted into an href or
// window.location.href. g2ml_sanitiseURL() (loaded by page_init.php for
// Component B) returns false for anything that is not a valid http(s) URL, so
// we drop any destination/fallback that fails the guard back to the safe main
// site. htmlspecialchars(..., ENT_QUOTES) is still applied at every sink.

// Use the shared address check when it is loaded, and a plain http(s) check when it is not.
if (function_exists('g2ml_sanitiseURL'))
{
    // The destination, or false when it is not a valid http(s) address.
    $safeDestination = g2ml_sanitiseURL($destination);

    // An address that failed the check is dropped, so no link is shown for it.
    if ($safeDestination === false)
    {
        $safeDestination = '';
    }

    // The fallback address, or false when it is not a valid http(s) address.
    $safeFallbackURL = g2ml_sanitiseURL($fallbackURL);

    // A fallback that failed the check is replaced by the main site.
    if ($safeFallbackURL === false)
    {
        $safeFallbackURL = $mainSiteURL;
    }
}
else
{
    // Defensive fallback if the shared helper is ever unavailable in this
    // include path: an http(s)-only scheme guard consistent with house style.
    if (preg_match('#^https?://#i', $destination) === 1)
    {
        $safeDestination = $destination;
    }
    else
    {
        $safeDestination = '';
    }

    // Keep the fallback only when it starts with http:// or https://; otherwise use the main site.
    if (preg_match('#^https?://#i', $fallbackURL) === 1)
    {
        $safeFallbackURL = $fallbackURL;
    }
    else
    {
        $safeFallbackURL = $mainSiteURL;
    }
}

// Show the destination domain for user context (not the full URL for safety).
// Derived from the GUARDED destination so a rejected scheme yields no domain.
$destinationDomain = '';
if ($safeDestination !== '')
{
    // Split the guarded address into its parts (false when it cannot be read).
    $parsed = parse_url($safeDestination);
    // Keep the host name when there is one; otherwise show no domain.
    if (isset($parsed['host']))
    {
        $destinationDomain = $parsed['host'];
    }
    else
    {
        $destinationDomain = '';
    }
}
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(g2ml_shortlinkLocale(), ENT_QUOTES, 'UTF-8'); ?>" dir="<?php echo htmlspecialchars(g2ml_shortlinkDirection(), ENT_QUOTES, 'UTF-8'); ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title><?php echo htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8'); ?> — <?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8'); ?></title>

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

    <?php echo g2ml_deviceOldThemeScript(); // Deletes what an older release stored. ?>

    <style>
        /* 🎨 Minimal self-contained styles for validation page */
        body {
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .validation-container {
            box-sizing: border-box;
            width: 100%;
            overflow-wrap: anywhere;
            max-width: 550px;
            text-align: center;
            padding: 2rem;
        }
        .validation-icon {
            font-size: 4rem;
            margin-bottom: 1.5rem;
        }
        .countdown-number {
            font-size: 1.5rem;
            font-weight: bold;
        }
        /* Someone who asked for less motion gets the number, not the moving bar. */
        @media (prefers-reduced-motion: reduce) {
            /* Hide the shrinking bar; the countdown and its button still work. */
            .countdown-progress {
                display: none;
            }
        }
        .destination-domain {
            font-family: monospace;
            word-break: break-all;
        }
    </style>
    <style type="text/css">
<?php echo g2ml_deviceBootstrapPageCSS(); // Dark, contrast, movement and forced colours follow the device (D-079). ?>

    </style>
</head>
<body>

    <main class="validation-container">
        <!-- 🔍 Validation Icon -->
        <div class="validation-icon text-warning" aria-hidden="true">
            <i class="fas fa-shield-halved"></i>
        </div>

        <!-- 📋 Title -->
        <h1 class="h3 mb-3"><?php echo htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8'); // The heading, made safe for HTML. ?></h1>

        <!-- 📋 Message -->
        <p class="text-body-secondary mb-2">
            <?php echo htmlspecialchars($pageMessage, ENT_QUOTES, 'UTF-8'); // The explanation, made safe for HTML. ?>
        </p>

        <?php if ($destinationDomain !== '') { // Show the destination's domain only when there is one. ?>
        <p class="text-body-secondary mb-4">
            <?php echo htmlspecialchars($destinationLabel, ENT_QUOTES, 'UTF-8'); ?> <span class="destination-domain"><?php echo htmlspecialchars($destinationDomain, ENT_QUOTES, 'UTF-8'); ?></span>
        </p>
        <?php } ?>

        <!-- ⚠️ Warning -->
        <div class="alert alert-warning text-start mb-4" role="alert">
            <i class="fas fa-exclamation-triangle" aria-hidden="true"></i>
            <strong><?php echo htmlspecialchars($cautionLabel, ENT_QUOTES, 'UTF-8'); // The short warning, made safe for HTML. ?></strong>
            <?php echo htmlspecialchars($cautionText, ENT_QUOTES, 'UTF-8'); ?>
        </div>

        <!-- ⏱️ Countdown: hidden until the script starts it, so nobody without JavaScript is told the page will move -->
        <div id="countdown-block" class="mb-3" role="group" aria-label="<?php echo htmlspecialchars($countdownLabel, ENT_QUOTES, 'UTF-8'); // The group's name for screen readers, made safe for HTML. ?>" hidden>
            <!-- The visible number. It is not a live region, so it is not read out every second. -->
            <p id="countdown-text" class="text-body-secondary">
                <?php echo str_replace('{seconds}', '<span id="countdown" class="countdown-number">' . (int) $countdownDelay . '</span>', htmlspecialchars($proceedingText, ENT_QUOTES, 'UTF-8')); ?>
            </p>
            <!-- A picture of the time left. Hidden from screen readers, which have the sentence above. -->
            <div id="countdown-progress" class="progress countdown-progress mb-3" aria-hidden="true" style="height: 4px;">
                <!-- The part of the bar that shrinks. -->
                <div id="countdown-bar" class="progress-bar bg-warning" style="width: 100%;"></div>
            </div>
            <!-- Stops the countdown (WCAG 2.2.1). It comes before the other buttons, so Tab reaches it first. -->
            <button type="button" id="countdown-stop" class="btn btn-secondary">
                <?php echo htmlspecialchars($stopLabel, ENT_QUOTES, 'UTF-8'); ?>
            </button>
        </div>

        <!-- 🔗 Action Buttons -->
        <div class="d-flex justify-content-center gap-3 mb-4">
            <?php if ($safeDestination !== '') { // The proceed button appears only when the destination passed the address check. ?>
            <a href="<?php echo htmlspecialchars($safeDestination, ENT_QUOTES, 'UTF-8'); ?>"
               class="btn btn-warning text-dark"
               rel="noopener noreferrer">
                <i class="fas fa-external-link-alt" aria-hidden="true"></i>
                <?php echo htmlspecialchars($proceedLabel, ENT_QUOTES, 'UTF-8'); ?>
            </a>
            <?php } ?>

            <a href="<?php echo htmlspecialchars($safeFallbackURL, ENT_QUOTES, 'UTF-8'); // The safe page's address, made safe for HTML. ?>"
               class="btn btn-primary">
                <i class="fas fa-shield-alt" aria-hidden="true"></i>
                <?php echo htmlspecialchars($safeLabel, ENT_QUOTES, 'UTF-8'); ?>
            </a>
        </div>

        <!-- ♿ Without JavaScript: no countdown and no automatic move, only a link -->
        <noscript>
            <p class="text-body-secondary">
                <?php echo htmlspecialchars($noScriptText, ENT_QUOTES, 'UTF-8'); // The sentence for visitors without JavaScript, made safe for HTML. ?>
                <!-- The link goes to the safe page, never to the unchecked destination. -->
                <a href="<?php echo htmlspecialchars($safeFallbackURL, ENT_QUOTES, 'UTF-8'); ?>">
                    <?php echo htmlspecialchars($noScriptLinkLabel, ENT_QUOTES, 'UTF-8'); ?>
                </a>
            </p>
        </noscript>

        <!-- 📋 Powered By -->
        <p class="text-body-secondary small">
            <?php echo htmlspecialchars($poweredByLabel, ENT_QUOTES, 'UTF-8'); // The words before the site name, made safe for HTML. ?>
            <a href="<?php echo htmlspecialchars($mainSiteURL, ENT_QUOTES, 'UTF-8'); ?>">
                <?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8'); ?>
            </a>
        </p>
    </main>

    <!-- ♿ ARIA Live Region for Countdown Announcements (polite: a countdown is not urgent) -->
    <div id="countdown-status" class="visually-hidden" aria-live="polite" role="status"></div>

    <!-- ⏱️ Countdown Timer Script — Redirects to the DESTINATION (not fallback) -->
    <script>
        (function() {
            // Seconds left, and the number the countdown started from.
            var remaining      = <?php echo (int) $countdownDelay; // The number of seconds, as a whole number. ?>;
            var total          = remaining;
            // JSON_HEX_TAG stops an address containing a closing script tag from ending this script early.
            var destinationURL = <?php echo json_encode($safeDestination, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE); ?>;
            var fallbackURL    = <?php echo json_encode($safeFallbackURL, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE); ?>;
            // The words used by the script.
            var announceMany   = <?php echo json_encode($announceManyText, JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE); ?>;
            var stoppedLabel   = <?php echo json_encode($stoppedLabel, JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE); ?>;
            var stoppedText    = <?php echo json_encode($stoppedText, JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE); ?>;
            // The parts of the page the script changes.
            var blockEl        = document.getElementById('countdown-block');
            var textEl         = document.getElementById('countdown-text');
            var countdownEl    = document.getElementById('countdown');
            var progressEl     = document.getElementById('countdown-progress');
            var barEl          = document.getElementById('countdown-bar');
            var stopEl         = document.getElementById('countdown-stop');
            var statusEl       = document.getElementById('countdown-status');

            // Never move the visitor unless the button that stops the move is there.
            if (!blockEl || !stopEl) {
                return;
            }

            // If no destination, redirect to fallback instead
            var targetURL;
            if (destinationURL && destinationURL !== '') {
                targetURL = destinationURL;
            } else {
                targetURL = fallbackURL;
            }

            // Show the countdown now that it is about to run.
            blockEl.hidden = false;

            // Run once a second.
            var timer = setInterval(function() {
                // One second has passed.
                remaining--;

                // Update the visible number.
                if (countdownEl) {
                    countdownEl.textContent = remaining;
                }

                // Shorten the bar to match.
                if (barEl) {
                    barEl.style.width = ((remaining / total) * 100) + '%';
                }

                // Screen readers hear one reminder, ten seconds before the move.
                if (statusEl && remaining === 10) {
                    statusEl.textContent = announceMany.replace('{seconds}', remaining);
                }

                // Time is up: stop the clock and move on.
                if (remaining <= 0) {
                    clearInterval(timer);
                    window.location.href = targetURL;
                }
            }, 1000);

            // A native button, so a click, Enter and Space all work.
            stopEl.addEventListener('click', function() {
                // Nothing more will happen by itself.
                clearInterval(timer);
                // Say so on screen, in place of the countdown sentence.
                if (textEl) {
                    textEl.textContent = stoppedText;
                }
                // The bar has nothing left to show.
                if (progressEl) {
                    progressEl.hidden = true;
                }
                // Keep the button, and so the keyboard focus, but mark it as used.
                stopEl.textContent = stoppedLabel;
                stopEl.setAttribute('aria-disabled', 'true');
                // Tell screen readers once, politely.
                if (statusEl) {
                    statusEl.textContent = stoppedText;
                }
            });
        })();
    </script>

</body>
</html>
