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
 * Go2My.Link — Cookie Policy Page (Component A)
 * ============================================================================
 *
 * Structured Cookie Policy template with cookie inventory table.
 * Contains {{LEGAL_REVIEW_NEEDED}} placeholders for professional review.
 *
 * @package    Go2My.Link
 * @subpackage ComponentA
 * @version    0.7.0
 * @since      Phase 3 (structured template Phase 6)
 * ============================================================================
 */

// The page title and description: the translated text, or built-in English when the translation function is not loaded.
if (function_exists('__')) {
    $pageTitle = __('legal.cookies_title');
} else {
    $pageTitle = 'Cookie Policy';
}
if (function_exists('__')) {
    $pageDesc = __('legal.cookies_description');
} else {
    $pageDesc = 'Go2My.Link Cookie Policy — how we use cookies and similar technologies.';
}

if (function_exists('getSetting')) {
    $legalVersion = getSetting('legal.cookies_version', '1.0');
} else {
    $legalVersion = '1.0';
}
if (function_exists('getSetting')) {
    $legalUpdated = getSetting('legal.last_updated', '2026-02-23');
} else {
    $legalUpdated = '2026-02-23';
}
if (function_exists('getSetting')) {
    $siteName = getSetting('site.name', 'Go2My.Link');
} else {
    $siteName = 'Go2My.Link';
}
$companyName    = 'MWBM Partners Ltd';
if (function_exists('getSetting')) {
    $contactEmail = getSetting('site.contact_email', 'hello@go2my.link');
} else {
    $contactEmail = 'hello@go2my.link';
}
// getSetting() returns this boolean setting as true/false, never the text '1' (#284).
$hideReviewPlaceholders = function_exists('getSetting') && getSetting('legal.hide_review_placeholders', false) === true;

// The one list of cookies and stored files, shared with the Privacy Policy (#349).
// THE WORDING NEEDS THE OWNER'S LEGAL REVIEW (D-014).
require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'browser_storage.php';
?>

<!-- ====================================================================== -->
<!-- Page Header                                                             -->
<!-- ====================================================================== -->
<section class="page-header text-center" aria-labelledby="cookies-heading">
    <div class="container">
        <h1 id="cookies-heading" class="display-4 fw-bold">
            <?php if (function_exists('__')) { echo __('legal.cookies_heading'); } else { echo 'Cookie Policy'; } // Shows the text for translation key "legal.cookies_heading", or built-in English wording when the translation function is not loaded. ?>
        </h1>
        <p class="lead text-body-secondary">
            <?php if (function_exists('__')) { echo __('legal.cookies_subtitle'); } else { echo 'How we use cookies and similar technologies.'; } ?>
        </p>
        <p class="text-body-secondary mb-0">
            <span class="badge bg-secondary">
                <?php if (function_exists('__')) { echo __('legal.version'); } else { echo 'Version'; } ?>
                <?php echo htmlspecialchars($legalVersion, ENT_QUOTES, 'UTF-8'); ?>
            </span>
            <span class="ms-2">
                <?php if (function_exists('__')) { echo __('legal.last_updated'); } else { echo 'Last updated:'; } ?>
                <time datetime="<?php echo htmlspecialchars($legalUpdated, ENT_QUOTES, 'UTF-8'); ?>">
                    <?php echo htmlspecialchars(date('j F Y', strtotime($legalUpdated)), ENT_QUOTES, 'UTF-8'); ?>
                </time>
            </span>
        </p>
    </div>
</section>

<!-- ====================================================================== -->
<!-- Cookie Policy Content                                                   -->
<!-- ====================================================================== -->
<section class="py-5" aria-labelledby="cookies-content-heading">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-lg-8">
                <h2 id="cookies-content-heading" class="visually-hidden">Cookie Policy Content</h2>

                <!-- ============================================================ -->
                <!-- Table of Contents                                             -->
                <!-- ============================================================ -->
                <nav aria-label="Table of Contents" class="mb-5">
                    <div class="card shadow-sm">
                        <div class="card-body">
                            <h2 class="h6 fw-bold mb-3">
                                <i class="fas fa-list" aria-hidden="true"></i>
                                <?php if (function_exists('__')) { echo __('legal.toc_heading'); } else { echo 'Table of Contents'; } // Shows the text for translation key "legal.toc_heading", or built-in English wording when the translation function is not loaded. ?>
                            </h2>
                            <ol class="mb-0">
                                <li><a href="#cookies-s1"><?php if (function_exists('__')) { echo __('legal.cookies_s1_title'); } else { echo 'What Are Cookies'; } ?></a></li>
                                <li><a href="#cookies-s2"><?php if (function_exists('__')) { echo __('legal.cookies_s2_title'); } else { echo 'How We Use Cookies'; } ?></a></li>
                                <li><a href="#cookies-s3"><?php if (function_exists('__')) { echo __('legal.cookies_s3_title'); } else { echo 'Cookie Categories &amp; Inventory'; } ?></a></li>
                                <li><a href="#cookies-s4"><?php if (function_exists('__')) { echo __('legal.cookies_s4_title'); } else { echo 'Managing Your Cookie Preferences'; } ?></a></li>
                                <li><a href="#cookies-s5"><?php if (function_exists('__')) { echo __('legal.cookies_s5_title'); } else { echo 'Do Not Track &amp; Global Privacy Control'; } ?></a></li>
                                <li><a href="#cookies-s6"><?php if (function_exists('__')) { echo __('legal.cookies_s6_title'); } else { echo 'Changes to This Policy'; } ?></a></li>
                                <li><a href="#cookies-s7"><?php if (function_exists('__')) { echo __('legal.cookies_s7_title'); } else { echo 'Contact'; } ?></a></li>
                            </ol>
                        </div>
                    </div>
                </nav>

                <!-- ============================================================ -->
                <!-- Section 1: What Are Cookies                                   -->
                <!-- ============================================================ -->
                <section class="mb-5" aria-labelledby="cookies-s1">
                    <h2 id="cookies-s1" class="h4 fw-bold mb-3">
                        <?php if (function_exists('__')) { echo __('legal.cookies_s1_heading'); } else { echo '1. What Are Cookies'; } // Shows the text for translation key "legal.cookies_s1_heading", or built-in English wording when the translation function is not loaded. ?>
                    </h2>

                    <p>
                        <?php if (function_exists('__')) { echo __('legal.cookies_s1_p1'); } else { echo 'Cookies are small text files that are placed on your device (computer, tablet, or mobile phone) when you visit a website. They are widely used to make websites work more efficiently, provide a better user experience, and supply information to website operators.'; } // Shows the text for translation key "legal.cookies_s1_p1", or built-in English wording when the translation function is not loaded. ?>
                    </p>

                    <p>
                        <?php if (function_exists('__')) { echo __('legal.cookies_s1_p2_v2'); } else { echo 'This site does not store anything in your browser\'s local storage. If an earlier version saved your theme there, it is deleted on a later visit.'; } // Shows the text for translation key "legal.cookies_s1_p2_v2", or built-in English wording when the translation function is not loaded. ?>
                    </p>

                    <h3 class="h6 fw-bold mt-4 mb-2">
                        <?php if (function_exists('__')) { echo __('legal.cookies_s1_first_vs_third_heading'); } else { echo 'First-Party vs Third-Party Cookies'; } // Shows the text for translation key "legal.cookies_s1_first_vs_third_heading", or built-in English wording when the translation function is not loaded. ?>
                    </h3>

                    <ul>
                        <li>
                            <strong><?php if (function_exists('__')) { echo __('legal.cookies_first_party'); } else { echo 'First-party cookies'; } // Shows the text for translation key "legal.cookies_first_party", or built-in English wording when the translation function is not loaded. ?></strong> —
                            <?php echo g2ml_sanitiseOutput(g2ml_words('legal.cookies_first_party_desc_v2', 'Set by the website you are visiting. The cookies listed in section 3 are all set by our own sites.')); ?>
                        </li>
                        <li>
                            <strong><?php if (function_exists('__')) { echo __('legal.cookies_third_party'); } else { echo 'Third-party cookies'; } ?></strong> —
                            <?php echo g2ml_sanitiseOutput(g2ml_words('legal.cookies_third_party_desc_v2', 'Set by another company. Our own code sets none. When a CAPTCHA check (Cloudflare Turnstile or Google reCAPTCHA) is switched on for a form, that company\'s script runs in the page and may set its own cookies or store its own data. We have not checked which.')); ?>
                        </li>
                    </ul>
                </section>

                <!-- ============================================================ -->
                <!-- Section 2: How We Use Cookies                                 -->
                <!-- ============================================================ -->
                <section class="mb-5" aria-labelledby="cookies-s2">
                    <h2 id="cookies-s2" class="h4 fw-bold mb-3">
                        <?php if (function_exists('__')) { echo __('legal.cookies_s2_heading'); } else { echo '2. How We Use Cookies'; } // Shows the text for translation key "legal.cookies_s2_heading", or built-in English wording when the translation function is not loaded. ?>
                    </h2>

                    <p>
                        <?php if (function_exists('__')) { echo __('legal.cookies_s2_intro'); } else { echo 'We use cookies and similar technologies on our service for the following purposes:'; } // Shows the text for translation key "legal.cookies_s2_intro", or built-in English wording when the translation function is not loaded. ?>
                    </p>

                    <ul>
                        <li>
                            <strong><?php if (function_exists('__')) { echo __('legal.cookies_use_session'); } else { echo 'Session Management'; } // Shows the text for translation key "legal.cookies_use_session", or built-in English wording when the translation function is not loaded. ?></strong> —
                            <?php if (function_exists('__')) { echo __('legal.cookies_use_session_desc'); } else { echo 'To maintain your session while you use the service, keeping you logged in and preserving your state as you navigate between pages.'; } ?>
                        </li>
                        <li>
                            <strong><?php if (function_exists('__')) { echo __('legal.cookies_use_preferences'); } else { echo 'Preferences'; } ?></strong> —
                            <?php if (function_exists('__')) { echo __('legal.cookies_use_preferences_desc'); } else { echo 'To remember your settings and preferences, such as your chosen theme (light or dark mode) and language preference, so you do not need to set them each time you visit.'; } ?>
                        </li>
                        <li>
                            <strong><?php if (function_exists('__')) { echo __('legal.cookies_use_security'); } else { echo 'Security'; } ?></strong> —
                            <?php if (function_exists('__')) { echo __('legal.cookies_use_security_desc'); } else { echo 'To protect you against cross-site request forgery (CSRF) attacks and other security threats by generating and validating security tokens.'; } ?>
                        </li>
                        <li>
                            <strong><?php if (function_exists('__')) { echo __('legal.cookies_use_consent'); } else { echo 'Cookie Consent'; } ?></strong> —
                            <?php if (function_exists('__')) { echo __('legal.cookies_use_consent_desc'); } else { echo 'To remember whether you have accepted or declined non-essential cookies, so we do not ask you repeatedly.'; } ?>
                        </li>
                        <li>
                            <strong><?php if (function_exists('__')) { echo __('legal.cookies_use_analytics'); } else { echo 'Analytics (Future)'; } ?></strong> —
                            <?php if (function_exists('__')) { echo __('legal.cookies_use_analytics_desc'); } else { echo 'In the future, we may use analytics cookies to understand how visitors interact with our service, helping us improve the user experience. These will only be set with your consent.'; } ?>
                        </li>
                    </ul>
                </section>

                <!-- ============================================================ -->
                <!-- Section 3: Cookie Categories & Inventory                      -->
                <!-- ============================================================ -->
                <section class="mb-5" aria-labelledby="cookies-s3">
                    <h2 id="cookies-s3" class="h4 fw-bold mb-3">
                        <?php if (function_exists('__')) { echo __('legal.cookies_s3_heading'); } else { echo '3. Cookie Categories &amp; Inventory'; } // Shows the text for translation key "legal.cookies_s3_heading", or built-in English wording when the translation function is not loaded. ?>
                    </h2>

                    <p>
                        <?php echo g2ml_sanitiseOutput(g2ml_words('legal.cookies_s3_intro_v2', 'Below are the cookies and stored files that our own code places in your browser. On test sites, some names end with the test site\'s name.')); // Shows the words for translation key "legal.cookies_s3_intro_v2" (built-in English when the translation function is not loaded), made safe for HTML. ?>
                    </p>

                    <!-- ======================================================== -->
                    <!-- 3a. Essential Cookies                                     -->
                    <!-- ======================================================== -->
                    <h3 class="h5 fw-bold mt-4 mb-3" id="cookies-s3a">
                        <i class="fas fa-lock text-success" aria-hidden="true"></i>
                        <?php if (function_exists('__')) { echo __('legal.cookies_s3a_heading'); } else { echo 'Essential Cookies'; } // Shows the text for translation key "legal.cookies_s3a_heading", or built-in English wording when the translation function is not loaded. ?>
                    </h3>

                    <p>
                        <?php echo g2ml_sanitiseOutput(g2ml_words('legal.cookies_s3a_desc_v2', 'These are needed for parts of the service to work, and the cookie banner does not switch them off. They hold a random session number, your cookie answers or a signed age confirmation, not your name or email address.')); // Shows the words for translation key "legal.cookies_s3a_desc_v2" (built-in English when the translation function is not loaded), made safe for HTML. ?>
                    </p>

                    <?php g2ml_browserStorageTable(['essential']); // From the shared list (#349). ?>

                    <!-- ======================================================== -->
                    <!-- 3b. Functional Cookies                                    -->
                    <!-- ======================================================== -->
                    <h3 class="h5 fw-bold mt-4 mb-3" id="cookies-s3b">
                        <i class="fas fa-sliders-h text-primary" aria-hidden="true"></i>
                        <?php if (function_exists('__')) { echo __('legal.cookies_s3b_heading'); } else { echo 'Functional Cookies'; } // Shows the text for translation key "legal.cookies_s3b_heading", or built-in English wording when the translation function is not loaded. ?>
                    </h3>

                    <p>
                        <?php echo g2ml_sanitiseOutput(g2ml_words('legal.cookies_s3b_desc_v2', 'These remember your preferences. They are set only while optional cookies are allowed.')); // Shows the words for translation key "legal.cookies_s3b_desc_v2" (built-in English when the translation function is not loaded), made safe for HTML. ?>
                    </p>

                    <?php g2ml_browserStorageTable(['functional']); // From the shared list (#349). ?>

                    <h3 class="h5 fw-bold mt-4 mb-3" id="cookies-storage">
                        <?php echo g2ml_sanitiseOutput(g2ml_words('legal.storage_heading', 'Files Stored for Offline Use')); // Shows the words for translation key "legal.storage_heading" (built-in English when the translation function is not loaded), made safe for HTML. ?>
                    </h3>

                    <p>
                        <?php echo g2ml_sanitiseOutput(g2ml_words('legal.storage_desc', 'The main website and the dashboard also keep a few of their own files in your browser. These are not cookies.')); // Shows the words for translation key "legal.storage_desc" (built-in English when the translation function is not loaded), made safe for HTML. ?>
                    </p>

                    <?php g2ml_browserStorageTable(['offline']); // From the shared list (#349). ?>

                    <?php if (!$hideReviewPlaceholders) { // Flagged until a lawyer has reviewed it (#349). ?>
                    <div class="alert alert-warning" role="alert">
                        <strong>{{LEGAL_REVIEW_NEEDED}}</strong>
                        <?php echo g2ml_sanitiseOutput(g2ml_words('legal.storage_review', 'The list of cookies and stored files, and the wording that goes with it, needs legal review, including which of them need consent.')); // What needs reviewing. ?>
                    </div>
                    <?php } // End of the review flag. ?>

                    <!-- ======================================================== -->
                    <!-- 3c. Analytics Cookies                                     -->
                    <!-- ======================================================== -->
                    <h3 class="h5 fw-bold mt-4 mb-3" id="cookies-s3c">
                        <i class="fas fa-chart-bar text-info" aria-hidden="true"></i>
                        <?php if (function_exists('__')) { echo __('legal.cookies_s3c_heading'); } else { echo 'Analytics Cookies'; } // Shows the text for translation key "legal.cookies_s3c_heading", or built-in English wording when the translation function is not loaded. ?>
                    </h3>

                    <div class="alert alert-info" role="alert">
                        <i class="fas fa-info-circle" aria-hidden="true"></i>
                        <?php if (function_exists('__')) { echo __('legal.cookies_s3c_none'); } else { echo 'We do not currently use any analytics cookies. If we introduce analytics cookies in the future, this section will be updated and your consent will be requested before any such cookies are set.'; } // Shows the text for translation key "legal.cookies_s3c_none", or built-in English wording when the translation function is not loaded. ?>
                    </div>

                    <!-- ======================================================== -->
                    <!-- 3d. Marketing Cookies                                     -->
                    <!-- ======================================================== -->
                    <h3 class="h5 fw-bold mt-4 mb-3" id="cookies-s3d">
                        <i class="fas fa-bullhorn text-secondary" aria-hidden="true"></i>
                        <?php if (function_exists('__')) { echo __('legal.cookies_s3d_heading'); } else { echo 'Marketing Cookies'; } // Shows the text for translation key "legal.cookies_s3d_heading", or built-in English wording when the translation function is not loaded. ?>
                    </h3>

                    <div class="alert alert-info" role="alert">
                        <i class="fas fa-info-circle" aria-hidden="true"></i>
                        <?php if (function_exists('__')) { echo __('legal.cookies_s3d_none'); } else { echo 'We do not use marketing or advertising cookies. We do not track you across websites, build advertising profiles, or sell your data to third parties.'; } // Shows the text for translation key "legal.cookies_s3d_none", or built-in English wording when the translation function is not loaded. ?>
                    </div>
                </section>

                <!-- ============================================================ -->
                <!-- Section 4: Managing Your Cookie Preferences                   -->
                <!-- ============================================================ -->
                <section class="mb-5" aria-labelledby="cookies-s4">
                    <h2 id="cookies-s4" class="h4 fw-bold mb-3">
                        <?php if (function_exists('__')) { echo __('legal.cookies_s4_heading'); } else { echo '4. Managing Your Cookie Preferences'; } // Shows the text for translation key "legal.cookies_s4_heading", or built-in English wording when the translation function is not loaded. ?>
                    </h2>

                    <h3 class="h6 fw-bold mt-4 mb-2">
                        <?php if (function_exists('__')) { echo __('legal.cookies_s4_banner_heading'); } else { echo 'Cookie Consent Banner'; } // Shows the text for translation key "legal.cookies_s4_banner_heading", or built-in English wording when the translation function is not loaded. ?>
                    </h3>

                    <p>
                        <?php echo g2ml_sanitiseOutput(g2ml_words('legal.cookies_s4_banner_desc_v2', 'While the cookie banner is switched on, the main website and the dashboard show it until you answer, so that you can accept or decline optional cookies. g2my.link and lnks.page show no banner. Essential cookies cannot be switched off in the banner.')); // Shows the words for translation key "legal.cookies_s4_banner_desc_v2" (built-in English when the translation function is not loaded), made safe for HTML. ?>
                    </p>

                    <h3 class="h6 fw-bold mt-4 mb-2">
                        <?php if (function_exists('__')) { echo __('legal.cookies_s4_change_heading'); } else { echo 'Changing Your Preferences'; } // Shows the text for translation key "legal.cookies_s4_change_heading", or built-in English wording when the translation function is not loaded. ?>
                    </h3>

                    <p>
                        <?php if (function_exists('__')) { echo __('legal.cookies_s4_change_desc'); } else { echo 'You can change your cookie preferences at any time by clicking the button below, or by visiting this page and using the cookie consent controls.'; } // Shows the text for translation key "legal.cookies_s4_change_desc", or built-in English wording when the translation function is not loaded. ?>
                    </p>

                    <p class="my-4">
                        <?php // A plain link, so it works without JavaScript: the page reloads with the cookie banner open (#345). ?>
                        <a class="btn btn-primary" href="/legal/cookies?cookie_preferences=1">
                            <i class="fas fa-cog" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('legal.cookies_manage_button'); } else { echo 'Manage Cookie Preferences'; } ?>
                        </a>
                    </p>

                    <h3 class="h6 fw-bold mt-4 mb-2">
                        <?php if (function_exists('__')) { echo __('legal.cookies_s4_browser_heading'); } else { echo 'Browser Settings'; } // Shows the text for translation key "legal.cookies_s4_browser_heading", or built-in English wording when the translation function is not loaded. ?>
                    </h3>

                    <p>
                        <?php if (function_exists('__')) { echo __('legal.cookies_s4_browser_desc'); } else { echo 'Most web browsers allow you to control cookies through their settings. You can typically find these options in the "Privacy" or "Security" section of your browser preferences. Common actions include:'; } // Shows the text for translation key "legal.cookies_s4_browser_desc", or built-in English wording when the translation function is not loaded. ?>
                    </p>

                    <ul>
                        <li><?php if (function_exists('__')) { echo __('legal.cookies_browser_view'); } else { echo 'Viewing all cookies stored on your device'; } // Shows the text for translation key "legal.cookies_browser_view", or built-in English wording when the translation function is not loaded. ?></li>
                        <li><?php if (function_exists('__')) { echo __('legal.cookies_browser_delete'); } else { echo 'Deleting some or all cookies'; } ?></li>
                        <li><?php if (function_exists('__')) { echo __('legal.cookies_browser_block'); } else { echo 'Blocking all cookies or only third-party cookies'; } ?></li>
                        <li><?php echo g2ml_sanitiseOutput(g2ml_words('legal.cookies_browser_clear_data', 'Clearing a website\'s stored data, including files kept for offline use')); ?></li>
                    </ul>

                    <div class="alert alert-warning" role="alert">
                        <i class="fas fa-exclamation-triangle" aria-hidden="true"></i>
                        <?php if (function_exists('__')) { echo __('legal.cookies_s4_browser_warning'); } else { echo 'Please note that blocking or deleting essential cookies may prevent you from using certain features of our service, such as staying logged in or maintaining your session.'; } // Shows the text for translation key "legal.cookies_s4_browser_warning", or built-in English wording when the translation function is not loaded. ?>
                    </div>

                    <?php if (!$hideReviewPlaceholders) { // Show the legal-review notice unless the settings ask to hide it. ?>
                    <div class="alert alert-warning" role="alert">
                        <i class="fas fa-balance-scale" aria-hidden="true"></i>
                        <strong>{{LEGAL_REVIEW_NEEDED}}</strong> —
                        <?php if (function_exists('__')) { echo __('legal.cookies_s4_review_note'); } else { echo 'Cookie consent mechanism details (banner behaviour, granularity of controls, re-consent intervals) should be reviewed for compliance with UK GDPR, the Privacy and Electronic Communications Regulations 2003 (PECR), and ePrivacy requirements.'; } ?>
                    </div>
                    <?php } ?>
                </section>

                <!-- ============================================================ -->
                <!-- Section 5: Do Not Track & Global Privacy Control              -->
                <!-- ============================================================ -->
                <section class="mb-5" aria-labelledby="cookies-s5">
                    <h2 id="cookies-s5" class="h4 fw-bold mb-3">
                        <?php if (function_exists('__')) { echo __('legal.cookies_s5_heading'); } else { echo '5. Do Not Track &amp; Global Privacy Control'; } // Shows the text for translation key "legal.cookies_s5_heading", or built-in English wording when the translation function is not loaded. ?>
                    </h2>

                    <p>
                        <?php if (function_exists('__')) { echo __('legal.cookies_s5_p1'); } else { echo 'We respect the <strong>Do Not Track (DNT)</strong> signal sent by your browser. When we detect that DNT is enabled, we will not set any non-essential cookies or engage in any cross-site tracking.'; } // Shows the text for translation key "legal.cookies_s5_p1", or built-in English wording when the translation function is not loaded. ?>
                    </p>

                    <p>
                        <?php if (function_exists('__')) { echo __('legal.cookies_s5_p2'); } else { echo 'We also honour the <strong>Global Privacy Control (GPC)</strong> signal, a newer standard that communicates your privacy preferences to websites. When we detect a GPC signal, we treat it as a request to opt out of non-essential cookies and any data sharing.'; } // Shows the text for translation key "legal.cookies_s5_p2", or built-in English wording when the translation function is not loaded. ?>
                    </p>

                    <p>
                        <?php echo g2ml_sanitiseOutput(g2ml_words('legal.cookies_s5_records', 'With either signal we still set the essential cookies, and still keep some records that include your IP address, such as security records, fault records and records of your cookie choices.')); // Shows the words for translation key "legal.cookies_s5_records" (built-in English when the translation function is not loaded), made safe for HTML. ?>
                    </p>

                    <p>
                        <?php if (function_exists('__')) { echo __('legal.cookies_s5_p3'); } else { echo 'For more information about how we handle these signals and your broader privacy rights, please see our'; } // Shows the text for translation key "legal.cookies_s5_p3", or built-in English wording when the translation function is not loaded. ?>
                        <a href="/legal/privacy#privacy-s12"><?php if (function_exists('__')) { echo __('legal.cookies_s5_privacy_link'); } else { echo 'Privacy Policy (Do Not Track section)'; } ?></a>.
                    </p>

                    <?php if (!$hideReviewPlaceholders) { // Show the legal-review notice unless the settings ask to hide it. ?>
                    <div class="alert alert-warning" role="alert">
                        <i class="fas fa-balance-scale" aria-hidden="true"></i>
                        <strong>{{LEGAL_REVIEW_NEEDED}}</strong> —
                        <?php if (function_exists('__')) { echo __('legal.cookies_s5_review_note'); } else { echo 'DNT/GPC implementation details and the legal effect of these signals under UK GDPR and applicable regulations should be confirmed by legal counsel.'; } ?>
                    </div>
                    <?php } ?>
                </section>

                <!-- ============================================================ -->
                <!-- Section 6: Changes to This Policy                             -->
                <!-- ============================================================ -->
                <section class="mb-5" aria-labelledby="cookies-s6">
                    <h2 id="cookies-s6" class="h4 fw-bold mb-3">
                        <?php if (function_exists('__')) { echo __('legal.cookies_s6_heading'); } else { echo '6. Changes to This Policy'; } // Shows the text for translation key "legal.cookies_s6_heading", or built-in English wording when the translation function is not loaded. ?>
                    </h2>

                    <p>
                        <?php if (function_exists('__')) { echo __('legal.cookies_s6_p1'); } else { echo 'We may update this Cookie Policy from time to time to reflect changes in our practices, the cookies we use, or for other operational, legal, or regulatory reasons. When we make changes, we will update the "Last updated" date at the top of this page and increment the version number.'; } // Shows the text for translation key "legal.cookies_s6_p1", or built-in English wording when the translation function is not loaded. ?>
                    </p>

                    <p>
                        <?php if (function_exists('__')) { echo __('legal.cookies_s6_p2'); } else { echo 'If we make material changes to this policy, such as introducing new cookie categories or changing how we use existing cookies, we will notify you by displaying a prominent notice on our service or, where appropriate, requesting your consent again.'; } // Shows the text for translation key "legal.cookies_s6_p2", or built-in English wording when the translation function is not loaded. ?>
                    </p>

                    <p>
                        <?php if (function_exists('__')) { echo __('legal.cookies_s6_p3'); } else { echo 'We encourage you to review this page periodically to stay informed about our use of cookies.'; } // Shows the text for translation key "legal.cookies_s6_p3", or built-in English wording when the translation function is not loaded. ?>
                    </p>

                    <?php if (!$hideReviewPlaceholders) { // Show the legal-review notice unless the settings ask to hide it. ?>
                    <div class="alert alert-warning" role="alert">
                        <i class="fas fa-balance-scale" aria-hidden="true"></i>
                        <strong>{{LEGAL_REVIEW_NEEDED}}</strong> —
                        <?php if (function_exists('__')) { echo __('legal.cookies_s6_review_note'); } else { echo 'Notification and re-consent requirements for material cookie policy changes should be reviewed for UK GDPR and PECR compliance.'; } ?>
                    </div>
                    <?php } ?>
                </section>

                <!-- ============================================================ -->
                <!-- Section 7: Contact                                            -->
                <!-- ============================================================ -->
                <section class="mb-4" aria-labelledby="cookies-s7">
                    <h2 id="cookies-s7" class="h4 fw-bold mb-3">
                        <?php if (function_exists('__')) { echo __('legal.cookies_s7_heading'); } else { echo '7. Contact'; } // Shows the text for translation key "legal.cookies_s7_heading", or built-in English wording when the translation function is not loaded. ?>
                    </h2>

                    <p>
                        <?php if (function_exists('__')) { echo __('legal.cookies_s7_p1'); } else { echo 'If you have any questions about this Cookie Policy or our use of cookies, please contact us:'; } // Shows the text for translation key "legal.cookies_s7_p1", or built-in English wording when the translation function is not loaded. ?>
                    </p>

                    <ul class="list-unstyled ms-3">
                        <li class="mb-2">
                            <i class="fas fa-envelope text-body-secondary" aria-hidden="true"></i>
                            <strong><?php if (function_exists('__')) { echo __('legal.contact_email_label'); } else { echo 'Email:'; } // Shows the text for translation key "legal.contact_email_label", or built-in English wording when the translation function is not loaded. ?></strong>
                            <a href="mailto:<?php echo htmlspecialchars($contactEmail, ENT_QUOTES, 'UTF-8'); ?>">
                                <?php echo htmlspecialchars($contactEmail, ENT_QUOTES, 'UTF-8'); ?>
                            </a>
                        </li>
                        <li class="mb-2">
                            <i class="fas fa-building text-body-secondary" aria-hidden="true"></i>
                            <strong><?php if (function_exists('__')) { echo __('legal.contact_company_label'); } else { echo 'Company:'; } ?></strong>
                            <?php echo htmlspecialchars($companyName, ENT_QUOTES, 'UTF-8'); ?>
                            (<?php if (function_exists('__')) { echo __('legal.trading_as'); } else { echo 'trading as'; } ?> MWservices)
                        </li>
                        <li class="mb-2">
                            <i class="fas fa-globe text-body-secondary" aria-hidden="true"></i>
                            <strong><?php if (function_exists('__')) { echo __('legal.contact_website_label'); } else { echo 'Website:'; } ?></strong>
                            <a href="/">go2my.link</a>
                        </li>
                    </ul>

                    <?php if (!$hideReviewPlaceholders) { // Show the legal-review notice unless the settings ask to hide it. ?>
                    <div class="alert alert-warning" role="alert">
                        <i class="fas fa-balance-scale" aria-hidden="true"></i>
                        <strong>{{LEGAL_REVIEW_NEEDED}}</strong> —
                        <?php if (function_exists('__')) { echo __('legal.cookies_s7_review_note'); } else { echo 'Contact information, registered address, and data protection officer details (if applicable) should be confirmed. Consider whether an ICO registration number should be included.'; } ?>
                    </div>
                    <?php } ?>
                </section>

                <!-- ============================================================ -->
                <!-- Back to Legal Pages + Contact CTA                             -->
                <!-- ============================================================ -->
                <hr class="my-5">

                <div class="d-flex flex-wrap justify-content-center gap-2">
                    <a href="/legal/privacy" class="btn btn-outline-secondary">
                        <i class="fas fa-user-shield" aria-hidden="true"></i>
                        <?php if (function_exists('__')) { echo __('legal.link_privacy'); } else { echo 'Privacy Policy'; } // Shows the text for translation key "legal.link_privacy", or built-in English wording when the translation function is not loaded. ?>
                    </a>
                    <a href="/legal/terms" class="btn btn-outline-secondary">
                        <i class="fas fa-file-contract" aria-hidden="true"></i>
                        <?php if (function_exists('__')) { echo __('legal.link_terms'); } else { echo 'Terms of Use'; } ?>
                    </a>
                    <a href="/contact" class="btn btn-outline-primary">
                        <i class="fas fa-envelope" aria-hidden="true"></i>
                        <?php if (function_exists('__')) { echo __('legal.contact_cta'); } else { echo 'Questions? Contact Us'; } ?>
                    </a>
                </div>

            </div>
        </div>
    </div>
</section>
