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
 * 📧 Go2My.Link — Email Template: Organisation choice after erasure (#247)
 * ============================================================================
 *
 * Sent once, just BEFORE a person's account is erased, when they are the
 * only member of an organisation but were never asked what should happen to
 * its details (owner decision D-040), so it says the account is being
 * erased: the erasure may still be waiting when they read it (D-047).
 * Sent by g2ml_orgChoiceSendQuestion() in web/_functions/data_rights.php.
 *
 * Available variables (from $data):
 *   $orgName    — The organisation's name
 *   $answerURL  — The one-off link to the answer page
 *   $days       — How many days the person has to answer
 *   $siteName, $siteURL, $currentYear, $preheader (auto-injected)
 *
 * @package    Go2My.Link
 * @subpackage EmailTemplates
 * @version    1.0.0
 * @since      v1.2.0 — Phase 8 (#247)
 * ============================================================================
 */

// 🛡️ Ensure variables exist

// Default for $orgName, used when the caller gave none.
if (!isset($orgName)) // Not given, or given as null.
{
    $orgName = ''; // Use the default.
}

// Default for $answerURL, used when the caller gave none.
if (!isset($answerURL)) // Not given, or given as null.
{
    $answerURL = '#'; // Use the default.
}

// Default for $days, used when the caller gave none; always a whole number.
if (isset($days)) // A value was given.
{
    $days = (int) $days; // Make it a whole number.
}
else // Not given, or given as null.
{
    $days = 30; // Use the default.
}

// Default for $siteName, used when the caller gave none.
if (!isset($siteName)) // Not given, or given as null.
{
    $siteName = 'Go2My.Link'; // Use the default.
}

// Default for $siteURL, used when the caller gave none.
if (!isset($siteURL)) // Not given, or given as null.
{
    $siteURL = 'https://go2my.link'; // Use the default.
}

// Default for $currentYear, used when the caller gave none.
if (!isset($currentYear)) // Not given, or given as null.
{
    $currentYear = date('Y'); // Use the default.
}


// Default for $preheader, used when the caller gave none.
if (!isset($preheader)) // Not given, or given as null.
{
    $preheader = ''; // Use the default.
}

if (function_exists('__'))
{
    $mailHeading = __('org_choice.email_heading');
    $mailIntro   = __('org_choice.email_intro', ['orgName' => $orgName]);
    $mailButton  = __('org_choice.email_button');
    $mailCopy    = __('org_choice.email_copy_link');
    $mailExpiry  = __('org_choice.email_expiry', ['days' => (string) $days]);
}
else
{
    $mailHeading = 'What should happen to your organisation?';
    $mailIntro   = 'Your Go2My.Link account is being erased, as you asked. You are the only member of the organisation ' . $orgName . ', so you decide whether its name, description, notes, web addresses and custom domains are removed or kept.';
    $mailButton  = 'Choose';
    $mailCopy    = 'If the button does not work, copy and paste this link into your browser:';
    $mailExpiry  = 'This link works once, for ' . $days . ' days. If you do not answer by then, the details are removed.';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($mailHeading, ENT_QUOTES, 'UTF-8'); // Show $mailHeading, made safe for HTML. ?> — <?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8'); ?></title>
    <!--[if !mso]><!-->
    <style>
        @media (prefers-color-scheme: dark) {
            body, .g2ml-body { background-color: #1a1a2e !important; }
            .g2ml-card { background-color: #2d2d44 !important; }
            .g2ml-header { background-color: #0a58ca !important; }
            .g2ml-heading { color: #e0e0e0 !important; }
            .g2ml-text { color: #b0b0c0 !important; }
            .g2ml-text-secondary { color: #8890a0 !important; }
            .g2ml-details { background-color: #3d3d55 !important; }
            .g2ml-details .g2ml-text { color: #b0b0c0 !important; }
            .g2ml-footer { background-color: #1a1a2e !important; border-top-color: #3d3d55 !important; }
            .g2ml-footer-text, .g2ml-footer-text a { color: #8890a0 !important; }
            .g2ml-link { color: #6ea8fe !important; }
            .g2ml-alert-danger { background-color: #2c0b0e !important; }
            .g2ml-alert-danger * { color: #f5c2c7 !important; }
            .g2ml-alert-warning { background-color: #332701 !important; }
            .g2ml-alert-warning * { color: #ffda6a !important; }
        }
    </style>
    <!--<![endif]-->
</head>
<body style="margin:0; padding:0; background-color:#f8f9fa; font-family:-apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;">
    <?php if (!empty($preheader)) { ?>
    <div style="display:none;font-size:1px;color:#f8f9fa;line-height:1px;max-height:0;max-width:0;opacity:0;overflow:hidden;">
        <?php echo htmlspecialchars($preheader, ENT_QUOTES, 'UTF-8'); ?>
        &zwnj;&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;
    </div>
    <?php } ?>
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" class="g2ml-body" style="background-color:#f8f9fa; padding:40px 20px;">
        <tr>
            <td align="center">
                <table role="presentation" width="600" cellpadding="0" cellspacing="0" class="g2ml-card" style="background-color:#ffffff; border-radius:8px; overflow:hidden; box-shadow:0 2px 4px rgba(0,0,0,0.1);">

                    <!-- Header -->
                    <tr>
                        <td class="g2ml-header" style="background-color:#0d6efd; padding:30px 40px; text-align:center;">
                            <h1 style="margin:0; color:#ffffff; font-size:24px; font-weight:700;">
                                <?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8'); // Show $siteName, made safe for HTML. ?>
                            </h1>
                        </td>
                    </tr>

                    <!-- Body -->
                    <tr>
                        <td style="padding:40px;">
                            <h2 class="g2ml-heading" style="margin:0 0 20px; color:#212529; font-size:20px;">
                                <?php echo htmlspecialchars($mailHeading, ENT_QUOTES, 'UTF-8'); // Show $mailHeading, made safe for HTML. ?>
                            </h2>

                            <p class="g2ml-text" style="margin:0 0 20px; color:#495057; font-size:16px; line-height:1.6;">
                                <?php echo htmlspecialchars($mailIntro, ENT_QUOTES, 'UTF-8'); // Show $mailIntro, made safe for HTML. ?>
                            </p>

                            <!-- CTA Button -->
                            <table role="presentation" cellpadding="0" cellspacing="0" style="margin:30px 0;">
                                <tr>
                                    <td style="background-color:#0d6efd; border-radius:6px;">
                                        <a href="<?php echo htmlspecialchars($answerURL, ENT_QUOTES, 'UTF-8'); // Show $answerURL, made safe for HTML. ?>"
                                           style="display:inline-block; padding:14px 32px; color:#ffffff; text-decoration:none; font-size:16px; font-weight:600;">
                                            <?php echo htmlspecialchars($mailButton, ENT_QUOTES, 'UTF-8'); ?>
                                        </a>
                                    </td>
                                </tr>
                            </table>

                            <p class="g2ml-text-secondary" style="margin:0 0 20px; color:#6c757d; font-size:14px; line-height:1.6;">
                                <?php echo htmlspecialchars($mailCopy, ENT_QUOTES, 'UTF-8'); // Show $mailCopy, made safe for HTML. ?>
                            </p>
                            <p class="g2ml-link" style="margin:0 0 20px; color:#0d6efd; font-size:14px; word-break:break-all;">
                                <?php echo htmlspecialchars($answerURL, ENT_QUOTES, 'UTF-8'); ?>
                            </p>

                            <p class="g2ml-text-secondary" style="margin:0 0 10px; color:#6c757d; font-size:14px; line-height:1.6;">
                                <?php echo htmlspecialchars($mailExpiry, ENT_QUOTES, 'UTF-8'); // Show $mailExpiry, made safe for HTML. ?>
                            </p>
                        </td>
                    </tr>

                    <!-- Footer -->
                    <tr>
                        <td class="g2ml-footer" style="background-color:#f8f9fa; padding:20px 40px; text-align:center; border-top:1px solid #dee2e6;">
                            <p class="g2ml-footer-text" style="margin:0; color:#5a6268; font-size:12px;">
                                &copy; <?php echo htmlspecialchars($currentYear, ENT_QUOTES, 'UTF-8'); // Show $currentYear, made safe for HTML. ?> <?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8'); ?> — MWBM Partners Ltd.
                                <br>
                                <a href="<?php echo htmlspecialchars($siteURL, ENT_QUOTES, 'UTF-8'); ?>" style="color:#5a6268;">
                                    <?php echo htmlspecialchars($siteURL, ENT_QUOTES, 'UTF-8'); ?>
                                </a>
                            </p>
                        </td>
                    </tr>

                </table>
            </td>
        </tr>
    </table>
</body>
</html>
