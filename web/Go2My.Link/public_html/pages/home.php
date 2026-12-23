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
 * 🏠 Go2My.Link — Homepage (Component A)
 * ============================================================================
 *
 * Public homepage for go2my.link. Features:
 *   - Hero section with site name and tagline
 *   - URL shortening form with AJAX submission (no-JS fallback)
 *   - Conditional bot protection (Turnstile/reCAPTCHA)
 *   - Result display with copy-to-clipboard
 *   - Feature highlights section
 *
 * @package    Go2My.Link
 * @subpackage ComponentA
 * @version    0.4.0
 * @since      Phase 2 (functional form added Phase 3)
 * ============================================================================
 */

// The home page shows its whole title ("Go2My.Link — Shorten. Track.
// Manage.") rather than "Home — Go2My.Link", and a real description (#282).
// The title is built from the site name and tagline settings, like the hero
// and the footer, so it is not translated.
$pageTitleFull = getSetting('site.name', 'Go2My.Link') . ' — ' . getSetting('site.tagline', 'Shorten. Track. Manage.');
if (function_exists('__')) {
    $pageDesc = __('home.meta_description');
} else {
    $pageDesc = 'Shorten long web addresses for free, with no account needed. Sign up free to keep all your links in one place and see how often each one is clicked.';
}

// 🤖 Bot protection box, and the security policy that lets the browser load it
$captchaWidget = ['type' => 'none', 'siteKey' => ''];

// Fetch the bot-protection box details when the helper is loaded.
if (function_exists('g2ml_captchaPrepareWidget'))
{
    $captchaWidget = g2ml_captchaPrepareWidget();
}

// Hand the chosen type and site key to the page below; both site keys hold the same value and only the one for the chosen type is used.
$captchaType      = $captchaWidget['type'];
$turnstileSiteKey = $captchaWidget['siteKey'];
$recaptchaSiteKey = $captchaWidget['siteKey'];

// ♿ No-JS fallback results, handed over by api/create/ as one-time session
// messages. They are never read from the address: a ?error= or ?created=
// value there could be written by anyone, which let a link to our own
// homepage show any text and any link someone chose (#281).
// 🛡️ $createdURL is rendered into an <a href="..."> attribute below, so it
// is still scheme-restricted (http/https only) via g2ml_sanitiseURL().
$createdURL        = '';
$createdURLChecked = g2ml_sanitiseURL(g2ml_flashTake('shorten_created'));
if ($createdURLChecked !== false)
{
    $createdURL = $createdURLChecked;
}
// ℹ️ $errorMsg is rendered as plain text only (never into a URL attribute),
// so g2ml_sanitiseOutput() entity-encoding at the echo site is sufficient.
$errorMsg = g2ml_flashTake('shorten_error');
?>

<!-- ====================================================================== -->
<!-- 🏠 Hero Section                                                        -->
<!-- ====================================================================== -->
<section class="py-5 text-center" aria-labelledby="hero-heading">
    <div class="container">
        <h1 id="hero-heading" class="display-3 fw-bold">
            <?php echo g2ml_sanitiseOutput(getSetting('site.name', 'Go2My.Link')); // The site's name from the settings, made safe for the page, shown as the main heading. ?>
        </h1>
        <p class="lead text-body-secondary mb-4">
            <?php echo g2ml_sanitiseOutput(getSetting('site.tagline', 'Shorten. Track. Manage.')); ?>
        </p>
    </div>
</section>

<!-- ====================================================================== -->
<!-- 🔗 URL Shortening Form                                                 -->
<!-- ====================================================================== -->
<section class="pb-5" aria-labelledby="shorten-heading">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-lg-8">
                <div class="card shadow-sm">
                    <div class="card-body p-4">
                        <h2 id="shorten-heading" class="h5 mb-3">
                            <i class="fas fa-link" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('home.shorten_url'); } else { echo 'Shorten a URL'; } // The form heading: translated, or built-in English when translation is not loaded. ?>
                        </h2>

                        <?php
                        // ♿ No-JS fallback: display server-side results from API redirect
                        if ($createdURL !== '') {
                        ?>
                        <div class="alert alert-success" role="status">
                            <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                                <div>
                                    <strong><?php if (function_exists('__')) { echo __('home.result_success'); } else { echo 'Your short URL is ready!'; } ?></strong>
                                    <div class="mt-1">
                                        <a href="<?php echo g2ml_sanitiseOutput($createdURL); ?>"
                                           target="_blank" rel="noopener noreferrer"
                                           class="fw-bold fs-5">
                                            <?php echo g2ml_sanitiseOutput($createdURL); ?><?php echo newTabNotice(); ?>
                                        </a>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <?php } ?>

                        <?php if ($errorMsg !== '') { // The error handed over from a failed shorten without JavaScript, when there is one. ?>
                        <div class="alert alert-danger" role="alert">
                            <i class="fas fa-exclamation-circle" aria-hidden="true"></i>
                            <?php echo g2ml_sanitiseOutput($errorMsg); ?>
                        </div>
                        <?php } ?>

                        <!-- 📝 URL Shortening Form -->
                        <form action="/api/create/" method="POST"
                              id="shorten-form"
                              data-g2ml-no-busy="true"
                              data-captcha-type="<?php echo g2ml_sanitiseOutput($captchaType); // The form's CAPTCHA kind, made safe for the page, for the page's script to read. ?>">

                            <?php echo g2ml_csrfField('shorten_url'); // The hidden security token that proves the form came from this site. ?>

                            <?php
                                // The URL field's label and help text, then the field itself.
                                if (function_exists('__')) {
                                    $fieldLabel = __('home.url_label');
                                } else {
                                    $fieldLabel = 'Enter your long URL';
                                }
                                if (function_exists('__')) {
                                    $fieldHelpText = __('home.url_help');
                                } else {
                                    $fieldHelpText = 'Paste the URL you want to shorten';
                                }
                            echo formField([
                                'id'           => 'destination-url',
                                'name'         => 'longURL',
                                'label' => $fieldLabel,
                                'type'         => 'url',
                                'placeholder'  => 'https://example.com/my-very-long-url',
                                'required'     => true,
                                'helpText' => $fieldHelpText,
                                'autocomplete' => 'url',
                            ]);
                            ?>

                            <?php if ($captchaType === 'turnstile') { // The CAPTCHA box for the kind in use, Cloudflare Turnstile or Google reCAPTCHA; nothing when there is none. ?>
                            <!-- ☁️ Cloudflare Turnstile Widget -->
                            <div class="cf-turnstile mb-3"
                                 data-sitekey="<?php echo g2ml_sanitiseOutput($turnstileSiteKey); ?>"
                                 data-theme="auto"
                                 data-callback="onCaptchaSuccess"
                                 data-expired-callback="onCaptchaExpired">
                            </div>
                            <?php } elseif ($captchaType === 'recaptcha') { ?>
                            <!-- 🤖 Google reCAPTCHA v2 Widget -->
                            <div class="g-recaptcha mb-3"
                                 data-sitekey="<?php echo g2ml_sanitiseOutput($recaptchaSiteKey); ?>"
                                 data-callback="onCaptchaSuccess"
                                 data-expired-callback="onCaptchaExpired">
                            </div>
                            <?php } ?>

                            <div class="d-grid">
                                <button type="submit" class="btn btn-primary btn-lg"
                                        id="shorten-submit">
                                    <i class="fas fa-magic" aria-hidden="true"></i>
                                    <?php if (function_exists('__')) { echo __('home.shorten_button'); } else { echo 'Shorten URL'; } // The submit button's words: translated, or built-in English. ?>
                                </button>
                            </div>
                        </form>

                        <!-- ✅ AJAX Result Area (hidden until URL created via JS) -->
                        <div id="shorten-result" class="mt-4 d-none"
                             role="region"
                             aria-label="<?php if (function_exists('__')) { echo __('home.result_label'); } else { echo 'Shortened URL result'; } ?>">
                            <div class="alert alert-success" role="status">
                                <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                                    <div>
                                        <strong><?php if (function_exists('__')) { echo __('home.result_success'); } else { echo 'Your short URL is ready!'; } ?></strong>
                                        <div class="mt-1">
                                            <?php // The link text is filled in by app.js, so the new-tab words sit beside it and the link points at them. ?>
                                            <a id="result-url" href="#" target="_blank" rel="noopener noreferrer"
                                               class="fw-bold fs-5" aria-describedby="result-url-newtab"></a><?php echo newTabNotice('result-url-newtab'); ?>
                                        </div>
                                    </div>
                                    <button type="button" class="btn btn-outline-success"
                                            id="copy-url-btn"
                                            aria-label="<?php if (function_exists('__')) { echo __('home.copy_to_clipboard'); } else { echo 'Copy short URL to clipboard'; } ?>"
                                            data-copied-text="<?php if (function_exists('__')) { echo htmlspecialchars(__('common.copied'), ENT_QUOTES, 'UTF-8'); } else { echo 'Copied!'; } ?>">
                                        <i class="fas fa-copy" aria-hidden="true"></i>
                                        <span id="copy-btn-text"><?php if (function_exists('__')) { echo __('home.copy_button'); } else { echo 'Copy'; } ?></span>
                                    </button>
                                </div>
                            </div>
                        </div>

                        <!-- ❌ AJAX Error Area (hidden until error via JS) -->
                        <div id="shorten-error" class="mt-4 d-none" role="alert"></div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- ====================================================================== -->
<!-- 🚀 Feature Highlights                                                  -->
<!-- ====================================================================== -->
<section class="py-5" aria-labelledby="features-heading">
    <div class="container">
        <h2 id="features-heading" class="visually-hidden">
            <?php if (function_exists('__')) { echo __('home.features_heading'); } else { echo 'Features'; } ?>
        </h2>
        <div class="row text-center g-4">
            <div class="col-md-4">
                <div class="p-3">
                    <i class="fas fa-bolt fa-3x text-primary mb-3" aria-hidden="true"></i>
                    <h3 class="h5"><?php if (function_exists('__')) { echo __('home.feature_fast'); } else { echo 'Fast Redirects'; } ?></h3>
                    <p class="text-body-secondary"><?php if (function_exists('__')) { echo __('home.feature_fast_desc'); } else { echo 'Lightning-fast URL resolution with alias chain support.'; } ?></p>
                </div>
            </div>
            <div class="col-md-4">
                <div class="p-3">
                    <i class="fas fa-chart-bar fa-3x text-success mb-3" aria-hidden="true"></i>
                    <h3 class="h5"><?php if (function_exists('__')) { echo __('home.feature_analytics'); } else { echo 'Detailed Analytics'; } ?></h3>
                    <?php
                    // #210: the old key (home.feature_analytics_desc) named "geographic
                    // data" as if every visitor gets it. That data only exists when an
                    // administrator switches on IP geolocation and supplies a GeoIP
                    // database (see the checklist item covering this), which is off by
                    // default, so this new key says "where enabled" instead. Translation
                    // seeds never overwrite an existing row, so the old key's text is left
                    // as-is in the database, unused from here on; the wording moves to a
                    // new key rather than editing that row (seed 058_truthful_marketing_translations.sql).
                    ?>
                    <p class="text-body-secondary"><?php if (function_exists('__')) { echo __('home.feature_analytics_desc_v3'); } else { echo 'Track clicks, devices, referrers and more.'; } ?></p>
                </div>
            </div>
            <div class="col-md-4">
                <div class="p-3">
                    <i class="fas fa-shield-alt fa-3x text-danger mb-3" aria-hidden="true"></i>
                    <h3 class="h5"><?php if (function_exists('__')) { echo __('home.feature_secure'); } else { echo 'Enterprise Security'; } ?></h3>
                    <?php
                    // #210: the old key (home.feature_secure_desc) promised 2FA and SSO,
                    // neither of which is built (#34, #36). This new key claims
                    // only what is actually built today: encryption at rest (g2ml_encrypt,
                    // web/_functions/security.php), role-based access (hasMinimumRole,
                    // web/_functions/auth.php) and the activity log (logActivity,
                    // web/_functions/activity_logger.php). Restore the old wording, or
                    // something like it, once #34 and #36 ship.
                    ?>
                    <p class="text-body-secondary"><?php if (function_exists('__')) { echo __('home.feature_secure_desc_v2'); } else { echo 'Encryption for sensitive data, role-based access and an activity log.'; } ?></p>
                </div>
            </div>
        </div>
    </div>
</section>

<?php
// ============================================================================
// 📋 Lnks.Page announcement (#320, D-012)
// ============================================================================
// Only say what the dashboard and lnks.page really do today.
?>
<section class="py-5 bg-body-tertiary text-center" aria-labelledby="home-linkspage-heading">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-lg-8">
                <h2 id="home-linkspage-heading" class="h3 mb-3">
                    <?php if (function_exists('__')) { echo __('home.linkspage_heading'); } else { echo 'One page for all your links'; } ?>
                </h2>
                <p class="text-body-secondary mb-4">
                    <?php if (function_exists('__')) { echo __('home.linkspage_text'); } else { echo 'With Lnks.Page you can put all your links on one page, pick a ready-made design and share a single address. It is included with a free account.'; } ?>
                </p>
                <a href="<?php echo g2ml_currentSiteURL('linkspage', '/'); ?>" class="btn btn-outline-primary">
                    <i class="fas fa-address-card" aria-hidden="true"></i>
                    <?php if (function_exists('__')) { echo __('home.linkspage_button'); } else { echo 'See what Lnks.Page does'; } ?>
                </a>
            </div>
        </div>
    </div>
</section>

<?php
// ============================================================================
// 📦 Load CAPTCHA JavaScript SDK (conditional)
// ============================================================================
if ($captchaType === 'turnstile') {
?>
<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
<?php } elseif ($captchaType === 'recaptcha') { ?>
<script src="https://www.google.com/recaptcha/api.js" async defer></script>
<?php } ?>
