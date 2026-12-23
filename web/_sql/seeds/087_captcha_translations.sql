-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- ============================================================================
-- 🌍 Go2My.Link — Seed: CAPTCHA messages (en-GB)
-- ============================================================================
--
-- Issue #334, decision D-042. Checked against web/_functions/captcha.php:
--   * captcha.error_missing      the home page link form was sent with no answer
--   * captcha.error_failed       the answer was wrong (home page and contact
--                                forms; the contact form also uses it for no
--                                answer)
--   * captcha.error_unavailable  every form: the provider could not be asked
--                                (unreachable, unreadable reply, secret key
--                                rejected, or the keys are only partly filled
--                                in). The form is refused.
-- The sign-in, sign-up and forgot-password pages keep their own
-- "*.error_captcha" texts (seed 010) for a missing or wrong answer.
--
-- ⚠️ Apply this file to every EXISTING database, not only a fresh install:
-- without it the pages show key names. It is INSERT IGNORE, so re-running it
-- is safe.
--
-- Dependencies: 035_translations.sql (schema), 005_languages.sql (en-GB).
--
-- @package    Go2My.Link
-- @subpackage Database
-- @author     MWBM Partners Ltd (MWservices)
-- @version    1.0.0
-- @since      v1.0.0 — Launch (#334)
-- ============================================================================

USE `mwtools_Go2MyLink`;

INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'captcha.error_missing', 'Please complete the CAPTCHA verification.', 'CAPTCHA — no answer', 1),
('en-GB', 'captcha.error_failed', 'CAPTCHA verification failed. Please try again.', 'CAPTCHA — wrong answer', 1),
('en-GB', 'captcha.error_unavailable', 'We could not check the CAPTCHA just now. Please try again in a few minutes.', 'CAPTCHA — cannot be checked', 1);
