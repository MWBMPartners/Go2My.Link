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
 * Go2My.Link — Features Page (Component A)
 * ============================================================================
 *
 * Public features page for go2my.link. Displays the platform's capabilities
 * with icons and descriptions.
 *
 * @package    Go2My.Link
 * @subpackage ComponentA
 * @version    0.4.0
 * @since      Phase 3
 * ============================================================================
 */

// The page title and description for the browser: the translated words, or built-in English when the translation function is not loaded.
if (function_exists('__')) {
    $pageTitle = __('features.title');
} else {
    $pageTitle = 'Features';
}
if (function_exists('__')) {
    $pageDesc = __('features.description');
} else {
    $pageDesc = 'Discover the powerful features of Go2My.Link.';
}
?>

<!-- ====================================================================== -->
<!-- Page Header                                                             -->
<!-- ====================================================================== -->
<section class="page-header text-center" aria-labelledby="features-heading">
    <div class="container">
        <h1 id="features-heading" class="display-4 fw-bold">
            <?php if (function_exists('__')) { echo __('features.heading'); } else { echo 'Features'; } // The page heading: translated, or built-in English when translation is not loaded. ?>
        </h1>
        <p class="lead text-body-secondary">
            <?php if (function_exists('__')) { echo __('features.subtitle'); } else { echo 'Everything you need to shorten, track, and manage your links.'; } ?>
        </p>
    </div>
</section>

<!-- ====================================================================== -->
<!-- Feature Grid                                                            -->
<!-- ====================================================================== -->
<section class="py-5" aria-labelledby="feature-grid-heading">
    <div class="container">
        <h2 id="feature-grid-heading" class="visually-hidden">
            <?php if (function_exists('__')) { echo __('features.grid_heading'); } else { echo 'Feature List'; } // The feature list heading: translated, or built-in English when translation is not loaded. ?>
        </h2>
        <div class="row g-4">

            <!-- URL Shortening -->
            <div class="col-md-6 col-lg-4">
                <div class="card h-100 border-0 shadow-sm">
                    <div class="card-body text-center p-4">
                        <div class="feature-icon bg-primary bg-opacity-10 text-primary mx-auto mb-3">
                            <i class="fas fa-link" aria-hidden="true"></i>
                        </div>
                        <h3 class="h5"><?php if (function_exists('__')) { echo __('features.shorten_title'); } else { echo 'URL Shortening'; } // The first feature's title: translated, or built-in English when translation is not loaded. ?></h3>
                        <p class="text-body-secondary mb-0">
                            <?php if (function_exists('__')) { echo __('features.shorten_desc'); } else { echo 'Create short, memorable links from any URL. Supports custom short codes for registered users.'; } ?>
                        </p>
                    </div>
                </div>
            </div>

            <!-- Analytics -->
            <div class="col-md-6 col-lg-4">
                <div class="card h-100 border-0 shadow-sm">
                    <div class="card-body text-center p-4">
                        <div class="feature-icon bg-success bg-opacity-10 text-success mx-auto mb-3">
                            <i class="fas fa-chart-bar" aria-hidden="true"></i>
                        </div>
                        <h3 class="h5"><?php if (function_exists('__')) { echo __('features.analytics_title'); } else { echo 'Detailed Analytics'; } ?></h3>
                        <?php
                        // #210: "geographic data" is only true when an administrator
                        // switches on IP geolocation, which is off by default — this key
                        // says "where enabled" instead. New key, old row left as-is (seed
                        // 058_truthful_marketing_translations.sql).
                        ?>
                        <p class="text-body-secondary mb-0">
                            <?php if (function_exists('__')) { echo __('features.analytics_desc_v3'); } else { echo 'Track clicks, device types, referrers and more on a clear dashboard.'; } ?>
                        </p>
                    </div>
                </div>
            </div>

            <!-- Custom Domains -->
            <div class="col-md-6 col-lg-4">
                <div class="card h-100 border-0 shadow-sm">
                    <div class="card-body text-center p-4">
                        <div class="feature-icon bg-info bg-opacity-10 text-info mx-auto mb-3">
                            <i class="fas fa-globe" aria-hidden="true"></i>
                        </div>
                        <h3 class="h5"><?php if (function_exists('__')) { echo __('features.domains_title'); } else { echo 'Custom Domains'; } // The custom domains feature's title: translated, or built-in English when translation is not loaded. ?></h3>
                        <p class="text-body-secondary mb-0">
                            <?php if (function_exists('__')) { echo __('features.domains_desc_v2'); } else { echo 'Organisations can use their own short domain instead of g2my.link. This is not part of the Free plan. Paid plans are coming and cannot be bought yet.'; } ?>
                        </p>
                    </div>
                </div>
            </div>

            <!-- Team Management -->
            <div class="col-md-6 col-lg-4">
                <div class="card h-100 border-0 shadow-sm">
                    <div class="card-body text-center p-4">
                        <div class="feature-icon bg-warning bg-opacity-10 text-warning mx-auto mb-3">
                            <i class="fas fa-users" aria-hidden="true"></i>
                        </div>
                        <h3 class="h5"><?php if (function_exists('__')) { echo __('features.teams_title'); } else { echo 'Team Management'; } // The team management feature's title: translated, or built-in English when translation is not loaded. ?></h3>
                        <p class="text-body-secondary mb-0">
                            <?php if (function_exists('__')) { echo __('features.teams_desc_v2'); } else { echo 'Invite people to your organisation by email. Each one is an admin or a user. Admins manage members, organisation settings and API keys. Users create and manage their own links.'; } ?>
                        </p>
                    </div>
                </div>
            </div>

            <!-- API Access -->
            <div class="col-md-6 col-lg-4">
                <div class="card h-100 border-0 shadow-sm">
                    <div class="card-body text-center p-4">
                        <div class="feature-icon bg-secondary bg-opacity-10 text-secondary mx-auto mb-3">
                            <i class="fas fa-code" aria-hidden="true"></i>
                        </div>
                        <h3 class="h5"><?php if (function_exists('__')) { echo __('features.api_title'); } else { echo 'REST API'; } // The API feature's title: translated, or built-in English when translation is not loaded. ?></h3>
                        <p class="text-body-secondary mb-0">
                            <?php if (function_exists('__')) { echo __('features.api_desc'); } else { echo 'Integrate URL shortening into your own applications with our RESTful API. Full documentation included.'; } ?>
                        </p>
                    </div>
                </div>
            </div>

            <!-- Security -->
            <div class="col-md-6 col-lg-4">
                <div class="card h-100 border-0 shadow-sm">
                    <div class="card-body text-center p-4">
                        <div class="feature-icon bg-danger bg-opacity-10 text-danger mx-auto mb-3">
                            <i class="fas fa-shield-alt" aria-hidden="true"></i>
                        </div>
                        <h3 class="h5"><?php if (function_exists('__')) { echo __('features.security_title'); } else { echo 'Enterprise Security'; } ?></h3>
                        <?php
                        // #210: two-factor authentication and SSO are not built (#34, #36).
                        // This new key claims only what exists — encryption, role-based
                        // access, an activity log. New key, old row left as-is (seed
                        // 058_truthful_marketing_translations.sql).
                        ?>
                        <p class="text-body-secondary mb-0">
                            <?php if (function_exists('__')) { echo __('features.security_desc_v2'); } else { echo 'Sensitive data encrypted with AES-256, role-based access for teams, and an activity log of important actions.'; } ?>
                        </p>
                    </div>
                </div>
            </div>

        </div>
    </div>
</section>

<?php
// ============================================================================
// 📋 Lnks.Page link pages (#320, D-012)
// ============================================================================
// Only list what the dashboard and lnks.page really do today.
?>
<section class="pb-5" aria-labelledby="features-linkspage-heading">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-lg-8 text-center">
                <h2 id="features-linkspage-heading" class="h3 mb-3">
                    <?php if (function_exists('__')) { echo __('features.linkspage_title'); } else { echo 'Link pages on Lnks.Page'; } ?>
                </h2>
                <p class="text-body-secondary">
                    <?php if (function_exists('__')) { echo __('features.linkspage_desc'); } else { echo 'Make one page that lists all your links. It is included with a free account, and you manage it from your dashboard.'; } ?>
                </p>
                <ul class="list-unstyled text-start d-inline-block mb-4">
                    <li class="mb-2"><i class="fas fa-check text-success" aria-hidden="true"></i> <?php if (function_exists('__')) { echo __('features.linkspage_item_address'); } else { echo 'Your own ending for the address, such as lnks.page/yourname, if it is free'; } ?></li>
                    <li class="mb-2"><i class="fas fa-check text-success" aria-hidden="true"></i> <?php if (function_exists('__')) { echo __('features.linkspage_item_links'); } else { echo 'Your short links or any other web address, in the order you choose'; } ?></li>
                    <li class="mb-2"><i class="fas fa-check text-success" aria-hidden="true"></i> <?php if (function_exists('__')) { echo __('features.linkspage_item_designs'); } else { echo 'Five ready-made designs and your choice of font'; } ?></li>
                    <li class="mb-2"><i class="fas fa-check text-success" aria-hidden="true"></i> <?php if (function_exists('__')) { echo __('features.linkspage_item_publish'); } else { echo 'Preview first, then publish or unpublish whenever you like'; } ?></li>
                    <li class="mb-2"><i class="fas fa-check text-success" aria-hidden="true"></i> <?php if (function_exists('__')) { echo __('features.linkspage_item_age_gate'); } else { echo 'An 18-or-older confirmation for pages with links marked as adult content'; } ?></li>
                </ul>
                <div>
                    <a href="<?php echo g2ml_currentSiteURL('linkspage', '/'); ?>" class="btn btn-outline-primary">
                        <i class="fas fa-address-card" aria-hidden="true"></i>
                        <?php if (function_exists('__')) { echo __('features.linkspage_button'); } else { echo 'See what Lnks.Page does'; } ?>
                    </a>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- ====================================================================== -->
<!-- CTA Section                                                             -->
<!-- ====================================================================== -->
<section class="py-5 bg-body-tertiary text-center" aria-labelledby="features-cta-heading">
    <div class="container">
        <h2 id="features-cta-heading" class="h3 mb-3">
            <?php if (function_exists('__')) { echo __('features.cta_heading'); } else { echo 'Ready to get started?'; } // The closing call to action heading: translated, or built-in English when translation is not loaded. ?>
        </h2>
        <p class="text-body-secondary mb-4">
            <?php if (function_exists('__')) { echo __('features.cta_text'); } else { echo 'Start shortening URLs for free — no account required.'; } ?>
        </p>
        <a href="/" class="btn btn-primary btn-lg">
            <i class="fas fa-magic" aria-hidden="true"></i>
            <?php if (function_exists('__')) { echo __('features.cta_button'); } else { echo 'Shorten a URL'; } ?>
        </a>
    </div>
</section>
