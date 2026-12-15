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
 * Go2My.Link — Privacy Policy Page (Component A)
 * ============================================================================
 *
 * Structured Privacy Policy template with GDPR, CCPA, and LGPD compliance.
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
    $pageTitle = __('legal.privacy_title');
} else {
    $pageTitle = 'Privacy Policy';
}
if (function_exists('__')) {
    $pageDesc = __('legal.privacy_description');
} else {
    $pageDesc = 'Go2My.Link Privacy Policy — how we collect, use, and protect your personal data.';
}

if (function_exists('getSetting')) {
    $legalVersion = getSetting('legal.privacy_version', '1.0');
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
$companyTrading = 'MWservices';
if (function_exists('getSetting')) {
    $contactEmail = getSetting('site.contact_email', 'hello@go2my.link');
} else {
    $contactEmail = 'hello@go2my.link';
}
// getSetting() returns this boolean setting as true/false, never the text '1' (#284).
$hideReviewPlaceholders = function_exists('getSetting') && getSetting('legal.hide_review_placeholders', false) === true;

// The retention numbers and wording come from the same settings the clean-up
// job reads (#253). THE WORDING NEEDS THE OWNER'S LEGAL REVIEW (D-014).
require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'legal_facts.php';
// The one list of cookies and stored files, shared with the Cookie Policy (#349).
require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'browser_storage.php';
// Whether the leaked password check is on, for the paragraph about it (#351).
require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'leaked_password.php';
// Read those settings once for the whole page.
$retentionFacts = g2ml_privacyRetentionFacts();
?>

<!-- ====================================================================== -->
<!-- Page Header                                                             -->
<!-- ====================================================================== -->
<section class="page-header text-center py-5" aria-labelledby="privacy-heading">
    <div class="container">
        <h1 id="privacy-heading" class="display-4 fw-bold">
            <i class="fas fa-user-shield me-2" aria-hidden="true"></i>
            <?php if (function_exists('__')) { echo __('legal.privacy_heading'); } else { echo 'Privacy Policy'; } // Shows the text for translation key "legal.privacy_heading", or built-in English wording when the translation function is not loaded. ?>
        </h1>
        <p class="lead text-body-secondary mt-3">
            <?php echo htmlspecialchars($pageDesc, ENT_QUOTES, 'UTF-8'); ?>
        </p>
        <div class="mt-3">
            <span class="badge bg-secondary fs-6">
                <?php if (function_exists('__')) { echo __('legal.version'); } else { echo 'Version'; } ?>
                <?php echo htmlspecialchars($legalVersion, ENT_QUOTES, 'UTF-8'); ?>
            </span>
            <span class="text-body-secondary ms-3">
                <i class="fas fa-calendar-alt me-1" aria-hidden="true"></i>
                <?php if (function_exists('__')) { echo __('legal.last_updated'); } else { echo 'Last Updated'; } ?>:
                <?php echo htmlspecialchars($legalUpdated, ENT_QUOTES, 'UTF-8'); ?>
            </span>
        </div>
    </div>
</section>

<!-- ====================================================================== -->
<!-- Table of Contents                                                       -->
<!-- ====================================================================== -->
<section class="py-4" aria-labelledby="privacy-toc-heading">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-lg-8">
                <div class="card">
                    <div class="card-body">
                        <h2 id="privacy-toc-heading" class="card-title h5 mb-3">
                            <i class="fas fa-list me-2" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('legal.toc_heading'); } else { echo 'Table of Contents'; } // Shows the text for translation key "legal.toc_heading", or built-in English wording when the translation function is not loaded. ?>
                        </h2>
                        <nav aria-label="Table of Contents">
                            <ol class="list-group list-group-numbered list-group-flush">
                                <li class="list-group-item bg-transparent">
                                    <a href="#privacy-s1" class="text-decoration-none">
                                        <?php if (function_exists('__')) { echo __('legal.privacy_s1_title'); } else { echo 'Introduction'; } ?>
                                    </a>
                                </li>
                                <li class="list-group-item bg-transparent">
                                    <a href="#privacy-s2" class="text-decoration-none">
                                        <?php if (function_exists('__')) { echo __('legal.privacy_s2_title'); } else { echo 'Data We Collect'; } ?>
                                    </a>
                                </li>
                                <li class="list-group-item bg-transparent">
                                    <a href="#privacy-s3" class="text-decoration-none">
                                        <?php if (function_exists('__')) { echo __('legal.privacy_s3_title'); } else { echo 'How We Use Your Data'; } ?>
                                    </a>
                                </li>
                                <li class="list-group-item bg-transparent">
                                    <a href="#privacy-s4" class="text-decoration-none">
                                        <?php if (function_exists('__')) { echo __('legal.privacy_s4_title'); } else { echo 'Legal Basis for Processing (GDPR Art. 6)'; } ?>
                                    </a>
                                </li>
                                <li class="list-group-item bg-transparent">
                                    <a href="#privacy-s5" class="text-decoration-none">
                                        <?php if (function_exists('__')) { echo __('legal.privacy_s5_title'); } else { echo 'Data Sharing'; } ?>
                                    </a>
                                </li>
                                <li class="list-group-item bg-transparent">
                                    <a href="#privacy-s6" class="text-decoration-none">
                                        <?php if (function_exists('__')) { echo __('legal.privacy_s6_title'); } else { echo 'International Data Transfers'; } ?>
                                    </a>
                                </li>
                                <li class="list-group-item bg-transparent">
                                    <a href="#privacy-s7" class="text-decoration-none">
                                        <?php if (function_exists('__')) { echo __('legal.privacy_s7_title'); } else { echo 'Data Retention'; } ?>
                                    </a>
                                </li>
                                <li class="list-group-item bg-transparent">
                                    <a href="#privacy-s8" class="text-decoration-none">
                                        <?php if (function_exists('__')) { echo __('legal.privacy_s8_title'); } else { echo 'Your Rights'; } ?>
                                    </a>
                                </li>
                                <li class="list-group-item bg-transparent">
                                    <a href="#privacy-s9" class="text-decoration-none">
                                        <?php if (function_exists('__')) { echo __('legal.privacy_s9_title'); } else { echo 'Children\'s Privacy'; } ?>
                                    </a>
                                </li>
                                <li class="list-group-item bg-transparent">
                                    <a href="#privacy-s10" class="text-decoration-none">
                                        <?php if (function_exists('__')) { echo __('legal.privacy_s10_title'); } else { echo 'Security'; } ?>
                                    </a>
                                </li>
                                <li class="list-group-item bg-transparent">
                                    <a href="#privacy-s11" class="text-decoration-none">
                                        <?php if (function_exists('__')) { echo __('legal.privacy_s11_title'); } else { echo 'Cookie Policy'; } ?>
                                    </a>
                                </li>
                                <li class="list-group-item bg-transparent">
                                    <a href="#privacy-s12" class="text-decoration-none">
                                        <?php if (function_exists('__')) { echo __('legal.privacy_s12_title'); } else { echo 'Do Not Track'; } ?>
                                    </a>
                                </li>
                                <li class="list-group-item bg-transparent">
                                    <a href="#privacy-s13" class="text-decoration-none">
                                        <?php if (function_exists('__')) { echo __('legal.privacy_s13_title'); } else { echo 'Changes to This Policy'; } ?>
                                    </a>
                                </li>
                                <li class="list-group-item bg-transparent">
                                    <a href="#privacy-s14" class="text-decoration-none">
                                        <?php if (function_exists('__')) { echo __('legal.privacy_s14_title'); } else { echo 'Contact &amp; Data Protection Officer'; } ?>
                                    </a>
                                </li>
                            </ol>
                        </nav>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- ====================================================================== -->
<!-- Section 1: Introduction                                                 -->
<!-- ====================================================================== -->
<section class="py-4" aria-labelledby="privacy-s1">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-lg-8">
                <h2 id="privacy-s1" class="h4 fw-bold mb-3">
                    1. <?php if (function_exists('__')) { echo __('legal.privacy_s1_title'); } else { echo 'Introduction'; } // Shows the text for translation key "legal.privacy_s1_title", or built-in English wording when the translation function is not loaded. ?>
                </h2>

                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s1_intro'); } else { echo 'Welcome to ' . htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8') . ' (the "Service"), operated by ' . htmlspecialchars($companyName, ENT_QUOTES, 'UTF-8') . ', trading as ' . htmlspecialchars($companyTrading, ENT_QUOTES, 'UTF-8') . ', a company registered in the United Kingdom.'; } // Shows the text for translation key "legal.privacy_s1_intro", or built-in English wording (with the site, company and trading names made safe for HTML) when the translation function is not loaded. ?>
                </p>

                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s1_scope'); } else { echo 'This Privacy Policy explains how we collect, use, store, share, and protect your personal data when you use our URL shortening service across our three domains:'; } // Shows the text for translation key "legal.privacy_s1_scope", or built-in English wording when the translation function is not loaded. ?>
                </p>

                <ul>
                    <li><strong>go2my.link</strong> &mdash; <?php if (function_exists('__')) { echo __('legal.privacy_domain_a'); } else { echo 'Main website, account management, and URL creation'; } // Shows the text for translation key "legal.privacy_domain_a", or built-in English wording when the translation function is not loaded. ?></li>
                    <li><strong>g2my.link</strong> &mdash; <?php if (function_exists('__')) { echo __('legal.privacy_domain_b'); } else { echo 'Short link redirection service'; } ?></li>
                    <li><strong>lnks.page</strong> &mdash; <?php if (function_exists('__')) { echo __('legal.privacy_domain_c'); } else { echo 'LinksPage public profile pages'; } ?></li>
                </ul>

                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s1_controller'); } else { echo 'For the purposes of applicable data protection legislation (including the UK General Data Protection Regulation, the EU General Data Protection Regulation, and the Data Protection Act 2018), the data controller is:'; } // Shows the text for translation key "legal.privacy_s1_controller", or built-in English wording when the translation function is not loaded. ?>
                </p>

                <div class="card bg-body-tertiary mb-3">
                    <div class="card-body">
                        <strong><?php echo htmlspecialchars($companyName, ENT_QUOTES, 'UTF-8'); // Shows $companyName, made safe for HTML. ?></strong><br>
                        <?php if (function_exists('__')) { echo __('legal.privacy_trading_as'); } else { echo 'Trading as'; } ?>
                        <?php echo htmlspecialchars($companyTrading, ENT_QUOTES, 'UTF-8'); ?><br>
                        <a href="mailto:<?php echo htmlspecialchars($contactEmail, ENT_QUOTES, 'UTF-8'); ?>">
                            <?php echo htmlspecialchars($contactEmail, ENT_QUOTES, 'UTF-8'); ?>
                        </a>
                    </div>
                </div>

                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s1_consent'); } else { echo 'By accessing or using the Service, you acknowledge that you have read and understood this Privacy Policy. If you do not agree with our data practices, please do not use the Service.'; } // Shows the text for translation key "legal.privacy_s1_consent", or built-in English wording when the translation function is not loaded. ?>
                </p>
            </div>
        </div>
    </div>
</section>

<!-- ====================================================================== -->
<!-- Section 2: Data We Collect                                              -->
<!-- ====================================================================== -->
<section class="py-4" aria-labelledby="privacy-s2">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-lg-8">
                <h2 id="privacy-s2" class="h4 fw-bold mb-3">
                    2. <?php if (function_exists('__')) { echo __('legal.privacy_s2_title'); } else { echo 'Data We Collect'; } // Shows the text for translation key "legal.privacy_s2_title", or built-in English wording when the translation function is not loaded. ?>
                </h2>

                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s2_intro'); } else { echo 'We collect different types of data depending on how you interact with the Service. Below is a summary of the categories of personal data we may collect.'; } // Shows the text for translation key "legal.privacy_s2_intro", or built-in English wording when the translation function is not loaded. ?>
                </p>

                <!-- 2.1 Account Data -->
                <h3 class="h5 mt-4 mb-2">
                    2.1 <?php if (function_exists('__')) { echo __('legal.privacy_s2_account_title'); } else { echo 'Account Data'; } ?>
                </h3>
                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s2_account_desc'); } else { echo 'When you create an account, we collect:'; } ?>
                </p>
                <ul>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s2_account_name'); } else { echo 'Full name (first name and surname)'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s2_account_email'); } else { echo 'Email address'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s2_account_password'); } else { echo 'Password (stored as a one-way cryptographic hash &mdash; we never store your plaintext password)'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s2_account_org'); } else { echo 'Organisation name (if you create or join an organisation)'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s2_account_prefs'); } else { echo 'Account preferences and settings'; } ?></li>
                    <li><?php echo g2ml_sanitiseOutput(g2ml_words('legal.privacy_s2_account_display', 'Your display choice (colour scheme, contrast, colours and movement), if you save one on the Display settings page while signed in. It is stored on your account whatever your cookie choice, including when your browser sends Do Not Track or Global Privacy Control, and is used on the main website and dashboard while you are signed in, and in the same browser after you sign out (until you close it, or for a year if you allow optional cookies). It is kept until you change it or your account is erased.')); // #367: stored on the account. Needs legal review (D-014). ?></li>
                </ul>

                <p>
                    <?php echo g2ml_sanitiseOutput(g2ml_words('legal.privacy_s2_account_age', 'You must be 16 or over to create an account, and we ask you to confirm this. We do not ask for or store your date of birth. When you register we also record the date and time you accepted the Terms and the version you accepted.')); // The age statement (#355, D-085). ?>
                </p>
                <?php if (!$hideReviewPlaceholders) { // Flagged until a lawyer has reviewed it. ?>
                <div class="alert alert-warning" role="alert">
                    <strong>{{LEGAL_REVIEW_NEEDED}}</strong>
                    <p class="mb-0 mt-2"><?php echo g2ml_sanitiseOutput(g2ml_words('legal.account_age_review', 'The minimum age of 16 for an account needs legal review, including how it fits with the other ages stated in the Terms and the Privacy Policy.')); // What needs reviewing. ?></p>
                </div>
                <?php } // End of the review flag. ?>

                <!-- 2.2 Usage Data -->
                <h3 class="h5 mt-4 mb-2">
                    2.2 <?php if (function_exists('__')) { echo __('legal.privacy_s2_usage_title'); } else { echo 'Usage Data'; } ?>
                </h3>
                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s2_usage_desc'); } else { echo 'When you interact with the Service, we automatically collect:'; } ?>
                </p>
                <ul>
                    <li><?php /* #253: from the settings */ echo htmlspecialchars(g2ml_privacyRetentionText('legal.privacy_retention_ip_collected', $retentionFacts), ENT_QUOTES, 'UTF-8'); ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s2_usage_ua'); } else { echo 'Browser type and user agent string'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s2_usage_time'); } else { echo 'Date and time of access (timestamps)'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s2_usage_referrer'); } else { echo 'Referring URL (the page that linked you to us)'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s2_usage_pages'); } else { echo 'Pages and features you access within the Service'; } ?></li>
                    <li><?php echo g2ml_sanitiseOutput(g2ml_words('legal.privacy_s2_usage_device_v2', 'Type of device, browser and operating system, worked out from what your browser sends')); ?></li>
                </ul>

                <!-- 2.3 Short URL Data -->
                <h3 class="h5 mt-4 mb-2">
                    2.3 <?php if (function_exists('__')) { echo __('legal.privacy_s2_shorturl_title'); } else { echo 'Short URL Data'; } // Shows the text for translation key "legal.privacy_s2_shorturl_title", or built-in English wording when the translation function is not loaded. ?>
                </h3>
                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s2_shorturl_desc'); } else { echo 'When you create or interact with short URLs, we collect:'; } ?>
                </p>
                <ul>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s2_shorturl_dest'); } else { echo 'Destination (long) URLs you submit for shortening'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s2_shorturl_code'); } else { echo 'Generated short codes and any custom aliases'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s2_shorturl_clicks'); } else { echo 'Click counts and click metadata (timestamp, IP, user agent, referrer)'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s2_shorturl_meta'); } else { echo 'URL metadata (title, description, creation date, expiry settings)'; } ?></li>
                </ul>

                <?php
                    /*
                        Added for #219: this section lists LinksPage data, which the
                        Service has been collecting since LinksPages launched. Nothing
                        here is a change in what is collected — it is a change in what
                        this policy discloses. This note is a PHP comment, not an HTML
                        comment, because anyone can read a public page's HTML with
                        View Source, and internal change notes and file names do not
                        belong there.
                    */
                ?>
                <!-- 2.4 LinksPage Data -->
                <h3 class="h5 mt-4 mb-2">
                    2.4 <?php if (function_exists('__')) { echo __('legal.privacy_s2_linkspage_title'); } else { echo 'LinksPage Data'; } ?>
                </h3>
                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s2_linkspage_desc'); } else { echo 'When you create a LinksPage — a public profile page on lnks.page — we collect:'; } ?>
                </p>
                <ul>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s2_linkspage_profile'); } else { echo 'Your page title, bio/description, and profile avatar image'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s2_linkspage_design'); } else { echo 'Your chosen template, theme and background colours, font, any social media links you add, and any custom HTML or CSS you add (where that feature is available on your plan)'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s2_linkspage_items'); } else { echo 'The links you add to the page, including each one\'s title, destination URL, description, and icon'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s2_linkspage_public'); } else { echo 'A published LinksPage is a public page: everything on it is visible to anyone who opens its address, not only to you'; } ?></li>
                </ul>

                <!-- 2.5 Cookies & Local Storage -->
                <h3 class="h5 mt-4 mb-2">
                    2.5 <?php if (function_exists('__')) { echo __('legal.privacy_s2_cookies_title'); } else { echo 'Cookies &amp; Local Storage'; } // Shows the text for translation key "legal.privacy_s2_cookies_title", or built-in English wording when the translation function is not loaded. ?>
                </h3>
                <p>
                    <?php echo g2ml_sanitiseOutput(g2ml_words('legal.privacy_s2_cookies_desc_v3', 'We use cookies for your session, your cookie answers and age confirmation on some LinksPages. Only while optional cookies are allowed, we also use cookies to remember your display choice and language. While they are not allowed, a display choice you make is held on our server, found through the session cookie, and used until you close your browser. If you save a display choice while signed in, it is also stored on your account, whatever your cookie choice. The main website and dashboard also keep a few of their own files in your browser for offline use. We do not store anything in your browser\'s local storage. Security tokens for forms are kept on our server, not in cookies. For full details, see our')); ?>
                    <a href="/legal/cookies"><?php if (function_exists('__')) { echo __('legal.cookie_policy_link'); } else { echo 'Cookie Policy'; } ?></a>.
                </p>

                <!-- 2.6 DNT / GPC Signals -->
                <h3 class="h5 mt-4 mb-2">
                    2.6 <?php if (function_exists('__')) { echo __('legal.privacy_s2_dnt_title'); } else { echo 'Do Not Track &amp; Global Privacy Control Signals'; } // Shows the text for translation key "legal.privacy_s2_dnt_title", or built-in English wording when the translation function is not loaded. ?>
                </h3>
                <p>
                    <?php echo g2ml_sanitiseOutput(g2ml_words('legal.privacy_s2_dnt_desc_v2', 'We respect Do Not Track (DNT) and Global Privacy Control (GPC) signals sent by your browser. When we detect either, and we are set to honour them (our normal setting), we set no optional cookies. We still keep some records that include your IP address, such as security records, fault records and records of your cookie choices. See Section 12 for more details.')); ?>
                </p>

                <?php // #352: what the contact form collects. This wording needs legal review (D-014). ?>
                <!-- 2.7 Contact Form Messages -->
                <h3 class="h5 mt-4 mb-2">
                    2.7 <?php if (function_exists('__')) { echo __('legal.privacy_s2_contact_title'); } else { echo 'Contact Form Messages'; } // The heading. ?>
                </h3>
                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s2_contact_desc'); } else { echo 'When you send us a message with the contact form, we collect your name, email address, subject (if you give one) and message. We email it to our team and also save a copy, so that we can read it and reply. Our global administrators can read saved messages. Section 7 says how long they are kept.'; } // What is collected. ?>
                </p>
                <p>
                    <?php echo g2ml_sanitiseOutput(g2ml_words('legal.privacy_s2_contact_record', 'When you send a message that passes our checks, we also make records in our activity log: one of the message being sent and, normally, one of the email to our team. They are made even if the email or the saved copy then fails. Between them they hold the date and time, your internet (IP) address, your browser details (and the browser, operating system and type of device worked out from them), the address of the page that referred you, the address of our page that received the form, your account number if you are signed in, whether you gave a subject, whether a copy of your message was saved and whether the email was sent. We do not put your name, email address, subject or message into these records. They are not made if activity logging is switched off, if your browser sends Do Not Track or Global Privacy Control while we are set to honour those signals (our normal setting), or if we are set to treat every visitor as asking not to be tracked. The "Click/analytics data" and "Activity/audit logs" rows in Section 7 say how long these records and the details in them are kept.')); // #367: the activity record. Needs legal review (D-014). ?>
                </p>
            </div>
        </div>
    </div>
</section>

<!-- ====================================================================== -->
<!-- Section 3: How We Use Your Data                                         -->
<!-- ====================================================================== -->
<section class="py-4" aria-labelledby="privacy-s3">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-lg-8">
                <h2 id="privacy-s3" class="h4 fw-bold mb-3">
                    3. <?php if (function_exists('__')) { echo __('legal.privacy_s3_title'); } else { echo 'How We Use Your Data'; } // Shows the text for translation key "legal.privacy_s3_title", or built-in English wording when the translation function is not loaded. ?>
                </h2>

                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s3_intro'); } else { echo 'We use the personal data we collect for the following purposes:'; } // Shows the text for translation key "legal.privacy_s3_intro", or built-in English wording when the translation function is not loaded. ?>
                </p>

                <h3 class="h5 mt-4 mb-2">
                    3.1 <?php if (function_exists('__')) { echo __('legal.privacy_s3_service_title'); } else { echo 'Providing the Service'; } // Shows the text for translation key "legal.privacy_s3_service_title", or built-in English wording when the translation function is not loaded. ?>
                </h3>
                <ul>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s3_service_shorten'); } else { echo 'Creating, managing, and resolving shortened URLs'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s3_service_accounts'); } else { echo 'Managing user accounts, authentication, and session management'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s3_service_linkspage'); } else { echo 'Rendering LinksPage profiles on lnks.page'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s3_service_redirect'); } else { echo 'Processing redirect requests through g2my.link'; } ?></li>
                </ul>

                <h3 class="h5 mt-4 mb-2">
                    3.2 <?php if (function_exists('__')) { echo __('legal.privacy_s3_analytics_title'); } else { echo 'Analytics &amp; Improvement'; } // Shows the text for translation key "legal.privacy_s3_analytics_title", or built-in English wording when the translation function is not loaded. ?>
                </h3>
                <ul>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s3_analytics_clicks'); } else { echo 'Tracking click statistics for your shortened URLs (visible in your dashboard)'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s3_analytics_improve'); } else { echo 'Understanding how users interact with the Service to improve features and performance'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s3_analytics_aggregate'); } else { echo 'Generating aggregate, anonymised usage statistics'; } ?></li>
                </ul>

                <h3 class="h5 mt-4 mb-2">
                    3.3 <?php if (function_exists('__')) { echo __('legal.privacy_s3_security_title'); } else { echo 'Security &amp; Abuse Prevention'; } // Shows the text for translation key "legal.privacy_s3_security_title", or built-in English wording when the translation function is not loaded. ?>
                </h3>
                <ul>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s3_security_rate'); } else { echo 'Rate limiting to prevent abuse of the URL creation service'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s3_security_attempts'); } else { echo 'Limiting how often the sign-up, contact, password-reset and home page link forms can be used from one connection, and asking for a CAPTCHA after repeated failed sign-ins, using a scrambled (keyed hash) form of your IP address. This is recorded even if your browser sends Do Not Track or Global Privacy Control'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s3_security_spam'); } else { echo 'Detecting and blocking spam, malicious URLs, and fraudulent activity'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s3_security_audit'); } else { echo 'Maintaining audit logs for security monitoring and incident response'; } ?></li>
                </ul>

                <h3 class="h5 mt-4 mb-2">
                    3.4 <?php if (function_exists('__')) { echo __('legal.privacy_s3_comms_title'); } else { echo 'Communications'; } // Shows the text for translation key "legal.privacy_s3_comms_title", or built-in English wording when the translation function is not loaded. ?>
                </h3>
                <ul>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s3_comms_service'); } else { echo 'Sending service-related notifications (e.g., account verification, password resets)'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s3_comms_updates'); } else { echo 'Notifying you of important changes to the Service or this policy'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s3_comms_support'); } else { echo 'Responding to your enquiries and support requests'; } ?></li>
                </ul>

                <h3 class="h5 mt-4 mb-2">
                    3.5 <?php if (function_exists('__')) { echo __('legal.privacy_s3_legal_title'); } else { echo 'Legal Obligations'; } // Shows the text for translation key "legal.privacy_s3_legal_title", or built-in English wording when the translation function is not loaded. ?>
                </h3>
                <ul>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s3_legal_comply'); } else { echo 'Complying with applicable laws, regulations, and legal processes'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s3_legal_enforce'); } else { echo 'Enforcing our Terms of Use and other agreements'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s3_legal_protect'); } else { echo 'Protecting the rights, property, and safety of our users and the public'; } ?></li>
                </ul>
            </div>
        </div>
    </div>
</section>

<!-- ====================================================================== -->
<!-- Section 4: Legal Basis for Processing (GDPR Art. 6)                     -->
<!-- ====================================================================== -->
<section class="py-4" aria-labelledby="privacy-s4">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-lg-8">
                <h2 id="privacy-s4" class="h4 fw-bold mb-3">
                    4. <?php if (function_exists('__')) { echo __('legal.privacy_s4_title'); } else { echo 'Legal Basis for Processing (GDPR Art. 6)'; } // Shows the text for translation key "legal.privacy_s4_title", or built-in English wording when the translation function is not loaded. ?>
                </h2>

                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s4_intro'); } else { echo 'Under the UK GDPR and EU GDPR, we rely on the following legal bases when processing your personal data:'; } // Shows the text for translation key "legal.privacy_s4_intro", or built-in English wording when the translation function is not loaded. ?>
                </p>

                <div class="table-responsive">
                    <table class="table table-bordered table-striped">
                        <thead class="table-dark">
                            <tr>
                                <th scope="col"><?php if (function_exists('__')) { echo __('legal.privacy_s4_col_basis'); } else { echo 'Legal Basis'; } // Shows the text for translation key "legal.privacy_s4_col_basis", or built-in English wording when the translation function is not loaded. ?></th>
                                <th scope="col"><?php if (function_exists('__')) { echo __('legal.privacy_s4_col_purpose'); } else { echo 'Purpose'; } ?></th>
                                <th scope="col"><?php if (function_exists('__')) { echo __('legal.privacy_s4_col_examples'); } else { echo 'Examples'; } ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td><strong><?php if (function_exists('__')) { echo __('legal.privacy_s4_contract'); } else { echo 'Performance of Contract'; } ?></strong><br><small class="text-body-secondary">Art. 6(1)(b)</small></td>
                                <td><?php if (function_exists('__')) { echo __('legal.privacy_s4_contract_purpose'); } else { echo 'Processing necessary to fulfil our agreement with you'; } ?></td>
                                <td><?php if (function_exists('__')) { echo __('legal.privacy_s4_contract_examples'); } else { echo 'Creating your account, shortening URLs, providing redirect services, managing your dashboard'; } ?></td>
                            </tr>
                            <tr>
                                <td><strong><?php if (function_exists('__')) { echo __('legal.privacy_s4_consent'); } else { echo 'Consent'; } ?></strong><br><small class="text-body-secondary">Art. 6(1)(a)</small></td>
                                <td><?php if (function_exists('__')) { echo __('legal.privacy_s4_consent_purpose'); } else { echo 'Processing based on your explicit, freely given consent'; } ?></td>
                                <td><?php if (function_exists('__')) { echo __('legal.privacy_s4_consent_examples'); } else { echo 'Optional marketing communications, non-essential cookies, analytics beyond basic service operation'; } ?></td>
                            </tr>
                            <tr>
                                <td><strong><?php if (function_exists('__')) { echo __('legal.privacy_s4_legitimate'); } else { echo 'Legitimate Interest'; } ?></strong><br><small class="text-body-secondary">Art. 6(1)(f)</small></td>
                                <td><?php if (function_exists('__')) { echo __('legal.privacy_s4_legitimate_purpose'); } else { echo 'Processing necessary for our legitimate business interests, balanced against your rights'; } ?></td>
                                <td><?php if (function_exists('__')) { echo __('legal.privacy_s4_legitimate_examples'); } else { echo 'Security monitoring, abuse prevention, service improvement, aggregate analytics'; } ?></td>
                            </tr>
                            <tr>
                                <td><strong><?php if (function_exists('__')) { echo __('legal.privacy_s4_obligation'); } else { echo 'Legal Obligation'; } ?></strong><br><small class="text-body-secondary">Art. 6(1)(c)</small></td>
                                <td><?php if (function_exists('__')) { echo __('legal.privacy_s4_obligation_purpose'); } else { echo 'Processing required to comply with legal requirements'; } ?></td>
                                <td><?php if (function_exists('__')) { echo __('legal.privacy_s4_obligation_examples'); } else { echo 'Responding to lawful data subject requests, cooperating with law enforcement when legally required, tax and accounting records'; } ?></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- ====================================================================== -->
<!-- Section 5: Data Sharing                                                 -->
<!-- ====================================================================== -->
<section class="py-4" aria-labelledby="privacy-s5">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-lg-8">
                <h2 id="privacy-s5" class="h4 fw-bold mb-3">
                    5. <?php if (function_exists('__')) { echo __('legal.privacy_s5_title'); } else { echo 'Data Sharing'; } // Shows the text for translation key "legal.privacy_s5_title", or built-in English wording when the translation function is not loaded. ?>
                </h2>

                <div class="alert alert-info" role="alert">
                    <i class="fas fa-info-circle me-2" aria-hidden="true"></i>
                    <strong><?php if (function_exists('__')) { echo __('legal.privacy_no_sale'); } else { echo 'We do not sell your personal data.'; } // Shows the text for translation key "legal.privacy_no_sale", or built-in English wording when the translation function is not loaded. ?></strong>
                    <?php if (function_exists('__')) { echo __('legal.privacy_no_sale_detail'); } else { echo 'We have never sold personal data and have no plans to do so. We do not share your data with third parties for their own marketing purposes.'; } ?>
                </div>

                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s5_intro'); } else { echo 'We may share your data with the following categories of recipients, strictly as necessary:'; } // Shows the text for translation key "legal.privacy_s5_intro", or built-in English wording when the translation function is not loaded. ?>
                </p>

                <h3 class="h5 mt-4 mb-2">
                    5.1 <?php if (function_exists('__')) { echo __('legal.privacy_s5_providers_title'); } else { echo 'Service Providers'; } // Shows the text for translation key "legal.privacy_s5_providers_title", or built-in English wording when the translation function is not loaded. ?>
                </h3>
                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s5_providers_desc'); } else { echo 'We use trusted third-party providers to help operate the Service. These providers only process data on our behalf and under our instructions:'; } ?>
                </p>
                <div class="table-responsive">
                    <table class="table table-bordered table-striped">
                        <thead class="table-dark">
                            <tr>
                                <th scope="col"><?php if (function_exists('__')) { echo __('legal.privacy_s5_col_provider'); } else { echo 'Provider'; } ?></th>
                                <th scope="col"><?php if (function_exists('__')) { echo __('legal.privacy_s5_col_purpose'); } else { echo 'Purpose'; } ?></th>
                                <th scope="col"><?php if (function_exists('__')) { echo __('legal.privacy_s5_col_location'); } else { echo 'Location'; } ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td><?php if (function_exists('__')) { echo __('legal.privacy_s5_dreamhost'); } else { echo 'DreamHost'; } ?></td>
                                <td><?php if (function_exists('__')) { echo __('legal.privacy_s5_dreamhost_purpose'); } else { echo 'Web hosting, database hosting, and email services'; } ?></td>
                                <td><?php if (function_exists('__')) { echo __('legal.privacy_s5_dreamhost_location'); } else { echo 'United States'; } ?></td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <p>
                    <?php echo g2ml_sanitiseOutput(g2ml_words('legal.privacy_s5_direct_v2', 'Your browser also contacts some companies directly, which gives them your IP address and details of your browser: jsDelivr and cdnjs (Cloudflare), which deliver design files for our pages; whoever hosts a picture or icon that a LinksPage owner has added to their page; Gravatar, only if we switch on its profile pictures; and, when a CAPTCHA check is switched on for a form, Cloudflare or Google.')); ?>
                </p>
                <?php if (function_exists('g2ml_leakedPasswordCheckIsOn') && g2ml_leakedPasswordCheckIsOn()) { // Said only while the check is switched on (#351). ?>
                <p>
                    <?php echo g2ml_sanitiseOutput(g2ml_words('legal.privacy_s5_leaked', 'When you choose a new password (when you sign up, change it or reset it), our server asks the Have I Been Pwned service (api.pwnedpasswords.com) whether that password is on its list of passwords leaked from other websites. We send it only the first five characters of a scrambled form of the password (a SHA-1 hash) and compare the rest ourselves. We do not send it your password, your name, your email address or your internet address; like any web request, ours shows it our server\'s internet address. We do not check passwords when you sign in.')); // What is sent, and to whom. ?>
                </p>
                <?php } // End of the leaked password paragraph. ?>
                <?php if (!$hideReviewPlaceholders) { // Flagged until a lawyer has reviewed it (#349). ?>
                <div class="alert alert-warning" role="alert">
                    <strong>{{LEGAL_REVIEW_NEEDED}}</strong>
                    <?php echo g2ml_sanitiseOutput(g2ml_words('legal.privacy_s5_direct_review', 'How these companies are described, and the safeguards for sending data to them, needs legal review.')); // What needs reviewing. ?>
                </div>
                <?php } // End of the review flag. ?>

                <h3 class="h5 mt-4 mb-2">
                    5.2 <?php if (function_exists('__')) { echo __('legal.privacy_s5_law_title'); } else { echo 'Law Enforcement &amp; Legal Requirements'; } // Shows the text for translation key "legal.privacy_s5_law_title", or built-in English wording when the translation function is not loaded. ?>
                </h3>
                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s5_law_desc'); } else { echo 'We may disclose your personal data if required to do so by law, or if we believe in good faith that such disclosure is necessary to:'; } ?>
                </p>
                <ul>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s5_law_comply'); } else { echo 'Comply with a legal obligation, court order, or lawful government request'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s5_law_protect'); } else { echo 'Protect and defend the rights or property of ' . htmlspecialchars($companyName, ENT_QUOTES, 'UTF-8'); } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s5_law_safety'); } else { echo 'Prevent or investigate potential wrongdoing in connection with the Service'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s5_law_public'); } else { echo 'Protect the personal safety of users or the public'; } ?></li>
                </ul>

                <h3 class="h5 mt-4 mb-2">
                    5.3 <?php if (function_exists('__')) { echo __('legal.privacy_s5_business_title'); } else { echo 'Business Transfers'; } // Shows the text for translation key "legal.privacy_s5_business_title", or built-in English wording when the translation function is not loaded. ?>
                </h3>
                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s5_business_desc'); } else { echo 'In the event of a merger, acquisition, reorganisation, or sale of assets, your personal data may be transferred as part of the transaction. We will notify you before your data becomes subject to a different privacy policy.'; } ?>
                </p>

                <?php if (!$hideReviewPlaceholders) { // Show the legal-review notice unless the settings ask to hide it. ?>
                <div class="alert alert-warning" role="alert">
                    <i class="fas fa-exclamation-triangle me-2" aria-hidden="true"></i>
                    <strong>{{LEGAL_REVIEW_NEEDED}}</strong>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s5_review'); } else { echo 'This section should be reviewed by a qualified legal professional to ensure all data sharing arrangements are accurately disclosed, and that appropriate Data Processing Agreements (DPAs) are in place with all third-party providers.'; } ?>
                </div>
                <?php } ?>
            </div>
        </div>
    </div>
</section>

<!-- ====================================================================== -->
<!-- Section 6: International Data Transfers                                 -->
<!-- ====================================================================== -->
<section class="py-4" aria-labelledby="privacy-s6">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-lg-8">
                <h2 id="privacy-s6" class="h4 fw-bold mb-3">
                    6. <?php if (function_exists('__')) { echo __('legal.privacy_s6_title'); } else { echo 'International Data Transfers'; } // Shows the text for translation key "legal.privacy_s6_title", or built-in English wording when the translation function is not loaded. ?>
                </h2>

                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s6_intro'); } else { echo htmlspecialchars($companyName, ENT_QUOTES, 'UTF-8') . ' is based in the United Kingdom. However, our hosting infrastructure is located in the United States (DreamHost). This means your personal data may be transferred to, stored, and processed in a country outside the United Kingdom and the European Economic Area (EEA).'; } // Shows the text for translation key "legal.privacy_s6_intro", or built-in English wording (with the company name made safe for HTML) when the translation function is not loaded. ?>
                </p>

                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s6_safeguards'); } else { echo 'When we transfer personal data internationally, we ensure that appropriate safeguards are in place to protect your data, including:'; } // Shows the text for translation key "legal.privacy_s6_safeguards", or built-in English wording when the translation function is not loaded. ?>
                </p>

                <ul>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s6_adequacy'); } else { echo 'Transfers to countries that have been deemed to provide an adequate level of data protection by the UK Secretary of State or the European Commission'; } // Shows the text for translation key "legal.privacy_s6_adequacy", or built-in English wording when the translation function is not loaded. ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s6_sccs'); } else { echo 'Standard Contractual Clauses (SCCs) approved by the UK Information Commissioner\'s Office (ICO) or the European Commission, as applicable'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s6_measures'); } else { echo 'Supplementary technical and organisational measures to ensure your data remains protected'; } ?></li>
                </ul>

                <?php if (!$hideReviewPlaceholders) { // Show the legal-review notice unless the settings ask to hide it. ?>
                <div class="alert alert-warning" role="alert">
                    <i class="fas fa-exclamation-triangle me-2" aria-hidden="true"></i>
                    <strong>{{LEGAL_REVIEW_NEEDED}}</strong>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s6_review'); } else { echo 'A legal professional should review the specific transfer mechanisms in use (e.g., UK International Data Transfer Agreement, EU SCCs, or adequacy decisions) and confirm that a Transfer Impact Assessment (TIA) has been conducted for US transfers, particularly in light of the UK-US Data Bridge and EU-US Data Privacy Framework.'; } ?>
                </div>
                <?php } ?>
            </div>
        </div>
    </div>
</section>

<!-- ====================================================================== -->
<!-- Section 7: Data Retention                                               -->
<!-- ====================================================================== -->
<section class="py-4" aria-labelledby="privacy-s7">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-lg-8">
                <h2 id="privacy-s7" class="h4 fw-bold mb-3">
                    7. <?php if (function_exists('__')) { echo __('legal.privacy_s7_title'); } else { echo 'Data Retention'; } // Shows the text for translation key "legal.privacy_s7_title", or built-in English wording when the translation function is not loaded. ?>
                </h2>

                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s7_intro'); } else { echo 'We retain your personal data only for as long as necessary to fulfil the purposes for which it was collected, or as required by law. The specific retention periods are:'; } // Shows the text for translation key "legal.privacy_s7_intro", or built-in English wording when the translation function is not loaded. ?>
                </p>

                <?php // ⚖️ New for #253: the retention wording below needs the owner's legal review. ?>
                <div class="table-responsive">
                    <table class="table table-bordered table-striped">
                        <thead class="table-dark">
                            <tr>
                                <th scope="col"><?php if (function_exists('__')) { echo __('legal.privacy_s7_col_data'); } else { echo 'Data Type'; } ?></th>
                                <th scope="col"><?php if (function_exists('__')) { echo __('legal.privacy_s7_col_period'); } else { echo 'Retention Period'; } ?></th>
                                <th scope="col"><?php if (function_exists('__')) { echo __('legal.privacy_s7_col_notes'); } else { echo 'Notes'; } ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td><?php if (function_exists('__')) { echo __('legal.privacy_s7_account'); } else { echo 'Account data'; } ?></td>
                                <td><?php /* #253: from the settings */ echo htmlspecialchars(g2ml_privacyRetentionText('legal.privacy_retention_account_period', $retentionFacts), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php /* #253: from the settings */ echo htmlspecialchars(g2ml_privacyRetentionText('legal.privacy_retention_account_notes_v2', $retentionFacts), ENT_QUOTES, 'UTF-8'); ?></td>
                            </tr>
                            <tr>
                                <td><?php if (function_exists('__')) { echo __('legal.privacy_s7_urls'); } else { echo 'Short URLs &amp; metadata'; } ?></td>
                                <td><?php /* #253: from the settings */ echo htmlspecialchars(g2ml_privacyRetentionText('legal.privacy_retention_urls_period', $retentionFacts), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php /* #253: from the settings */ echo htmlspecialchars(g2ml_privacyRetentionText('legal.privacy_retention_urls', $retentionFacts), ENT_QUOTES, 'UTF-8'); ?>
                                    <?php if (function_exists('__')) { echo __('legal.privacy_s7_urls_erasure_addresses'); } else { echo 'When your account is erased your links are switched off, unless you chose to keep them working for 30 days, 90 days, 1 year or for ever. Every link is disconnected from your account and its title and notes are removed. Its short code and the address it points to are kept, including for a link that is switched off. Links belonging to an organisation with other active members stay with that organisation.'; } ?></td>
                            </tr>
                            <tr>
                                <td><?php if (function_exists('__')) { echo __('legal.privacy_s7_clicks'); } else { echo 'Click/analytics data'; } ?></td>
                                <td><?php /* #253: from the settings */ echo htmlspecialchars(g2ml_privacyRetentionText('legal.privacy_retention_clicks_period', $retentionFacts), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php /* #253: from the settings */ echo htmlspecialchars(g2ml_privacyRetentionText('legal.privacy_retention_clicks_notes', $retentionFacts), ENT_QUOTES, 'UTF-8'); ?></td>
                            </tr>
                            <tr>
                                <td><?php if (function_exists('__')) { echo __('legal.privacy_s7_activity'); } else { echo 'Activity/audit logs'; } ?></td>
                                <td><?php /* #253: from the settings */ echo htmlspecialchars(g2ml_privacyRetentionText('legal.privacy_retention_activity_period', $retentionFacts), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php /* #253: from the settings */ echo htmlspecialchars(g2ml_privacyRetentionText('legal.privacy_retention_activity_notes_v2', $retentionFacts), ENT_QUOTES, 'UTF-8'); ?></td>
                            </tr>
                            <tr>
                                <td><?php /* #253: from the settings */ echo htmlspecialchars(g2ml_privacyRetentionText('legal.privacy_retention_counts_label', $retentionFacts), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php /* #253: from the settings */ echo htmlspecialchars(g2ml_privacyRetentionText('legal.privacy_retention_counts_period', $retentionFacts), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php /* #253: from the settings */ echo htmlspecialchars(g2ml_privacyRetentionText('legal.privacy_retention_counts', $retentionFacts), ENT_QUOTES, 'UTF-8'); ?></td>
                            </tr>
                            <?php // #346: fault records, worded from the settings. ?>
                            <tr>
                                <td><?php /* #346: what the row is about */ echo htmlspecialchars(g2ml_privacyRetentionText('legal.privacy_retention_faults_label', $retentionFacts), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php /* #346: how long */ echo htmlspecialchars(g2ml_privacyRetentionText('legal.privacy_retention_faults_period', $retentionFacts), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php /* #346: the explanation */ echo htmlspecialchars(g2ml_privacyRetentionText('legal.privacy_retention_faults_notes', $retentionFacts), ENT_QUOTES, 'UTF-8'); ?></td>
                            </tr>
                            <?php // #346: organisation invitations, worded from the settings. ?>
                            <tr>
                                <td><?php /* #346: what the row is about */ echo htmlspecialchars(g2ml_privacyRetentionText('legal.privacy_retention_invitations_label', $retentionFacts), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php /* #346: how long */ echo htmlspecialchars(g2ml_privacyRetentionText('legal.privacy_retention_invitations_period', $retentionFacts), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php /* #346: the explanation */ echo htmlspecialchars(g2ml_privacyRetentionText('legal.privacy_retention_invitations_notes', $retentionFacts), ENT_QUOTES, 'UTF-8'); ?></td>
                            </tr>
                            <?php // #352: contact form messages, worded from the settings. Needs legal review. ?>
                            <tr>
                                <td><?php /* #352: what the row is about */ echo htmlspecialchars(g2ml_privacyRetentionText('legal.privacy_retention_messages_label', $retentionFacts), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php /* #352: how long */ echo htmlspecialchars(g2ml_privacyRetentionText('legal.privacy_retention_messages_period', $retentionFacts), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php /* #352: the explanation */ echo htmlspecialchars(g2ml_privacyRetentionText('legal.privacy_retention_messages_notes_v2', $retentionFacts), ENT_QUOTES, 'UTF-8'); ?></td>
                            </tr>
                            <?php // #346: cookie choice records, worded from the settings. ?>
                            <tr>
                                <td><?php /* #346: what the row is about */ echo htmlspecialchars(g2ml_privacyRetentionText('legal.privacy_retention_consent_label', $retentionFacts), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php /* #346: how long */ echo htmlspecialchars(g2ml_privacyRetentionText('legal.privacy_retention_consent_period', $retentionFacts), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php /* #346: the explanation */ echo htmlspecialchars(g2ml_privacyRetentionText('legal.privacy_retention_consent_notes', $retentionFacts), ENT_QUOTES, 'UTF-8'); ?></td>
                            </tr>
                            <tr>
                                <td><?php /* #253: from the settings */ echo htmlspecialchars(g2ml_privacyRetentionText('legal.privacy_retention_exports_label', $retentionFacts), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php /* #253: from the settings */ echo htmlspecialchars(g2ml_privacyRetentionText('legal.privacy_retention_exports_period', $retentionFacts), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php /* #253: from the settings */ echo htmlspecialchars(g2ml_privacyRetentionText('legal.privacy_retention_exports_notes', $retentionFacts), ENT_QUOTES, 'UTF-8'); ?></td>
                            </tr>
                            <tr>
                                <td><?php /* #253: from the settings */ echo htmlspecialchars(g2ml_privacyRetentionText('legal.privacy_retention_other_label', $retentionFacts), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php /* #253: from the settings */ echo htmlspecialchars(g2ml_privacyRetentionText('legal.privacy_retention_other_period', $retentionFacts), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php /* #253: from the settings */ echo htmlspecialchars(g2ml_privacyRetentionText('legal.privacy_retention_network_notes', $retentionFacts), ENT_QUOTES, 'UTF-8'); ?></td>
                            </tr>
                            <tr>
                                <td><?php if (function_exists('__')) { echo __('legal.privacy_s7_forms'); } else { echo 'Form attempt records'; } ?></td>
                                <td><?php if (function_exists('__')) { echo __('legal.privacy_s7_forms_period'); } else { echo 'About 1 day'; } ?></td>
                                <td><?php if (function_exists('__')) { echo __('legal.privacy_s7_attempts_notes'); } else { echo 'Kept for the sign-up, contact, password-reset and home page link forms and for failed sign-ins. Counted for up to 1 hour, or up to 24 hours for the home page link form. Deleted after a day, when one of these records is next made or when the scheduled clean-up runs.'; } ?></td>
                            </tr>
                            <tr>
                                <td><?php if (function_exists('__')) { echo __('legal.privacy_s7_session'); } else { echo 'Session data'; } ?></td>
                                <td><?php if (function_exists('__')) { echo __('legal.privacy_s7_session_period'); } else { echo 'Duration of session'; } ?></td>
                                <td><?php /* #253: from the settings */ echo htmlspecialchars(g2ml_privacyRetentionText('legal.privacy_retention_session_notes', $retentionFacts), ENT_QUOTES, 'UTF-8'); ?></td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <p>
                    <?php /* #253: from the settings */ echo htmlspecialchars(g2ml_privacyRetentionText('legal.privacy_retention_deletion', $retentionFacts), ENT_QUOTES, 'UTF-8'); ?>
                </p>
            </div>
        </div>
    </div>
</section>

<!-- ====================================================================== -->
<!-- Section 8: Your Rights                                                  -->
<!-- ====================================================================== -->
<section class="py-4" aria-labelledby="privacy-s8">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-lg-8">
                <h2 id="privacy-s8" class="h4 fw-bold mb-3">
                    8. <?php if (function_exists('__')) { echo __('legal.privacy_s8_title'); } else { echo 'Your Rights'; } // Shows the text for translation key "legal.privacy_s8_title", or built-in English wording when the translation function is not loaded. ?>
                </h2>

                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s8_intro'); } else { echo 'Depending on your location, you may have specific rights regarding your personal data under applicable data protection laws. Below is a summary of rights under the key frameworks we comply with.'; } // Shows the text for translation key "legal.privacy_s8_intro", or built-in English wording when the translation function is not loaded. ?>
                </p>

                <!-- 8.1 GDPR Rights -->
                <h3 class="h5 mt-4 mb-2">
                    8.1 <?php if (function_exists('__')) { echo __('legal.privacy_s8_gdpr_title'); } else { echo 'Rights Under UK GDPR &amp; EU GDPR'; } // Shows the text for translation key "legal.privacy_s8_gdpr_title", or built-in English wording when the translation function is not loaded. ?>
                </h3>
                <div class="alert alert-info" role="alert">
                    <i class="fas fa-info-circle me-2" aria-hidden="true"></i>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s8_gdpr_note'); } else { echo 'If you are located in the United Kingdom or the European Economic Area, you have the following rights under the General Data Protection Regulation:'; } ?>
                </div>
                <ul>
                    <li>
                        <strong><?php if (function_exists('__')) { echo __('legal.privacy_s8_gdpr_access'); } else { echo 'Right of Access (Art. 15)'; } ?></strong> &mdash;
                        <?php if (function_exists('__')) { echo __('legal.privacy_s8_gdpr_access_desc'); } else { echo 'You have the right to request a copy of the personal data we hold about you.'; } ?>
                    </li>
                    <li>
                        <strong><?php if (function_exists('__')) { echo __('legal.privacy_s8_gdpr_rectify'); } else { echo 'Right to Rectification (Art. 16)'; } ?></strong> &mdash;
                        <?php if (function_exists('__')) { echo __('legal.privacy_s8_gdpr_rectify_desc'); } else { echo 'You have the right to request correction of inaccurate or incomplete personal data.'; } ?>
                    </li>
                    <li>
                        <strong><?php if (function_exists('__')) { echo __('legal.privacy_s8_gdpr_erase'); } else { echo 'Right to Erasure (Art. 17)'; } ?></strong> &mdash;
                        <?php if (function_exists('__')) { echo __('legal.privacy_s8_gdpr_erase_desc'); } else { echo 'You have the right to request deletion of your personal data in certain circumstances (the "right to be forgotten").'; } ?>
                    </li>
                    <li>
                        <strong><?php if (function_exists('__')) { echo __('legal.privacy_s8_gdpr_restrict'); } else { echo 'Right to Restrict Processing (Art. 18)'; } ?></strong> &mdash;
                        <?php if (function_exists('__')) { echo __('legal.privacy_s8_gdpr_restrict_desc'); } else { echo 'You have the right to request that we limit the processing of your personal data in certain situations.'; } ?>
                    </li>
                    <li>
                        <strong><?php if (function_exists('__')) { echo __('legal.privacy_s8_gdpr_port'); } else { echo 'Right to Data Portability (Art. 20)'; } ?></strong> &mdash;
                        <?php if (function_exists('__')) { echo __('legal.privacy_s8_gdpr_port_desc'); } else { echo 'You have the right to receive your personal data in a structured, commonly used, machine-readable format and to transmit it to another controller.'; } ?>
                    </li>
                    <li>
                        <strong><?php if (function_exists('__')) { echo __('legal.privacy_s8_gdpr_object'); } else { echo 'Right to Object (Art. 21)'; } ?></strong> &mdash;
                        <?php if (function_exists('__')) { echo __('legal.privacy_s8_gdpr_object_desc'); } else { echo 'You have the right to object to processing of your personal data based on legitimate interests or for direct marketing purposes.'; } ?>
                    </li>
                    <li>
                        <strong><?php if (function_exists('__')) { echo __('legal.privacy_s8_gdpr_withdraw'); } else { echo 'Right to Withdraw Consent'; } ?></strong> &mdash;
                        <?php if (function_exists('__')) { echo __('legal.privacy_s8_gdpr_withdraw_desc'); } else { echo 'Where processing is based on your consent, you may withdraw that consent at any time without affecting the lawfulness of prior processing.'; } ?>
                    </li>
                </ul>

                <!-- 8.2 CCPA Rights -->
                <h3 class="h5 mt-4 mb-2">
                    8.2 <?php if (function_exists('__')) { echo __('legal.privacy_s8_ccpa_title'); } else { echo 'Rights Under the California Consumer Privacy Act (CCPA/CPRA)'; } // Shows the text for translation key "legal.privacy_s8_ccpa_title", or built-in English wording when the translation function is not loaded. ?>
                </h3>
                <div class="alert alert-info" role="alert">
                    <i class="fas fa-info-circle me-2" aria-hidden="true"></i>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s8_ccpa_note'); } else { echo 'If you are a California resident, you have the following rights under the CCPA, as amended by the CPRA:'; } ?>
                </div>
                <ul>
                    <li>
                        <strong><?php if (function_exists('__')) { echo __('legal.privacy_s8_ccpa_know'); } else { echo 'Right to Know'; } ?></strong> &mdash;
                        <?php if (function_exists('__')) { echo __('legal.privacy_s8_ccpa_know_desc'); } else { echo 'You have the right to know what personal information we collect, use, disclose, and sell (if applicable) about you.'; } ?>
                    </li>
                    <li>
                        <strong><?php if (function_exists('__')) { echo __('legal.privacy_s8_ccpa_delete'); } else { echo 'Right to Delete'; } ?></strong> &mdash;
                        <?php if (function_exists('__')) { echo __('legal.privacy_s8_ccpa_delete_desc'); } else { echo 'You have the right to request deletion of your personal information, subject to certain exceptions.'; } ?>
                    </li>
                    <li>
                        <strong><?php if (function_exists('__')) { echo __('legal.privacy_s8_ccpa_optout'); } else { echo 'Right to Opt-Out of Sale'; } ?></strong> &mdash;
                        <?php if (function_exists('__')) { echo __('legal.privacy_s8_ccpa_optout_desc'); } else { echo 'We do not sell personal information. If this changes, you will have the right to opt-out of any such sale.'; } ?>
                    </li>
                    <li>
                        <strong><?php if (function_exists('__')) { echo __('legal.privacy_s8_ccpa_nondiscrim'); } else { echo 'Right to Non-Discrimination'; } ?></strong> &mdash;
                        <?php if (function_exists('__')) { echo __('legal.privacy_s8_ccpa_nondiscrim_desc'); } else { echo 'We will not discriminate against you for exercising any of your CCPA rights. You will not receive different pricing or quality of service for making a rights request.'; } ?>
                    </li>
                </ul>

                <!-- 8.3 LGPD Rights -->
                <h3 class="h5 mt-4 mb-2">
                    8.3 <?php if (function_exists('__')) { echo __('legal.privacy_s8_lgpd_title'); } else { echo 'Rights Under Brazil\'s LGPD'; } // Shows the text for translation key "legal.privacy_s8_lgpd_title", or built-in English wording when the translation function is not loaded. ?>
                </h3>
                <div class="alert alert-info" role="alert">
                    <i class="fas fa-info-circle me-2" aria-hidden="true"></i>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s8_lgpd_note'); } else { echo 'If you are located in Brazil, you have rights under the Lei Geral de Prote&ccedil;&atilde;o de Dados (LGPD), including:'; } ?>
                </div>
                <ul>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s8_lgpd_confirm'); } else { echo 'Confirmation of the existence of data processing'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s8_lgpd_access'); } else { echo 'Access to your personal data'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s8_lgpd_correct'); } else { echo 'Correction of incomplete, inaccurate, or outdated data'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s8_lgpd_anon'); } else { echo 'Anonymisation, blocking, or deletion of unnecessary or excessive data'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s8_lgpd_port'); } else { echo 'Data portability to another service or product provider'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s8_lgpd_delete'); } else { echo 'Deletion of personal data processed with your consent'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s8_lgpd_info'); } else { echo 'Information about public and private entities with which we have shared your data'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s8_lgpd_withdraw'); } else { echo 'Revocation of consent'; } ?></li>
                </ul>

                <!-- 8.4 How to Exercise Your Rights -->
                <h3 class="h5 mt-4 mb-2">
                    8.4 <?php if (function_exists('__')) { echo __('legal.privacy_s8_exercise_title'); } else { echo 'How to Exercise Your Rights'; } // Shows the text for translation key "legal.privacy_s8_exercise_title", or built-in English wording when the translation function is not loaded. ?>
                </h3>
                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s8_exercise_desc'); } else { echo 'You can exercise your data rights in any of the following ways:'; } ?>
                </p>
                <ul>
                    <li>
                        <strong><?php if (function_exists('__')) { echo __('legal.privacy_s8_exercise_dashboard'); } else { echo 'Privacy Dashboard'; } ?></strong> &mdash;
                        <?php if (function_exists('__')) { echo __('legal.privacy_s8_exercise_dashboard_desc'); } else { echo 'Log in to your account and visit your privacy settings to download, modify, or delete your data.'; } ?>
                    </li>
                    <li>
                        <strong><?php if (function_exists('__')) { echo __('legal.privacy_s8_exercise_email'); } else { echo 'Email'; } ?></strong> &mdash;
                        <?php if (function_exists('__')) { echo __('legal.privacy_s8_exercise_email_desc'); } else { echo 'Send a request to'; } ?>
                        <a href="mailto:<?php echo htmlspecialchars($contactEmail, ENT_QUOTES, 'UTF-8'); ?>">
                            <?php echo htmlspecialchars($contactEmail, ENT_QUOTES, 'UTF-8'); ?>
                        </a>
                        <?php if (function_exists('__')) { echo __('legal.privacy_s8_exercise_email_detail'); } else { echo 'with the subject line "Data Rights Request". Please include sufficient information for us to verify your identity.'; } ?>
                    </li>
                </ul>
                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s8_exercise_timeframe'); } else { echo 'We will respond to all verified rights requests within 30 days. If the request is complex or we receive a large number of requests, we may extend this period by an additional 60 days, and we will inform you of the extension.'; } ?>
                </p>
            </div>
        </div>
    </div>
</section>

<!-- ====================================================================== -->
<!-- Section 9: Children's Privacy                                           -->
<!-- ====================================================================== -->
<section class="py-4" aria-labelledby="privacy-s9">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-lg-8">
                <h2 id="privacy-s9" class="h4 fw-bold mb-3">
                    9. <?php if (function_exists('__')) { echo __('legal.privacy_s9_title'); } else { echo 'Children\'s Privacy'; } // Shows the text for translation key "legal.privacy_s9_title", or built-in English wording when the translation function is not loaded. ?>
                </h2>

                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s9_intro'); } else { echo 'The Service is not directed at children. We take the protection of children\'s privacy seriously and comply with applicable child protection laws.'; } // Shows the text for translation key "legal.privacy_s9_intro", or built-in English wording when the translation function is not loaded. ?>
                </p>

                <ul>
                    <li>
                        <strong><?php if (function_exists('__')) { echo __('legal.privacy_s9_coppa'); } else { echo 'COPPA (United States)'; } // Shows the text for translation key "legal.privacy_s9_coppa", or built-in English wording when the translation function is not loaded. ?></strong> &mdash;
                        <?php if (function_exists('__')) { echo __('legal.privacy_s9_coppa_desc'); } else { echo 'We do not knowingly collect personal information from children under the age of 13. If you are under 13, please do not use the Service or provide any personal information.'; } ?>
                    </li>
                    <li>
                        <strong><?php if (function_exists('__')) { echo __('legal.privacy_s9_gdpr_age'); } else { echo 'GDPR (UK/EU)'; } ?></strong> &mdash;
                        <?php if (function_exists('__')) { echo __('legal.privacy_s9_gdpr_age_desc'); } else { echo 'We do not knowingly process personal data of individuals under the age of 16 without parental consent. In jurisdictions where the age of digital consent is lower (but not below 13), we comply with the local threshold.'; } ?>
                    </li>
                </ul>

                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s9_discovery'); } else { echo 'If we discover that we have inadvertently collected personal data from a child below the applicable age threshold, we will take immediate steps to delete such data. If you believe that a child has provided us with personal data, please contact us at'; } // Shows the text for translation key "legal.privacy_s9_discovery", or built-in English wording when the translation function is not loaded. ?>
                    <a href="mailto:<?php echo htmlspecialchars($contactEmail, ENT_QUOTES, 'UTF-8'); ?>">
                        <?php echo htmlspecialchars($contactEmail, ENT_QUOTES, 'UTF-8'); ?>
                    </a>.
                </p>
            </div>
        </div>
    </div>
</section>

<!-- ====================================================================== -->
<!-- Section 10: Security                                                    -->
<!-- ====================================================================== -->
<section class="py-4" aria-labelledby="privacy-s10">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-lg-8">
                <h2 id="privacy-s10" class="h4 fw-bold mb-3">
                    10. <?php if (function_exists('__')) { echo __('legal.privacy_s10_title'); } else { echo 'Security'; } // Shows the text for translation key "legal.privacy_s10_title", or built-in English wording when the translation function is not loaded. ?>
                </h2>

                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s10_intro'); } else { echo 'We take the security of your personal data seriously and implement appropriate technical and organisational measures to protect it against unauthorised access, alteration, disclosure, or destruction.'; } // Shows the text for translation key "legal.privacy_s10_intro", or built-in English wording when the translation function is not loaded. ?>
                </p>

                <h3 class="h5 mt-4 mb-2">
                    10.1 <?php if (function_exists('__')) { echo __('legal.privacy_s10_technical_title'); } else { echo 'Technical Measures'; } // Shows the text for translation key "legal.privacy_s10_technical_title", or built-in English wording when the translation function is not loaded. ?>
                </h3>
                <ul>
                    <li>
                        <strong><?php if (function_exists('__')) { echo __('legal.privacy_s10_https'); } else { echo 'HTTPS Encryption'; } ?></strong> &mdash;
                        <?php if (function_exists('__')) { echo __('legal.privacy_s10_https_desc'); } else { echo 'All communication between your browser and our servers is encrypted using TLS/SSL. All three domains (go2my.link, g2my.link, lnks.page) enforce HTTPS.'; } ?>
                    </li>
                    <li>
                        <strong><?php if (function_exists('__')) { echo __('legal.privacy_s10_passwords'); } else { echo 'Password Hashing'; } ?></strong> &mdash;
                        <?php echo g2ml_sanitiseOutput(g2ml_words('legal.privacy_s10_passwords_desc_v2', 'Passwords are stored only as a one-way hash (Argon2id, or bcrypt on a server where Argon2id is not available). We never store your plaintext password.')); ?>
                    </li>
                    <li>
                        <strong><?php if (function_exists('__')) { echo __('legal.privacy_s10_sessions'); } else { echo 'Secure Sessions'; } ?></strong> &mdash;
                        <?php if (function_exists('__')) { echo __('legal.privacy_s10_sessions_desc'); } else { echo 'Session tokens are generated using cryptographically secure random number generators. Session cookies are marked as Secure, HttpOnly, and SameSite.'; } ?>
                    </li>
                    <li>
                        <strong><?php if (function_exists('__')) { echo __('legal.privacy_s10_csrf'); } else { echo 'CSRF Protection'; } ?></strong> &mdash;
                        <?php echo g2ml_sanitiseOutput(g2ml_words('legal.privacy_s10_csrf_desc_v2', 'Forms on our websites that change something are protected with Cross-Site Request Forgery (CSRF) tokens. The public API is protected by API keys instead, and the address that starts automated maintenance by a secret token.')); ?>
                    </li>
                    <li>
                        <strong><?php if (function_exists('__')) { echo __('legal.privacy_s10_input'); } else { echo 'Input Validation'; } ?></strong> &mdash;
                        <?php if (function_exists('__')) { echo __('legal.privacy_s10_input_desc'); } else { echo 'All user input is validated and sanitised to prevent injection attacks (SQL injection, XSS, etc.).'; } ?>
                    </li>
                </ul>

                <h3 class="h5 mt-4 mb-2">
                    10.2 <?php if (function_exists('__')) { echo __('legal.privacy_s10_org_title'); } else { echo 'Organisational Measures'; } // Shows the text for translation key "legal.privacy_s10_org_title", or built-in English wording when the translation function is not loaded. ?>
                </h3>
                <ul>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s10_org_access'); } else { echo 'Access to personal data is restricted to authorised personnel on a need-to-know basis'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s10_org_review'); } else { echo 'Regular review of security practices and access controls'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s10_org_incident'); } else { echo 'Incident response procedures for detecting and responding to data breaches'; } ?></li>
                </ul>

                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s10_disclaimer'); } else { echo 'While we strive to protect your personal data, no method of transmission over the Internet or method of electronic storage is 100% secure. We cannot guarantee absolute security, but we are committed to maintaining a high standard of protection.'; } // Shows the text for translation key "legal.privacy_s10_disclaimer", or built-in English wording when the translation function is not loaded. ?>
                </p>

                <?php if (!$hideReviewPlaceholders) { // Show the legal-review notice unless the settings ask to hide it. ?>
                <div class="alert alert-warning" role="alert">
                    <i class="fas fa-exclamation-triangle me-2" aria-hidden="true"></i>
                    <strong>{{LEGAL_REVIEW_NEEDED}}</strong>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s10_review'); } else { echo 'A security professional and legal counsel should review this section to ensure all technical and organisational measures are accurately described, and that the disclaimer language is appropriate for the jurisdictions in which the Service operates.'; } ?>
                </div>
                <?php } ?>
            </div>
        </div>
    </div>
</section>

<!-- ====================================================================== -->
<!-- Section 11: Cookie Policy                                               -->
<!-- ====================================================================== -->
<section class="py-4" aria-labelledby="privacy-s11">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-lg-8">
                <h2 id="privacy-s11" class="h4 fw-bold mb-3">
                    11. <?php if (function_exists('__')) { echo __('legal.privacy_s11_title'); } else { echo 'Cookie Policy'; } // Shows the text for translation key "legal.privacy_s11_title", or built-in English wording when the translation function is not loaded. ?>
                </h2>

                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s11_intro'); } else { echo 'We use cookies and similar technologies to provide essential functionality and improve your experience. Here is a brief summary:'; } // Shows the text for translation key "legal.privacy_s11_intro", or built-in English wording when the translation function is not loaded. ?>
                </p>

                <?php g2ml_browserStorageTable(['essential', 'functional', 'offline']); // From the shared list (#349). ?>

                <?php if (!$hideReviewPlaceholders) { // Flagged until a lawyer has reviewed it (#349). ?>
                <div class="alert alert-warning" role="alert">
                    <strong>{{LEGAL_REVIEW_NEEDED}}</strong>
                    <?php echo g2ml_sanitiseOutput(g2ml_words('legal.storage_review', 'The list of cookies and stored files, and the wording that goes with it, needs legal review, including which of them need consent.')); // What needs reviewing. ?>
                </div>
                <?php } // End of the review flag. ?>

                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s11_full_policy'); } else { echo 'For a comprehensive list of all cookies, their lifetimes, and your options for managing them, please see our full'; } // Shows the text for translation key "legal.privacy_s11_full_policy", or built-in English wording when the translation function is not loaded. ?>
                    <a href="/legal/cookies">
                        <?php if (function_exists('__')) { echo __('legal.cookie_policy_link'); } else { echo 'Cookie Policy'; } ?>
                    </a>.
                </p>

                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s11_preferences'); } else { echo 'You can manage your cookie preferences at any time through your browser settings or by visiting our'; } // Shows the text for translation key "legal.privacy_s11_preferences", or built-in English wording when the translation function is not loaded. ?>
                    <a href="/legal/cookies#cookies-s4">
                        <?php if (function_exists('__')) { echo __('legal.privacy_s11_preferences_link'); } else { echo 'cookie preferences centre'; } ?>
                    </a>.
                </p>
            </div>
        </div>
    </div>
</section>

<!-- ====================================================================== -->
<!-- Section 12: Do Not Track                                                -->
<!-- ====================================================================== -->
<section class="py-4" aria-labelledby="privacy-s12">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-lg-8">
                <h2 id="privacy-s12" class="h4 fw-bold mb-3">
                    12. <?php if (function_exists('__')) { echo __('legal.privacy_s12_title'); } else { echo 'Do Not Track'; } // Shows the text for translation key "legal.privacy_s12_title", or built-in English wording when the translation function is not loaded. ?>
                </h2>

                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s12_intro'); } else { echo 'We respect your privacy preferences as expressed through browser signals.'; } // Shows the text for translation key "legal.privacy_s12_intro", or built-in English wording when the translation function is not loaded. ?>
                </p>

                <h3 class="h5 mt-4 mb-2">
                    12.1 <?php if (function_exists('__')) { echo __('legal.privacy_s12_dnt_title'); } else { echo 'Do Not Track (DNT)'; } ?>
                </h3>
                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s12_dnt_desc'); } else { echo 'Do Not Track is a browser setting that sends a signal to websites requesting that they do not track your browsing activity. When we detect a DNT signal (the <code>DNT: 1</code> HTTP header), we:'; } ?>
                </p>
                <ul>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s12_dnt_no_analytics'); } else { echo 'Disable non-essential analytics collection'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s12_dnt_no_tracking'); } else { echo 'Do not record detailed click metadata beyond what is necessary for the redirect service'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s12_dnt_essential'); } else { echo 'Continue to use only essential cookies required for the Service to function'; } ?></li>
                    <?php // ⚖️ New for #256 (D-044); the wording needs the owner's legal review. ?>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s12_dnt_daily_total'); } else { echo 'Still count your click on a short link, by adding one to that link\'s total for the day. Nothing else about the visit is stored with it: not your IP address, your location, your browser or device, or the page you came from, and we do not look up where your IP address is'; } ?></li>
                </ul>

                <h3 class="h5 mt-4 mb-2">
                    12.2 <?php if (function_exists('__')) { echo __('legal.privacy_s12_gpc_title'); } else { echo 'Global Privacy Control (GPC)'; } ?>
                </h3>
                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s12_gpc_desc'); } else { echo 'Global Privacy Control is a newer browser signal (the <code>Sec-GPC: 1</code> HTTP header) that communicates your privacy preferences under laws like the CCPA. When we detect a GPC signal, we treat it as:'; } ?>
                </p>
                <ul>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s12_gpc_optout'); } else { echo 'A valid opt-out of the sale or sharing of personal information (CCPA)'; } ?></li>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s12_gpc_object'); } else { echo 'An objection to processing for targeted advertising purposes'; } ?></li>
                    <?php // ⚖️ New for #256 (D-044); the wording needs the owner's legal review. ?>
                    <li><?php if (function_exists('__')) { echo __('legal.privacy_s12_gpc_daily_total'); } else { echo 'A request not to be tracked, handled in the same way as Do Not Track above: a click on a short link is only added to that link\'s total for the day'; } ?></li>
                </ul>

                <h3 class="h5 mt-4 mb-2">
                    12.3 <?php if (function_exists('__')) { echo __('legal.privacy_s12_enable_title'); } else { echo 'How to Enable These Signals'; } ?>
                </h3>
                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s12_enable_desc'); } else { echo 'Most modern browsers support DNT and/or GPC settings:'; } ?>
                </p>
                <ul>
                    <li><strong>DNT</strong> &mdash; <?php if (function_exists('__')) { echo __('legal.privacy_s12_enable_dnt'); } else { echo 'Usually found in your browser\'s privacy or security settings under "Send a Do Not Track request" or similar'; } ?></li>
                    <li><strong>GPC</strong> &mdash; <?php
                        // The sentence holds a link that opens a new tab, so the new-tab words are added to it here.
                        if (function_exists('__')) {
                            $gpcSentence = __('legal.privacy_s12_enable_gpc');
                        } else {
                            $gpcSentence = 'Supported natively in some browsers (e.g., Firefox, Brave) or via browser extensions. Visit <a href="https://globalprivacycontrol.org/" rel="noopener noreferrer" target="_blank">globalprivacycontrol.org</a> for more information';
                        }
                        echo newTabNoticeInLinks($gpcSentence);
                    ?></li>
                </ul>
            </div>
        </div>
    </div>
</section>

<!-- ====================================================================== -->
<!-- Section 13: Changes to This Policy                                      -->
<!-- ====================================================================== -->
<section class="py-4" aria-labelledby="privacy-s13">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-lg-8">
                <h2 id="privacy-s13" class="h4 fw-bold mb-3">
                    13. <?php if (function_exists('__')) { echo __('legal.privacy_s13_title'); } else { echo 'Changes to This Policy'; } // Shows the text for translation key "legal.privacy_s13_title", or built-in English wording when the translation function is not loaded. ?>
                </h2>

                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s13_intro'); } else { echo 'We may update this Privacy Policy from time to time to reflect changes in our practices, technology, legal requirements, or other factors.'; } // Shows the text for translation key "legal.privacy_s13_intro", or built-in English wording when the translation function is not loaded. ?>
                </p>

                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s13_notification'); } else { echo 'When we make changes:'; } // Shows the text for translation key "legal.privacy_s13_notification", or built-in English wording when the translation function is not loaded. ?>
                </p>

                <ul>
                    <li>
                        <strong><?php if (function_exists('__')) { echo __('legal.privacy_s13_minor_title'); } else { echo 'Minor Changes'; } // Shows the text for translation key "legal.privacy_s13_minor_title", or built-in English wording when the translation function is not loaded. ?></strong> &mdash;
                        <?php if (function_exists('__')) { echo __('legal.privacy_s13_minor_desc'); } else { echo 'We will update the "Last Updated" date at the top of this policy and increment the version number.'; } ?>
                    </li>
                    <li>
                        <strong><?php if (function_exists('__')) { echo __('legal.privacy_s13_material_title'); } else { echo 'Material Changes'; } ?></strong> &mdash;
                        <?php if (function_exists('__')) { echo __('legal.privacy_s13_material_desc'); } else { echo 'For significant changes that affect how we collect, use, or share your personal data, we will provide prominent notice through one or more of the following methods: a banner on the Service, an email to registered account holders, or a notification in your account dashboard.'; } ?>
                    </li>
                </ul>

                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s13_continued'); } else { echo 'Your continued use of the Service after the effective date of any updated Privacy Policy constitutes your acceptance of the changes. If you do not agree with the updated policy, you should stop using the Service and may request deletion of your account and personal data.'; } // Shows the text for translation key "legal.privacy_s13_continued", or built-in English wording when the translation function is not loaded. ?>
                </p>

                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s13_archive'); } else { echo 'Previous versions of this Privacy Policy are available upon request by contacting us at'; } // Shows the text for translation key "legal.privacy_s13_archive", or built-in English wording when the translation function is not loaded. ?>
                    <a href="mailto:<?php echo htmlspecialchars($contactEmail, ENT_QUOTES, 'UTF-8'); ?>">
                        <?php echo htmlspecialchars($contactEmail, ENT_QUOTES, 'UTF-8'); ?>
                    </a>.
                </p>
            </div>
        </div>
    </div>
</section>

<!-- ====================================================================== -->
<!-- Section 14: Contact & Data Protection Officer                           -->
<!-- ====================================================================== -->
<section class="py-4 mb-5" aria-labelledby="privacy-s14">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-lg-8">
                <h2 id="privacy-s14" class="h4 fw-bold mb-3">
                    14. <?php if (function_exists('__')) { echo __('legal.privacy_s14_title'); } else { echo 'Contact &amp; Data Protection Officer'; } // Shows the text for translation key "legal.privacy_s14_title", or built-in English wording when the translation function is not loaded. ?>
                </h2>

                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s14_intro'); } else { echo 'If you have questions, concerns, or requests regarding this Privacy Policy or our data practices, you can reach us through the following channels:'; } // Shows the text for translation key "legal.privacy_s14_intro", or built-in English wording when the translation function is not loaded. ?>
                </p>

                <div class="card bg-body-tertiary mb-4">
                    <div class="card-body">
                        <h3 class="h6 fw-bold mb-2">
                            <?php if (function_exists('__')) { echo __('legal.privacy_s14_company_heading'); } else { echo 'Data Controller'; } // Shows the text for translation key "legal.privacy_s14_company_heading", or built-in English wording when the translation function is not loaded. ?>
                        </h3>
                        <p class="mb-1">
                            <strong><?php echo htmlspecialchars($companyName, ENT_QUOTES, 'UTF-8'); ?></strong>
                            (<?php if (function_exists('__')) { echo __('legal.privacy_trading_as'); } else { echo 'Trading as'; } ?> <?php echo htmlspecialchars($companyTrading, ENT_QUOTES, 'UTF-8'); ?>)
                        </p>
                        <p class="mb-1">
                            <i class="fas fa-envelope me-2" aria-hidden="true"></i>
                            <a href="mailto:<?php echo htmlspecialchars($contactEmail, ENT_QUOTES, 'UTF-8'); ?>">
                                <?php echo htmlspecialchars($contactEmail, ENT_QUOTES, 'UTF-8'); ?>
                            </a>
                        </p>
                        <p class="mb-0">
                            <i class="fas fa-globe me-2" aria-hidden="true"></i>
                            <a href="/contact">go2my.link/contact</a>
                        </p>
                    </div>
                </div>

                <h3 class="h5 mt-4 mb-2">
                    14.1 <?php if (function_exists('__')) { echo __('legal.privacy_s14_dpo_title'); } else { echo 'Data Protection Officer'; } // Shows the text for translation key "legal.privacy_s14_dpo_title", or built-in English wording when the translation function is not loaded. ?>
                </h3>
                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s14_dpo_desc'); } else { echo 'For data protection enquiries specifically, including exercising your rights under GDPR, CCPA, or LGPD, please contact our Data Protection Officer:'; } ?>
                </p>
                <p>
                    <i class="fas fa-envelope me-2" aria-hidden="true"></i>
                    <a href="mailto:<?php echo htmlspecialchars($contactEmail, ENT_QUOTES, 'UTF-8'); ?>?subject=Data%20Protection%20Enquiry">
                        <?php echo htmlspecialchars($contactEmail, ENT_QUOTES, 'UTF-8'); ?>
                    </a>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s14_dpo_subject'); } else { echo '(subject line: "Data Protection Enquiry")'; } ?>
                </p>

                <h3 class="h5 mt-4 mb-2">
                    14.2 <?php if (function_exists('__')) { echo __('legal.privacy_s14_complaints_title'); } else { echo 'Complaints'; } // Shows the text for translation key "legal.privacy_s14_complaints_title", or built-in English wording when the translation function is not loaded. ?>
                </h3>
                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s14_complaints_intro'); } else { echo 'If you are not satisfied with our response to your enquiry or believe we are processing your personal data unlawfully, you have the right to lodge a complaint with a supervisory authority.'; } ?>
                </p>

                <div class="card bg-body-tertiary mb-4">
                    <div class="card-body">
                        <h3 class="h6 fw-bold mb-2">
                            <?php if (function_exists('__')) { echo __('legal.privacy_s14_ico_heading'); } else { echo 'UK Information Commissioner\'s Office (ICO)'; } // Shows the text for translation key "legal.privacy_s14_ico_heading", or built-in English wording when the translation function is not loaded. ?>
                        </h3>
                        <p class="mb-1">
                            <i class="fas fa-globe me-2" aria-hidden="true"></i>
                            <a href="https://ico.org.uk/make-a-complaint/" rel="noopener noreferrer" target="_blank">ico.org.uk/make-a-complaint<?php echo newTabNotice(); ?></a>
                        </p>
                        <p class="mb-1">
                            <i class="fas fa-phone me-2" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('legal.privacy_s14_ico_phone'); } else { echo '0303 123 1113'; } ?>
                        </p>
                        <p class="mb-0">
                            <i class="fas fa-envelope me-2" aria-hidden="true"></i>
                            <a href="mailto:icocasework@ico.org.uk">icocasework@ico.org.uk</a>
                        </p>
                    </div>
                </div>

                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s14_complaints_eu'); } else { echo 'If you are located in the EU, you may also contact your local Data Protection Authority. A list of EU DPAs is available at'; } // Shows the text for translation key "legal.privacy_s14_complaints_eu", or built-in English wording when the translation function is not loaded. ?>
                    <a href="https://edpb.europa.eu/about-edpb/about-edpb/members_en" rel="noopener noreferrer" target="_blank">edpb.europa.eu<?php echo newTabNotice(); ?></a>.
                </p>

                <p>
                    <?php if (function_exists('__')) { echo __('legal.privacy_s14_encourage'); } else { echo 'We encourage you to contact us first so we can try to resolve your concern directly.'; } // Shows the text for translation key "legal.privacy_s14_encourage", or built-in English wording when the translation function is not loaded. ?>
                </p>

                <!-- Back to Legal Hub -->
                <hr class="my-4">
                <div class="text-center">
                    <a href="/legal/terms" class="btn btn-outline-secondary me-2">
                        <i class="fas fa-file-contract me-1" aria-hidden="true"></i>
                        <?php if (function_exists('__')) { echo __('legal.terms_link'); } else { echo 'Terms of Use'; } // Shows the text for translation key "legal.terms_link", or built-in English wording when the translation function is not loaded. ?>
                    </a>
                    <a href="/legal/cookies" class="btn btn-outline-secondary me-2">
                        <i class="fas fa-cookie-bite me-1" aria-hidden="true"></i>
                        <?php if (function_exists('__')) { echo __('legal.cookies_link'); } else { echo 'Cookie Policy'; } ?>
                    </a>
                    <a href="/contact" class="btn btn-outline-primary">
                        <i class="fas fa-envelope me-1" aria-hidden="true"></i>
                        <?php if (function_exists('__')) { echo __('legal.contact_cta'); } else { echo 'Contact Us'; } ?>
                    </a>
                </div>
            </div>
        </div>
    </div>
</section>
