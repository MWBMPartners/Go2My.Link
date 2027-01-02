# 🔐 Personal-data inventory

**Issue:** #338 ([D-054](../decisions/D-054-remaining-standards-gaps-before-launch.md)).
**Standard:** `.llm-rules/standards/B05-privacy.md`.
**Written:** 2026-11-29, from the code at commit `d733d00`.

This lists the personal data the code keeps or sends. It is **not legal advice**.

- Every "proposed basis" is a suggestion that **needs the owner's legal review** ([D-014](../decisions/D-014-legal-review-before-launch.md)).
- The questions for the legal reviewer, one box each, are in [../LEGAL_REVIEW.md](../LEGAL_REVIEW.md) (#322).
- It comes from reading the code and seed files. Nothing was run against a live server, database or browser.
- "Default" means the value the seed files set. A live database may differ.
- Update this file in the same change as anything that alters what is collected, sent, kept or erased.

## 1. Read this first: what deletes data at the default settings

| Clean-up | Default | Effect |
| --- | --- | --- |
| Account erasure job | **Off**: `cron.enabled` = 0, `gdpr.deletion_job_enabled` = 0, `gdpr.deletion_job_dry_run` = 1 | **No account is ever erased.** Only this job erases; no screen does it. Going live also needs `gdpr.deletion_job_actor_uid` |
| Retention job | **Off**: `retention.enforcement_enabled` = 0 | No IP addresses blanked; **expired export files stay on disk** |
| Activity-log purge | **Off**: `retention.activity_log_purge_days` = 0 | Activity rows are kept for ever |
| Old fault records, invitations, consent choices (#346, [D-062](../decisions/D-062-retention-periods-configurable.md)) | Part of the retention job, so **off** until it is switched on. Periods: 90 days, 30 days after expiry, 6 years; 0 = never | Once on, those rows are deleted |
| Sessions | On (1 in 100 page requests, live copy only) | Deleted once expired, or 30 days after being switched off |
| API request log | On (1 in 100 API calls, live copy only) | Deleted after 30 days |
| Form-attempt hashes | On | Deleted after 1 day, when a form is next used or a clean-up runs |
| Usage events (no personal detail) | Logging off; 90-day pruning exists | |

- No code or workflow in this repository **calls** the timed-job address (`admin.go2my.link/cron`). The choice of caller ([D-008](../decisions/D-008-timed-jobs-trigger-configurable.md)) is not built.
- A smaller clean-up also runs by chance on page requests (about 1 in 500). With enforcement on it deletes exports, the three kinds of old record (#346) and old contact messages (#352) and blanks activity rows if a period is set, but never purges. It never erases accounts.
- Only a copy marked `live` runs clean-ups.

## 2. Regions and laws

| Short name | Laws |
| --- | --- |
| **All** | UK GDPR, Data Protection Act 2018, EU GDPR, and (if their conditions are met) California CCPA/CPRA, Brazil LGPD, Canada PIPEDA, Australia Privacy Act and other local laws. Where they differ, meet the strictest (B5 point 1) |
| **+Cookies** | All, plus UK PECR and EU ePrivacy rules for anything stored on or read from the visitor's device |
| **+Children** | All, plus US COPPA and children's design codes, if children are likely to use the service |

The services are public, so any region can be served. Whether each law actually applies is a lawyer's question.

## 3. Data kept in the database

"Basis" is a **proposal only; needs legal review**. C = contract, LI = legitimate interests, LO = legal obligation, Con = consent. "Erasure" means account erasure (section 7).

### 3.1 Accounts and sign-in

| What and why | Basis | Where | Who receives it | Kept, and what deletes it | On erasure | Laws |
| --- | --- | --- | --- | --- | --- | --- |
| Name, display name, e-mail, made-up username, time zone, language, role: running the account | C | `tblUsers` (`firstName`, `lastName`, `displayName`, `email`, `username`, `timezone`, `locale`, `role`, `avatarPath`, `passwordChangedAt`) | Host; the person's organisation (members list shows name, e-mail, last sign-in); staff link screen shows owner name and e-mail | Until erasure. Nothing else deletes it, including unused or unconfirmed accounts | Replaced with placeholders; row stays | All |
| Display choice (colour scheme, contrast, colours, movement), saved by the person on the Display settings page (#354). Stored whatever the cookie choice and with Do Not Track or GPC; said in Privacy §2.1 and §2.5 and the Cookie Policy (#367) | C (review) | `tblUsers.displayPrefs` | Host | Until changed or erasure | Emptied | All |
| Date and time the Terms were accepted, and the version: at sign-up (#355, D-084), or for installer-made, moved and older accounts when they tick both boxes at their next sign-in (#365, D-095). The age confirmation (16 or over, D-085) is required but not stored separately; no date of birth is asked. An acceptance at the next sign-in is also written to the activity log (`logAction` `terms`, `logStatus` `accepted`, with the version), under that log's own rules | C / LO (review) | `tblUsers.termsAcceptedAt`, `termsVersion`; `tblActivityLog` (#365) | Host; the person (in their export) | Until erasure. Empty for installer-made, moved and older accounts until they accept | Emptied (review: whether proof of acceptance should be kept) | All |
| Password (Argon2id, or bcrypt if unavailable), e-mail-confirm and reset tokens (hashed) | C | `tblUsers.passwordHash`, `emailVerifyToken`, `passwordResetToken` and expiry columns | Host | Until replaced or used | Cleared | All |
| Last sign-in time and **full IP**, failed-attempt count, lock time: security | LI | `tblUsers.lastLoginAt`, `lastLoginIP`, `failedLoginAttempts`, `lockedUntil` | Host | **Nothing deletes it**; overwritten at next sign-in | Cleared | All |
| Test-site access: which test copies (alpha, beta, release-candidate) an account may use, who added it and when; one-time sign-in hand-overs between a test copy's addresses (fingerprint only, about a minute, used once): keeping the test copies, which work on live data, to named people (#357, [D-087](../decisions/D-087-only-named-people-use-test-sites.md)) | LI | `tblTestCopyAccess`, `tblTestCopyHandOvers` | Host; global administrators (`/staff/test-access`). Included in the account's export | Names until a global administrator removes them; hand-overs deleted by the timed clean-up a day after they expire | Names and hand-overs deleted; where the person added someone else, that name stays without their account number | All |
| Sessions: hashed token, **full IP**, browser string, device summary, times, the copy of the site it was made on and whether "Keep me signed in" was ticked (#368): sign-in security, new-sign-in alerts, keeping a ticked sign-in | C / LI | `tblUserSessions` | Host; the person (IP shown part-hidden; full in their export) | Unticked: 24 hours after signing in. Ticked: 30 days after the last use (`security.signin_lifetime_days`), renewed by use; global administrators 24 hours (`security.signin_lifetime_admin_hours`). Deleted by session clean-up once expired | Rows deleted | All |
| Staff notes and suspension reason | LI | `tblUsers.userNotes`, `suspendedReason` | Staff, host. Moved accounts carry old notes | Until erasure | Cleared | All |
| Account types and who granted them | C / LI | `tblUserAccountTypes` (`userUID`, `grantedByUserUID`) | Host | Nothing | **Not touched**; still points at the emptied account | All |
| Social sign-in, passkeys, two-step codes | None yet | `tblUserSocialLogins`, `tblUserPassKeys`, `tblUsers.twoFactor*` | I found no code that writes them | Not applicable | Deleted or cleared | All |

### 3.2 Organisations and teams

| What and why | Basis | Where | Who receives it | Kept, and what deletes it | On erasure | Laws |
| --- | --- | --- | --- | --- | --- | --- |
| Organisation name, description, web addresses, logo path, notes (personal when it is one person's) | C | `tblOrganisations`, `tblOrgShortDomains`, `tblOrgDomains` (old) | Host; members; domain names to DNS | Until removed | Only for a sole member: removed or kept as chosen ([D-031](../decisions/D-031-sole-member-organisation-choice.md), [D-040](../decisions/D-040-org-choice-asked-later.md)). Blocked domain row remains | All |
| Invitations: invitee's **e-mail** (may not be a user), role, inviter, hashed token | LI | `tblOrgInvitations` | Host; organisation admins; invitee by e-mail | Not accepted (lapsed, expired, cancelled): deleted by the retention job `retention.dead_invitation_days` (30) after the expiry date; the cancelling date is not recorded. **Accepted rows: nothing deletes them** except removal of their organisation or inviter. The e-mail is also in the activity log, with no time limit | Rows to the erased person's e-mail deleted; ones they sent stay | All |
| Plan overrides: who made them | LI | `tblOrgFeatureOverrides.createdByUserUID` | Host | Nothing | Not touched | All |
| Payments and subscriptions | Not built | `tblSubscriptions`, `tblPayments` | I found no code that writes them | Not applicable | Not handled | All |

### 3.3 Links, LinksPages and published content

| What and why | Basis | Where | Who receives it | Kept, and what deletes it | On erasure | Laws |
| --- | --- | --- | --- | --- | --- | --- |
| Short links: destination (may contain personal data), title, notes, dates, creator, API key used, click count, last click | C | `tblShortURLs` | Anyone with the link or its information page; team; staff | No row is ever deleted. An app holding `urls:erase` can have a link it made through the API **erased**: everything in this column goes (and its tag names, when no other link uses them) except the code, organisation, dates, how it was made and the click count ([D-170](../decisions/D-170-erasing-a-link-through-the-api.md), #447) | Own links: switched off or kept for the chosen period; creator, title, notes removed; **destination kept** ([D-030](../decisions/D-030-erased-link-addresses-kept.md)). Team links stay ([D-022](../decisions/D-022-team-links-stay-with-team.md)) | All |
| Record of an erased link: code, organisation, key number, the key owner's account number, the app's own reference (must not be personal data), request id, when: proving the request was met and keeping the daily limit | LI / legal duty (needs review) | `tblLinkErasures` | Host | Kept; no job deletes it | **Kept** (numbers only; no name or address) | All |
| Staff blocks: which staff member and their free-text reason | LI | `tblShortURLs.staffDisabledByUserUID`, `staffDisableReason` | Staff, host | Nothing | Not touched | All |
| LinksPage: title, bio, avatar address, social links, link items, custom HTML/CSS; may reveal sensitive things (including adult content) | C; **sensitive categories need legal review** | `tblLinksPages`, `tblLinksPageItems` | **The public** once published | Until the owner deletes it | Pages deleted (items go with them) | +Children |
| Daily click totals: organisation, code, date, count | LI | `tblDailyClickCounts` | Link owners | Kept for ever, an erased link's included. No visitor detail | Not touched | All |

### 3.4 Logs about visitors and users

| What and why | Basis | Where | Who receives it | Kept, and what deletes it | On erasure | Laws |
| --- | --- | --- | --- | --- | --- | --- |
| Contact form messages: name, e-mail, subject, text, time, whether e-mailed, live or test copy, who marked it handled. **No IP address or browser details** in this table (the separate `contact_form` and `send_email` activity records have them: see the next rows): answering enquiries (#352, [D-067](../decisions/D-067-contact-messages-are-saved.md)) | LI / C | `tblContactMessages` | Host; global administrators. Included in the export of an account with that confirmed address | Retention job after `retention.contact_message_months` (12, 0 = never; [D-073](../decisions/D-073-contact-messages-kept-12-months.md)); deleted by a global administrator | Rows from the exact confirmed address deleted. A person without an account must ask | All |
| **Contact form activity records**, made when a message passes the checks, whether or not the e-mail or the save works: `contact_form` (the message being sent) and, normally, `send_email` (the e-mail to our team, written by `web/_functions/email.php`; not written if the e-mail cannot be built). Between them: time, full IP, browser string and parsed browser/system/device, referring page, our host and page address, account number if signed in, outcome of the e-mail, whether a subject was given and whether a copy was saved; `send_email` also holds the team address (masked), the template name and an AMP flag. No name, e-mail address, subject or message put in it. Neither is made with activity logging off, with DNT/GPC while `analytics.respect_dnt` is on, or with `compliance.always_assume_dnt` on. Said in Privacy §2.7 (#367) | LI (review) | `tblActivityLog` | Host | As the activity log (next row): no time limit with the starting settings | As the activity log, where it carries the account number | All |
| **Activity log**: clicks, LinksPage views, sign-ins, changes, e-mails sent. Full IP, browser string and parsed browser/system/device, referring page, request path, host, account, organisation, destination, QR scan, free-form data (e-mail addresses masked since #347; older and moved rows hold them in full). Statistics and security. The IP address in the password change and reset records also decides whether a connection is trusted at sign-in (#455, [D-171](../decisions/D-171-strangers-do-not-keep-the-owner-locked-out.md)) | LI; Con may be required for click statistics | `tblActivityLog` | Host. Link owners see totals, referrers, countries, browsers and a count of distinct IPs (screen, CSV, API), not raw rows | With enforcement on, after 90 days **only** `ipAddress` and `requestUserAgent` are blanked. Referrer, parsed browser, place, account and e-mails in `logData` stay. Rows go only by the purge (off) | Identity fields removed (clicks made while signed in keep country, place, browser and system names and referrer for the link owner), e-mail, or its masked form, replaced with `[erased]`, staff and membership audit rows keep the account number; moved old rows cleaned ([D-038](../decisions/D-038-erasure-cleans-moved-history.md)) | All |
| Country, region, city of a click (local MaxMind file; no IP sent out) | LI / Con | `countryCode`, `regionCode`, `cityName` | Country shown to owners on paid plans | **Off** (`analytics.geolocation_enabled` = 0). The bundled lookup is a country file. As activity log | Kept on click rows; cleared on the person's other rows | All |
| Campaign tags and ad click IDs (`utm_*`, `gclid`, `fbclid`, `msclkid`) | Con likely | `logData.trackingParams` (not redacted) | Link owners if reported | **Off** by default. As activity log | As activity log | +Cookies |
| **Error log**: message, trace, request address, selected headers, full IP, account | LI | `tblErrorLog` | Host | Retention job, after `retention.error_log_days` (90) | Own rows stripped; e-mail mentions replaced | All |
| **API request log**: address called, IP, browser string, request body (secret-named fields removed), key, request id (random, also sent in the reply) | C / LI | `tblAPIRequestLog` | Host | 30 days | IP and browser blanked; body blanked only for keys deleted as the person's own | All |
| Safe retries of API creates (#440): key, fingerprints of the `Idempotency-Key` value and of the request (not the values themselves), outcome, and for a success the reply, which holds short codes, short addresses and a single create's destination address: so a repeated call does not make a second link | C | `tblAPIIdempotency` | Host; sent again to the same key on a repeat | The stored reply is emptied after 24 hours (timed job, and when the name is used again), and when its link is erased. The rows are kept and no job deletes them | Stored replies emptied for every key of the account; the rows (numbers and fingerprints) are kept | All |
| API keys: hash, prefix, name, permissions, last use, and when and by whom a key was withdrawn (#438) | C | `tblAPIKeys` | Host; owner | Until removed. Refused, but not changed, while the owner must set a new password (#344). The account number of who withdrew a key is emptied if that account is removed | Own deleted; organisation's switched off, dated as withdrawn and renamed | All |
| Records of making and withdrawing an API key: account number of who did it, IP and browser details, the key's number, first characters, name, permissions and expiry; never the key or its hash (#438) | LI (review) | `tblActivityLog` (`api_key_created`, `api_key_revoked`), kept whatever the logging and Do Not Track settings say | Host | As the activity log: no time limit with the starting settings | As the activity log, and the key's name replaced | All |
| E-mail about a key made or withdrawn: who did it (user name), organisation, the key's name, first characters, permissions and expiry; never the key (#438) | LI (review) | Not stored; handed to the mail system | The organisation's active administrators; for the shared `[default]` organisation only the key's owner | Each mailbox's own | Not reachable | All |
| Form attempts: keyed hash of IP, form, time (sign-up, contact, reset, failed sign-in, home-page link; also, under `log_...` keys, the hourly cap on security records, #348). Under the `login_known`, `login_known_day` and `login_account` keys (#455) the hash is instead of the account number and its stored password hash (and, under `login_known`, the IP address), so wrong passwords can be counted per account | LI | `tblFormAttempts` | Host | About 1 day | Not linked to an account, except the `login_...` rows, which the site can match to one while the password is unchanged | All |
| **Upgrade ledger** (#383): one row per set-up or upgrade step: step name, file name, file checksum, status, times, statement count, a short cleaned sentence (quoted pieces, e-mail and IP addresses masked), how it was started, copy name, code version, and the **account number** of the administrator who ran it (a number, no name). Showing what was applied to this database | LI | `tblUpgradeLedger` | Host; administrators | Until removed by hand; no job deletes it | The account number is **kept** (no foreign key; a number only, like other audit account numbers) | All |
| **Upgrade run lock** (#383): one row per upgrade run: status, times, a hash of the run's secret, how it was started, copy name, code versions and the **account number** of the administrator who started it | LI | `tblUpgradeRuns` | Host; administrators | Until removed by hand; no job deletes it | The account number is **kept** (a number only) | All |

**Do Not Track and Global Privacy Control.** With either signal (`analytics.respect_dnt` = 1), most activity rows are not written and clicks go to the daily total. Security and staff records are still written (the list is `g2ml_activitySecurityRecords()` in `web/_functions/activity_logger.php`), with the IP address but without referring page, browser details, location or query string (#343). Security records are also written, cut down the same way, when `analytics.log_activity` is 0; setting `compliance.always_assume_dnt` to 1 treats everybody as not tracked (#348). They include failed sign-ins (an address with no account is stored masked for visitors who are tracked, and left out otherwise), refused security tokens, reached form limits, signing out other devices and data export requests. Repeatable ones are capped at 10 an hour per network address and kind. A bad token on the LinksPage age check is deliberately not a security record, as that would tie an IP address to an adult page; for a tracked visitor with logging on it is still an ordinary activity row. Public API refusals are in the API request log, not here. Sessions, error log, API log, consent records and form hashes are still written. See section 8, point 3.

**Masking.** Secrets in web addresses and text are redacted before logging. Since #347 every e-mail address written to the activity log, the error log table or the server error log is replaced by `[email:<first unaccented letter or digit, if any>***(at)<domain>:<code>]`. The code is a keyed hash (made with `ENCRYPTION_KEY_SECONDARY`) that erasure uses to find that one person's records; it is still personal data. Without a usable key (unset, blank or the example text) the code is `nocode`: erasure cleans records it finds by account number, but a signed-out record naming a person only by address stays until the usual clean-up. **Not masked:** rows written before this change or moved from the old system (they are not rewritten), the API request log's stored request body, and lines PHP or the host write themselves. The breach tool's own log file holds no address by design (B5 point 9).

### 3.5 Consent, rights requests and moved data

| What and why | Basis | Where | Who receives it | Kept, and what deletes it | On erasure | Laws |
| --- | --- | --- | --- | --- | --- | --- |
| Consent choices: account or session ID, category, yes/no, **full IP**, browser, guessed region (from browser language), version, expiry: proof of consent | LO | `tblConsentRecords` | Host; person (history and export, without IP) | Retention job, after `retention.consent_record_years` (6), **even a person's only or latest choice**; the choice is then unknown. A note of each choice may stay in the activity log | IP, browser, session ID removed; rows stay. Anonymous rows are never matched | +Cookies |
| Rights requests: account, type, reason, choices (with the organisation an organisation answer is about, and one left but asked to be removed, #379, D-113), staff notes, export file path | LO | `tblDataDeletionRequests` | Host; staff | **Nothing deletes rows** | Reason cleared; row stays; `adminNotes` not cleared | All |
| Old-service import: accounts, organisations, links, activity history copied exactly ([D-018](../decisions/D-018-old-history-copied-exactly.md)), including old IPs (also as the hex text `logReqIPHex`), usernames, old keys and the old request data (`logReqData`, in `tblActivityLog.logData`; replaced with `[erased]` when the person is erased, as are `logReqIPHex` and the old key; none of the three is touched by the optional anonymising age clean-up, which never looks inside `logData`; it may hold sign-in details or keys, so the check before the move counts the rows with password-like words and the owner must accept that count, never seeing a value) | As the target table; **lawful re-use needs review** | New tables, plus `tblLegacyImportMap` (hashed old username) and `tblLegacyImportSkipped` | Host | As target tables. The retention clean-up applies once on | Cleaned in the new tables only | All |
| **Old database** `mwtools_mwlink`, which the migration notes say holds **plain-text passwords** | Needs review | Outside the new schema | Host; the owner's local export ([D-010](../decisions/D-010-old-data-export.md)) | **No code deletes it.** [D-015](../decisions/D-015-old-database-password.md) retires it after the move | Not touched | All |

## 4. Cookies and browser storage

The list the public pages print is `web/_functions/browser_storage.php` (#349). `tests/unit/browser_storage_test.php` compares it with the code. Change both with this table.

| Name | What it holds and why | Lasts | Addresses | Set when | Basis (review) |
| --- | --- | --- | --- | --- | --- |
| `G2ML_SESSION` (test copies `G2ML_SESSION_ALPHA`, `_BETA`, `_RC`) | Random session ID. HttpOnly, SameSite=Lax, Secure on live | Until the browser closes; deleted at sign-out (a new one holds a display choice if needed) | Live go2my.link and its subdomains share `.go2my.link`; otherwise that address only | On go2my.link only when a page has a form, when a person signs in, or when a language or display choice is held without optional cookies (#369, D-159); on g2my.link redirects, lnks.page and the dashboard, every request. Never the programming interface | Strictly necessary; doubtful for redirects |
| `G2ML_SIGNIN` (test copies `G2ML_SIGNIN_ALPHA`, `_BETA`, `_RC`) | The random sign-in token whose SHA-256 is in `tblUserSessions`; keeps a ticked sign-in after the browser closes (#368, D-100). HttpOnly, SameSite=Lax, Secure on live | 30 days after the last use (renewed at most once a day); global administrators 24 hours; deleted at sign-out and whenever its sign-in is refused | As the session cookie | Only when "Keep me signed in" is ticked at sign-in, on the main site or dashboard | Strictly necessary as asked for by the person (review: question 26 below) |
| `g2ml_consent` (test copies add `_alpha`, `_beta`, `_rc`) | The cookie answers and policy version. Readable by scripts | `compliance.consent_expiry_days`, default 365 days | As the session cookie | When a choice is made | Strictly necessary (review) |
| `G2ML_TEST_PASS_ALPHA`, `_BETA`, `_RC` (test copies only) | A random code, the same for everyone the copy lets in, renewed on every upload: lets the web server send pictures, styles and scripts only to people allowed to use the test copy (#357). Never set on the live site | Until the browser closes | That test address only | When someone allowed to use a test copy opens one of its pages; removed when the copy refuses them | Strictly necessary |
| `g2ml_agegate` | Signed expiry time, no birth date. HttpOnly, Secure | 24 hours | That address only | After confirming on an age-gated LinksPage | Strictly necessary (review) |
| `g2ml_theme` (test copies add `_alpha`, `_beta`, `_rc`) | Display choice. HttpOnly | 365 days from last set; deleted on refusal | As the session cookie; g2my.link and lnks.page never set it | Only while optional cookies are allowed: choice saved, cookies accepted after choosing, or sign-out | Functional |
| `g2ml_locale` | Language. Readable by scripts, Secure | 30 days from the latest page; deleted on refusal | That address only | Only while optional cookies are allowed (#345) | Functional |
| `go2mylink-v5`, `go2mylink-admin-v5` (service worker caches) | The site's own offline page, style sheet, script, icons and manifest; no visited pages | Until replaced or cleared | Main site; dashboard | Registered by the shared page header. Not covered by the cookie choice | Functional (review) |
| `g2ml-theme` (local storage) | Theme saved by earlier releases | Until a page removes it | | **No longer written** (#354); only deleted | None |
| `PHPSESSID` (installer; PHP's default name unless the host changes it) | Installer's session | Host default | The installing address | Only on a site not yet installed. **Not in the public policies** | Operator only |
| `g2ml_setup` (setup wizard, #383) | The setup wizard's own session: which way the person came in, the account number and name for a signed-in global administrator, and the form code | Ends 30 minutes after the last action, 8 hours at most; stored in the copy's `_sessions/setup/` | The person installing, upgrading or repairing | Only on `admin.go2my.link/setup/`. **Not in the public policies** | Operator only |
| `_auth_keys/.setup_attempts` (setup wizard, #383) | Wrong sign-in passwords and codes: the time and a keyed hash of the connection's address (never the address itself; the file does not show it, but somebody holding this file, which also holds the key, could work it out) | A wrong password is forgotten after a day, a wrong code after an hour | The setup wizard's sign-in | Server file only | Operator only |
| `_auth_keys/.setup_recovery_token` (setup wizard, #383, #456) | One random code. No personal data | Removed when used; stops working after 60 minutes | Repairing the site, or restoring an administrator | Server file only | Operator only |
| `g2ml_old_source_key` (setup wizard, #389) | One random key. It opens the old database's password, which the server holds only encrypted in the wizard's session. HttpOnly, Secure, SameSite=Strict | Until the browser closes; removed by "Forget the old password", at sign-out and when the move is finished | The person bringing the old data across | Only on `admin.go2my.link/setup/`, after testing the old database. **Not in the public policies** | Operator only |
| `_auth_keys/.update_reauth` and `.update_reauth.lock` (#384, #462, #463) | For any account whose password was typed wrongly on a page that asks for it again (change password, delete account, the staff pages): the **account number**, how many wrong ones, when the last was and until when it is refused. Never a password. The lock file is empty | A row is dropped when the file is next written after its lock has ended and its last wrong password is 15 minutes old. A right password drops the account's row at once. Until something writes the file, old rows stay. Erasure does not touch it | The pages that ask for the password again, to stop guessing | Server file only (`0600`) | Strictly necessary for security; not in the public policies (review) |
| `_auth_keys/.old_source_tries` (setup wizard, #389) | The times of recent tries to connect to the old database; no address and no name | Old entries are dropped as new tries are made | The old-data stage | Server file only | Operator only |
| `_auth_keys/.old_import_state.json` (setup wizard, #389) | Where the old-data move has got to, with the old database's server address, port, name and user name. **Never the password** | The connection details are removed when the move is finished or the copy is thrown away | The old-data stage | Server file only | Operator only |
| `lnkspage-v3` | `Lnks.page/public_html/sw.js` exists but **no page registers it**. Not in the public policies | | | Never by current code | None |

"Optional cookies are allowed" means: the visitor accepted them, or the banner is switched off and nothing was refused; never with DNT/GPC (unless `analytics.respect_dnt` is switched off).

The server-side session holds the sign-in details (e-mail, name, role, organisation), security tokens and consent cache, and a display choice: the account's saved one while signed in, one made without accepting optional cookies, or one kept after sign-out (used until the browser closes). All are in **+Cookies**.

Since #337 ([D-093](../decisions/D-093-forms-and-sign-in-last-24-hours.md)) the main site and the dashboard keep each copy's session files in its own folder, `<copy>/_sessions/`, outside every web folder, and PHP deletes a file there once it has not been used for 25 hours (a form token's 24 hours plus one). g2my.link and lnks.page keep the host's own (short) session lifetime. If the host refuses those settings, the server's log says so and the host's own times apply until the owner sets them (docs/DEPLOYMENT.md, "Session storage"). Calls to the programming interface (`api/v1`) keep the host's own times too. Text kept to put back into a form after a sign-in ran out is offered for one hour at most, but stays in the session file until the session is next used or the file is removed (up to 25 idle hours). Not yet checked on the live server.

**Typed form values after a sign-in ran out** ([D-094](../decisions/D-094-typed-text-is-put-back-after-a-refusal.md), `web/_functions/form_refill.php`). When a dashboard form is sent just after the person's sign-in has run out, what they typed in it (never passwords, security tokens, card numbers, keys or secrets, and at most 256 KB) is kept in that browser's session file so it can be put back after they sign in again. Purpose: not losing their work (WCAG 2.2 criteria 2.2.1 and 3.3.7); basis C. Kept for at most **one hour**, and removed earlier when it is put back, when a different account signs in in that browser, or at sign-out. A session not used again is deleted with its file after 25 hours. It is shown only to the same account, at the same page address, and only when the form was sent from our own site. Not encrypted beyond the session file itself, which already holds the sign-in details. A form refused while the person is still signed in (or signed out throughout) is filled in again from the request itself; nothing is kept for that. Not in the export, and not reached by erasure (like the rest of the session file).

**Display on g2my.link and lnks.page** (#354, [D-079](../decisions/D-079-short-sites-follow-the-device-only.md)): their pages follow the device through the style sheet and keep no display choice. The device's settings are not sent to the server by these rules. The one script about display on g2my.link's own pages only deletes the old `g2ml-theme` item.

**The choice controls the optional items** (#345, [D-061](../decisions/D-061-cookie-choice-made-real.md)): nothing optional before a choice or with DNT/GPC. Click logging still does not depend on it. The service worker cache is not covered by the choice. Cookies set by an outside script (a CAPTCHA, when on) were not checked.

## 5. E-mail and files

| Item | Contents | Where it goes | Kept, and what deletes it | On erasure |
| --- | --- | --- | --- | --- |
| Service e-mails (confirm, reset, password changed, new sign-in with **IP and device**, invitation, export ready, deletion, organisation question, breach) | Name, address, links; basis C / LI / LO | PHP `mail()` through the host, then the recipient's provider | Mail logs and mailboxes: outside the code | Not reachable |
| Administrator notices (#456): a reset link was asked for a global administrator through the setup wizard (every usable global administrator), or an organisation got a new administrator (that person and the organisation's administrators) | Name, address, user name, organisation; basis LI | PHP `mail()` through the host, then the recipient's provider | Mail logs and mailboxes: outside the code | Not reachable |
| Contact form | Name, e-mail, subject, message; basis LI / C | E-mailed to `contact.email_recipient` (default `support@go2my.link`) and saved in `tblContactMessages`; activity records without those four are also made (`contact_form`, `send_email`) (section 3.4, #352, #367) | **Nothing in code deletes the mailbox copy** | Mailbox copy not reachable; saved copy deleted (confirmed address only) |
| Data export (JSON): what section 5.1 lists | Basis LO | `web/_uploads/exports/`, outside web roots; download needs sign-in; made and sent only by the live copy (and local development: `php -S`, or a marker file saying `live`), never a test copy (#371) | Link expires after 48 hours; **file deleted only if retention is on**, or at erasure; a file that cannot be deleted keeps its stored path and is reported (half-written and unrecorded files: after 3 hours by any clean-up run, section 5.1) | Deleted |
| Analytics CSV and API results | Totals, referrers, countries | Downloaded by the user; not saved on the server | User's copy | Not reachable |
| Breach tool log | Admin account, **IP**, reason, counts | `web/_logs/breach_response.log` and server error log | **Nothing** | Not touched |
| Server PHP error log and web access logs | IPs, addresses (can include one-off tokens and `?token=`); the application's own lines mask e-mails (#347) | Host | Host settings: **not checked** | Not touched |
| Upgrade backups (`web/_functions/setup/backup.php`, #383; no screen makes one yet) | Every row of the tables chosen (and of tables that foreign keys would change with them), or of all tables; live copy only | `_backups/upgrade/<run>/` in the copy, outside web roots, private files; download needs a password typed in the last 10 minutes | Seven days (D-126); removed by the next clean-up run after that, so later if no clean-up runs | **Not reached**: the person stays in a backup until it is deleted, and restoring one brings them back |
| Other backups (host's own, hand exports) | Everything | Host and owner | **Unknown** | Unknown |

### 5.1 What the data download holds and leaves out (#366, [D-096](../decisions/D-096-data-download-gains-the-missing-items.md))

The code is `web/_functions/data_export.php` and `g2ml_requestDataExport()`; the words shown to the person are in seed `115`. The file is written as `export_*.json.part`, readable by its owner only (0600), and renamed when whole; a failed or stopped request removes it. The timed clean-up and the page-visit clean-up remove part files, and files no request points at, once 3 hours old, **whether or not retention is switched on**. A byte that is not valid text is replaced by the unknown-character mark. Change all of them with this table. Needs legal review (box 18).

| Table | In the file | Left out |
| --- | --- | --- |
| `tblUsers` | Whether two-step sign-in is on, account number, organisation handle, user name, e-mail, names, picture address, time zone, language, role, active and suspended flags, e-mail confirmed and when, password changed date, last sign-in time and IP, account dates, display choice, Terms date and version | Password hash, e-mail and reset codes and expiry, two-step secrets, recovery codes and verification date, forced-reset flag, failed sign-in count, lock time, suspension reason, staff notes |
| `tblShortURLs`, `tblCategories`, `tblTags` | Every link the account created: code, organisation, destination and type, title, private notes, category, tags, UTM tags, how created, QR references, link settings, on or off, staff block date, click count (plan window, [D-048](../decisions/D-048-export-click-counts-30-days-on-free.md)), dates | Last click time, block reason and who blocked, internal row numbers and key numbers, links others created |
| `tblLinksPages`, `tblLinksPageItems` | Own pages including custom HTML and CSS, and their links | Pages with no owner account (organisation pages) |
| `tblConsentRecords` | Category, answer, method, region, version, IP, browser, dates | Session ID |
| `tblUserSessions` | Row number, device, browser, IP, active flag, dates | Session token |
| `tblDataDeletionRequests` | Earlier requests: type, status, reason, choices, the handle of the organisation an organisation answer is about, when the question was asked and the answer given, and organisations left but asked to be removed (once migration `059` has run, #379, D-113, D-115), dates | The request making this file, staff notes, who processed it, file path, answer-link fingerprint |
| `tblAPIKeys` | Name, organisation, permissions, rate override, on or off, dates (including when withdrawn, not who withdrew it) | Key hash and prefix |
| `tblUserAccountTypes` | Type, organisation, dates, active | Who granted it |
| `tblOrganisations`, `tblOrgShortDomains`, `tblOrgDomains`, `tblCategories` | Handle and name; for the only active member also addresses, description, logo path, plan, flags, dates, web addresses and categories | Staff notes, domain checking codes, settings; everything but handle and name where others are active |
| `tblOrgInvitations` | Those sent to the confirmed address: address, organisation, role, status, dates | Code, who sent it; invitations the person sent (they name others) |
| `tblContactMessages` | Messages from the confirmed address | Who marked it handled; other or unconfirmed addresses |
| `tblTestCopyAccess` | Test sites and dates | Who added the name |
| `tblActivityLog`, `tblErrorLog`, `tblAPIRequestLog` | **Nothing** | Everything: rows can name other people, hold security detail and (moved rows) old keys. Owner and lawyer to decide |
| `tblDailyClickCounts`, `tblFormAttempts`, `tblTestCopyHandOvers` | Nothing | Totals; short-lived security records |
| Pricing, subscription and payment tables; "who did it" numbers in other tables; organisation settings | Nothing | Not built, about the organisation, or records of staff actions on others |
| `tblUserSocialLogins`, `tblUserPassKeys`, link schedule, device, country and age-rule tables | Nothing | I found no code that writes them |
| E-mails, server logs, backups, old files, old database | Nothing | Outside the account's records |

A person without an account has no self-service route.

**Correction:** the profile page changes name, display name, time zone and password, **not e-mail address**.

## 6. Outside services

| Service | When contacted | What it receives | Default | Needs |
| --- | --- | --- | --- | --- |
| Hosting company (DreamHost, per the Privacy Policy and docs) | Always | Everything: web, database, files, e-mail | In use | Processing agreement; transfer safeguard |
| jsDelivr (Bootstrap) and cdnjs/Cloudflare (Font Awesome) | Browser loads main and admin pages; g2my.link error and waiting pages | Visitor IP, browser, referring site | **On** | Review; own copies already exist as fallback |
| Cloudflare Turnstile or Google reCAPTCHA | Browser: home, sign-in, sign-up, forgot password, resend confirmation, contact. Server checks the answer | Whatever the provider script reads and any cookies it sets; server sends token and **visitor IP** | **Off** until keys are entered | Notice, agreement, cookie review |
| Google Translate widget | Page tag added on main and admin pages when the language is not `en-GB` | Would receive IP and page text | The site security policies do not allow its address, so the browser should block it. **Not browser-tested** | Remove it or decide and disclose |
| Remote images on LinksPages (avatar, icons: any `https` address) | Visitor opens the page | Visitor IP and browser, to whoever the page owner chose | **On** | Disclose, or copy images locally (#243 item 11) |
| `cdn.redoc.ly` | Nothing. The public API documentation page (`/api/docs/`) blocks Redoc's logo image in its security policy (D-152, #421) | None: no request is made | **Off**: seen in a browser on 14 December 2026 | Redoc's usage reports to Redocly are switched off, and the page stores nothing in the browser |
| Gravatar | Would receive a hash of the e-mail | None | **Off** (`avatar.gravatar_enabled` not seeded) | Review before use |
| Have I Been Pwned (`api.pwnedpasswords.com`, #351, D-120) | Our server, when someone chooses a new password: at sign-up, password change, password reset and the setup wizard's first administrator. Never at sign-in | The first five characters of a SHA-1 hash of the new password, and our server's internet address (as with any web request). Not the password, the full hash, a name, an e-mail address or an account number. Padding lines are requested so the answer's length says less | **On** (`security.password_leak_check` = 1; set to 0 to stop). If the service cannot be reached the password is accepted and a log line without any secret is written | Privacy Policy Section 5 paragraph (new wording, legal review D-014); whether a data agreement with the service is needed |
| DNS servers | Checking destinations and custom domains | Domain names; no visitor IP | On | Low risk |
| Destination websites | Server checks a link is reachable (`redirect.validate_destination`); visitor's browser is then redirected | Server request; the browser itself on redirect | Server check **off** (System value 0); redirect always | Low / inherent |
| MaxMind | Deployment downloads the country file | Licence key only | Only if the key is set | None for visitors |
| CueRCode | It calls this API; I found no code calling it | QR record numbers stored here | **Off** | Review before enabling |
| `cdn.ampproject.org` | AMP e-mail opened in a supporting mail program | Reader's IP | **Off** (`email.amp_enabled` = 0) | Review before enabling |
| Timed-job caller (host timer, GitHub task or web timer) | Not built | Would hold the secret token; reply gives counts and request numbers | Off | Choose; send token in the header |
| GitHub (code and deployment) | Deployment | Program files; no visitor data found | On | None found |

Test copies share the live database ([D-029](../decisions/D-029-test-sites-shared-database.md)), so anyone using a test site's code can reach live personal data. Separate test tables ([D-056](../decisions/D-056-test-copies-of-four-kinds-of-data.md)) cover settings, plans, wording and designs, not personal data.

## 7. What account erasure does

1. The person asks, picks what happens to their links ([D-017](../decisions/D-017-erased-account-links.md), [D-021](../decisions/D-021-kept-links-one-choice.md)) and can cancel for 30 days.
2. The timed job then erases, **only if switched on** (section 1).
3. It acts as listed in section 3. Sole-member organisations may be asked by e-mail ([D-040](../decisions/D-040-org-choice-asked-later.md), [D-047](../decisions/D-047-undeliverable-question-retry-then-erase.md)); the address is not stored for that.
4. Not reached: sent and received e-mails, server and host logs, backups, the breach log file, server session files (the database session is deleted), the old database, `tblUserAccountTypes`, staff and override "who did it" numbers, kept link destinations.

**Erasing one link** ([D-170](../decisions/D-170-erasing-a-link-through-the-api.md), #447) is separate from account erasure. It removes the link's content at once, then clears the destination, visitor details, account and key numbers from its activity rows (staff and membership records are left as they are; date, code, country, browser and system names and device stay) and empties the logged request bodies that held the destination. **Not reached:** backups, server log files, error-log entries (kept 90 days), data-export files already made, LinksPage items typed in by hand, the app's own data and copies elsewhere. A click or view recorded without the organisation and code (for example a signed-in person's "edited" or "deleted" record on the dashboard, which holds the code but no destination) is not changed.

## 8. Privacy and cookie pages against the code

Compared with the English text built into the two pages and the seeded settings-driven retention wording. Wording stored in the translation table can replace it and was not compared line by line. Not browser-tested. All wording changed by #349 **needs legal review**.

### Still open (needs the owner or a lawyer)

| No. | The page says | The code does |
| --- | --- | --- |
| 3 | §12 and Cookie Policy §5: GPC is treated as an opt-out of "any data sharing" and of sale | The signal stops optional cookies and detailed click records; content delivery networks are still contacted |
| 7 | §5.1: providers act only on our instructions; only DreamHost is in the table | #349 added a sentence naming those the browser contacts directly. Whether they are processors, and the safeguards, is not decided |
| 11 | §4: consent covers analytics and non-essential cookies | Click logging does not wait for consent |
| 12 | §8.4: download, modify or delete in the privacy dashboard | Export does not hold everything (section 5.1); e-mail cannot be changed; deletion needs the job |
| 13 | §6, §10.2: Standard Contractual Clauses, extra measures, regular reviews, incident procedures | Cannot be shown from code; section 10 is all that exists |
| 14 | §9: nothing knowingly from under-13s; under-16s only with parental consent; data deleted on discovery | Sign-up requires confirming 16 or over (#355). Visitors are asked nothing |
| 15 | Lawful basis and retention not listed for: sign-in IP, API request log, sign-in alert IP, old imported data | |
| 23 | Cookie Policy and banner call some cookies essential, including the session cookie on redirects | Whether each needs consent is question 13 in section 11 |
| 24 | Both pages show a version and "Last updated" date from settings | #349 did not change them |
| 25 | Cookie Policy §1: cookies used for CSRF protection and "preserving your state" | Tokens are kept in the server session, reached through the session cookie |
| 26 | The cookie list calls the "Keep me signed in" cookie essential | It is set only when the person ticks the box (#368, D-100), whatever the cookie choice. Whether that tick is enough, or the cookie choice must also allow it, is `docs/LEGAL_REVIEW.md` box 6 |

§8.4 and §14 also promise response times and a data protection officer that code cannot show.

### Matched to the code

| No. | Fault found on 2026-11-29 | Now |
| --- | --- | --- |
| 1, 2, 4, 5 | Fixed deletion times and soft deletion in §7 | §7 is worded from the settings (#253); checked in the seed wording, no change by #349 |
| 3 (part) | §2.6: collection limited to what is strictly necessary | §2.6 and Cookie Policy §5 say which records are still kept (#349) |
| 6 | IP truncated; screen resolution collected | IP wording from settings (#253); screen resolution removed (#349) |
| 8, 9 | bcrypt; CSRF tokens on all API requests | Argon2id or bcrypt; API keys and the timed-job token stated (#349) |
| 10, 16, 18, 19, 22 | Wrong, missing or unused cookies; wrong language duration; "no third-party cookies" | Both tables come from the shared list; outside scripts mentioned (#349) |
| 17, 20, 21 | Consent memory, preferences button, DNT/GPC cookies | Fixed by #345. **Not browser-tested** |

Both pages still show `LEGAL_REVIEW_NEEDED` boxes. I found no privacy link in the lnks.page page renderer.

## 9. Gaps to fix (engineering)

1. Clean-ups and erasure are off, with nothing built to start them (section 1).
2. No retention clean-up for: rights requests, links, accepted invitations, breach log. The error log, consent records and other invitations have one (#346), off until the clean-up is switched on.
3. Logs: rows written before #347, moved rows and the API request body can still hold whole e-mail addresses; the host's own logs are not covered.
4. Consent choices do not control click logging (the rest of #345 is fixed).
5. Export, correction and erasure are incomplete (sections 5 and 7).
6. I found no log of staff reading personal data (B5 point 8).

## 10. Personal-data breaches (B5 point 13)

### Detect

| What the code records | Limit |
| --- | --- |
| Failed sign-ins (known and unknown addresses), lockouts, refused security tokens, reached form limits, refusals for lack of rights and wrong current passwords, including on the delete-account page, where a request refused after a right password is recorded too, as is a password change refused for its new password after a right current one; those two have their own hourly limit (#463) (`tblActivityLog`) | Kept whatever the logging and Do Not Track settings say, with fewer details for those cases (#343, #348). At most 10 an hour per network address and kind for repeatable ones, so a flood is not counted in full, and many addresses can each add 10. Nothing is recorded if the cap cannot be counted. A failed CAPTCHA is not recorded. No screen to review the log |
| Errors, including a refused CAPTCHA key (`tblErrorLog`, server log) | Nobody is notified |
| API failed-sign-in back-off (`tblAPIRequestLog`) | 30 days; no alert |
| New-sign-in e-mail to the user | Only a new IP |
| Reports: GitHub private reporting or the contact page (`.github/SECURITY.md`) | `security.txt` on each site gives `security@go2my.link` ([D-059](../decisions/D-059-security-contact-address.md)); the owner must make that address receive mail |

**There is no automatic alert to anyone.**

### Contain

The global-admin **breach response** page: cancels every password, signs everyone out, e-mails active users a reset link (default life 1 hour), and optionally re-encrypts sensitive settings with a new salt (the admin must then update the credentials file by hand). It does **not** revoke API keys: each person's keys are paused (refused, not changed) until that person sets a new password (#344). It also does not change the timed-job token, database or hosting passwords, remove outside access or take the site offline. Those are manual. Evidence to copy early: the logs above, before any clean-up removes it.

### Report (manual; nothing in code does it) — proposed, needs legal review

1. Record when the breach became known, what and who is affected.
2. The owner decides within hours whether it is a risk to people.
3. If required, tell the UK ICO (and the relevant EU authority) **within 72 hours**.
4. Tell affected people without undue delay if the risk to them is high. The tool's password e-mail may not contain what the law requires.
5. Check other regions' deadlines, and tell the host and any other provider involved.
6. Keep a record of every breach, reported or not.

No named contact, deputy, breach register or notice wording exists yet.

## 11. Questions only the owner or a lawyer can answer

1. Is each proposed basis right? In particular click logging and statistics about people who are not our users, and does it need consent?
2. How long should each kind of data be kept, including those with no limit today?
3. When will erasure and retention be switched on, and who starts the timed jobs on day one?
4. Which regions and laws apply? Is an EU representative needed? Is MWBM Partners Ltd registered with the ICO?
5. Controller or processor for visitor data collected on behalf of link owners and organisations? What agreement do they get?
6. Are processing agreements in place with each provider, and which transfer safeguard covers the United States? Where is the data really held, backups included?
7. Is there a data protection officer? What registered address goes in the notices?
8. Is an impact assessment (DPIA) needed for tracking, LinksPages that may reveal sensitive matters, adult content or location?
9. May children use the service? What minimum age, and how is it shown?
10. May old accounts and click history be reused, and when is the old database destroyed?
11. Are kept destinations ([D-030](../decisions/D-030-erased-link-addresses-kept.md)), kept consent rows and kept audit account numbers lawful after erasure?
12. Does a Free user's export with 30-day counts meet access rights ([D-048](../decisions/D-048-export-click-counts-30-days-on-free.md))?
13. Do the language and theme cookies, and a session cookie on redirects, need consent?
14. How are requests from people without accounts handled within one month?
15. How long are support mailboxes, host logs and backups kept?
16. Who decides and sends breach reports, and who stands in?
