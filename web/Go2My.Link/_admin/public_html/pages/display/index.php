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
 * 🎨 Go2My.Link — Display Settings Page (dashboard, #354)
 * ============================================================================
 *
 * Colour scheme and movement (contrast and colour choices follow when their
 * styles exist). The form itself is shared: _includes/display_form.php.
 *
 * @package    Go2My.Link
 * @subpackage ComponentA_Admin
 * @since      v1.0.0 — Launch Hardening (#354)
 * ============================================================================
 */

// The page's title and description.
$pageTitle = g2ml_words('display.title', 'Display settings');
$pageDesc  = g2ml_words('display.description', 'Choose light or dark colours, contrast, colour-blind friendly colours and how much the pages move.');

// A settings page has nothing for a search engine.
$pageRobots = 'noindex, follow';

// The shared form.
require G2ML_INCLUDES . DIRECTORY_SEPARATOR . 'display_form.php';
