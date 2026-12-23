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
 * Go2My.Link — About Page (Component A)
 * ============================================================================
 *
 * Public about page for go2my.link. Describes the service, mission,
 * and the team behind Go2My.Link.
 *
 * @package    Go2My.Link
 * @subpackage ComponentA
 * @version    0.4.0
 * @since      Phase 3
 * ============================================================================
 */

// The page title and description for the browser: the translated words, or built-in English when the translation function is not loaded.
if (function_exists('__')) {
    $pageTitle = __('about.title');
} else {
    $pageTitle = 'About';
}
if (function_exists('__')) {
    $pageDesc = __('about.description');
} else {
    $pageDesc = 'Learn about Go2My.Link — the smart URL shortening platform.';
}
?>

<!-- ====================================================================== -->
<!-- Page Header                                                             -->
<!-- ====================================================================== -->
<section class="page-header text-center" aria-labelledby="about-heading">
    <div class="container">
        <h1 id="about-heading" class="display-4 fw-bold">
            <?php if (function_exists('__')) { echo __('about.heading'); } else { echo 'About Go2My.Link'; } // The page heading: translated, or built-in English when translation is not loaded. ?>
        </h1>
        <p class="lead text-body-secondary">
            <?php if (function_exists('__')) { echo __('about.subtitle'); } else { echo 'Smarter links for a connected world.'; } ?>
        </p>
    </div>
</section>

<!-- ====================================================================== -->
<!-- Mission Section                                                         -->
<!-- ====================================================================== -->
<section class="py-5" aria-labelledby="mission-heading">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-lg-8">
                <h2 id="mission-heading" class="h3 mb-3">
                    <?php if (function_exists('__')) { echo __('about.mission_heading'); } else { echo 'Our Mission'; } // The mission heading: translated, or built-in English when translation is not loaded. ?>
                </h2>
                <p class="text-body-secondary">
                    <?php if (function_exists('__')) { echo __('about.mission_text_v2'); } else { echo 'Go2My.Link was built to make link management simple, secure, and powerful. Whether you\'re sharing a single web address or looking after links with your organisation, we provide tools to shorten, track, and manage your links with confidence.'; } ?>
                </p>
            </div>
        </div>
    </div>
</section>

<!-- ====================================================================== -->
<!-- What We Offer                                                           -->
<!-- ====================================================================== -->
<section class="py-5 bg-body-tertiary" aria-labelledby="offer-heading">
    <div class="container">
        <h2 id="offer-heading" class="h3 text-center mb-4">
            <?php if (function_exists('__')) { echo __('about.offer_heading'); } else { echo 'What We Offer'; } ?>
        </h2>
        <div class="row g-4">
            <div class="col-md-6">
                <div class="card h-100 border-0 shadow-sm">
                    <div class="card-body">
                        <h3 class="h5">
                            <i class="fas fa-link text-primary" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('about.offer_shorten'); } else { echo 'URL Shortening'; } ?>
                        </h3>
                        <p class="text-body-secondary mb-0">
                            <?php if (function_exists('__')) { echo __('about.offer_shorten_desc_v2'); } else { echo 'Create clean, memorable short links from long web addresses on our g2my.link domain. Using your own domain is not part of the Free plan.'; } ?>
                        </p>
                    </div>
                </div>
            </div>
            <div class="col-md-6">
                <div class="card h-100 border-0 shadow-sm">
                    <div class="card-body">
                        <h3 class="h5">
                            <i class="fas fa-chart-bar text-success" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('about.offer_analytics'); } else { echo 'Detailed Analytics'; } ?>
                        </h3>
                        <?php
                        // #210: "geographic data" is only true when an administrator
                        // switches on IP geolocation, which is off by default — this key
                        // says "where enabled" instead. New key, old row left as-is (seed
                        // 058_truthful_marketing_translations.sql).
                        ?>
                        <p class="text-body-secondary mb-0">
                            <?php if (function_exists('__')) { echo __('about.offer_analytics_desc_v3'); } else { echo 'Understand your audience with click tracking, device breakdowns and referrer insights.'; } ?>
                        </p>
                    </div>
                </div>
            </div>
            <div class="col-md-6">
                <div class="card h-100 border-0 shadow-sm">
                    <div class="card-body">
                        <h3 class="h5">
                            <i class="fas fa-building text-info" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('about.offer_orgs'); } else { echo 'Organisation Management'; } ?>
                        </h3>
                        <p class="text-body-secondary mb-0">
                            <?php if (function_exists('__')) { echo __('about.offer_orgs_desc_v2'); } else { echo 'Work as a team with two roles, admin and user. Members can see click statistics for the whole organisation.'; } ?>
                        </p>
                    </div>
                </div>
            </div>
            <div class="col-md-6">
                <div class="card h-100 border-0 shadow-sm">
                    <div class="card-body">
                        <h3 class="h5">
                            <i class="fas fa-shield-alt text-danger" aria-hidden="true"></i>
                            <?php if (function_exists('__')) { echo __('about.offer_security'); } else { echo 'Enterprise Security'; } ?>
                        </h3>
                        <?php
                        // #210: two-factor authentication and SSO are not built (#34, #36).
                        // This new key claims only what exists — encryption at rest,
                        // role-based access, an activity log. New key, old row left as-is
                        // (seed 058_truthful_marketing_translations.sql).
                        ?>
                        <p class="text-body-secondary mb-0">
                            <?php if (function_exists('__')) { echo __('about.offer_security_desc_v2'); } else { echo 'Sensitive data encrypted at rest with AES-256, role-based access, and an activity log of important actions.'; } ?>
                        </p>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- ====================================================================== -->
<!-- Team Section                                                            -->
<!-- ====================================================================== -->
<section class="py-5" aria-labelledby="team-heading">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-lg-8 text-center">
                <h2 id="team-heading" class="h3 mb-3">
                    <?php if (function_exists('__')) { echo __('about.team_heading'); } else { echo 'Built by MWBM Partners'; } // The team heading: translated, or built-in English when translation is not loaded. ?>
                </h2>
                <p class="text-body-secondary">
                    <?php if (function_exists('__')) { echo __('about.team_text'); } else { echo 'Go2My.Link is developed and maintained by MWBM Partners Ltd (t/a MWservices), a technology company focused on building practical, reliable web tools. We believe in clean architecture, strong security, and accessible design.'; } ?>
                </p>
                <a href="/contact" class="btn btn-primary mt-3">
                    <i class="fas fa-envelope" aria-hidden="true"></i>
                    <?php if (function_exists('__')) { echo __('about.contact_cta'); } else { echo 'Get in Touch'; } ?>
                </a>
            </div>
        </div>
    </div>
</section>
