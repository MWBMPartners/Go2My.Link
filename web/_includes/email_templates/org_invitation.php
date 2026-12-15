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
 * 📧 Go2My.Link — Email Template: Organisation Invitation
 * ============================================================================
 *
 * Sent when an org Admin or GlobalAdmin invites someone to join their org.
 *
 * Available variables (from $data):
 *   $orgName       — Organisation display name
 *   $inviterName   — Name of the person who sent the invitation
 *   $inviterEmail  — Email of the inviter
 *   $role          — Role being assigned ('User' or 'Admin')
 *   $acceptURL     — Full acceptance link with token
 *   $expiryDays    — Number of days until token expires
 *   $siteName      — Site name (auto-injected)
 *   $siteURL       — Site URL (auto-injected)
 *   $currentYear   — Current year (auto-injected)
 *   $preheader     — Optional preview text (auto-injected)
 *
 * @package    Go2My.Link
 * @subpackage EmailTemplates
 * @version    1.0.0
 * @since      Phase 5
 * ============================================================================
 */

// 🛡️ Ensure variables exist (prevent undefined variable notices)

// Default for $orgName, used when the caller gave none.
if (!isset($orgName)) // Not given, or given as null.
{
    $orgName = 'an organisation'; // Use the default.
}

// Default for $inviterName, used when the caller gave none.
if (!isset($inviterName)) // Not given, or given as null.
{
    $inviterName = 'Someone'; // Use the default.
}

// Default for $inviterEmail, used when the caller gave none.
if (!isset($inviterEmail)) // Not given, or given as null.
{
    $inviterEmail = ''; // Use the default.
}

// Default for $role, used when the caller gave none.
if (!isset($role)) // Not given, or given as null.
{
    $role = 'User'; // Use the default.
}

// Default for $acceptURL, used when the caller gave none.
if (!isset($acceptURL)) // Not given, or given as null.
{
    $acceptURL = '#'; // Use the default.
}

// Default for $expiryDays, used when the caller gave none.
if (!isset($expiryDays)) // Not given, or given as null.
{
    $expiryDays = 7; // Use the default.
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
    <title>Organisation Invitation — <?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8'); ?></title>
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
                                You've Been Invited!
                            </h2>

                            <p class="g2ml-text" style="margin:0 0 20px; color:#495057; font-size:16px; line-height:1.6;">
                                <strong><?php echo htmlspecialchars($inviterName, ENT_QUOTES, 'UTF-8'); // Show $inviterName, made safe for HTML. ?></strong>
                                has invited you to join
                                <strong><?php echo htmlspecialchars($orgName, ENT_QUOTES, 'UTF-8'); ?></strong>
                                on <?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8'); ?>.
                            </p>

                            <table role="presentation" cellpadding="0" cellspacing="0" class="g2ml-details" style="margin:0 0 20px; background-color:#f8f9fa; border-radius:6px; width:100%;">
                                <tr>
                                    <td style="padding:16px 20px;">
                                        <p class="g2ml-text-secondary" style="margin:0 0 8px; color:#6c757d; font-size:14px;">
                                            <strong>Organisation:</strong>
                                            <?php echo htmlspecialchars($orgName, ENT_QUOTES, 'UTF-8'); // Show $orgName, made safe for HTML. ?>
                                        </p>
                                        <p class="g2ml-text-secondary" style="margin:0 0 8px; color:#6c757d; font-size:14px;">
                                            <strong>Your Role:</strong>
                                            <?php echo htmlspecialchars($role, ENT_QUOTES, 'UTF-8'); ?>
                                        </p>
                                        <p class="g2ml-text-secondary" style="margin:0; color:#6c757d; font-size:14px;">
                                            <strong>Invited By:</strong>
                                            <?php echo htmlspecialchars($inviterName, ENT_QUOTES, 'UTF-8'); ?>
                                            <?php if ($inviterEmail !== '') { ?>
                                            (<?php echo htmlspecialchars($inviterEmail, ENT_QUOTES, 'UTF-8'); ?>)
                                            <?php } ?>
                                        </p>
                                    </td>
                                </tr>
                            </table>

                            <!-- CTA Button -->
                            <table role="presentation" cellpadding="0" cellspacing="0" style="margin:30px 0;">
                                <tr>
                                    <td style="background-color:#198754; border-radius:6px;">
                                        <a href="<?php echo htmlspecialchars($acceptURL, ENT_QUOTES, 'UTF-8'); // Show $acceptURL, made safe for HTML. ?>"
                                           style="display:inline-block; padding:14px 32px; color:#ffffff; text-decoration:none; font-size:16px; font-weight:600;">
                                            Accept Invitation
                                        </a>
                                    </td>
                                </tr>
                            </table>

                            <p class="g2ml-text-secondary" style="margin:0 0 20px; color:#6c757d; font-size:14px; line-height:1.6;">
                                If the button doesn't work, copy and paste this link into your browser:
                            </p>
                            <p class="g2ml-link" style="margin:0 0 20px; color:#0d6efd; font-size:14px; word-break:break-all;">
                                <?php echo htmlspecialchars($acceptURL, ENT_QUOTES, 'UTF-8'); // Show $acceptURL, made safe for HTML. ?>
                            </p>

                            <p class="g2ml-text-secondary" style="margin:0 0 10px; color:#6c757d; font-size:14px; line-height:1.6;">
                                This invitation expires in <?php echo (int) $expiryDays; ?> days. If you don't have a
                                <?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8'); // Show $siteName, made safe for HTML. ?> account, you'll be asked
                                to create one first.
                            </p>

                            <p class="g2ml-text-secondary" style="margin:0; color:#6c757d; font-size:14px; line-height:1.6;">
                                If you weren't expecting this invitation, you can safely ignore this email.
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
