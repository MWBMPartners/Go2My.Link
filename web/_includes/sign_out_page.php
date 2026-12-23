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
 * 🚪 Go2My.Link — The Sign-Out Page (#372)
 * ============================================================================
 *
 * The body of /logout on the main site and on the dashboard. Only a form sent
 * from one of our own pages, with its form token, signs anybody out. A plain
 * visit (a link, a bookmark, another website's image) shows a page with a
 * "Sign out" button, which works without JavaScript. The rules are in
 * auth.php → g2ml_signOutAction() and g2ml_signOutNextAddress().
 *
 * The including page sets $signOutSite to 'main' or 'admin' first.
 *
 * Dependencies: auth.php (logoutUser), security.php (form token), i18n
 *
 * @package    Go2My.Link
 * @subpackage Includes
 * @since      v1.0.0 — Launch Hardening (#372)
 * ============================================================================
 */

// Only a page may include this file.
if (!function_exists('g2ml_signOutAction'))
{
    header('Location: https://go2my.link'); // Send a direct visitor to the main site.
    exit; // Stop here.
}

// Which site this is; the main site unless the page said otherwise.
if (!isset($signOutSite) || $signOutSite !== 'admin')
{
    $signOutSite = 'main'; // go2my.link.
}

// Whether somebody is signed in on this request (page_init.php has checked the sign-in).
$signOutSignedIn = (isset($_SESSION['user_uid']) && (int) $_SESSION['user_uid'] > 0);

// The request method, as sent.
$signOutMethod = 'GET';

// Read only when it is text.
if (isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']))
{
    $signOutMethod = strtoupper($_SERVER['REQUEST_METHOD']); // For example POST.
}

// Whether the form's token is good: checked only for a form from a signed-in person.
$signOutTokenOK = false;

// Only a form needs the check; the token is used up by it.
if ($signOutMethod === 'POST' && $signOutSignedIn)
{
    $signOutTokenOK = g2ml_validateCSRFToken(g2ml_postedText('_csrf_token'), 'sign_out'); // Old, used or forged tokens fail.
}

// What to do with this request.
$signOutAction = g2ml_signOutAction($signOutMethod, $signOutSignedIn, $signOutTokenOK);

// A good form: sign out now and send the browser on, as a fresh request.
if ($signOutAction === 'sign_out')
{
    logoutUser(); // Ends the sign-in, here and in the database.
    header('Cache-Control: no-store, private'); // Never stored.
    header('Location: ' . g2ml_signOutNextAddress($signOutSite, true), true, 303); // On this site only.
    exit; // Nothing more.
}

// Nobody signed in on the main site: its home page.
if ($signOutAction === 'signed_out' && $signOutSite === 'main')
{
    header('Location: ' . g2ml_signOutNextAddress('main', false), true, 303); // The home page.
    exit; // Nothing more.
}

// Everything below is a page; it holds a form token, so it is never stored.
header('Cache-Control: no-store, private');

// Where "Stay signed in" goes: this site's home page.
$signOutStayAddress = '/';

// Nobody is signed in on the dashboard: say so, with the ways on.
if ($signOutAction === 'signed_out')
{
    $pageTitle = g2ml_words('signout.done_title', 'You are signed out'); // The tab title.
    ?>
<section class="py-5" aria-labelledby="signout-heading">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-md-8 col-lg-6">
                <h1 id="signout-heading" class="h2 mb-3"><?php echo g2ml_sanitiseOutput($pageTitle); // The heading. ?></h1>
                <p><?php echo g2ml_sanitiseOutput(g2ml_words('signout.done_text', 'You are not signed in on this browser.')); // What it means. ?></p>
                <p class="d-flex flex-wrap gap-2">
                    <a class="btn btn-primary" href="<?php echo g2ml_sanitiseOutput(g2ml_mainSiteURL('/login')); // The sign-in page, on the main site. ?>"><?php echo g2ml_sanitiseOutput(g2ml_words('signout.sign_in_again', 'Sign in again')); // Its words. ?></a>
                    <a class="btn btn-outline-secondary" href="<?php echo g2ml_sanitiseOutput(g2ml_mainSiteURL('/')); // The main site's home page. ?>"><?php echo g2ml_sanitiseOutput(g2ml_words('signout.home', 'Go to the home page')); // Its words. ?></a>
                </p>
            </div>
        </div>
    </div>
</section>
    <?php
    return; // The page is done.
}
?>
<section class="py-5" aria-labelledby="signout-heading">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-md-8 col-lg-6">
                <h1 id="signout-heading" class="h2 mb-3"><?php echo g2ml_sanitiseOutput(g2ml_words('signout.heading', 'Sign out?')); // The heading. ?></h1>

                <?php if ($signOutAction === 'refused') { // A form whose token failed. ?>
                <div class="alert alert-warning" role="alert"><?php echo g2ml_sanitiseOutput(g2ml_words('signout.refused_stale', 'You are still signed in. The page you used may have been open too long, or already used, so nothing was changed. Press the "Sign out" button below to sign out.')); // Why nothing happened (#382). ?></div>
                <?php } // End of the note. ?>

                <p><?php echo g2ml_sanitiseOutput(g2ml_words('signout.intro', 'Press the button to sign out of Go2My.Link on this browser.')); // What the button does. ?></p>

                <form method="post" action="/logout" class="d-flex flex-wrap align-items-center gap-2">
                    <?php echo g2ml_csrfField('sign_out'); // The form's token. ?>
                    <button type="submit" class="btn btn-primary">
                        <i class="fas fa-sign-out-alt" aria-hidden="true"></i>
                        <?php echo g2ml_sanitiseOutput(g2ml_words('signout.button', 'Sign out')); // The button's words. ?>
                    </button>
                    <a class="btn btn-outline-secondary" href="<?php echo g2ml_sanitiseOutput($signOutStayAddress); // This site's home page. ?>"><?php echo g2ml_sanitiseOutput(g2ml_words('signout.stay', 'Stay signed in')); // Its words. ?></a>
                </form>
            </div>
        </div>
    </div>
</section>
