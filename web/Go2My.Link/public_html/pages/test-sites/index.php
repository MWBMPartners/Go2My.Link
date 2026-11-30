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
 * Go2My.Link — The Other Addresses of This Test Site (#357, D-087)
 * ============================================================================
 *
 * Only on a test copy (alpha, beta, release-candidate), and only for someone
 * the gate has let in (web/_functions/test_gate.php). Each of the copy's
 * addresses has its own sign-in cookie, so this page hands the sign-in over:
 * pressing a button makes a one-time hand-over that works for about a minute,
 * on that one address only, and posts it there. The hand-over is in the body
 * of a form, never in the web address, so it is not written to any log. No
 * password is carried.
 *
 * On the live copy the page does not exist (404).
 *
 * @package    Go2My.Link
 * @subpackage ComponentA
 * @since      #357
 * ============================================================================
 */

$pageRobots = 'noindex, nofollow'; // Never indexed.
$copy       = g2ml_testGateCurrentCopy(); // Which test copy, if any.

// Nothing here on the live copy.
if ($copy === null) // Not a test copy.
{
    http_response_code(404); // Not found.
    $pageTitle = g2ml_testGateText('test_sites.not_here_title', 'Page not found'); // The tab title.
    $pageDesc  = ''; // No description.
    ?>
<section class="py-5" aria-labelledby="test-sites-missing">
    <div class="container">
        <h1 id="test-sites-missing" class="h2"><?php echo g2ml_sanitiseOutput($pageTitle); // The heading. ?></h1>
        <p><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_sites.not_here', 'This page exists only on the test sites.')); // Why. ?></p>
    </div>
</section>
    <?php
    return; // Stop here.
}

header('Cache-Control: no-store, private'); // Never stored.

$pageTitle = g2ml_testGateText('test_sites.title', 'Open the other test addresses'); // The tab title.
$pageDesc  = g2ml_testGateText('test_sites.description', 'Carry your sign-in to the dashboard, short-link and LinksPage addresses of this test site.'); // The page description.

$hosts  = g2ml_testGateCopyHosts($copy); // The copy's addresses.
$places = [ // site => words; the main site is where this page is.
    'admin'      => g2ml_testGateText('test_sites.admin', 'The dashboard'), // alpha.admin.go2my.link and so on.
    'shortlinks' => g2ml_testGateText('test_sites.shortlinks', 'Short links'), // alpha.g2my.link and so on.
    'linkspage'  => g2ml_testGateText('test_sites.linkspage', 'LinksPage'), // alpha.lnks.page and so on.
];

$handOver   = ''; // The hand-over, once made.
$targetHost = ''; // Where it goes.
$formError  = ''; // A message, if any.

if ($_SERVER['REQUEST_METHOD'] === 'POST') // A button was pressed.
{
    $site = g2ml_postedText('site'); // Which address.

    if (!isset($places[$site])) // Not one of them.
    {
        $formError = g2ml_testGateText('test_sites.error_unknown', 'That address is not part of this test site.'); // Say so.
    }
    elseif (!g2ml_validateCSRFToken(g2ml_postedText('_csrf_token'), 'test_sites_hand_over_' . $site)) // Old or forged form.
    {
        $formError = g2ml_testGateText('test_sites.error_session', 'This page had been open too long. Please try again.'); // Say so.
    }
    else
    {
        $userUID = 0; // Nobody until read.

        if (isset($_SESSION['user_uid'])) // Signed in (the gate made sure).
        {
            $userUID = (int) $_SESSION['user_uid']; // The account.
        }

        $targetHost = $hosts[$site]; // That address.
        $handOver   = g2ml_testGateHandOverCreate($userUID, $copy, $targetHost); // Make the hand-over.

        if ($handOver === '') // It could not be made.
        {
            $formError = g2ml_testGateText('test_sites.error_failed', 'The sign-in could not be handed over. Sign in on that address instead.'); // Say so.
        }
        elseif (function_exists('g2ml_captchaBasePolicy')) // The main site's usual security policy is known.
        {
            // The usual policy, with that one address added to where forms may go.
            $policy = g2ml_captchaBasePolicy(); // Directive => sources.
            $policy['form-action'] .= ' https://' . $targetHost; // The one address.
            $parts = []; // Directive texts.

            foreach ($policy as $directive => $sources) // Each directive.
            {
                $parts[] = $directive . ' ' . $sources; // Name, then sources.
            }

            header('Content-Security-Policy: ' . implode('; ', $parts)); // Sent instead of the usual one.
        }
    }
}
?>

<section class="py-5" aria-labelledby="test-sites-heading">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-lg-7">
                <h1 id="test-sites-heading" class="h2 mb-3"><?php echo g2ml_sanitiseOutput($pageTitle); // The heading. ?></h1>

                <?php if (isset($_SESSION['user_role']) && $_SESSION['user_role'] === 'GlobalAdmin' && g2ml_testGateStaticRuleMissing(g2ml_testGateRoot(), $copy)) { // For administrators: plain files are open. ?>
                <div class="alert alert-warning" role="alert"><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_gate.static_open', 'This test site\'s pictures, styles and scripts are open to anyone: the rule that protects them is missing or out of date. Only the upload script writes it. Run the upload for this test site again.')); // Say what to do. ?></div>
                <?php } // End of the warning. ?>

                <?php if ($formError !== '') { // Something went wrong. ?>
                <div class="alert alert-danger" role="alert"><?php echo g2ml_sanitiseOutput($formError); // What. ?></div>
                <?php } // End of the error. ?>

                <?php if ($handOver !== '') { // Ready to go. ?>
                <p><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_sites.going', 'Taking you to {address}. If nothing happens, press the button within a minute.', ['address' => $targetHost])); // What happens. ?></p>
                <form id="g2ml-hand-over" method="POST" action="<?php echo g2ml_sanitiseOutput('https://' . $targetHost . '/'); // That address. ?>">
                    <input type="hidden" name="g2ml_test_handover" value="<?php echo g2ml_sanitiseOutput($handOver); // Used once. ?>">
                    <button type="submit" class="btn btn-primary"><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_sites.continue', 'Continue')); // Go. ?></button>
                </form>
                <script>
                    // Send the form at once; the button stays for anyone without scripts.
                    document.getElementById('g2ml-hand-over').submit();
                </script>
                <?php } else { // The choices. ?>
                <p><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_sites.intro', 'Each address of this test site has its own sign-in. Choose where to go, and your sign-in goes with you. It works once, for about a minute.')); // What this does. ?></p>
                <ul class="list-unstyled">
                    <?php foreach ($places as $site => $label) { // Each address. ?>
                    <li class="mb-2">
                        <form method="POST" action="/test-sites" class="d-flex flex-wrap align-items-center gap-2">
                            <?php echo g2ml_csrfField('test_sites_hand_over_' . $site); // This form's own token (#147). ?>
                            <input type="hidden" name="site" value="<?php echo g2ml_sanitiseOutput($site); // Fixed words. ?>">
                            <button type="submit" class="btn btn-outline-primary"><?php echo g2ml_sanitiseOutput($label); // Where. ?></button>
                            <span class="text-body-secondary small"><?php echo g2ml_sanitiseOutput($hosts[$site]); // Its address. ?></span>
                        </form>
                    </li>
                    <?php } // End of the addresses. ?>
                </ul>
                <?php } // End of what is shown. ?>
            </div>
        </div>
    </div>
</section>
