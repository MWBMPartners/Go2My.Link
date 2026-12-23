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
 * 🌍 Go2My.Link — Interim Google Translate Widget
 * ============================================================================
 *
 * Adds the Google Translate inline widget as an interim solution until
 * formal professional translations are available (Phase 10).
 *
 * This widget is included in footer.php and provides machine translation
 * for languages that don't have formal translations yet.
 *
 * The widget is hidden when the current locale has formal translations
 * (completionPercent >= 80 in tblLanguages).
 *
 * Dependencies: i18n.php (getLocale(), getActiveLanguages())
 *
 * @package    Go2My.Link
 * @subpackage Includes
 * @author     MWBM Partners Ltd (MWservices)
 * @version    0.3.0
 * @since      Phase 2
 *
 * 📖 References:
 *     - Google Translate Widget: https://cloud.google.com/translate/docs/basic/translating-text
 *     - Privacy: The widget sends page content to Google for translation.
 *       This is noted in the Privacy Policy (Phase 10).
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
// Compares the real resolved paths, not just the file names. Comparing names
// wrongly fired when a different file with the same name (for example the
// admin cron.php endpoint loading the shared cron.php library) was the script
// being run, which redirected before the endpoint's jobs could run (#198).
// realpath('') returns the current folder, hence the empty check.
if (isset($_SERVER['SCRIPT_FILENAME'])) // The web server told us which script is running.
{
    $g2mlGuardRawScript = $_SERVER['SCRIPT_FILENAME']; // Use the reported path.
}
else // Not reported.
{
    $g2mlGuardRawScript = ''; // Treat it as empty so the guard does nothing.
}
$g2mlGuardScriptPath = (string) $g2mlGuardRawScript; // Always a string for the path comparison below.
unset($g2mlGuardRawScript); // Keep the global scope clean.
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__))
{
    header('Location: https://go2my.link');
    exit;
}
unset($g2mlGuardScriptPath);

// Only show the translate widget if the current language doesn't have
// high-quality formal translations
if (function_exists('getLocale')) {
    $currentLocale = getLocale();
} else {
    $currentLocale = 'en-GB';
}

// The site's default language, or British English when none is recorded.
if (isset($GLOBALS['_g2ml_default_locale'])) // The default language is recorded.
{
    $defaultLocale = $GLOBALS['_g2ml_default_locale']; // Use it.
}
else // Not recorded, or null.
{
    $defaultLocale = 'en-GB'; // The fallback language.
}

// Don't show widget for the default language (English already complete)
if ($currentLocale === $defaultLocale)
{
    return;
}
?>

<?php
// Interim Google Translate Widget
// This will be removed when formal translations are complete (Phase 10)
?>
<div id="g2ml-translate-widget" class="text-center py-2"
     style="background:#f8f9fa;border-top:1px solid #dee2e6;">
    <small class="text-muted">
        <i class="fas fa-language" aria-hidden="true"></i>
        <?php if (function_exists('__')) { echo __('translate.powered_by'); } else { echo 'Machine translation powered by'; } ?>
    </small>
    <div id="google_translate_element" class="d-inline-block ms-2"></div>
</div>

<?php
// Google Translate initialisation
// 📖 Reference: https://cloud.google.com/translate/docs/basic/translating-text
?>
<script>
    function googleTranslateElementInit() {
        new google.translate.TranslateElement({
            pageLanguage: '<?php echo htmlspecialchars(explode('-', $defaultLocale)[0], ENT_QUOTES, 'UTF-8'); ?>',
            includedLanguages: 'en,es,fr,de,pt,ar,zh-CN,ja,hi',
            layout: google.translate.TranslateElement.InlineLayout.SIMPLE,
            autoDisplay: false
        }, 'google_translate_element');
    }
</script>
<script src="https://translate.google.com/translate_a/element.js?cb=googleTranslateElementInit" async defer></script>
