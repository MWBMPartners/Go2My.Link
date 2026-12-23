<?php
/**
 * Copyright (c) 2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * ============================================================================
 * Go2My.Link — Accessibility Statement (Component A)
 * ============================================================================
 *
 * Says which accessibility standard the sites aim for, what has and has not
 * been tested, the problems we know about, and how to report one. Required by
 * the project's accessibility standard (.llm-rules/standards/B06, rule 4).
 *
 * Keep it true: change it in the same piece of work that fixes, finds or tests
 * something it describes. The facts behind it are in
 * docs/ACCESSIBILITY_AUDIT_2.2.md. The words are in seed
 * 113_accessibility_statement_translations.sql; the English given here must
 * match those rows.
 *
 * @package    Go2My.Link
 * @subpackage ComponentA
 * @since      #337
 * ============================================================================
 */

$pageTitle = g2ml_words('accessibility.title', 'Accessibility Statement'); // The browser tab and page title.
$pageDesc  = g2ml_words('accessibility.description', 'How accessible Go2My.Link is, what has been tested, the problems we know about and how to report one.'); // The description shared with search engines.
$contactEmail = 'hello@go2my.link'; // Used when the settings cannot be read.

if (function_exists('getSetting')) // The settings are available.
{
    $contactEmail = getSetting('site.contact_email', $contactEmail); // The address the owner set.
}
?>

<section class="page-header text-center" aria-labelledby="accessibility-heading">
    <div class="container">
        <h1 id="accessibility-heading" class="display-4 fw-bold">
            <?php echo g2ml_sanitiseOutput($pageTitle); // The page's name. ?>
        </h1>
        <p class="lead text-body-secondary mb-0">
            <?php echo g2ml_sanitiseOutput(g2ml_words('accessibility.updated', 'Last updated: 30 November 2026')); // The date of the facts below. ?>
        </p>
    </div>
</section>

<section class="py-5">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-lg-8">
                <section class="mb-5" aria-labelledby="a11y-standard">
                    <h2 id="a11y-standard" class="h3 mb-3"><?php echo g2ml_sanitiseOutput(g2ml_words('accessibility.standard_heading', 'The standard we aim for')); // Section heading. ?></h2>
                    <p><?php echo g2ml_sanitiseOutput(g2ml_words('accessibility.standard_p1', 'We aim to meet the Web Content Accessibility Guidelines (WCAG) 2.2 at level AA on go2my.link, its dashboard, g2my.link and lnks.page.')); // A paragraph. ?></p>
                    <p><?php echo g2ml_sanitiseOutput(g2ml_words('accessibility.standard_p2', 'We cannot yet say that the sites meet it. Some problems are still open and several kinds of testing have not been done. Both are listed below.')); // A paragraph. ?></p>
                </section>

                <section class="mb-5" aria-labelledby="a11y-tested">
                    <h2 id="a11y-tested" class="h3 mb-3"><?php echo g2ml_sanitiseOutput(g2ml_words('accessibility.tested_heading', 'What has been tested')); // Section heading. ?></h2>
                    <p><?php echo g2ml_sanitiseOutput(g2ml_words('accessibility.tested_p1', 'On 30 November 2026 a copy of the sites with made-up information was checked in one browser, Microsoft Edge, without a visible window. The checks were scripts we wrote ourselves and a reading of the code. They measured things such as text contrast, the size of buttons and links, the names read out for controls, and where the keyboard focus goes, on many pages but not on every page or in every state.')); // A paragraph. ?></p>
                </section>

                <section class="mb-5" aria-labelledby="a11y-untested">
                    <h2 id="a11y-untested" class="h3 mb-3"><?php echo g2ml_sanitiseOutput(g2ml_words('accessibility.untested_heading', 'What has not been tested')); // Section heading. ?></h2>
                    <ul>
                        <li><?php echo g2ml_sanitiseOutput(g2ml_words('accessibility.untested_screen_readers', 'Screen readers such as VoiceOver, NVDA and TalkBack: not tested.')); // One point. ?></li>
                        <li><?php echo g2ml_sanitiseOutput(g2ml_words('accessibility.untested_keyboard', 'A full check by a person using only a keyboard: not done.')); // One point. ?></li>
                        <li><?php echo g2ml_sanitiseOutput(g2ml_words('accessibility.untested_tools', 'Automated accessibility tools such as axe, WAVE and Lighthouse: not run.')); // One point. ?></li>
                        <li><?php echo g2ml_sanitiseOutput(g2ml_words('accessibility.untested_browsers', 'Safari, Firefox, real phones and tablets, touch, and Windows high-contrast themes: not tested.')); // One point. ?></li>
                        <li><?php echo g2ml_sanitiseOutput(g2ml_words('accessibility.untested_other', 'E-mails we send, the "are you a person" check, the automatic translation tool and other languages: not tested.')); // One point. ?></li>
                    </ul>
                </section>

                <section class="mb-5" aria-labelledby="a11y-known">
                    <h2 id="a11y-known" class="h3 mb-3"><?php echo g2ml_sanitiseOutput(g2ml_words('accessibility.known_heading', 'Problems we know about')); // Section heading. ?></h2>
                    <ul>
                        <li><?php echo g2ml_sanitiseOutput(g2ml_words('accessibility.known_form_time', 'A form stays usable for 24 hours. One left open longer, or sent after you were signed out, is refused. On most forms we then put back what you typed, apart from passwords, for you to check and send again. On a few we do not: the name of a new API key, a file chosen for upload, and a form sent from a browser too old to say which site it came from.')); // One point. ?></li>
                        <li><?php echo g2ml_sanitiseOutput(g2ml_words('accessibility.known_idle', 'Unless you tick "Keep me signed in", you are signed out 24 hours after you sign in, even while you are using the dashboard, and when you close your browser. If you tick it, you stay signed in on that browser until you sign out or have not used the site for 30 days; global administrators are signed out after 24 hours. There is no warning. If it happens while you are filling in a dashboard form, sign in again within an hour and that form is filled in again for you. We have not yet checked these times on the live server.')); // One point. ?></li>
                        <li><?php echo g2ml_sanitiseOutput(g2ml_words('accessibility.known_api', 'The two pages that describe our API for programmers are built with tools made by others. We have corrected the problems we found, but not every part of those pages has been checked. They are in English only, and the reference manual always uses light colours.')); // One point. ?></li>
                        <li><?php echo g2ml_sanitiseOutput(g2ml_words('accessibility.known_linkspage', 'People who make a link page on lnks.page choose its colours and may write their own content. We cannot promise that those pages are accessible.')); // One point. ?></li>
                    </ul>
                </section>

                <section class="mb-5" aria-labelledby="a11y-display">
                    <h2 id="a11y-display" class="h3 mb-3"><?php echo g2ml_sanitiseOutput(g2ml_words('accessibility.display_heading', 'Changing how the sites look')); // Section heading. ?></h2>
                    <p><?php echo g2ml_sanitiseOutput(g2ml_words('accessibility.display_p1', 'On go2my.link and its dashboard you can choose light or dark colours, high contrast, colour-blind friendly colours and less movement. g2my.link and lnks.page follow your device\'s light or dark setting.')); // A paragraph. ?></p>
                    <p><a href="/display"><?php echo g2ml_sanitiseOutput(g2ml_words('accessibility.display_link', 'Open the display settings')); // The link to the settings. ?></a></p>
                </section>

                <section class="mb-5" aria-labelledby="a11y-report">
                    <h2 id="a11y-report" class="h3 mb-3"><?php echo g2ml_sanitiseOutput(g2ml_words('accessibility.report_heading', 'Tell us about a problem')); // Section heading. ?></h2>
                    <p><?php echo g2ml_sanitiseOutput(g2ml_words('accessibility.report_p1', 'If something is hard or impossible to use, or you need information in another form, please tell us. Say which page it was, what you were trying to do, and what browser, device and assistive tool you use, if you are happy to.')); // A paragraph. ?></p>
                    <ul>
                        <li><a href="/contact"><?php echo g2ml_sanitiseOutput(g2ml_words('accessibility.report_contact', 'Use the contact form')); // The link to the form. ?></a></li>
                        <li><a href="mailto:<?php echo g2ml_sanitiseOutput($contactEmail); // The address in the link. ?>"><?php echo g2ml_sanitiseOutput($contactEmail); // The address shown. ?></a></li>
                    </ul>
                </section>
            </div>
        </div>
    </div>
</section>
