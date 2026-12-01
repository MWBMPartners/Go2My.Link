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
 * 📜 Go2My.Link — Accept the Terms Page, dashboard (admin.go2my.link) (#365, D-095)
 * ============================================================================
 *
 * Asks an account with no acceptance of the Terms recorded to tick the two
 * sign-up boxes before it carries on. The page itself is shared by both sites:
 * _includes/terms_accept_page.php. The check that sends people here is
 * terms.php → g2ml_termsGateEnforce(), run by page_init.php on every request.
 *
 * @package    Go2My.Link
 * @subpackage ComponentA_Admin
 * @since      #365
 * ============================================================================
 */

// The page's title, from the translation table or the English in the code.
$pageTitle = g2ml_termsText('terms_accept.title', 'Accept the Terms to carry on');
// The page's description, in the same way.
$pageDesc  = g2ml_termsText('terms_accept.description', 'Your account has no record of accepting the Terms. Tick both boxes to carry on using it.');

// A page about one person's account has nothing for a search engine.
$pageRobots = 'noindex, nofollow';

// The shared page.
require G2ML_INCLUDES . DIRECTORY_SEPARATOR . 'terms_accept_page.php';
