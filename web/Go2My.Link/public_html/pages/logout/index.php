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
 * 🚪 Go2My.Link — Sign-Out Page (Component A)
 * ============================================================================
 *
 * Only a form sent from our own page, with its form token, signs a person out
 * (#372). A plain visit shows a "Sign out" button instead, so another website
 * can no longer sign anybody out with a link. After signing out the browser
 * goes to the home page. The page itself is shared with the dashboard:
 * _includes/sign_out_page.php.
 *
 * @package    Go2My.Link
 * @subpackage ComponentA
 * @version    0.6.0
 * @since      Phase 4 (form required since #372)
 * ============================================================================
 */

// This is the main site's copy of the page.
$signOutSite = 'main';

// Kept out of search results (#282).
$pageRobots = 'noindex, nofollow';

// The page's own title and description; the shared page changes the title
// when it says the person is signed out.
$pageTitle = g2ml_words('signout.title', 'Sign out');
$pageDesc  = g2ml_words('signout.description', 'Sign out of Go2My.Link on this browser.');

// The shared page: it signs out, redirects, or shows the button.
require G2ML_INCLUDES . DIRECTORY_SEPARATOR . 'sign_out_page.php';
