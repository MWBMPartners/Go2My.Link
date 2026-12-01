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
 * 📜 Go2My.Link — Accept the Terms at the Next Sign-in (#365, D-095)
 * ============================================================================
 *
 * The body of the /accept-terms page, shared by go2my.link and the dashboard
 * (each site's pages/accept-terms/index.php sets the title and includes this).
 * It is on both sites because a test site's main address and dashboard do not
 * share a sign-in: the person is always asked on the site they are signed in
 * on.
 *
 * Shown to an account that has no acceptance of the Terms recorded: moved from
 * the old service, made before the sign-up boxes (#355), or the installer's
 * first administrator. It shows the same two boxes as sign-up (D-084, D-085).
 * Ticking both saves the time and the Terms version on the account, in the
 * columns sign-up uses (migration 056), and sends the person on to where they
 * were going. Anyone who does not want to accept is shown how to download
 * their data, delete the account or sign out, which stay open to them.
 *
 * An account that has accepted, or whose acceptance cannot be read (before
 * migration 056), is sent straight on: this page never holds anyone back.
 *
 * Dependencies: terms.php (the state and the saving), security.php (form
 * token, escaping), auth.php (sign-in), activity_logger.php (the record).
 *
 * @package    Go2My.Link
 * @subpackage Includes
 * @since      #365
 * ============================================================================
 */

// Only a page may include this file: the functions it needs come from page_init.php.
if (!function_exists('g2ml_termsAcceptanceState') || !function_exists('g2ml_getComponent'))
{
    // Send a direct visitor to the main site.
    header('Location: https://go2my.link');
    // Stop here.
    exit;
}

// Which site this is: 'A' (main site) or 'Admin' (dashboard).
$termsComponent = g2ml_getComponent();

// The account signed in, once checked.
$termsUserUID = 0;

// Signed in, checked against the database.
if (function_exists('isAuthenticated') && isAuthenticated())
{
    // The account's number.
    $termsUserUID = (int) $_SESSION['user_uid'];
}

// Nobody signed in: there is nothing to accept for.
if ($termsUserUID <= 0)
{
    // The dashboard has its own sign-in redirect.
    if ($termsComponent === 'Admin' && function_exists('requireAuth'))
    {
        // Sends the person to sign in, then back here; does not return.
        requireAuth('User');
    }

    // The main site: sign in first, then come back to this page.
    header('Location: /login?redirect=' . rawurlencode('/accept-terms'), true, 303);
    // Stop here.
    exit;
}

// Where to go once this is done: a path on this site that was asked for.
$termsReturnPath = '';

// A form sends it back in a hidden field; a redirect brings it in the address.
if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['redirect']))
{
    // Checked: a path on this site only, never this page or signing out.
    $termsReturnPath = g2ml_termsSafeReturnPath($_POST['redirect']);
}
elseif (isset($_GET['redirect']))
{
    // Checked in the same way.
    $termsReturnPath = g2ml_termsSafeReturnPath($_GET['redirect']);
}

// Where to go when nothing was asked for: the dashboard's home page.
$termsDestination = '/';

// From the main site that is the dashboard's own address on this copy.
if ($termsComponent === 'A')
{
    // For example https://admin.go2my.link/ on the live site.
    $termsDestination = g2ml_currentSiteURL('admin', '/');
}

// What was asked for comes first.
if ($termsReturnPath !== '')
{
    // Back to it.
    $termsDestination = $termsReturnPath;
}

// Already accepted, or the acceptance cannot be read: nothing to ask.
if (g2ml_termsAcceptanceState($termsUserUID) !== 'pending')
{
    // Never stored.
    header('Cache-Control: no-store, private');
    // On to where the person was going.
    header('Location: ' . $termsDestination, true, 303);
    // Stop here.
    exit;
}

// A message at the top of the form, when something went wrong.
$termsFormError = '';
// The message beside the Terms box.
$termsBoxError  = '';
// The message beside the age box.
$termsAgeError  = '';
// Whether each box was ticked, so a refused form keeps the person's ticks.
$termsTicked = false;
// The same for the age box.
$termsAgeTicked = false;

// The form was sent.
if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST')
{
    // The form's security token.
    $termsToken = '';

    // Sent as text.
    if (isset($_POST['_csrf_token']) && is_string($_POST['_csrf_token']))
    {
        // Read it.
        $termsToken = $_POST['_csrf_token'];
    }

    // A box counts as ticked only when it was sent with its own value.
    $termsTicked = (isset($_POST['accept_terms']) && $_POST['accept_terms'] === '1');
    // The same for the age box.
    $termsAgeTicked = (isset($_POST['confirm_age']) && $_POST['confirm_age'] === '1');

    // A form from another website, or one left open too long.
    // 📖 Reference: https://cheatsheetseries.owasp.org/cheatsheets/Cross-Site_Request_Forgery_Prevention_Cheat_Sheet.html
    if (!g2ml_validateCSRFToken($termsToken, 'terms_accept_form'))
    {
        // Say so; nothing is saved.
        $termsFormError = g2ml_termsText('terms_accept.error_csrf', 'This page had been open too long, so nothing was saved. Please tick both boxes again and press the button.');
        // Agreeing must be done afresh, as on the sign-up page.
        $termsTicked = false;
        // The same for the age box.
        $termsAgeTicked = false;
    }
    else
    {
        // The Terms box must be ticked (D-084).
        if (!$termsTicked)
        {
            // The message beside the box.
            $termsBoxError = g2ml_termsText('terms_accept.error_terms', 'Tick the box to accept the Terms and confirm that you have read the Privacy Policy.');
        }

        // The age box must be ticked (D-085).
        if (!$termsAgeTicked)
        {
            // The message beside the box.
            $termsAgeError = g2ml_termsText('terms_accept.error_age', 'Tick the box to confirm that you are 16 or over. You must be 16 or over to use an account.');
        }

        // Both ticked: save the acceptance.
        if ($termsTicked && $termsAgeTicked)
        {
            // Written only if none is recorded yet.
            $termsOutcome = g2ml_termsRecordAcceptance($termsUserUID);

            // Saved now: write it to the activity log as well.
            if ($termsOutcome === 'saved' && function_exists('logActivity'))
            {
                // Which version, and that it was asked after sign-up.
                logActivity('terms', 'accepted', 200, [
                    'userUID' => $termsUserUID, // Whose account.
                    'logData' => ['termsVersion' => g2ml_currentTermsVersion(), 'when' => 'next_sign_in'], // What was accepted.
                ]);
            }

            // Saved, saved before, or nowhere to save it (then the check is off too).
            if ($termsOutcome !== 'failed')
            {
                // Never stored.
                header('Cache-Control: no-store, private');
                // On to where the person was going.
                header('Location: ' . $termsDestination, true, 303);
                // Stop here.
                exit;
            }

            // The database refused: say so, and keep the ticks.
            $termsFormError = g2ml_termsText('terms_accept.error_save', 'We could not save your answer just now, so nothing has changed. Please try again in a few minutes.');
        }
        else
        {
            // One line above the form, so a screen reader hears it first.
            $termsFormError = g2ml_termsText('terms_accept.error_summary', 'Both boxes must be ticked before you can carry on.');
        }
    }
}

// The legal pages live on the main site. From the dashboard of a test site
// they open on the live site, which needs no sign-in, because the test site's
// own main address would show its sign-in gate instead.
$termsLegalBase = '';

// The dashboard.
if ($termsComponent === 'Admin')
{
    // The live main site from a test site; this copy's main site otherwise.
    if (in_array(g2ml_getEnvironment(), ['alpha', 'beta', 'rc'], true))
    {
        // https://go2my.link
        $termsLegalBase = g2ml_accountLinkURL('');
    }
    else
    {
        // https://go2my.link on the live site.
        $termsLegalBase = g2ml_mainSiteURL('');
    }
}

// The privacy pages live on the dashboard: relative there, the dashboard's address from the main site.
$termsPrivacyBase = '';

// The main site.
if ($termsComponent === 'A')
{
    // For example https://admin.go2my.link on the live site.
    $termsPrivacyBase = g2ml_currentSiteURL('admin', '');
}

// The Terms link, opening in a new tab so the ticks are not lost. newTabNotice()
// (accessibility.php, loaded by both sites) adds the hidden words "opens in a
// new tab" for screen readers (#287).
$termsLink = '<a href="' . g2ml_sanitiseOutput($termsLegalBase . '/legal/terms') . '" target="_blank" rel="noopener">'
    . g2ml_sanitiseOutput(g2ml_termsText('terms_accept.terms_link', 'Terms')) . newTabNotice() . '</a>';
// The Privacy Policy link, in the same way.
$termsPrivacyLink = '<a href="' . g2ml_sanitiseOutput($termsLegalBase . '/legal/privacy') . '" target="_blank" rel="noopener">'
    . g2ml_sanitiseOutput(g2ml_termsText('terms_accept.privacy_link', 'Privacy Policy')) . newTabNotice() . '</a>';
// The sentence made safe first, then the two links put into its places.
$termsLabel = str_replace(
    ['{terms}', '{privacy}'],
    [$termsLink, $termsPrivacyLink],
    g2ml_sanitiseOutput(g2ml_termsText('terms_accept.accept_terms', 'I accept the {terms} and have read the {privacy}'))
);

// The two boxes: name, id, label (already safe), whether ticked, and message.
$termsBoxes = [
    // Acceptance of the Terms (D-084).
    ['accept_terms', 'terms-accept-terms', $termsLabel, $termsTicked, $termsBoxError],
    // Confirmation of age (D-085).
    ['confirm_age', 'terms-confirm-age', g2ml_sanitiseOutput(g2ml_termsText('terms_accept.confirm_age', 'I confirm that I am 16 or over')), $termsAgeTicked, $termsAgeError],
];
?>

<!-- ====================================================================== -->
<!-- Accept the Terms (#365, D-095)                                          -->
<!-- ====================================================================== -->
<section class="py-5" aria-labelledby="terms-accept-heading">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-lg-7 col-md-9">

                <h1 id="terms-accept-heading" class="h2 mb-3">
                    <?php echo g2ml_sanitiseOutput(g2ml_termsText('terms_accept.title', 'Accept the Terms to carry on')); // The heading. ?>
                </h1>

                <p class="lead">
                    <?php echo g2ml_sanitiseOutput(g2ml_termsText('terms_accept.intro', 'We have no record that you have accepted our Terms. This happens with accounts made before we started asking, and accounts moved from our earlier service. To carry on using your account, read the Terms and the Privacy Policy, then tick both boxes below.')); // Why this page is shown. ?>
                </p>

                <p>
                    <?php echo g2ml_sanitiseOutput(g2ml_termsText('terms_accept.meanwhile', 'Your short links and LinksPages keep working while you decide. Your API keys are paused until you accept.')); // What still works. ?>
                </p>

                <?php if ($termsFormError !== '') { // Something went wrong. ?>
                <div class="alert alert-danger" role="alert">
                    <i class="fas fa-exclamation-circle" aria-hidden="true"></i>
                    <?php echo g2ml_sanitiseOutput($termsFormError); // What went wrong. ?>
                </div>
                <?php } // End of the message. ?>

                <div class="card shadow-sm mb-4">
                    <div class="card-body p-4">
                        <h2 class="h5 mb-3">
                            <?php echo g2ml_sanitiseOutput(g2ml_termsText('terms_accept.form_heading', 'Your answer')); // The form's heading. ?>
                        </h2>

                        <form action="/accept-terms" method="POST" id="terms-accept-form" novalidate>
                            <?php echo g2ml_csrfField('terms_accept_form'); // The form's security token. ?>

                            <?php if ($termsReturnPath !== '') { // Somewhere to go back to afterwards. ?>
                            <input type="hidden" name="redirect" value="<?php echo g2ml_sanitiseOutput($termsReturnPath); // The checked path. ?>">
                            <?php } // End of the hidden field. ?>

                            <?php
                            // Draw each box. Neither is ticked unless the person ticked it.
                            foreach ($termsBoxes as [$boxName, $boxID, $boxLabel, $boxTicked, $boxError])
                            {
                                // The extra attributes of this box.
                                $boxState = '';
                                // The styling of this box.
                                $boxClass = 'form-check-input';

                                // Keep the person's own tick.
                                if ($boxTicked)
                                {
                                    // Draw it ticked.
                                    $boxState .= ' checked';
                                }

                                // Tie a message to its box.
                                if ($boxError !== '')
                                {
                                    // Mark it as wrong, point to the message and move the keyboard there.
                                    $boxState .= ' aria-invalid="true" aria-describedby="' . $boxID . '-error" autofocus';
                                    // Show it as wrong.
                                    $boxClass .= ' is-invalid';
                                }

                                // The wrapper.
                                echo '<div class="form-check mb-3">';
                                // The box itself; its label makes the whole sentence a place to click.
                                echo '<input class="' . $boxClass . '" type="checkbox" value="1" id="' . $boxID . '" name="' . $boxName . '" required' . $boxState . '>';
                                // Its label, already made safe above.
                                echo '<label class="form-check-label" for="' . $boxID . '">' . $boxLabel . '</label>';

                                // The message under the box.
                                if ($boxError !== '')
                                {
                                    // The line above the form announces the problem, so this is not announced twice.
                                    echo '<div id="' . $boxID . '-error" class="invalid-feedback">' . g2ml_sanitiseOutput($boxError) . '</div>';
                                }

                                // Close the wrapper.
                                echo '</div>';
                            }
                            ?>

                            <div class="d-grid">
                                <button type="submit" class="btn btn-primary btn-lg">
                                    <?php echo g2ml_sanitiseOutput(g2ml_termsText('terms_accept.submit', 'Accept and carry on')); // The button's words. ?>
                                </button>
                            </div>
                        </form>
                    </div>
                </div>

                <h2 class="h5">
                    <?php echo g2ml_sanitiseOutput(g2ml_termsText('terms_accept.refuse_heading', 'If you do not want to accept')); // The heading. ?>
                </h2>

                <p>
                    <?php echo g2ml_sanitiseOutput(g2ml_termsText('terms_accept.refuse_intro', 'You do not have to accept. Without accepting you can still:')); // What stays open. ?>
                </p>

                <ul>
                    <li><a href="<?php echo g2ml_sanitiseOutput($termsPrivacyBase . '/privacy/export'); // The data download. ?>"><?php echo g2ml_sanitiseOutput(g2ml_termsText('terms_accept.refuse_export', 'Download a copy of your data')); // Its words. ?></a></li>
                    <li><a href="<?php echo g2ml_sanitiseOutput($termsPrivacyBase . '/profile'); // The profile page (D-109). ?>"><?php echo g2ml_sanitiseOutput(g2ml_termsText('terms_accept.refuse_profile', 'Correct your details or change your password')); // Its words. ?></a></li>
                    <li><a href="<?php echo g2ml_sanitiseOutput($termsPrivacyBase . '/privacy/delete'); // Account deletion. ?>"><?php echo g2ml_sanitiseOutput(g2ml_termsText('terms_accept.refuse_delete', 'Delete your account')); // Its words. ?></a></li>
                    <li><a href="<?php echo g2ml_sanitiseOutput('/logout'); // This site's sign-out page, which shows the "Sign out" button (#372). ?>"><?php echo g2ml_sanitiseOutput(g2ml_termsText('terms_accept.refuse_signout', 'Sign out')); // Its words. ?></a></li>
                </ul>

                <p>
                    <?php echo g2ml_sanitiseOutput(g2ml_termsText('terms_accept.contact_intro', 'Questions about the Terms?')); // The question. ?>
                    <a href="<?php echo g2ml_sanitiseOutput($termsLegalBase . '/contact'); // The contact form on the main site. ?>"><?php echo g2ml_sanitiseOutput(g2ml_termsText('terms_accept.contact_link', 'Contact us')); // Its words. ?></a>
                </p>

            </div>
        </div>
    </div>
</section>
