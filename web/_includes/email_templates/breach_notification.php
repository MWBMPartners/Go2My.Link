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
 * 📧 Go2My.Link — Email Template: Breach Notification
 * ============================================================================
 *
 * Sent to all users during a mass credential reset (breach response).
 * Informs users their password has been invalidated and provides a
 * unique reset link.
 *
 * Available variables (from $data):
 *   $firstName  — User's first name
 *   $reason     — Admin-provided reason for the breach response
 *   $resetURL   — Individual password reset link with token
 *   $breachAt   — Date/time the breach response was triggered
 *   $siteName   — Site name (auto-injected)
 *   $siteURL    — Site URL (auto-injected)
 *   $currentYear — Current year (auto-injected)
 *   $preheader  — Optional preview text (auto-injected)
 *
 * @package    Go2My.Link
 * @subpackage EmailTemplates
 * @version    1.0.0
 * @since      Phase 7
 * ============================================================================
 */

// 🛡️ Ensure variables exist

// Default for $firstName, used when the caller gave none.
if (!isset($firstName)) // Not given, or given as null.
{
    $firstName = 'User'; // Use the default.
}

// Default for $reason, used when the caller gave none.
if (!isset($reason)) // Not given, or given as null.
{
    $reason = 'a security precaution'; // Use the default.
}

// Default for $resetURL, used when the caller gave none.
if (!isset($resetURL)) // Not given, or given as null.
{
    $resetURL = '#'; // Use the default.
}

// Default for $breachAt, used when the caller gave none.
if (!isset($breachAt)) // Not given, or given as null.
{
    $breachAt = date('j M Y, H:i T'); // Use the default.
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
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Security Notice — <?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8'); ?></title>
    <!--[if !mso]><!-->
    <style>
        @media (prefers-color-scheme: dark) {
            body, .g2ml-body { background-color: #1a1a2e !important; }
            .g2ml-card { background-color: #2d2d44 !important; }
            .g2ml-header { background-color: #b02a37 !important; }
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

                    <!-- Header (Red — urgent/security) -->
                    <tr>
                        <td class="g2ml-header" style="background-color:#dc3545; padding:30px 40px; text-align:center;">
                            <h1 style="margin:0; color:#ffffff; font-size:24px; font-weight:700;">
                                <?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8'); // Show $siteName, made safe for HTML. ?>
                            </h1>
                        </td>
                    </tr>

                    <!-- Body -->
                    <tr>
                        <td style="padding:40px;">
                            <h2 class="g2ml-heading" style="margin:0 0 20px; color:#212529; font-size:20px;">
                                Security Notice — Password Reset Required
                            </h2>

                            <p class="g2ml-text" style="margin:0 0 20px; color:#495057; font-size:16px; line-height:1.6;">
                                Hi <?php echo htmlspecialchars($firstName, ENT_QUOTES, 'UTF-8'); // Show $firstName, made safe for HTML. ?>,
                            </p>

                            <p class="g2ml-text" style="margin:0 0 20px; color:#495057; font-size:16px; line-height:1.6;">
                                As a security precaution, we have reset all user passwords on
                                <?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8'); // Show $siteName, made safe for HTML. ?>.
                                Your previous password has been invalidated and all active sessions
                                have been terminated.
                            </p>

                            <!-- Alert Box -->
                            <table role="presentation" cellpadding="0" cellspacing="0" class="g2ml-alert-danger" style="margin:0 0 20px; background-color:#f8d7da; border-radius:6px; width:100%;">
                                <tr>
                                    <td style="padding:16px 20px;">
                                        <p style="margin:0 0 8px; color:#842029; font-size:14px;">
                                            <strong>Reason:</strong>
                                            <?php echo htmlspecialchars($reason, ENT_QUOTES, 'UTF-8'); // Show $reason, made safe for HTML. ?>
                                        </p>
                                        <p style="margin:0; color:#842029; font-size:14px;">
                                            <strong>When:</strong>
                                            <?php echo htmlspecialchars($breachAt, ENT_QUOTES, 'UTF-8'); ?>
                                        </p>
                                    </td>
                                </tr>
                            </table>

                            <p class="g2ml-text" style="margin:0 0 20px; color:#495057; font-size:16px; line-height:1.6;">
                                <strong>Please reset your password as soon as possible</strong> by clicking
                                the button below. You will not be able to log in until you set a new password.
                            </p>

                            <!-- CTA Button -->
                            <table role="presentation" cellpadding="0" cellspacing="0" style="margin:30px 0;">
                                <tr>
                                    <td style="background-color:#dc3545; border-radius:6px;">
                                        <a href="<?php echo htmlspecialchars($resetURL, ENT_QUOTES, 'UTF-8'); // Show $resetURL, made safe for HTML. ?>"
                                           style="display:inline-block; padding:14px 32px; color:#ffffff; text-decoration:none; font-size:16px; font-weight:600;">
                                            Reset Your Password
                                        </a>
                                    </td>
                                </tr>
                            </table>

                            <p class="g2ml-text-secondary" style="margin:0 0 20px; color:#6c757d; font-size:14px; line-height:1.6;">
                                If the button doesn't work, copy and paste this link into your browser:
                            </p>
                            <p class="g2ml-link" style="margin:0 0 20px; color:#0d6efd; font-size:14px; word-break:break-all;">
                                <?php echo htmlspecialchars($resetURL, ENT_QUOTES, 'UTF-8'); // Show $resetURL, made safe for HTML. ?>
                            </p>

                            <p class="g2ml-text-secondary" style="margin:0 0 10px; color:#6c757d; font-size:14px; line-height:1.6;">
                                When choosing a new password, please use a unique password that you don't
                                use on any other website. We recommend using a password manager.
                            </p>

                            <p class="g2ml-text-secondary" style="margin:0; color:#6c757d; font-size:14px; line-height:1.6;">
                                If you have any questions or concerns, please contact our support team
                                at <a href="mailto:support@go2my.link" style="color:#0d6efd;">support@go2my.link</a>.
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
