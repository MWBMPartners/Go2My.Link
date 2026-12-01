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
 * On go2my.link itself (the live copy only) the page lists the test sites the
 * signed-in person may use whose sign-in choice is "live" or "shared" (#158,
 * D-057, D-072, D-111), and makes the hand-over to a test site's main address:
 *   - "shared": one press of a button, with a form token;
 *   - "live": only straight after the person typed their password on
 *     go2my.link's sign-in page to come back here (a one-time code in the
 *     address, matched in their own session); otherwise a link to sign in
 *     again.
 * The test site is named only by ?copy=alpha, beta or rc, and the address the
 * hand-over goes to is built from that name, so the page cannot be used to
 * send anyone elsewhere.
 *
 * Anywhere else (an organisation's own domain, local development, or the live
 * copy reached at an address that is not one of its own) the page answers
 * with the status 404 and a short "Page not found" message of its own, not
 * the site's usual 404 page, and does nothing else. The page itself still
 * runs there, so the site's menu and footer are shown around that message
 * (#380: this comment used to say the page "does not exist").
 *
 * @package    Go2My.Link
 * @subpackage ComponentA
 * @since      #357
 * ============================================================================
 */

$pageRobots = 'noindex, nofollow'; // Never indexed.
$copy       = g2ml_testGateCurrentCopy(); // Which test copy, if any.

// ============================================================================
// On go2my.link: open a test site with the go2my.link sign-in (#158, D-111)
// ============================================================================
if ($copy === null && g2ml_testSignInLiveSideHere()) // The live copy, at a live address.
{
    // Signed in on go2my.link, or sent to its sign-in page and back here.
    requireAuth('User');

    header('Cache-Control: no-store, private'); // Never stored.

    $pageTitle = g2ml_testGateText('test_signin.live_title', 'Open a test site'); // The tab title.
    $pageDesc  = g2ml_testGateText('test_signin.live_description', 'Open a test site you are named for with your go2my.link sign-in.'); // The page description.

    $userUID = 0; // Nobody until read.

    if (isset($_SESSION['user_uid'])) // Signed in (requireAuth() made sure).
    {
        $userUID = (int) $_SESSION['user_uid']; // The account.
    }

    $sessionToken = ''; // No token until read.

    if (isset($_SESSION['session_token']) && is_string($_SESSION['session_token'])) // The sign-in's token.
    {
        $sessionToken = $_SESSION['session_token']; // Read it; the person is checked through it.
    }

    $askedCopy = null; // The test site named in the address, if any.

    if (isset($_GET['copy'])) // One was named.
    {
        $askedCopy = g2ml_testSignInCopyFromQuery($_GET['copy']); // Only an exact name counts.
    }

    $freshCode = null; // The code of a password sign-in made to come back here.

    if (isset($_GET['signed_in'])) // One was sent.
    {
        $freshCode = $_GET['signed_in']; // Checked against this browser's own session below.
    }

    $pressedCopy = null; // The test site whose button was pressed, if any.
    $formError   = '';   // A message, if any.

    if ($_SERVER['REQUEST_METHOD'] === 'POST') // A button was pressed.
    {
        $postedCopy = g2ml_testSignInCopyFromQuery(g2ml_postedText('copy')); // Which test site.

        if ($postedCopy === null) // Not one of them.
        {
            $formError = g2ml_testGateText('test_sites.error_unknown', 'That address is not part of this test site.'); // Say so.
        }
        elseif (!g2ml_validateCSRFToken(g2ml_postedText('_csrf_token'), 'test_signin_open_' . $postedCopy)) // Old or forged form.
        {
            $formError = g2ml_testGateText('test_sites.error_session', 'This page had been open too long. Please try again.'); // Say so.
        }
        else
        {
            $pressedCopy = $postedCopy; // A real press.
        }
    }

    $offers       = []; // copy => 'offer_button' or 'offer_sign_in'.
    $handOverCopy = null; // The test site to send the person to now, if any.

    foreach (g2ml_testAccessCopies() as $siteCopy) // Each test site.
    {
        $siteMode = g2ml_testSignInMode($siteCopy); // Its choice; "stay" when unreadable.

        if (!g2ml_testSignInModeAllowsLive($siteMode)) // It keeps its own sign-in.
        {
            continue; // Not offered, and nothing more is asked.
        }

        $verdict = g2ml_testGateVerdict($siteCopy, $userUID, g2ml_testGateAccountLookup($userUID, $siteCopy, $sessionToken)); // Named, or a global administrator?
        $fresh   = false; // Not just signed in for this site, until shown.

        if ($askedCopy === $siteCopy && $freshCode !== null) // Back from the sign-in page for this site.
        {
            $fresh = g2ml_testSignInTakeFresh($siteCopy, $freshCode); // Works once.
        }

        $decision = g2ml_testSignInLiveDecision($siteMode, $verdict, $fresh, ($pressedCopy === $siteCopy)); // What to do.

        if ($decision === 'refused') // Not for this person.
        {
            continue; // Not offered.
        }

        if ($siteMode === 'shared') // One press.
        {
            $offers[$siteCopy] = 'offer_button'; // Offered as a button.
        }
        else
        {
            $offers[$siteCopy] = 'offer_sign_in'; // Offered as a new sign-in.
        }

        if ($decision === 'hand_over' && $handOverCopy === null) // Send them now.
        {
            $handOverCopy = $siteCopy; // This one.
        }
    }

    $handOver   = ''; // The hand-over, once made.
    $targetHost = ''; // Where it goes.

    if ($handOverCopy !== null) // Someone to send.
    {
        $handOver = g2ml_testSignInLiveHandOver($userUID, $handOverCopy); // Made by go2my.link.

        if ($handOver === '') // It could not be made.
        {
            $formError = g2ml_testGateText('test_signin.live_failed', 'The test site could not be opened just now. Please try again.'); // Say so.
        }
        else
        {
            $targetHost = g2ml_testGateCopyHosts($handOverCopy)['main']; // Its main address, from the name alone.

            if (function_exists('g2ml_captchaBasePolicy')) // The main site's usual security policy is known.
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
    elseif ($pressedCopy !== null) // A press for a site not offered to this person.
    {
        $formError = g2ml_testGateText('test_signin.live_not_offered', 'That test site cannot be opened from here. It keeps its own sign-in, or your account is not named for it.'); // Say so.
    }

    $askedNotOffered = ($askedCopy !== null && !isset($offers[$askedCopy]) && $handOver === '' && $formError === ''); // Named in the address, but not for this person.
    ?>

<section class="py-5" aria-labelledby="test-signin-heading">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-lg-7">
                <h1 id="test-signin-heading" class="h2 mb-3"><?php echo g2ml_sanitiseOutput($pageTitle); // The heading. ?></h1>

                <?php if ($formError !== '') { // Something went wrong. ?>
                <div class="alert alert-danger" role="alert"><?php echo g2ml_sanitiseOutput($formError); // What. ?></div>
                <?php } // End of the error. ?>

                <?php if ($askedNotOffered) { // The site named cannot be opened by this person. ?>
                <div class="alert alert-warning" role="alert"><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_signin.live_not_offered', 'That test site cannot be opened from here. It keeps its own sign-in, or your account is not named for it.')); // Why. ?></div>
                <?php } // End of the notice. ?>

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
                <?php } elseif (count($offers) === 0) { // Nothing to offer. ?>
                <p><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_signin.live_empty', 'No test site that you may use takes go2my.link sign-ins.')); // Said plainly. ?></p>
                <?php } else { // The choices. ?>
                <p><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_signin.live_intro', 'These test sites let you in with your go2my.link sign-in. They work on the live data.')); // What this is. ?></p>
                <ul class="list-unstyled">
                    <?php foreach ($offers as $siteCopy => $offer) { // Each test site offered. ?>
                    <li class="mb-3">
                        <?php if ($offer === 'offer_button') { // "shared": one press. ?>
                        <form method="POST" action="/test-sites" class="d-flex flex-wrap align-items-center gap-2">
                            <?php echo g2ml_csrfField('test_signin_open_' . $siteCopy); // This form's own token. ?>
                            <input type="hidden" name="copy" value="<?php echo g2ml_sanitiseOutput($siteCopy); // Fixed words. ?>">
                            <button type="submit" class="btn btn-primary"><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_signin.live_open', 'Open {copy} with your go2my.link sign-in', ['copy' => g2ml_testSignInCopyLabel($siteCopy)])); // Where. ?></button>
                            <span class="text-body-secondary small"><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_signin.live_shared_note', 'Signing out on go2my.link also signs you out there.')); // What else it means. ?></span>
                        </form>
                        <?php } else { // "live": the password again. ?>
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <a class="btn btn-outline-primary" href="<?php echo g2ml_sanitiseOutput('/login?redirect=' . rawurlencode(g2ml_testSignInReturnPath($siteCopy))); // go2my.link's sign-in page, and back. ?>"><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_signin.live_sign_in_again', 'Sign in again to open {copy}', ['copy' => g2ml_testSignInCopyLabel($siteCopy)])); // Where. ?></a>
                            <span class="text-body-secondary small"><?php echo g2ml_sanitiseOutput(g2ml_testGateText('test_signin.live_note', 'This test site asks for your password each time.')); // Why. ?></span>
                        </div>
                        <?php } // End of the offer. ?>
                    </li>
                    <?php } // End of the test sites. ?>
                </ul>
                <?php } // End of what is shown. ?>
            </div>
        </div>
    </div>
</section>
    <?php
    return; // Stop here.
}

// Anywhere else: a 404 status with a short message, and nothing more (#380).
if ($copy === null) // A custom domain, local development, or a copy nothing identifies.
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
