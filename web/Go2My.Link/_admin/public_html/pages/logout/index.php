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
 * 🚪 Go2My.Link — Sign-Out Page (Admin Dashboard) (#372)
 * ============================================================================
 *
 * The dashboard's own /logout. The dashboard's security policy lets its forms
 * post only to the dashboard itself, so the menu's "Log Out" button posts
 * here. Only that form, with its token, signs a person out; a plain visit
 * shows the button. After signing out the browser comes back here and is told
 * it is signed out. The router (index.php) lets this one page answer people
 * who are not signed in. The page itself is shared with the main site:
 * _includes/sign_out_page.php.
 *
 * @package    Go2My.Link
 * @subpackage ComponentA_Admin
 * @since      v1.0.0 — Launch Hardening (#372)
 * ============================================================================
 */

// This is the dashboard's copy of the page.
$signOutSite = 'admin';

// Kept out of search results (#282).
$pageRobots = 'noindex, nofollow';

// The page's own title and description; the shared page changes the title
// when it says the person is signed out.
$pageTitle = g2ml_words('signout.title', 'Sign out');
$pageDesc  = g2ml_words('signout.description', 'Sign out of Go2My.Link on this browser.');

// The shared page: it signs out, redirects, or shows the button.
require G2ML_INCLUDES . DIRECTORY_SEPARATOR . 'sign_out_page.php';
