-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: the Updates screen (#384, U8)
-- =============================================================================
-- The setting that switches the install button on (it starts OFF, D-124), and
-- the words of the dashboard's Updates screen, its menu entry and its e-mails.
--
-- No table change. INSERT IGNORE, so safe to run again and a row already there
-- (a changed value, a translation) is kept. Without it the screen shows the
-- same English from the code and the install button stays off.
--
-- Dependencies: web/_sql/schema/010_core_settings.sql,
-- web/_sql/schema/035_translations.sql and web/_sql/seeds/005_languages.sql.
--
-- @package    Go2My.Link
-- @subpackage Database
-- @since      #384
-- =============================================================================

USE `mwtools_Go2MyLink`;

-- The install button's switch. Off unless an administrator switches it on.
INSERT IGNORE INTO `tblSettings` (`settingID`, `settingScope`, `settingScopeRef`, `settingValue`, `settingDefault`, `settingDescription`, `settingDataType`, `isSensitive`, `isEditable`)
VALUES
('updates.install_button', 'Default', NULL, '0', '0', 'Whether the Updates screen may install a prepared release (only signed releases, and only on a copy also marked for it); off until switched on', 'boolean', 0, 1);

-- The words, one row per sentence, in British English.
INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'nav.staff_updates', 'Staff: updates', 'Dashboard menu', 1),
('en-GB', 'updates.busy', 'An earlier swap of the site''s folders was left part-way. No new update starts until it is put right. Check the site''s folders by hand (docs/DEPLOYMENT.md, "If the update button stops part-way").', 'Updates screen', 1),
('en-GB', 'updates.button_check', 'Check now', 'Updates screen', 1),
('en-GB', 'updates.button_install', 'Install', 'Updates screen', 1),
('en-GB', 'updates.button_journal', 'Delete the file', 'Updates screen', 1),
('en-GB', 'updates.button_off_route', 'Off for this copy, which is updated by the GitHub upload.', 'Updates screen', 1),
('en-GB', 'updates.button_off_setting', 'Off. It is off until it is switched on below. This copy is updated by the GitHub upload.', 'Updates screen', 1),
('en-GB', 'updates.button_off_sodium', 'Off, because this server cannot check signatures (the PHP sodium extension is missing).', 'Updates screen', 1),
('en-GB', 'updates.button_off_unknown', 'Off, because the note that says how this copy is updated could not be read. Switch the install button off and on again below.', 'Updates screen', 1),
('en-GB', 'updates.button_on', 'On for this copy. Only signed releases can be installed.', 'Updates screen', 1),
('en-GB', 'updates.button_prepare', 'Prepare', 'Updates screen', 1),
('en-GB', 'updates.button_rollback', 'Roll back', 'Updates screen', 1),
('en-GB', 'updates.button_route_off', 'Go back to the GitHub upload', 'Updates screen', 1),
('en-GB', 'updates.button_route_on', 'Switch the install button on for this copy', 'Updates screen', 1),
('en-GB', 'updates.check_heading', 'Check for a newer release', 'Updates screen', 1),
('en-GB', 'updates.check_help', 'The site also checks by itself once a day. This asks GitHub now; it can be used once every five minutes.', 'Updates screen', 1),
('en-GB', 'updates.checked_never', 'Never', 'Updates screen', 1),
('en-GB', 'updates.denied_heading', 'Access Denied', 'Updates screen', 1),
('en-GB', 'updates.denied_text', 'You do not have permission to see this page.', 'Updates screen', 1),
('en-GB', 'updates.description', 'Staff only: the version this copy runs, whether a newer release is waiting, and the buttons to prepare, install or go back.', 'Updates screen', 1),
('en-GB', 'updates.done_back_link', 'Back to the Updates screen', 'Updates screen', 1),
('en-GB', 'updates.done_database', 'The database was not changed. Open the setup wizard, sign in and run the steps it lists.', 'Updates screen', 1),
('en-GB', 'updates.done_installed_heading', 'The release is installed', 'Updates screen', 1),
('en-GB', 'updates.done_previous', 'The earlier version is kept, so "Roll back" on this screen can put it back.', 'Updates screen', 1),
('en-GB', 'updates.done_rolled_back_heading', 'The earlier version is back', 'Updates screen', 1),
('en-GB', 'updates.done_wizard_link', 'Open the setup wizard', 'Updates screen', 1),
('en-GB', 'updates.email_button', 'Open the Updates screen', 'Updates e-mail', 1),
('en-GB', 'updates.email_heading_failed', 'An update did not work', 'Updates e-mail', 1),
('en-GB', 'updates.email_heading_installed', 'A new release was installed', 'Updates e-mail', 1),
('en-GB', 'updates.email_heading_prepared', 'A new release was prepared', 'Updates e-mail', 1),
('en-GB', 'updates.email_heading_rolled_back', 'The site went back to the earlier version', 'Updates e-mail', 1),
('en-GB', 'updates.email_line_failed', 'On the {copy} copy, the update screen tried to {action} and it did not work. The copy was left as it was, or put back. The reason given was: {reason}', 'Updates e-mail', 1),
('en-GB', 'updates.email_line_installed', 'On the {copy} copy, a global administrator installed version {version} (build {build}) with the install button. The database has not been changed: its steps wait in the setup wizard.', 'Updates e-mail', 1),
('en-GB', 'updates.email_line_prepared', 'On the {copy} copy, a global administrator prepared version {version} (build {build}). Nothing on that copy has changed yet.', 'Updates e-mail', 1),
('en-GB', 'updates.email_line_rolled_back', 'On the {copy} copy, a global administrator put version {version} (build {build}) back. The database was not changed.', 'Updates e-mail', 1),
('en-GB', 'updates.email_subject_failed', 'Go2My.Link ({copy} copy): an update did not work', 'Updates e-mail', 1),
('en-GB', 'updates.email_subject_installed', 'Go2My.Link ({copy} copy): a new release was installed', 'Updates e-mail', 1),
('en-GB', 'updates.email_subject_prepared', 'Go2My.Link ({copy} copy): a new release was prepared', 'Updates e-mail', 1),
('en-GB', 'updates.email_subject_rolled_back', 'Go2My.Link ({copy} copy): the site went back to the earlier version', 'Updates e-mail', 1),
('en-GB', 'updates.error_locked', 'Nothing changed. Too many wrong passwords were typed on this screen, so it is locked. Try again in {minutes} minutes.', 'Updates screen', 1),
('en-GB', 'updates.error_nothing_changed', 'It did not work.', 'Updates screen', 1),
('en-GB', 'updates.error_password_empty', 'Nothing changed. Type your password to confirm.', 'Updates screen', 1),
('en-GB', 'updates.error_password_unavailable', 'Nothing changed. The wrong-password count cannot be kept (the private folder _auth_keys cannot be written to), so no action is allowed here.', 'Updates screen', 1),
('en-GB', 'updates.error_password_wrong', 'Nothing changed. The password is not right.', 'Updates screen', 1),
('en-GB', 'updates.error_session', 'Nothing changed, because this form was open too long or was not sent from this page. Please try again.', 'Updates screen', 1),
('en-GB', 'updates.error_unknown_action', 'Nothing changed. That button is not known to this page.', 'Updates screen', 1),
('en-GB', 'updates.found', 'Version {version}, build {build}', 'Updates screen', 1),
('en-GB', 'updates.found_failed', 'The last check could not tell (GitHub could not be reached, or its answer failed a check).', 'Updates screen', 1),
('en-GB', 'updates.found_never', 'Not checked yet.', 'Updates screen', 1),
('en-GB', 'updates.found_none', 'None. This copy is up to date.', 'Updates screen', 1),
('en-GB', 'updates.found_refused', 'A release was found, but this copy cannot take it.', 'Updates screen', 1),
('en-GB', 'updates.found_refused_channel', 'A release was found, but it is meant for a different kind of copy, so this copy does not take it.', 'Updates screen', 1),
('en-GB', 'updates.found_refused_older', 'A release was found, but it is not newer than the one this copy runs, so it is not offered.', 'Updates screen', 1),
('en-GB', 'updates.found_refused_same', 'None. The newest release is the one this copy already runs.', 'Updates screen', 1),
('en-GB', 'updates.hatch_active', 'Active until {time}. Its address and code were shown once, after the install.', 'Updates screen', 1),
('en-GB', 'updates.hatch_address', 'Address', 'Updates screen', 1),
('en-GB', 'updates.hatch_code', 'One-time code', 'Updates screen', 1),
('en-GB', 'updates.hatch_expires', 'Works until {time} UTC, and once.', 'Updates screen', 1),
('en-GB', 'updates.hatch_heading', 'Escape hatch', 'Updates screen', 1),
('en-GB', 'updates.hatch_intro', 'If the new version will not open, this page puts the earlier version back without using the new code. It needs the one-time code below. Write both down now: they are shown only here and only once, and nothing keeps them.', 'Updates screen', 1),
('en-GB', 'updates.hatch_none', 'None is active.', 'Updates screen', 1),
('en-GB', 'updates.install_confirm', 'Pressing Install will replace the site''s files with version {version}, build {build}, and the site will be closed for a moment while this happens.', 'Updates screen', 1),
('en-GB', 'updates.install_heading', 'Install the prepared release', 'Updates screen', 1),
('en-GB', 'updates.install_help', 'The main site and the dashboard are closed for a moment while the files are swapped, then the site checks itself. If anything is wrong the old files are put back. You will be shown an escape hatch address and a one-time code once: write them down. The database is not changed.', 'Updates screen', 1),
('en-GB', 'updates.install_off_note', 'A release is prepared, but the install button is off, so it cannot be installed from here.', 'Updates screen', 1),
('en-GB', 'updates.intro', 'This screen can replace the site''s own files with a newer, signed release. The normal way to update is still the automatic upload from GitHub. Database changes are never run from here: after an install they wait in the setup wizard.', 'Updates screen', 1),
('en-GB', 'updates.journal_heading', 'A swap was set aside', 'Updates screen', 1),
('en-GB', 'updates.journal_help', 'The updater could not put an earlier swap right, so it kept its notes in a file and stopped. Check the site''s folders by hand first (docs/DEPLOYMENT.md, "If the update button stops part-way"). Then delete the file here so new updates can start.', 'Updates screen', 1),
('en-GB', 'updates.label_arrived', 'Arrived by', 'Updates screen', 1),
('en-GB', 'updates.label_build', 'build', 'Updates screen', 1),
('en-GB', 'updates.label_channel', 'Channel', 'Updates screen', 1),
('en-GB', 'updates.label_checked', 'Last checked', 'Updates screen', 1),
('en-GB', 'updates.label_found', 'Newest release for this copy', 'Updates screen', 1),
('en-GB', 'updates.label_hatch', 'Escape hatch', 'Updates screen', 1),
('en-GB', 'updates.label_install_button', 'Install button', 'Updates screen', 1),
('en-GB', 'updates.label_journal', 'File to delete', 'Updates screen', 1),
('en-GB', 'updates.label_journal_checked', 'I have checked the site''s folders by hand', 'Updates screen', 1),
('en-GB', 'updates.label_last', 'Last change made here', 'Updates screen', 1),
('en-GB', 'updates.label_password_check', 'Your password, to check for a newer release', 'Updates screen', 1),
('en-GB', 'updates.label_password_install', 'Your password, to install the release', 'Updates screen', 1),
('en-GB', 'updates.label_password_journal', 'Your password, to delete the set-aside file', 'Updates screen', 1),
('en-GB', 'updates.label_password_prepare', 'Your password, to prepare the release', 'Updates screen', 1),
('en-GB', 'updates.label_password_rollback', 'Your password, to roll back to the earlier version', 'Updates screen', 1),
('en-GB', 'updates.label_password_route_off', 'Your password, to go back to the GitHub upload', 'Updates screen', 1),
('en-GB', 'updates.label_password_route_on', 'Your password, to switch the install button on for this copy', 'Updates screen', 1),
('en-GB', 'updates.label_prepared', 'Prepared release', 'Updates screen', 1),
('en-GB', 'updates.label_version', 'Installed version', 'Updates screen', 1),
('en-GB', 'updates.last_change', 'From {from} to {to}', 'Updates screen', 1),
('en-GB', 'updates.notice_download', 'The download is not finished. Press "Prepare" again to carry on from where it stopped.', 'Updates screen', 1),
('en-GB', 'updates.ok_checked', 'The check ran. The answer is shown below.', 'Updates screen', 1),
('en-GB', 'updates.ok_journal', 'The set-aside journal was deleted. New updates may start again.', 'Updates screen', 1),
('en-GB', 'updates.ok_prepared', 'The release is downloaded, unpacked and self-tested. Nothing on the live site has changed yet.', 'Updates screen', 1),
('en-GB', 'updates.ok_route_off', 'This copy is updated by the GitHub upload again.', 'Updates screen', 1),
('en-GB', 'updates.ok_route_on', 'The install button is on for this copy. The GitHub upload now refuses to overwrite it.', 'Updates screen', 1),
('en-GB', 'updates.prepare_heading', 'Prepare the release', 'Updates screen', 1),
('en-GB', 'updates.prepare_help', 'Downloads the release, checks its signature, unpacks it beside the site and tests it. The live site is not changed. A big download may need more than one press.', 'Updates screen', 1),
('en-GB', 'updates.prepared', 'Version {version}, build {build}, downloaded and self-tested', 'Updates screen', 1),
('en-GB', 'updates.prepared_none', 'None', 'Updates screen', 1),
('en-GB', 'updates.rollback_confirm', 'Pressing Roll back will replace the site''s files with the earlier version that was kept, and the site will be closed for a moment while this happens.', 'Updates screen', 1),
('en-GB', 'updates.rollback_heading', 'Roll back to the earlier version', 'Updates screen', 1),
('en-GB', 'updates.rollback_help', 'Puts the kept earlier version of the site''s files back. The database is never rolled back; its changes only add things, so the earlier files still work.', 'Updates screen', 1),
('en-GB', 'updates.route_heading', 'How this copy is updated', 'Updates screen', 1),
('en-GB', 'updates.route_help_off', 'This copy is updated by the GitHub upload, the normal way. Switching the install button on marks the copy so that the upload refuses to overwrite it, and allows the Install button above. It also saves the install setting as on. On the live copy that is the live setting; a test copy keeps its own value unless it follows the live one, so each copy is switched on by its own button.', 'Updates screen', 1),
('en-GB', 'updates.route_help_on', 'This copy is marked as updated by the install button, so the GitHub upload refuses to overwrite it. Switch back if you want the GitHub upload to update it again.', 'Updates screen', 1),
('en-GB', 'updates.status_heading', 'This copy now', 'Updates screen', 1),
('en-GB', 'updates.title', 'Updates', 'Updates screen', 1);
