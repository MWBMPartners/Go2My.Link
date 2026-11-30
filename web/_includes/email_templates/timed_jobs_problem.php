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
 * 📧 Go2My.Link — Email Template: a timed job reported a problem (#342)
 * ============================================================================
 *
 * Sent to active global administrators, at most once a day, by
 * g2ml_timedJobsEmailProblem() in web/_functions/timed_jobs.php. It names the
 * jobs only: no request numbers and nobody's details.
 *
 * Available variables (from $data):
 *   $mailHeading — The heading
 *   $mailLines   — The sentences, in order
 *   $mailButton  — The words of the link to the Timed Jobs page
 *   $siteName, $dashboardURL, $currentYear, $preheader (auto-injected)
 *
 * @package    Go2My.Link
 * @subpackage EmailTemplates
 * @since      #342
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

// Use an empty link text if none was given.
if (!isset($mailButton))
{
    $mailButton = ''; // Nothing to show.
}

// The site's name, normally added by the renderer.
if (!isset($siteName))
{
    $siteName = 'Go2My.Link'; // The product's name.
}

// The dashboard's address, normally added by the renderer.
if (!isset($dashboardURL))
{
    $dashboardURL = 'https://admin.go2my.link'; // The live dashboard.
}

// The year for the footer, normally added by the renderer.
if (!isset($currentYear))
{
    $currentYear = date('Y'); // This year.
}

// The staff page that lists the runs.
$pageURL = rtrim($dashboardURL, '/') . '/staff/timed-jobs';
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
    <p><a href="<?php echo htmlspecialchars($pageURL, ENT_QUOTES, 'UTF-8'); // The staff page. ?>" style="color:#0a58ca;"><?php echo htmlspecialchars($mailButton, ENT_QUOTES, 'UTF-8'); // The link's words. ?></a></p>
    <p style="font-size:14px; word-break:break-all;"><?php echo htmlspecialchars($pageURL, ENT_QUOTES, 'UTF-8'); // The address in full. ?></p>
    <p style="font-size:12px; color:#5a6268;">&copy; <?php echo htmlspecialchars((string) $currentYear, ENT_QUOTES, 'UTF-8'); // Year. ?> <?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8'); // Site. ?> — MWBM Partners Ltd.</p>
</body>
</html>
