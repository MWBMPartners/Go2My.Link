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
 * 🧭 Go2My.Link — Navigation Bar Include
 * ============================================================================
 *
 * Responsive Bootstrap 5 navbar with i18n support and login state placeholder.
 * Adapts content based on the current component (A, B, C, Admin).
 *
 * Dependencies: page_init.php, accessibility.php, i18n.php
 *
 * @package    Go2My.Link
 * @subpackage Includes
 * @author     MWBM Partners Ltd (MWservices)
 * @version    0.7.0
 * @since      Phase 2 (display settings #354, auth dropdown Phase 4, org link Phase 5, privacy Phase 6)
 *
 * 📖 References:
 *     - Bootstrap Navbar: https://getbootstrap.com/docs/5.3/components/navbar/
 *     - WCAG Navigation:  https://www.w3.org/TR/WCAG21/#multiple-ways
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

// ============================================================================
// 📋 Navigation Configuration
// ============================================================================
// g2ml_getComponent() (page_init.php) is a typed wrapper around
// G2ML_COMPONENT — see its docblock for why this include reads the
// constant through that function rather than directly: each component's
// entry point defines G2ML_COMPONENT with a DIFFERENT literal, which
// would otherwise make PHPStan (incorrectly) treat the per-component
// branching below as dead code.
$component = g2ml_getComponent();

// Links to pages that exist only on the main site (About, Pricing, Log Out
// and so on) go through g2ml_mainSiteURL() (page_init.php). On the dashboard
// a plain "/about" would give "page not found". "Home" and the logo stay as
// "/", which is the dashboard's own home page there.
if (function_exists('getSetting')) {
    $siteName = getSetting('site.name', 'Go2My.Link');
} else {
    $siteName = 'Go2My.Link';
}
$isLoggedIn   = isset($_SESSION['user_uid']) && $_SESSION['user_uid'] > 0;
if (function_exists('getCurrentRoute')) {
    $currentRoute = getCurrentRoute();
} else {
    $currentRoute = '';
}

// Whether the person signed in still has to accept the Terms (#365, D-095).
// Their menu then offers only what is open to them, not links that would
// all lead back to the acceptance page.
$g2mlNavTermsPending = false;

// Set by terms.php → g2ml_termsGateEnforce() on this request.
if (function_exists('g2ml_termsPending'))
{
    // True or false.
    $g2mlNavTermsPending = g2ml_termsPending();
}
?>

<?php
// Navigation
// 📖 Reference: https://getbootstrap.com/docs/5.3/components/navbar/
?>
<header>
<nav class="navbar navbar-expand-lg bg-primary" data-bs-theme="dark" aria-label="<?php if (function_exists('__')) { echo __('nav.aria_label'); } else { echo 'Main navigation'; } ?>">
    <div class="container">

        <?php
        // The logo's dark lettering would nearly disappear on the deep blue bar, so it sits on a white rounded chip.
        // The logo is shown 160 pixels wide and 36 high. The image is made at exactly that size, plus one twice as
        // large for sharp screens, so the browser fetches about 12 KB (37 KB on a sharp screen). It used to fetch a
        // 350 KB picture wrapped as an SVG on every page (#285). The address is on go2my.link so the dashboard
        // does not need copies of its own.
        ?>
        <a class="navbar-brand d-flex align-items-center" href="/">
            <span class="d-inline-block bg-white rounded px-2 py-1">
                <img src="https://go2my.link/img/logo-160.png"
                     srcset="https://go2my.link/img/logo-160.png 1x, https://go2my.link/img/logo-320.png 2x"
                     alt="<?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8'); ?>"
                     height="36"
                     width="160"
                     class="d-block"
                     loading="eager">
            </span>
        </a>

        <?php // Mobile toggle button ?>
        <button class="navbar-toggler" type="button"
                data-bs-toggle="collapse" data-bs-target="#mainNavbar"
                aria-controls="mainNavbar" aria-expanded="false"
                aria-label="<?php if (function_exists('__')) { echo __('nav.toggle'); } else { echo 'Toggle navigation'; } ?>">
            <span class="navbar-toggler-icon" aria-hidden="true"></span>
        </button>

        <?php // Collapsible content ?>
        <div class="collapse navbar-collapse" id="mainNavbar">

            <?php if ($component === 'A' || $component === 'Admin') { ?>
            <?php // Component A (Main Website) + Admin Navigation ?>
            <ul class="navbar-nav me-auto mb-2 mb-lg-0">
                <li class="nav-item">
                    <a class="nav-link<?php if ($currentRoute === '') { echo ' active'; } ?>"
                       <?php if ($currentRoute === '') { echo 'aria-current="page"'; } ?>
                       href="/">
                        <i class="fas fa-home" aria-hidden="true"></i>
                        <?php if (function_exists('__')) { echo __('nav.home'); } else { echo 'Home'; } ?>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link<?php if ($currentRoute === 'about') { echo ' active'; } ?>"
                       <?php if ($currentRoute === 'about') { echo 'aria-current="page"'; } ?>
                       href="<?php echo g2ml_mainSiteURL('/about'); ?>">
                        <i class="fas fa-info-circle" aria-hidden="true"></i>
                        <?php if (function_exists('__')) { echo __('nav.about'); } else { echo 'About'; } ?>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link<?php if ($currentRoute === 'features') { echo ' active'; } ?>"
                       <?php if ($currentRoute === 'features') { echo 'aria-current="page"'; } ?>
                       href="<?php echo g2ml_mainSiteURL('/features'); ?>">
                        <i class="fas fa-star" aria-hidden="true"></i>
                        <?php if (function_exists('__')) { echo __('nav.features'); } else { echo 'Features'; } ?>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link<?php if ($currentRoute === 'pricing') { echo ' active'; } ?>"
                       <?php if ($currentRoute === 'pricing') { echo 'aria-current="page"'; } ?>
                       href="<?php echo g2ml_mainSiteURL('/pricing'); ?>">
                        <i class="fas fa-tags" aria-hidden="true"></i>
                        <?php if (function_exists('__')) { echo __('nav.pricing'); } else { echo 'Pricing'; } ?>
                    </a>
                </li>
                <?php
                // Help. Marked active for /help and for every page
                // beneath it (/help/analytics and so on), so somebody
                // reading a guide can still see where they are.
                ?>
                <li class="nav-item">
                    <?php
                    // Start by assuming the visitor is not in the help section.
                    $g2mlInHelpSection = false;

                    // The help index itself is in the help section.
                    if ($currentRoute === 'help')
                    {
                        $g2mlInHelpSection = true;
                    }

                    // So is every page beneath it.
                    if (strncmp($currentRoute, 'help/', 5) === 0)
                    {
                        $g2mlInHelpSection = true;
                    }
                    ?>
                    <a class="nav-link<?php if ($g2mlInHelpSection === true) { echo ' active'; } ?>"
                       <?php if ($g2mlInHelpSection === true) { echo 'aria-current="page"'; } ?>
                       href="<?php echo g2ml_mainSiteURL('/help'); ?>">
                        <i class="fas fa-circle-question" aria-hidden="true"></i>
                        <?php if (function_exists('__')) { echo __('nav.help'); } else { echo 'Help'; } ?>
                    </a>
                </li>
            </ul>
            <?php } ?>

            <?php // Right-aligned items ?>
            <ul class="navbar-nav ms-auto mb-2 mb-lg-0">

                <?php
                // 🎨 Display settings (#354). An ordinary link, so it works with the
                // keyboard and without JavaScript. Each site has its own page;
                // g2my.link and lnks.page follow the device, so they have none.
                ?>
                <?php if ($component === 'A' || $component === 'Admin') { ?>
                <li class="nav-item">
                    <a class="nav-link<?php if ($currentRoute === 'display') { echo ' active'; } ?>"
                       <?php if ($currentRoute === 'display') { echo 'aria-current="page"'; } ?>
                       id="g2ml-display-link"
                       href="/display"
                       title="<?php echo g2ml_sanitiseOutput(g2ml_words('nav.display', 'Display settings')); // Shown on hover. ?>">
                        <i class="fas fa-circle-half-stroke" aria-hidden="true"></i>
                        <span class="ms-1"><?php echo g2ml_sanitiseOutput(g2ml_words('nav.display_short', 'Display')); // The link's words. ?></span>
                    </a>
                </li>
                <?php } ?>

                <?php
                // Language switcher (included inline)
                if (file_exists(G2ML_INCLUDES . DIRECTORY_SEPARATOR . 'language_switcher.php'))
                {
                    require_once G2ML_INCLUDES . DIRECTORY_SEPARATOR . 'language_switcher.php';
                }
                ?>

                <?php if ($isLoggedIn) { ?>
                <?php // 👤 Logged-in User Dropdown ?>
                <?php
                // The signed-in user's picture, or none.
                if (isset($_SESSION['user_avatar'])) // A picture is stored.
                {
                    $userAvatar = $_SESSION['user_avatar']; // Use it.
                }
                else // None stored, or null.
                {
                    $userAvatar = ''; // No picture.
                }

                // The signed-in user's name for the menu, or the word "Account".
                if (isset($_SESSION['user_display_name'])) // A name is stored.
                {
                    $userDisplayName = $_SESSION['user_display_name']; // Use it.
                }
                else // None stored, or null.
                {
                    $userDisplayName = 'Account'; // The plain fallback word.
                }

                // The signed-in user's email address, or none.
                if (isset($_SESSION['user_email'])) // An address is stored.
                {
                    $userEmail = $_SESSION['user_email']; // Use it.
                }
                else // None stored, or null.
                {
                    $userEmail = ''; // No address.
                }

                // The signed-in user's first name, or none (used for the avatar).
                if (isset($_SESSION['user_first_name'])) // A first name is stored.
                {
                    $g2mlNavFirstName = $_SESSION['user_first_name']; // Use it.
                }
                else // None stored, or null.
                {
                    $g2mlNavFirstName = ''; // No first name.
                }

                // The signed-in user's last name, or none (used for the avatar).
                if (isset($_SESSION['user_last_name'])) // A last name is stored.
                {
                    $g2mlNavLastName = $_SESSION['user_last_name']; // Use it.
                }
                else // None stored, or null.
                {
                    $g2mlNavLastName = ''; // No last name.
                }

                // The signed-in user's number, or 0 (used for the avatar).
                if (isset($_SESSION['user_uid'])) // A number is stored.
                {
                    $g2mlNavUserUID = $_SESSION['user_uid']; // Use it.
                }
                else // None stored, or null.
                {
                    $g2mlNavUserUID = 0; // No user number.
                }

                // The signed-in user's role for the staff-only menu items, or "User".
                if (isset($_SESSION['user_role'])) // A role is stored.
                {
                    $g2mlNavRole = $_SESSION['user_role']; // Use it.
                }
                else // None stored, or null.
                {
                    $g2mlNavRole = 'User'; // The least-privileged role.
                }

                // FG-005 — avatar priority cascade. Load the resolver/renderer
                // once (page_init.php normally loads it; this guarded require
                // keeps the navbar self-sufficient if it did not).
                if (!function_exists('g2ml_renderAvatar'))
                {
                    if (defined('G2ML_FUNCTIONS') && file_exists(G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'avatar.php'))
                    {
                        require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'avatar.php';
                    }
                    elseif (file_exists(__DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'avatar.php'))
                    {
                        require_once __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'avatar.php';
                    }
                }

                // Assemble a user array for the cascade from whatever the
                // session carries (any missing key degrades gracefully).
                $avatarUser = [
                    'avatarPath'  => $userAvatar,
                    'displayName' => $userDisplayName,
                    'email'       => $userEmail,
                    'firstName'   => $g2mlNavFirstName,
                    'lastName'    => $g2mlNavLastName,
                    'userUID'     => $g2mlNavUserUID,
                ];
                ?>
                <li class="nav-item dropdown">
                    <a class="nav-link dropdown-toggle d-flex align-items-center" href="#" id="userMenuDropdown"
                       role="button" data-bs-toggle="dropdown" aria-expanded="false">
                        <?php
                        if (function_exists('g2ml_renderAvatar'))
                        {
                            echo g2ml_renderAvatar($avatarUser, 24, 'me-1');
                        }
                        else
                        {
                            echo '<i class="fas fa-user-circle me-1" aria-hidden="true"></i>';
                        }
                        ?>
                        <?php echo htmlspecialchars($userDisplayName, ENT_QUOTES, 'UTF-8'); ?>
                    </a>
                    <ul class="dropdown-menu dropdown-menu-end" aria-labelledby="userMenuDropdown">
                        <?php // User info header ?>
                        <li class="dropdown-header">
                            <strong><?php echo htmlspecialchars($userDisplayName, ENT_QUOTES, 'UTF-8'); ?></strong>
                            <?php if ($userEmail !== '') { ?>
                            <br><small class="text-body-secondary"><?php echo htmlspecialchars($userEmail, ENT_QUOTES, 'UTF-8'); ?></small>
                            <?php } ?>
                        </li>
                        <li><hr class="dropdown-divider"></li>

                        <?php if ($g2mlNavTermsPending) { // Terms not yet accepted: only what is open (#365). ?>
                        <?php // The acceptance page, on this same site ?>
                        <li><a class="dropdown-item" href="/accept-terms">
                            <i class="fas fa-file-signature fa-fw" aria-hidden="true"></i>
                            <?php echo g2ml_sanitiseOutput(g2ml_termsText('terms_accept.nav_link', 'Accept the Terms')); // The menu words. ?>
                        </a></li>

                        <?php // Privacy & Data: the data download and account deletion stay open ?>
                        <li><a class="dropdown-item" href="<?php echo g2ml_currentSiteURL('admin', '/privacy'); ?>">
                            <i class="fas fa-shield-halved fa-fw" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('nav.privacy'); } else { echo 'Privacy & Data'; } ?>
                        </a></li>

                        <?php // Profile: correcting one's details stays open (D-109) ?>
                        <li><a class="dropdown-item" href="<?php echo g2ml_currentSiteURL('admin', '/profile'); ?>">
                            <i class="fas fa-user-cog fa-fw" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('nav.profile'); } else { echo 'Profile'; } ?>
                        </a></li>
                        <?php } else { // The full menu. ?>

                        <?php // Dashboard ?>
                        <li><a class="dropdown-item" href="<?php echo g2ml_currentSiteURL('admin', '/'); ?>">
                            <i class="fas fa-tachometer-alt fa-fw" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('nav.dashboard'); } else { echo 'Dashboard'; } ?>
                        </a></li>

                        <?php // My Links ?>
                        <li><a class="dropdown-item" href="<?php echo g2ml_currentSiteURL('admin', '/links'); ?>">
                            <i class="fas fa-link fa-fw" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('nav.my_links'); } else { echo 'My Links'; } ?>
                        </a></li>

                        <?php // LinksPage (Component C.2, #48) ?>
                        <li><a class="dropdown-item" href="<?php echo g2ml_currentSiteURL('admin', '/linkspage'); ?>">
                            <i class="fas fa-address-card fa-fw" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('nav.linkspage'); } else { echo 'LinksPage'; } ?>
                        </a></li>

                        <?php // Analytics (#42) ?>
                        <li><a class="dropdown-item" href="<?php echo g2ml_currentSiteURL('admin', '/analytics'); ?>">
                            <i class="fas fa-chart-line fa-fw" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('nav.analytics'); } else { echo 'Analytics'; } ?>
                        </a></li>

                        <?php // Organisation ?>
                        <li><a class="dropdown-item" href="<?php echo g2ml_currentSiteURL('admin', '/org'); ?>">
                            <i class="fas fa-building fa-fw" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('nav.organisation'); } else { echo 'Organisation'; } ?>
                        </a></li>

                        <?php // Staff only: find and switch off any short link (#325) ?>
                        <?php if (function_exists('hasMinimumRole') && hasMinimumRole($g2mlNavRole, 'GlobalAdmin')) { ?>
                        <li><a class="dropdown-item" href="<?php echo g2ml_currentSiteURL('admin', '/staff/links'); ?>">
                            <i class="fas fa-shield-alt fa-fw" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('nav.staff_links'); } else { echo 'Staff: find a link'; } ?>
                        </a></li>
                        <?php } ?>

                        <?php // Staff only: who is a global administrator (#457) ?>
                        <?php if (function_exists('hasMinimumRole') && isset($_SESSION['user_role']) && hasMinimumRole($_SESSION['user_role'], 'GlobalAdmin')) { // A global administrator. ?>
                        <li><a class="dropdown-item" href="<?php echo g2ml_currentSiteURL('admin', '/staff/global-administrators'); // The staff page. ?>">
                            <i class="fas fa-user-lock fa-fw" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('nav.staff_global_admins'); } else { echo 'Staff: global administrators'; } // The menu words. ?>
                        </a></li>
                        <?php } // End of the staff entry. ?>

                        <?php // Staff only: a new administrator for an organisation that lost theirs (#456) ?>
                        <?php if (function_exists('hasMinimumRole') && isset($_SESSION['user_role']) && hasMinimumRole($_SESSION['user_role'], 'GlobalAdmin')) { // A global administrator. ?>
                        <li><a class="dropdown-item" href="<?php echo g2ml_currentSiteURL('admin', '/staff/org-administrators'); // The staff page. ?>">
                            <i class="fas fa-user-shield fa-fw" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('nav.staff_org_admins'); } else { echo 'Staff: organisation administrators'; } // The menu words. ?>
                        </a></li>
                        <?php } // End of the staff entry. ?>

                        <?php // Staff only: whether the timed jobs run, and how they are started (#178) ?>
                        <?php if (function_exists('hasMinimumRole') && hasMinimumRole($g2mlNavRole, 'GlobalAdmin')) { ?>
                        <li><a class="dropdown-item" href="<?php echo g2ml_currentSiteURL('admin', '/staff/timed-jobs'); ?>">
                            <i class="fas fa-clock fa-fw" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('nav.staff_timed_jobs'); } else { echo 'Staff: timed jobs'; } ?>
                        </a></li>
                        <?php } ?>

                        <?php // Staff only: the keys of the anti-robot check (#374) ?>
                        <?php if (function_exists('hasMinimumRole') && isset($_SESSION['user_role']) && hasMinimumRole($_SESSION['user_role'], 'GlobalAdmin')) { // A global administrator. ?>
                        <li><a class="dropdown-item" href="<?php echo g2ml_currentSiteURL('admin', '/staff/captcha'); // The staff page. ?>">
                            <i class="fas fa-robot fa-fw" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('nav.staff_captcha'); } else { echo 'Staff: anti-robot check'; } // The menu words. ?>
                        </a></li>
                        <?php } // End of the staff entry. ?>

                        <?php // Staff only: messages sent with the contact form (#352) ?>
                        <?php if (function_exists('hasMinimumRole') && isset($_SESSION['user_role']) && hasMinimumRole($_SESSION['user_role'], 'GlobalAdmin')) { ?>
                        <li><a class="dropdown-item" href="<?php echo g2ml_currentSiteURL('admin', '/staff/contact-messages'); ?>">
                            <i class="fas fa-inbox fa-fw" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('nav.staff_contact_messages'); } else { echo 'Staff: contact messages'; } // The menu words. ?>
                        </a></li>
                        <?php } // End of the staff entry. ?>

                        <?php // Staff only: who may use the test sites (#357) ?>
                        <?php if (function_exists('hasMinimumRole') && isset($_SESSION['user_role']) && hasMinimumRole($_SESSION['user_role'], 'GlobalAdmin')) { ?>
                        <li><a class="dropdown-item" href="<?php echo g2ml_currentSiteURL('admin', '/staff/test-access'); ?>">
                            <i class="fas fa-user-lock fa-fw" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('nav.staff_test_access'); } else { echo 'Staff: who may use the test sites'; } // The menu words. ?>
                        </a></li>
                        <?php } // End of the staff entry. ?>

                        <?php // Staff only, on a test site only: the values this test site keeps for itself (#158) ?>
                        <?php if (function_exists('hasMinimumRole') && function_exists('g2ml_testCopyName') && g2ml_testCopyName() !== null && isset($_SESSION['user_role']) && hasMinimumRole($_SESSION['user_role'], 'GlobalAdmin')) { // A global administrator on a test site. ?>
                        <li><a class="dropdown-item" href="<?php echo g2ml_currentSiteURL('admin', '/staff/test-copy'); // The staff page. ?>">
                            <i class="fas fa-vial fa-fw" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('nav.staff_test_copy'); } else { echo 'Staff: this test site\'s values'; } // The menu words. ?>
                        </a></li>
                        <?php } // End of the staff entry. ?>

                        <?php // Staff only: updating the site's own files from a signed release (#384) ?>
                        <?php if (function_exists('hasMinimumRole') && isset($_SESSION['user_role']) && hasMinimumRole($_SESSION['user_role'], 'GlobalAdmin')) { // A global administrator. ?>
                        <li><a class="dropdown-item" href="<?php echo g2ml_currentSiteURL('admin', '/staff/updates'); // The staff page. ?>">
                            <i class="fas fa-cloud-arrow-down fa-fw" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('nav.staff_updates'); } else { echo 'Staff: updates'; } // The menu words. ?>
                        </a></li>
                        <?php } // End of the staff entry. ?>

                        <?php // Staff only: how long sign-ins last (#368) ?>
                        <?php if (function_exists('hasMinimumRole') && isset($_SESSION['user_role']) && hasMinimumRole($_SESSION['user_role'], 'GlobalAdmin')) { ?>
                        <li><a class="dropdown-item" href="<?php echo g2ml_currentSiteURL('admin', '/staff/sign-in-length'); ?>">
                            <i class="fas fa-user-clock fa-fw" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('nav.staff_signin_length'); } else { echo 'Staff: how long sign-ins last'; } // The menu words. ?>
                        </a></li>
                        <?php } // End of the staff entry. ?>

                        <?php // Staff only: one API key's own per-minute limit (#359) ?>
                        <?php if (function_exists('hasMinimumRole') && isset($_SESSION['user_role']) && hasMinimumRole($_SESSION['user_role'], 'GlobalAdmin')) { // A global administrator. ?>
                        <li><a class="dropdown-item" href="<?php echo g2ml_currentSiteURL('admin', '/staff/api-key-limits'); // The staff page. ?>">
                            <i class="fas fa-gauge-high fa-fw" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('nav.staff_api_key_limits'); } else { echo 'Staff: limits for one API key'; } // The menu words. ?>
                        </a></li>
                        <?php } // End of the staff entry. ?>

                        <?php // On a test site only: carry the sign-in to its other addresses (#357) ?>
                        <?php if (function_exists('g2ml_testGateCurrentCopy') && g2ml_testGateCurrentCopy() !== null) { ?>
                        <li><a class="dropdown-item" href="<?php echo g2ml_currentSiteURL('main', '/test-sites'); ?>">
                            <i class="fas fa-right-left fa-fw" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('nav.test_sites'); } else { echo 'Other addresses of this test site'; } // The menu words. ?>
                        </a></li>
                        <?php } // End of the test-site entry. ?>

                        <?php // API Keys ?>
                        <li><a class="dropdown-item" href="<?php echo g2ml_currentSiteURL('admin', '/api-keys'); ?>">
                            <i class="fas fa-key fa-fw" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('nav.api_keys'); } else { echo 'API Keys'; } ?>
                        </a></li>

                        <?php // Privacy & Data ?>
                        <li><a class="dropdown-item" href="<?php echo g2ml_currentSiteURL('admin', '/privacy'); ?>">
                            <i class="fas fa-shield-halved fa-fw" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('nav.privacy'); } else { echo 'Privacy & Data'; } ?>
                        </a></li>

                        <?php // Profile ?>
                        <li><a class="dropdown-item" href="<?php echo g2ml_currentSiteURL('admin', '/profile'); ?>">
                            <i class="fas fa-user-cog fa-fw" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('nav.profile'); } else { echo 'Profile'; } ?>
                        </a></li>
                        <?php } // End of the full menu. ?>

                        <li><hr class="dropdown-divider"></li>

                        <?php // Log Out: a small form posting to this site's own /logout, with its token (#372). It needs no JavaScript. ?>
                        <li>
                            <form method="post" action="/logout" class="m-0">
                                <?php echo g2ml_csrfField('sign_out'); // The form's token: only our own page can sign anybody out. ?>
                                <button type="submit" class="dropdown-item">
                                    <i class="fas fa-sign-out-alt fa-fw" aria-hidden="true"></i>
                                    <?php if (function_exists('__')) { echo __('nav.logout'); } else { echo 'Log Out'; } // The menu words. ?>
                                </button>
                            </form>
                        </li>
                    </ul>
                </li>
                <?php } else { ?>
                <?php // 🔐 Login / Register Links ?>
                <li class="nav-item">
                    <a class="nav-link" href="<?php echo g2ml_mainSiteURL('/login'); ?>">
                        <i class="fas fa-sign-in-alt" aria-hidden="true"></i>
                        <?php if (function_exists('__')) { echo __('nav.login'); } else { echo 'Log In'; } ?>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="btn btn-outline-light btn-sm ms-2 mt-1 mt-lg-0" href="<?php echo g2ml_mainSiteURL('/register'); ?>">
                        <?php if (function_exists('__')) { echo __('nav.register'); } else { echo 'Sign Up'; } ?>
                    </a>
                </li>
                <?php } ?>
            </ul>
        </div>
    </div>
</nav>
</header>

<?php // Main content area (target for skip-to-content link) ?>
<main id="main-content" tabindex="-1">
<?php
// Database upgrade steps waiting: said at the top of every dashboard page, to
// global administrators only (#383 W9).
if ($component === 'Admin' && function_exists('g2ml_upgradeNoticeBanner')) // The dashboard.
{
    echo g2ml_upgradeNoticeBanner(); // Empty for everyone else, and when nothing waits.
}
?>
