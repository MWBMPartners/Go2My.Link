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
 * 📧 Go2My.Link — Email Template: New Login Alert
 * ============================================================================
 *
 * Sent as a security notification when a login is detected from a new
 * device or IP address that hasn't been seen before.
 *
 * Available variables (from $data):
 *   $firstName  — User's first name
 *   $deviceInfo — Parsed device description (e.g., "Chrome on Windows")
 *   $ipAddress  — IP address of the login
 *   $loginAt    — Date/time of the login (formatted string)
 *   $siteName   — Site name (auto-injected)
 *   $siteURL    — Site URL (auto-injected)
 *   $currentYear — Current year (auto-injected)
 *   $preheader  — Optional preview text (auto-injected)
 *
 * @package    Go2My.Link
 * @subpackage EmailTemplates
 * @version    1.0.0
 * @since      Phase 4
 * ============================================================================
 */

// 🛡️ Ensure variables exist

// Default for $firstName, used when the caller gave none.
if (!isset($firstName)) // Not given, or given as null.
{
    $firstName = 'there'; // Use the default.
}

// Default for $deviceInfo, used when the caller gave none.
if (!isset($deviceInfo)) // Not given, or given as null.
{
    $deviceInfo = 'Unknown device'; // Use the default.
}

// Default for $ipAddress, used when the caller gave none.
if (!isset($ipAddress)) // Not given, or given as null.
{
    $ipAddress = 'Unknown'; // Use the default.
}

// Default for $loginAt, used when the caller gave none.
if (!isset($loginAt)) // Not given, or given as null.
{
    $loginAt = date('j M Y, H:i T'); // Use the default.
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

// Default for $dashboardURL, used when the caller gave none.
if (!isset($dashboardURL)) // Not given, or given as null.
{
    $dashboardURL = 'https://admin.go2my.link'; // Use the default.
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
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>New Login Detected — <?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8'); ?></title>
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
                                New Login to Your Account
                            </h2>

                            <p class="g2ml-text" style="margin:0 0 20px; color:#495057; font-size:16px; line-height:1.6;">
                                Hi <?php echo htmlspecialchars($firstName, ENT_QUOTES, 'UTF-8'); // Show $firstName, made safe for HTML. ?>,
                            </p>

                            <p class="g2ml-text" style="margin:0 0 20px; color:#495057; font-size:16px; line-height:1.6;">
                                We detected a new sign-in to your <?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8'); // Show $siteName, made safe for HTML. ?> account. Here are the details:
                            </p>

                            <!-- Details Box -->
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" class="g2ml-details" style="background-color:#f8f9fa; border-radius:6px; margin:20px 0;">
                                <tr>
                                    <td style="padding:20px;">
                                        <p class="g2ml-text" style="margin:0 0 8px; color:#495057; font-size:14px;">
                                            <strong>Device:</strong> <?php echo htmlspecialchars($deviceInfo, ENT_QUOTES, 'UTF-8'); // Show $deviceInfo, made safe for HTML. ?>
                                        </p>
                                        <p class="g2ml-text" style="margin:0 0 8px; color:#495057; font-size:14px;">
                                            <strong>IP Address:</strong> <?php echo htmlspecialchars($ipAddress, ENT_QUOTES, 'UTF-8'); ?>
                                        </p>
                                        <p class="g2ml-text" style="margin:0; color:#495057; font-size:14px;">
                                            <strong>When:</strong> <?php echo htmlspecialchars($loginAt, ENT_QUOTES, 'UTF-8'); ?>
                                        </p>
                                    </td>
                                </tr>
                            </table>

                            <p class="g2ml-text" style="margin:0 0 20px; color:#495057; font-size:16px; line-height:1.6;">
                                If this was you, no action is needed.
                            </p>

                            <p style="margin:0 0 10px; color:#dc3545; font-size:14px; line-height:1.6;">
                                <strong>If this wasn't you</strong>, please change your password immediately and review your active sessions.
                            </p>

                            <!-- CTA Buttons -->
                            <table role="presentation" cellpadding="0" cellspacing="0" style="margin:20px 0;">
                                <tr>
                                    <td style="background-color:#dc3545; border-radius:6px; margin-right:10px;">
                                        <a href="<?php echo htmlspecialchars($siteURL . '/forgot-password', ENT_QUOTES, 'UTF-8'); // The forgotten-password page's address, made safe for HTML. ?>"
                                           style="display:inline-block; padding:12px 24px; color:#ffffff; text-decoration:none; font-size:14px; font-weight:600;">
                                            Change Password
                                        </a>
                                    </td>
                                    <td style="width:10px;">&nbsp;</td>
                                    <td style="background-color:#6c757d; border-radius:6px;">
                                        <a href="<?php echo htmlspecialchars($dashboardURL, ENT_QUOTES, 'UTF-8'); ?>/profile/sessions"
                                           style="display:inline-block; padding:12px 24px; color:#ffffff; text-decoration:none; font-size:14px; font-weight:600;">
                                            Review Sessions
                                        </a>
                                    </td>
                                </tr>
                            </table>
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
