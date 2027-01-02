# 🗳️ Decisions — one file each

**Search this folder before putting any question to the owner.** If a record covers it, follow it
and say so. Ask again only when a measured fact makes the recorded answer unworkable, quoting the
record and stating the fact.

**Never edit a record.** A decision taken again is a new file that names the one it replaces.
Each record gives the date, the question, the answer, what it rules out, where it is implemented and
what it replaces, and is also noted on the GitHub issue it governs.

**Older decisions** (up to 2026-09-25, numbered 1–46 on GitHub issue **#243**) are copied into
[older/](older/README.md) where this repository records them; numbers 24, 39 and 44 are not
recorded here, so read the issue for those. Search both.

`tests/unit/decisions_register_test.php` checks the shape of both folders (numbers, fields, that
the lists are complete), that a record which replaces or narrows another is named in that record's
**Status** below (and the other way round), and that the assistants' entry files give a record
number beside a dated decision. It cannot tell whether a record is still true.

## The register

| No. | Date | Decision | Status |
|---|---|---|---|
| [D-001](D-001-install-scope.md) | 2026-11-26 | Install scope: essentials first | In force; widened by D-053, D-054, D-068, D-078 and D-122 |
| [D-002](D-002-install-starts-with-old-data.md) | 2026-11-26 | New install moves the old data too | In force |
| [D-003](D-003-org-links-share-g2my-codes.md) | 2026-11-26 | Organisation links share the g2my.link codes | In force |
| [D-004](D-004-dev-team-plugin-install.md) | 2026-11-26 | The owner installs the dev-team plugin | In force |
| [D-005](D-005-push-to-working-branch.md) | 2026-11-27 | Finished work is pushed to the working branch | In force |
| [D-006](D-006-dead-links-show-a-page.md) | 2026-11-27 | Dead short links show an explanation page | In force |
| [D-007](D-007-deploy-separate-folder.md) | 2026-11-27 | Automatic upload goes to a folder used only by this service | In force |
| [D-008](D-008-timed-jobs-trigger-configurable.md) | 2026-11-27 | The global admin chooses what starts the timed jobs | In force |
| [D-009](D-009-update-main-folder.md) | 2026-11-27 | The old main folder on the owner's Mac was brought up to date | In force |
| [D-010](D-010-old-data-export.md) | 2026-11-27 | The owner supplies an export of the old database | In force |
| [D-011](D-011-debug-panel-global-admin.md) | 2026-11-27 | The debug panel is shown only to a signed-in global admin | In force |
| [D-012](D-012-announce-linkspage.md) | 2026-11-27 | The first version announces LinksPage | In force |
| [D-013](D-013-brand-spelling.md) | 2026-11-27 | Names are spelled Go2My.Link and Lnks.Page | In force |
| [D-014](D-014-legal-review-before-launch.md) | 2026-11-27 | Launch waits for the owner's legal review | In force |
| [D-015](D-015-old-database-password.md) | 2026-11-27 | The old database password is dealt with when that database is retired | In force |
| [D-016](D-016-pull-request-after-essentials.md) | 2026-11-27 | The pull request is opened when the essentials are done | In force |
| [D-017](D-017-erased-account-links.md) | 2026-11-28 | Erasing an account switches its links off unless the person chooses otherwise | In force |
| [D-018](D-018-old-history-copied-exactly.md) | 2026-11-28 | The old click history is copied across complete and unchanged | In force; the sentence about the 90-day clean-up superseded by D-065; limited by D-038 |
| [D-019](D-019-test-sites-own-copy.md) | 2026-11-28 | Alpha and beta each get their own full copy of the program files | In force |
| [D-020](D-020-pricing-page-only-true.md) | 2026-11-28 | The pricing page says only what is true at launch | In force; changed in part by D-025 |
| [D-021](D-021-kept-links-one-choice.md) | 2026-11-28 | One choice with set periods covers all of a person's links | In force |
| [D-022](D-022-team-links-stay-with-team.md) | 2026-11-28 | A team keeps its links when a member leaves | In force |
| [D-023](D-023-admin-link-switch-before-launch.md) | 2026-11-28 | A screen to switch any short link off is built before launch | In force |
| [D-024](D-024-enforce-free-link-limit.md) | 2026-11-28 | The Free link limit applies to individuals and to switching links back on | In force |
| [D-025](D-025-free-no-api-30-day-statistics.md) | 2026-11-28 | Free has no API access and shows 30 days of statistics at launch | In force; changed in scope by D-044 |
| [D-026](D-026-unblocking-restores-state.md) | 2026-11-28 | Removing a staff block restores the link as it was | In force |
| [D-027](D-027-blocked-link-hides-destination.md) | 2026-11-28 | The information page hides a blocked link's destination | In force |
| [D-028](D-028-old-links-without-organisation.md) | 2026-11-28 | Old links with no organisation belong to the owner's account | In force |
| [D-029](D-029-test-sites-shared-database.md) | 2026-11-28 | Test sites share the live database, with separate fields or tables where behaviour differs | In force |
| [D-030](D-030-erased-link-addresses-kept.md) | 2026-11-28 | Erasure keeps the address a switched-off link pointed to | In force |
| [D-031](D-031-sole-member-organisation-choice.md) | 2026-11-28 | The sole member of an organisation chooses what happens to its details | In force |
| [D-032](D-032-release-candidate-own-copy.md) | 2026-11-28 | Release-candidate gets its own copy and web address | In force |
| [D-033](D-033-demoted-admin-keys-stop.md) | 2026-11-28 | API keys stop working when their owner is no longer an administrator | In force |
| [D-034](D-034-old-accounts-arrive-confirmed.md) | 2026-11-28 | Moved accounts arrive switched on with confirmed email addresses | In force |
| [D-035](D-035-home-page-links-own-allowance.md) | 2026-11-28 | Home-page links by signed-in team members have their own allowance | In force |
| [D-036](D-036-unblock-may-exceed-limit.md) | 2026-11-28 | Removing a staff block may take a person over the limit | In force |
| [D-037](D-037-limit-check-fault-allows.md) | 2026-11-28 | If the limit cannot be checked, the link is allowed | In force |
| [D-038](D-038-erasure-cleans-moved-history.md) | 2026-11-28 | Erasing a moved person removes their identifiers from old history | In force |
| [D-039](D-039-removed-address-shows-not-found.md) | 2026-11-28 | A removed organisation's own web address keeps answering "not found" | In force |
| [D-040](D-040-org-choice-asked-later.md) | 2026-11-28 | The account is erased on time; an unanswered organisation choice is asked for by e-mail | In force; narrowed by D-092, D-116, D-119 and D-160 |
| [D-041](D-041-deleted-organisation-keeps-links-inactive.md) | 2026-11-28 | A deleted organisation keeps its links and QR codes, marked inactive | In force |
| [D-042](D-042-fix-captcha-before-launch.md) | 2026-11-28 | The CAPTCHA is fixed before launch, allowing the provider's addresses | In force |
| [D-043](D-043-free-click-counts-30-days.md) | 2026-11-28 | Free click counts show the last 30 days | In force |
| [D-044](D-044-dated-tallies-for-no-tracking-visits.md) | 2026-11-28 | Visits that ask not to be tracked are counted in dated daily totals | In force |
| [D-045](D-045-plan-fault-shows-30-days.md) | 2026-11-28 | If the plan cannot be read, only 30 days of statistics are shown | In force; narrowed by D-168 for the API |
| [D-046](D-046-hide-countries-on-free-before-launch.md) | 2026-11-28 | Country figures are hidden from Free accounts before launch | In force |
| [D-047](D-047-undeliverable-question-retry-then-erase.md) | 2026-11-28 | If the organisation question cannot be e-mailed, retry, then erase anyway | In force |
| [D-048](D-048-export-click-counts-30-days-on-free.md) | 2026-11-28 | A Free person's data download shows 30-day click counts | In force |
| [D-049](D-049-separate-test-tables-before-launch.md) | 2026-11-29 | Separate test copies of chosen data are built before launch | In force |
| [D-050](D-050-purge-may-keep-a-row-one-day-longer.md) | 2026-11-29 | The optional purge may keep a record up to one day longer | In force |
| [D-051](D-051-adopt-llm-standing-rules.md) | 2026-11-29 | The owner's LLM Standing Rules are adopted for this project now | In force |
| [D-052](D-052-rules-copy-without-personal-details.md) | 2026-11-29 | The rules copy in this public repository has the personal details removed | In force |
| [D-053](D-053-convert-all-code-before-launch.md) | 2026-11-29 | All existing code is brought up to the stricter code-writing rules before launch | In force; "a comment on every line" for old code superseded by D-156 |
| [D-054](D-054-remaining-standards-gaps-before-launch.md) | 2026-11-29 | The remaining standards gaps are all closed before launch | In force |
| [D-055](D-055-routine-merge-clashes-fixed-and-reported.md) | 2026-11-29 | Routine clashes when combining work are fixed and reported | In force |
| [D-056](D-056-test-copies-of-four-kinds-of-data.md) | 2026-11-29 | Test sites keep their own copy of settings, plans, wording and LinksPage designs | In force; narrowed by D-112 |
| [D-057](D-057-test-site-sign-in-stays-by-default.md) | 2026-11-29 | Signing in on a test site stays on that site unless a global admin chooses otherwise | In force |
| [D-058](D-058-timed-jobs-page-refuses-changes-on-test-sites.md) | 2026-11-29 | The timed-jobs page refuses changes on test sites | In force |
| [D-059](D-059-security-contact-address.md) | 2026-11-29 | The security contact file shows security@go2my.link | In force |
| [D-060](D-060-breach-pauses-api-keys.md) | 2026-11-29 | The breach response pauses API keys until the owner sets a new password | In force |
| [D-061](D-061-cookie-choice-made-real.md) | 2026-11-29 | The cookie choice is made real before launch | In force; changed in part by D-077 |
| [D-062](D-062-retention-periods-configurable.md) | 2026-11-29 | Old error records, dead invitations and consent choices are deleted after periods a global admin can change | In force |
| [D-063](D-063-email-confirmation-required-to-sign-in.md) | 2026-11-29 | Confirming the e-mail address is required before signing in | In force |
| [D-064](D-064-clean-up-starts-off-until-moved-data-checked.md) | 2026-11-29 | A new installation starts with the automatic clean-up off until the moved data is checked | In force |
| [D-065](D-065-activity-records-are-not-anonymised-by-age.md) | 2026-11-29 | Activity records are not anonymised by age: nothing is removed from them after 90 days | In force |
| [D-066](D-066-password-reset-link-confirms-the-address.md) | 2026-11-30 | Using a password-reset link also confirms the e-mail address | In force |
| [D-067](D-067-contact-messages-are-saved.md) | 2026-11-30 | Contact-form messages are saved as well as e-mailed | In force |
| [D-068](D-068-time-zone-setting-works-before-launch.md) | 2026-11-30 | The time zone setting is made to work before launch | In force |
| [D-069](D-069-switched-off-link-allowed-at-the-limit.md) | 2026-11-30 | A switched-off link may be created at the link limit | In force |
| [D-070](D-070-test-copies-follow-live.md) | 2026-11-30 | A test site follows live for anything it has not changed | In force |
| [D-071](D-071-test-copy-unreadable-shows-live-with-banner.md) | 2026-11-30 | A test site that cannot read its own values shows live values with a red warning | In force |
| [D-072](D-072-test-sign-in-offers-live-and-shared.md) | 2026-11-30 | The test sign-in setting offers three choices, including one shared sign-in | In force |
| [D-073](D-073-contact-messages-kept-12-months.md) | 2026-11-30 | Saved contact messages are kept for 12 months | In force |
| [D-074](D-074-checking-page-countdown-with-pause.md) | 2026-11-30 | The short-link checking page keeps its countdown, with a way to stop it | In force |
| [D-075](D-075-breach-response-refused-on-test-sites.md) | 2026-11-30 | The breach response is refused on test sites | In force |
| [D-076](D-076-api-keys-menu-stays-visible.md) | 2026-11-30 | The API Keys menu item stays visible to people with no organisation | In force |
| [D-077](D-077-display-choice-storage.md) | 2026-11-30 | Display choices follow the device, then the server or profile; cookies only after acceptance | In force |
| [D-078](D-078-all-display-modes-before-launch.md) | 2026-11-30 | All the display modes are ready before launch | In force |
| [D-079](D-079-short-sites-follow-the-device-only.md) | 2026-11-30 | g2my.link and lnks.page follow the device settings only | In force |
| [D-080](D-080-link-pages-keep-the-owners-colours.md) | 2026-11-30 | A LinksPage keeps its owner's colours whatever the visitor chose | In force |
| [D-081](D-081-colour-blind-mode-changes-colours.md) | 2026-11-30 | The colour-blind-friendly mode may change brand colours | In force |
| [D-082](D-082-account-display-choice-wins-at-sign-in.md) | 2026-11-30 | At sign-in the account's display choice wins | In force |
| [D-083](D-083-unknown-address-sign-in-failures-keep-the-masked-form.md) | 2026-11-30 | A failed sign-in for an unknown address keeps the disguised e-mail form | In force |
| [D-084](D-084-sign-up-requires-accepting-terms.md) | 2026-11-30 | Creating an account requires a tick box accepting the Terms | In force |
| [D-085](D-085-minimum-age-16.md) | 2026-11-30 | The minimum age to create an account is 16 | In force |
| [D-086](D-086-test-site-limits-are-the-stricter.md) | 2026-11-30 | On a test site, creating things obeys the stricter of the test and live limits | In force |
| [D-087](D-087-only-named-people-use-test-sites.md) | 2026-11-30 | Only named people may use the test sites | In force |
| [D-088](D-088-test-site-access-chosen-per-site.md) | 2026-11-30 | Test-site access is chosen for each test site separately | In force |
| [D-089](D-089-test-site-hand-over-link.md) | 2026-11-30 | Testers sign in once and are handed over to the other test addresses | In force |
| [D-090](D-090-named-peoples-api-keys-work-on-test-sites.md) | 2026-11-30 | API keys of named people work on test sites | In force |
| [D-091](D-091-test-site-files-behind-a-hidden-pass.md) | 2026-11-30 | Plain files on test sites are protected by a hidden pass the web server checks | In force |
| [D-092](D-092-breach-cancels-links-of-erased-accounts.md) | 2026-11-30 | A breach response cancels the organisation question links of erased accounts too | In force |
| [D-093](D-093-forms-and-sign-in-last-24-hours.md) | 2026-11-30 | Forms and idle sign-ins both last 24 hours | In force for forms; sign-in length superseded by D-099 |
| [D-094](D-094-typed-text-is-put-back-after-a-refusal.md) | 2026-11-30 | Typed text is put back after a form is refused for being open too long | In force |
| [D-095](D-095-old-accounts-accept-terms-at-next-sign-in.md) | 2026-11-30 | Accounts that never accepted the Terms are asked at their next sign-in | In force |
| [D-096](D-096-data-download-gains-the-missing-items.md) | 2026-11-30 | The personal data download gains the items it leaves out | In force |
| [D-097](D-097-api-manual-follows-display-modes.md) | 2026-11-30 | The API manual page follows the display modes | In force |
| [D-098](D-098-age-screen-follows-the-visitor.md) | 2026-11-30 | The 18-or-older screen follows the visitor's display settings | In force |
| [D-099](D-099-sign-ins-last-30-days-set-by-global-admin.md) | 2026-11-30 | Sign-ins last 30 days, renewed by use, with the length set by a global administrator | In force |
| [D-100](D-100-keep-me-signed-in-tick-box-unticked.md) | 2026-11-30 | The sign-in page has an unticked "Keep me signed in" box | In force |
| [D-101](D-101-global-admins-have-a-shorter-sign-in.md) | 2026-11-30 | Global administrators have their own, shorter sign-in length | In force |
| [D-102](D-102-old-service-is-live-on-g2my-link.md) | 2026-11-30 | The old service still answers on g2my.link while the new one is installed | In force |
| [D-103](D-103-no-command-line-on-the-host.md) | 2026-11-30 | The host is set up with web tools only | In force; superseded in part by D-128 |
| [D-104](D-104-owners-old-account-is-listed-not-moved.md) | 2026-11-30 | The owner's old account is listed, not merged into the new administrator | In force |
| [D-105](D-105-move-reads-the-old-database-on-the-host.md) | 2026-11-30 | The data move reads the old database already on the host; the export is never uploaded | In force |
| [D-106](D-106-data-downloads-refused-on-test-sites.md) | 2026-12-01 | Personal data downloads are refused on test sites | In force |
| [D-107](D-107-captcha-provider-chooser.md) | 2026-12-01 | A global administrator chooses which anti-robot service is used | In force |
| [D-108](D-108-api-keys-pause-until-terms-accepted.md) | 2026-12-01 | API keys pause until their owner accepts the Terms | In force |
| [D-109](D-109-profile-open-without-accepting.md) | 2026-12-01 | The profile page is open to someone who has not accepted the Terms | In force |
| [D-110](D-110-no-re-ask-on-new-terms-before-launch.md) | 2026-12-01 | A new Terms version asks nobody again, before launch | In force |
| [D-111](D-111-test-sign-in-options-meanings.md) | 2026-12-01 | What the two other test-site sign-in choices do | In force |
| [D-112](D-112-test-sites-use-live-values-for-settings-that-write-shared-records.md) | 2026-12-01 | Test sites use live values for settings that write into shared records | In force |
| [D-113](D-113-left-organisation-removed-if-it-has-no-other-member.md) | 2026-12-01 | A removal answer about an organisation the person has left is still carried out if it has no other member | In force; narrowed by D-115 |
| [D-114](D-114-logs-are-enough-for-unconfirmed-answers.md) | 2026-12-01 | For a removal answer that cannot be tied to an organisation, logs are enough | In force |
| [D-115](D-115-later-member-blocks-an-old-removal.md) | 2026-12-01 | Anyone who has been in the organisation since the answer blocks an old "remove" | In force |
| [D-116](D-116-silence-never-removes-a-left-organisation.md) | 2026-12-01 | Not answering never removes an organisation the person has left | In force |
| [D-117](D-117-new-checks-block-after-first-clean-run.md) | 2026-12-01 | New automatic checks block merges once they have run cleanly | In force |
| [D-118](D-118-checks-may-contact-osv-and-semgrep.md) | 2026-12-01 | Two checks may contact osv.dev and semgrep.dev | In force |
| [D-119](D-119-a-later-joiner-blocks-removal-by-silence.md) | 2026-12-01 | Anyone joining since the question blocks removal by silence | In force |
| [D-120](D-120-leaked-passwords-refused-before-launch.md) | 2026-12-01 | New passwords are checked against known leaked passwords before launch | In force |
| [D-121](D-121-install-upgrade-wizard-and-update-checker.md) | 2026-12-01 | One wizard for install and upgrade, and updates from the dashboard | In force |
| [D-122](D-122-wizard-and-updater-before-launch.md) | 2026-12-01 | Both the wizard and the updater are built before launch | In force |
| [D-123](D-123-updates-from-github-first-updater-later.md) | 2026-12-01 | Updates come from signed GitHub releases first, MWBM Updater later | In force |
| [D-124](D-124-github-upload-and-install-button-by-setting.md) | 2026-12-01 | The GitHub upload stays; the install button is off until switched on | In force |
| [D-125](D-125-release-key-held-by-github-first.md) | 2026-12-01 | The release signing key is held by GitHub first, later by the owner | In force |
| [D-126](D-126-upgrade-backups-kept-seven-days.md) | 2026-12-01 | The wizard keeps upgrade backups on the host for 7 days | In force |
| [D-127](D-127-stopped-upgrade-reopens-after-30-minutes.md) | 2026-12-01 | A stopped upgrade reopens the site after 30 minutes | In force |
| [D-128](D-128-wizard-does-the-old-data-move.md) | 2026-12-01 | The wizard moves the old data, with the hand method as a back-up | In force |
| [D-129](D-129-add-only-changes-wait-for-an-administrator.md) | 2026-12-01 | Add-only database changes wait for an administrator, with a banner | In force |
| [D-130](D-130-expired-staff-access-keeps-the-sign-in.md) | 2026-12-01 | When staff access expires the person stays signed in as an ordinary account | In force |
| [D-131](D-131-wizard-reads-old-database-live.md) | 2026-12-08 | The wizard reads the old database live, even on another server, through a temporary copy | In force |
| [D-132](D-132-copy-route-encrypts-the-new-server-link.md) | 2026-12-09 | The command-line copy route encrypts its link to the new database by default | In force |
| [D-133](D-133-build-the-wizard-before-the-import-screen.md) | 2026-12-09 | The new setup wizard is built first; the live-import screen goes into it | In force |
| [D-134](D-134-old-data-import-first-install-or-global-admin.md) | 2026-12-09 | The old-data import runs only on a first install, or for a global administrator who has typed their password again | In force |
| [D-135](D-135-import-gate-first-install-and-password-window.md) | 2026-12-09 | What "first install" means for the import gate, and how long a typed password lasts | In force |
| [D-136](D-136-codex-review-only-before-a-new-version.md) | 2026-12-13 | The Codex review is done when a new version is ready to upload and put in place | In force |
| [D-137](D-137-wizard-lockout-never-keeps-the-owner-out.md) | 2026-12-13 | Wrong guesses by a stranger never keep the owner out of the setup wizard | In force |
| [D-138](D-138-old-default-organisation-joins-the-new-one.md) | 2026-12-13 | The old system's [default] organisation joins the new [default] organisation | In force |
| [D-139](D-139-build-numbers-count-up-for-ever.md) | 2026-12-14 | Build numbers count up for ever and are never reset | In force |
| [D-140](D-140-ownerless-organisation-links-go-to-its-administrator.md) | 2026-12-14 | Moved links with an organisation but no person go to that organisation's administrator | In force |
| [D-141](D-141-site-stays-closed-until-the-import-check-passes.md) | 2026-12-14 | Finishing set-up does not open the site while an import has not passed its check | In force |
| [D-142](D-142-private-repository-free-security-tools-only.md) | 2026-12-14 | The repository stays private and uses free security tools only | In force; "stays private" superseded by D-153, "no CodeQL workflow" by D-167 |
| [D-143](D-143-dependabot-pull-requests-merge-themselves.md) | 2026-12-14 | Dependabot update pull requests merge themselves on all four branches once every check has passed | In force |
| [D-144](D-144-a-later-administrator-takes-over-unedited-links.md) | 2026-12-14 | An administrator who arrives on a later run takes over the unedited links | In force |
| [D-145](D-145-github-security-trial-is-switched-on.md) | 2026-12-14 | GitHub's paid security features are used during a 30-day trial | In force |
| [D-146](D-146-one-update-pull-request-per-target-branch.md) | 2026-12-14 | Dependency and security updates make one pull request per target branch | In force |
| [D-147](D-147-upload-workflow-updates-merge-themselves-too.md) | 2026-12-14 | Dependabot updates that touch the upload workflow merge themselves like any other | In force |
| [D-148](D-148-security-automation-reaches-main-then-the-other-three.md) | 2026-12-14 | The security automation goes to main first, then to the other three branches | In force |
| [D-149](D-149-owner-creates-the-access-key-for-self-merging.md) | 2026-12-14 | The owner creates the access key for self-merging updates | In force |
| [D-150](D-150-beta-gets-the-workflow-check.md) | 2026-12-14 | beta gets the workflow-file check so its updates can merge themselves | In force |
| [D-151](D-151-the-api-manual-is-rebuilt-on-redoc-3.md) | 2026-12-14 | The API reference manual is rebuilt on Redoc 3 | In force; narrowed by D-162 |
| [D-152](D-152-the-api-manual-asks-nothing-of-other-companies.md) | 2026-12-14 | The API manual has no outside menu and fetches no outside logo | In force |
| [D-153](D-153-the-repository-stays-public.md) | 2026-12-15 | The repository stays public (replaces the "private" part of D-142) | In force; see D-167 |
| [D-154](D-154-public-for-now-owner-makes-it-private-later.md) | 2026-12-15 | Public for now; the owner will make it private later | In force |
| [D-155](D-155-font-awesome-and-geolite2-licences-accepted.md) | 2026-12-15 | Font Awesome Free and MaxMind GeoLite2 are accepted, with credits | In force |
| [D-156](D-156-old-code-comments-per-group-of-lines.md) | 2026-12-15 | Old code gets a comment on every group of lines, not every line (replaces that part of D-053) | In force |
| [D-157](D-157-keep-the-writing-style-check.md) | 2026-12-16 | The writing-style check stays on as a zero-problems gate | In force |
| [D-158](D-158-after-the-security-trial-keep-what-stays-free.md) | 2026-12-16 | After the 30-day security trial, keep only what stays free | In force |
| [D-159](D-159-start-sessions-only-where-needed.md) | 2026-12-16 | Pages on go2my.link start a session only when they need one | In force; narrowed by D-161 |
| [D-160](D-160-save-a-keep-answer-sent-without-its-organisation.md) | 2026-12-16 | A "keep" answer sent without its organisation is saved against the current one (changes part of D-040) | In force |
| [D-161](D-161-sessions-in-the-database-later-and-369-scope.md) | 2026-12-16 | Sessions move into the database later; #369 keeps the home page session and leaves the other two sites | In force; narrows D-159 |
| [D-162](D-162-the-test-console-is-rebuilt-with-a-fixed-dompurify.md) | 2026-12-23 | The test console is built by us with a fixed DOMPurify, until an official release has one | In force; narrows D-151 |
| [D-163](D-163-our-own-apps-connect-through-their-servers-first.md) | 2026-12-23 | Our own apps connect through their own servers first, CueRCode first, all treated the same | In force |
| [D-164](D-164-keep-todays-api-request-limits.md) | 2026-12-23 | The API request limits stay as they are | In force; narrowed by D-169 |
| [D-165](D-165-apps-may-erase-links-with-their-own-permission.md) | 2026-12-23 | Apps may erase links, with a permission of its own | In force |
| [D-166](D-166-check-link-destinations-with-google-web-risk.md) | 2026-12-23 | Link destinations are checked with Google Web Risk | In force |
| [D-167](D-167-add-a-codeql-workflow-while-public.md) | 2026-12-23 | A CodeQL workflow is added, and runs only while the repository is public | In force |
| [D-168](D-168-api-says-try-again-when-the-plan-cannot-be-read.md) | 2026-12-23 | The API says "try again" when a plan cannot be read | In force |
| [D-169](D-169-enterprise-gets-75000-requests-a-day.md) | 2026-12-23 | Enterprise gets 75,000 API requests a day | In force; narrows D-164 |
| [D-170](D-170-erasing-a-link-through-the-api.md) | 2026-12-24 | An app may erase only links made through the API, and never one staff have blocked | In force |
| [D-171](D-171-strangers-do-not-keep-the-owner-locked-out.md) | 2026-12-24 | Strangers' wrong passwords do not keep the owner locked out (applied from D-137; no question asked) | In force |
| [D-172](D-172-emergency-access.md) | 2026-12-24 | Emergency access: the reset link may be shown on screen after the server-file code; no outsiders as organisation administrators yet; a second-administrator page is its own issue | In force |
| [D-173](D-173-global-administrator-page.md) | 2026-12-24 | A staff page adds and removes global administrators; a removal always leaves another one who can sign in, and the only one's own erasure is held | In force |
| [D-174](D-174-a-limit-on-links-one-api-key-may-make.md) | 2026-12-24 | One API key may make at most 1,000 links an hour; the number can be changed or the limit switched off | In force |
| [D-175](D-175-next-pull-request-after-all-pre-launch-building.md) | 2027-01-02 | The next pull request into alpha waits until all pre-launch building is done | In force |
| [D-176](D-176-dangerous-link-check-on-at-launch.md) | 2027-01-02 | The dangerous-link check is built and switched on for launch, sending addresses to Google | In force |
| [D-177](D-177-make-the-api-count-faster-then-make-the-limit-exact.md) | 2027-01-02 | Make the API's 24-hour count faster, then add the exact daily limit | In force |
| [D-178](D-178-rehearse-the-wizard-no-by-hand-install.md) | 2027-01-02 | No by-hand install route: the owner rehearses the setup wizard on a test copy | In force |
