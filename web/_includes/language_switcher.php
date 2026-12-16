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
 * 🌐 Go2My.Link — Language Switcher Dropdown
 * ============================================================================
 *
 * Renders a Bootstrap dropdown for switching between active languages.
 * Designed to be included within the navbar (nav.php).
 *
 * Persists the language choice via cookie and session (handled by g2ml_setLocale()).
 *
 * Dependencies: i18n.php (getActiveLanguages(), getLocale())
 *
 * @package    Go2My.Link
 * @subpackage Includes
 * @author     MWBM Partners Ltd (MWservices)
 * @version    0.3.0
 * @since      Phase 2
 *
 * 📖 References:
 *     - Bootstrap Dropdown: https://getbootstrap.com/docs/5.3/components/dropdowns/
 *     - WCAG Language:      https://www.w3.org/TR/WCAG21/#language-of-page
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

// The languages the site offers, and the language of this visit.
if (function_exists('getActiveLanguages')) {
    $activeLanguages = getActiveLanguages();
} else {
    $activeLanguages = [];
}
if (function_exists('getLocale')) {
    $currentLocale = getLocale();
} else {
    $currentLocale = 'en-GB';
}

// Only show the switcher if there are multiple active languages
if (count($activeLanguages) > 1) {
    // The names of the current language, or British English when it is not in the list.
    if (isset($activeLanguages[$currentLocale])) // The current language is in the list.
    {
        $currentLang = $activeLanguages[$currentLocale]; // Use its names.
    }
    else // Not in the list, or listed as null.
    {
        $currentLang = ['nativeName' => 'English', 'name' => 'English (UK)']; // The fallback names.
    }

?>
<li class="nav-item dropdown">
    <a class="nav-link dropdown-toggle" href="#" id="languageSwitcher"
       role="button" data-bs-toggle="dropdown" aria-expanded="false">
        <i class="fas fa-globe" aria-hidden="true"></i>
        <?php // Hidden words before the visible language name, so the button's spoken name contains what is on screen (#337, WCAG 2.5.3). ?>
        <span class="visually-hidden"><?php if (function_exists('__')) { echo __('nav.language'); } else { echo 'Language'; } // The word "Language". ?>: </span>
        <span class="d-none d-lg-inline"><?php echo htmlspecialchars($currentLang['nativeName'], ENT_QUOTES, 'UTF-8'); ?></span>
    </a>
    <ul class="dropdown-menu dropdown-menu-end" aria-labelledby="languageSwitcher">
        <?php foreach ($activeLanguages as $localeCode => $langInfo) { ?>
            <?php
            // Build the URL with the lang parameter
            if (isset($_SERVER['REQUEST_URI'])) // The server reported the address asked for.
            {
                $currentURL = $_SERVER['REQUEST_URI']; // Use it.
            }
            else // Not reported.
            {
                $currentURL = '/'; // Fall back to the home page.
            }
            // Remove any existing lang= parameter
            $cleanURL   = preg_replace('/([?&])lang=[^&]*(&|$)/', '$1', $currentURL);
            $cleanURL   = rtrim($cleanURL, '?&');
            if ((strpos($cleanURL, '?') !== false)) {
                $separator = '&';
            } else {
                $separator = '?';
            }
            $switchURL   = $cleanURL . $separator . 'lang=' . urlencode($localeCode);
            $isCurrent   = ($localeCode === $currentLocale);
            ?>
            <li>
                <a class="dropdown-item<?php if ($isCurrent) { echo ' active'; } ?>"
                   href="<?php echo htmlspecialchars($switchURL, ENT_QUOTES, 'UTF-8'); ?>"
                   rel="nofollow"
                   <?php if ($isCurrent) { echo 'aria-current="true"'; } ?>
                   lang="<?php echo htmlspecialchars($localeCode, ENT_QUOTES, 'UTF-8'); ?>"
                   dir="<?php echo htmlspecialchars($langInfo['direction'], ENT_QUOTES, 'UTF-8'); ?>">
                    <?php echo htmlspecialchars($langInfo['nativeName'], ENT_QUOTES, 'UTF-8'); ?>
                    <small class="text-muted ms-1">(<?php echo htmlspecialchars($langInfo['name'], ENT_QUOTES, 'UTF-8'); ?>)</small>
                </a>
            </li>
        <?php } ?>
    </ul>
</li>
<?php } ?>
