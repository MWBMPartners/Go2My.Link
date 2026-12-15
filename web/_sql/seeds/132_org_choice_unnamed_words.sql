-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: an organisation answer sent without its organisation (#379)
-- =============================================================================
-- One sentence for the Delete Account page. An answer to the organisation
-- question is saved only when the form says which organisation it asked about
-- and that is still the one the person is the only member of. A form that does
-- not say (a page opened before the organisation was sent with it, or a
-- hand-made request) may have asked about another organisation, so its answer
-- is not saved and the person is asked by e-mail at erasure instead. This
-- sentence tells them so. The case where the form named a different
-- organisation already has its own sentence (delete.org_not_stored, seed 122).
--
-- No table change. Safe to run again (INSERT IGNORE): a row already there is
-- left alone. Without it the page shows the same English from the code.
--
-- Dependencies: web/_sql/schema/035_translations.sql
-- and web/_sql/seeds/005_languages.sql.
--
-- @package    Go2My.Link
-- @subpackage Database
-- @author     MWBM Partners Ltd (MWservices)
-- @since      #379
-- =============================================================================

-- The database these words belong to.
USE `mwtools_Go2MyLink`;

-- One row, in British English; a row already there is left alone.
INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
-- Added to the confirmation when the answer was not saved because the form did not name the organisation.
('en-GB', 'delete.org_not_stored_unnamed', 'Your answer about the organisation was not saved, because the page did not say which organisation it asked about. If you are the only member of an organisation when your account is erased, we e-mail you to ask about it.', 'Delete account page', 1);
