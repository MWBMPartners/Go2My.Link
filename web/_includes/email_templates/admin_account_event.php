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
 * 📧 Go2My.Link — Email Template: something happened to an administrator (#456)
 * ============================================================================
 *
 * Sent by g2ml_sendAdminNotices() when the setup wizard is used to ask for a
 * reset link for a global administrator, or an organisation is given a new administrator.
 * It never carries a password reset link or any other secret.
 *
 * Available variables (from $data):
 *   $mailHeading — The heading
 *   $mailLines   — The sentences, in order
 *   $siteName, $currentYear, $preheader (auto-injected)
 *
 * @package    Go2My.Link
 * @subpackage EmailTemplates
 * @since      #456
 * ============================================================================
 */

// Use an empty heading if none was given.
if (!isset($mailHeading))
{
    $mailHeading = ''; // Nothing to show.
}

// Use no sentences if none were given.
if (!isset($mailLines) || !is_array($mailLines))
{
    $mailLines = []; // Nothing to show.
}

// The site's name, normally added by the renderer.
if (!isset($siteName))
{
    $siteName = 'Go2My.Link'; // The product's name.
}

// The year for the footer, normally added by the renderer.
if (!isset($currentYear))
{
    $currentYear = date('Y'); // This year.
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($mailHeading, ENT_QUOTES, 'UTF-8'); // The heading. ?></title>
</head>
<body style="margin:0; padding:20px; background-color:#ffffff; color:#212529; font-family:-apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;">
    <h1 style="font-size:20px;"><?php echo htmlspecialchars($mailHeading, ENT_QUOTES, 'UTF-8'); // The heading. ?></h1>
    <?php foreach ($mailLines as $mailLine) { // One paragraph for each sentence. ?>
    <p style="font-size:16px; line-height:1.6;"><?php echo htmlspecialchars((string) $mailLine, ENT_QUOTES, 'UTF-8'); // The sentence. ?></p>
    <?php } // End of the sentences. ?>
    <p style="font-size:12px; color:#5a6268;">&copy; <?php echo htmlspecialchars((string) $currentYear, ENT_QUOTES, 'UTF-8'); // Year. ?> <?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8'); // Site. ?> — MWBM Partners Ltd.</p>
</body>
</html>
