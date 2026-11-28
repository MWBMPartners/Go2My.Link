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
 * 🔞 Go2My.Link — LinksPage visitor steps shared by every public address (#229)
 * ============================================================================
 *
 * A LinksPage is shown to the public on two addresses:
 *
 *   - lnks.page/<name>  (web/Lnks.page/public_html/index.php)
 *   - a partner's own verified domain
 *     (web/G2My.Link/_functions/linkspage_fallback.php)
 *
 * The 18-or-older step was once written only into the first, so a page with
 * links marked as adult content was shown straight away on a partner's domain
 * (#229). It lives here so that both addresses run the same code. Any new
 * public address must call it before it shows a page.
 *
 * The owner's preview in the dashboard does not call it: only the signed-in
 * owner can see that, and it shows their own page.
 *
 * Functions:
 *   - g2ml_linkspageApplyAgeGate() — show, accept, or pass the 18-or-older step
 *
 * Dependencies: web/_functions/adult_content.php (the signed cookie),
 *               web/_functions/security.php (CSRF token),
 *               web/_functions/activity_logger.php (logActivity()) — loaded by
 *               page_init.php; linkspage_resolver.php and
 *               linkspage_renderer.php in this folder.
 *
 * @package    Go2My.Link
 * @subpackage ComponentC
 * @author     MWBM Partners Ltd (MWservices)
 * @since      v1.0.0 — Launch Hardening (#229)
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
// Compares the real resolved paths, not just the file names (#198).
// realpath('') returns the current folder, hence the empty check.
$g2mlGuardScriptPath = (string) ($_SERVER['SCRIPT_FILENAME'] ?? '');
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__))
{
    header('Location: https://go2my.link');
    exit;
}
unset($g2mlGuardScriptPath);

// ============================================================================
// 🔞 g2ml_linkspageApplyAgeGate
// ============================================================================
// Whole-page gating (C.5, #50): if ANY active item on the page is flagged
// requiresAgeGate = 1, the visitor sees a good-faith confirmation step instead
// of the page until their browser carries a valid signed g2ml_agegate cookie
// for the address they are on. See g2ml_linkspageHasAgeGatedItems()'s
// docblock (linkspage_resolver.php) for why the whole page is gated.
//
// Both cookies involved (the session that holds the form token, and the
// confirmation) are set without a wider Domain on lnks.page and on a
// partner's domain, so the browser keeps them for that address only. A visitor
// therefore confirms once on each address.
//
// Never calls exit; the caller stops unless the answer is 'open'.
//
// @param  array  $pageModel      A resolved page model.
// @param  string $slug           The page's name: used in the form token's name
//                                and in the log.
// @param  string $selfPath       The path on THIS address that shows the page:
//                                where the form is sent, and where the visitor
//                                goes afterwards. Set by our code, never taken
//                                from the request as it stands.
// @param  string $requestMethod  'GET', 'POST', ...
// @return string  'open'         — nothing to confirm; show the page.
//                 'interstitial' — the confirmation step has been echoed.
//                 'redirected'   — a confirmation was submitted; a redirect to
//                                  $selfPath has been sent.
// ============================================================================
function g2ml_linkspageApplyAgeGate(array $pageModel, string $slug, string $selfPath, string $requestMethod): string
{
    if (g2ml_linkspageHasAgeGatedItems($pageModel['items']) !== true)
    {
        return 'open';
    }

    $pageUID = $pageModel['page']['pageUID'] ?? null;

    // Handle the Confirm form submission FIRST (Post/Redirect/Get): a
    // same-origin POST, protected by the session-backed CSRF token.
    if ($requestMethod === 'POST' && isset($_POST['g2ml_agegate_confirm']))
    {
        $submittedCSRFToken = '';

        // A token sent as a list (_csrf_token[]=x) is treated as no token.
        if (isset($_POST['_csrf_token']) && is_string($_POST['_csrf_token']))
        {
            $submittedCSRFToken = $_POST['_csrf_token'];
        }

        if (g2ml_validateCSRFToken($submittedCSRFToken, 'linkspage_agegate_confirm_' . $slug))
        {
            g2ml_ageGateSetConfirmedCookie();

            logActivity('linkspage_agegate', 'confirmed', 200, [
                'logData' => ['slug' => $slug, 'pageUID' => $pageUID],
            ]);
        }
        else
        {
            logActivity('linkspage_agegate', 'invalid_csrf', 403, [
                'logData' => ['slug' => $slug],
            ]);
        }

        // Redirect back with GET whether or not the token was good, so the
        // browser never resubmits the form. Whether the visitor is now let in
        // is decided only by the cookie on the next request.
        if (!headers_sent())
        {
            header('Location: ' . $selfPath);
        }

        return 'redirected';
    }

    if (g2ml_ageGateHasValidCookie())
    {
        return 'open';
    }

    logActivity('linkspage_view', 'age_gate_shown', 200, [
        'logData' => ['slug' => $slug, 'pageUID' => $pageUID],
    ]);

    // The renderer is given no page data, so no link can leak through it.
    echo g2ml_linkspageRenderAgeGateInterstitial($slug, $selfPath);

    return 'interstitial';
}
