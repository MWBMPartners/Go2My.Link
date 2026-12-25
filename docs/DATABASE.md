# Go2My.Link — Database Documentation

> Database schema, migration strategy, and conventions for the Go2My.Link platform.

## 📋 Overview

| Property | Value |
| --- | --- |
| **🗄️ Database name** | `mwtools_Go2MyLink` |
| **⚙️ Engine** | InnoDB (all tables) |
| **🔤 Character set** | utf8mb4 |
| **🔤 Collation** | utf8mb4_unicode_ci |
| **🗄️ Database version** | MariaDB 10.4+ or MySQL 8.0+ |
| **🔌 Access method** | MySQLi only (no PDO) |
| **🔒 Connection** | Prepared statements exclusively |

> 🔤 **The collation above is required, not a default to leave alone.** A
> database created through a hosting panel usually gets the *server's* own
> default collation instead, and a stored procedure's local variables take
> their collation from the database, not from the column they are compared
> against — a different utf8mb4 collation can break short-link creation for
> a procedure created from files older than #196 (#197). `.github/workflows/ci.yml`
> and the web installer both check and enforce the database's own collation now; see
> [DEV_NOTES.md](../DEV_NOTES.md) → "Database collation (required)" for the
> full explanation, the check query, and how to fix an existing database
> (`web/_sql/migrations/042_database_collation.sql`).

## 📦 Legacy Database

The existing old MWlink database (today called `mwtools_mwlink`; MyISAM, utf8mb4) contains data to be migrated. The move works with any name for either database (#317): see [MIGRATION_PLAN.md](MIGRATION_PLAN.md), Phase D. Nothing in the repository describes these tables except the move scripts themselves; what they assume, and what only the real export can confirm, is listed there too.

| Table | Records | Migrated? |
| --- | --- | --- |
| `tblShortURLs` | 480 | ✅ Yes — core short URL records |
| `tblActivityLog` | about 621,000 (2026-12-08 export) | ✅ Yes — all of it, copied exactly (owner decision D-018), in batches of 10,000. The four columns `toolVerBuildTime`, `logReqIPHex`, `logReqData` and `requestLastUpdate` go into the new row's `logData` under the same names, as the old text |
| `tblQRCodes` | 55 | ❌ **NO** — QR codes handled by separate first-party service |
| `tblSettingsDictionary` | 23 | ✅ Yes — expanded with new settings |
| `tblCustomerOrg` | 5 | ✅ Yes — mapped to tblOrganisations |
| `tblCustomers` | 7 | ✅ Yes — passwords force-reset |
| `tblCategories` | 4 | ✅ Yes — with org FK added |
| `tblSettings` | 1 | ✅ Yes — merged into new schema |
| `tblCustomerAPIs` | 0 | 📝 Schema only — no data |
| `tblLicenses` | 2 | ❌ **NO** — legacy NetPLAYER data |

## 🗄️ New Schema

Schema files are located in `web/_sql/schema/`.

> 🔗 **CueRCode dynamic-QR integration** (v1.0.0 — Launch Hardening): `tblShortURLs`
> and `tblActivityLog` carry nullable hooks so the external CueRCode QR service can
> own a short code and have scans attributed. There is **no local `tblQRCodes`** —
> the QR record lives in CueRCode. See `web/_sql/migrations/009_cuercode_qr_integration.sql`,
> seed `013_cuercode_settings.sql`, and `docs/SCHEMA_REVIEW_2026-06-04.md`.

### 📂 Table Groups

#### 🔧 Core

| Table | Purpose |
| --- | --- |
| `tblSettings` | ⚙️ Settings dictionary + values merged, `isSensitive` flag, encrypted values |
| `tblOrganisations` | 🏢 Organisations with custom domains, subscription tier, verification |
| `tblUsers` | 👤 User accounts (Argon2id hashing, roles, 2FA, PassKey, avatar). `displayPrefs` (#354, migration `054`) keeps the account's display choice as `scheme.contrast.colours.motion`; NULL means none. `termsAcceptedAt` and `termsVersion` (#355, migration `056`) record acceptance of the Terms at sign-up; NULL for installer-made, moved and older accounts |
| `tblUserSocialLogins` | 🔗 OAuth provider links, encrypted tokens |
| `tblUserSessions` | 🔐 Active session tracking. `copyName` and `staysSignedIn` (#368, migration `058`): which copy of the site the sign-in was made on (`production`, `alpha`, `beta`, `rc` or `local`; the test copies share this database) and whether "Keep me signed in" was ticked. Only a ticked row of the same copy can be picked up again from the `G2ML_SIGNIN` cookie, and only a ticked row is renewed by use. Lengths: `security.session_lifetime` (unticked, from signing in), `security.signin_lifetime_days` (ticked, from the last use) and `security.signin_lifetime_admin_hours` (global administrators) |
| `tblOrgDomains` | 🌐 ⚠️ **DEPRECATED (GT-6)** — legacy Phase 5 domain DNS verification; superseded by `tblOrgShortDomains`, gates no routing. See `web/_sql/migrations/018_deprecate_org_domains.sql`. |
| `tblOrgShortDomains` | 🔗 Organisation custom short domains — the ONLY table the redirect resolver and LinksPage custom-domain fallback (#46) read (`isActive` + `verificationStatus='verified'`, #91) |
| `tblAccountTypes` | 🏷️ Reference table of available account types (system + custom) |
| `tblUserAccountTypes` | 🔀 Junction table linking users to account types (org-scoped, multi-type) |
| `tblFormAttempts` | 🚦 Per-IP attempt counts for the registration, contact and password-reset forms (#212), and, since #332, for failed sign-ins (`formKey` `login_failure`, which decides when the sign-in CAPTCHA is shown) and links made on the home page (`anonymous_link`). Written whatever the visitor's tracking preference or `analytics.log_activity` says. Since #348 keys beginning `log_` count security records, to cap how many one address can cause in an hour. Since #455 the keys `login_known`, `login_known_day` and `login_account` count wrong passwords per account; in those rows `ipHash` is a keyed hash of the account number and its stored password hash (and, for `login_known`, the IP address). Otherwise it holds only a keyed hash of the IP address. Never the address itself; rows older than a day are deleted when a record is next made or by the retention job. See `web/_sql/schema/044_form_attempts.sql` and `web/_functions/form_rate_limit.php`. |
| `tblTestCopyAccess` | 🚧 Who may use each test copy besides global administrators (#357, D-087): the account (`userUID`), the copy (`copyName`: alpha, beta or rc), who added the name (`grantedByUserUID`, cleared when that account is erased) and when. One row per account and copy. Read by the test-site gate on every request to a test copy; changed only on the live dashboard page `/staff/test-access`. The live copy never reads it. `web/_sql/schema/057_test_copy_access.sql`; existing databases: migration `057`. |
| `tblTestCopyHandOvers` | 🤝 One-time hand-overs of a sign-in from a test copy's main address to its other addresses (#357): a SHA-256 fingerprint of the random part only (`tokenHash`), the account, the copy, the one address it is for (`targetHost`), when it expires (about a minute) and when it was used. Each works once. Rows are tidied away a day after they expire, when a name is removed, and by account erasure. Same schema file and migration as `tblTestCopyAccess`. |
| `tblTestCopyValues` | 🧪 What a test copy (alpha, beta, rc) has changed: one row per copy, kind of data and live row (`rowKey`, such as `System\|site.name`), with only the differing columns as JSON in `changedColumns`, read in PHP. Anything else follows live. The live copy never reads or writes it. Used for settings, page wording, plans, features, plan values and LinksPage designs; keys and columns are listed in `docs/DEPLOYMENT.md` (#158, D-056, D-070, D-071). Seen, changed and reset on a test copy's staff page `/staff/test-copy`, which writes only this table and the activity log. `web/_sql/schema/055_test_copy_values.sql`; existing databases: migration `053`. |

> 🚨 **Emergency access (#456, D-172)** adds no table or column. It writes two actions to `tblActivityLog`:
> `admin_restore` (the account restored, and whether the link was e-mailed or shown) and `org_admin_given` (the
> staff member, the organisation, the new administrator's account number and how the request was checked). A
> restore uses the ordinary `tblUsers.passwordResetToken` columns; its link begins `server-`, and so does the
> stored fingerprint, which is why "Forgot password" leaves it alone while it works.

#### 🔗 Short URLs

| Table | Purpose |
| --- | --- |
| `tblShortURLs` | 🔗 Enhanced short URL records (`createdByUserUID` FK, `isActive`, `clickCount` cache) + CueRCode provenance/QR columns (`createdVia`, `createdViaAPIKeyUID`, `qrCodeExternalID`/`qrCodeExternalUUID`, `qrCodeLinkedAt`). **Two sets of codes (#289, owner decision D-003):** `sharedShortCode` holds a copy of `shortCode` for every link that opens on g2my.link, and its unique key `UQ_url_shared_code` lets each code be used there only once across everybody — the default organisation, people with no organisation, and members of an organisation without its own verified default short domain. It is `NULL` for a link that lives only on its organisation's own domain, so those codes are the organisation's own. The check `CK_url_shared_code_matches` keeps it empty or equal to `shortCode`. `UQ_shortcode_org (shortCode, orgHandle)` is kept, so the dashboard, API and statistics still find one row by code and organisation. The g2my.link redirect looks up `sharedShortCode` and reports the owning organisation, so the click is counted for it. Existing databases: migration `044_shared_g2my_codes.sql` |
| `tblCategories` | 🏷️ Link categories |
| `tblTags` | 🏷️ Link tags |
| `tblShortURLTags` | 🔀 Junction table (short URLs ↔ tags) |
| `tblShortURLSchedules` | 📅 JSON schedule definitions for scheduled redirects |
| `tblShortURLDeviceRedirects` | 📱 Device-based redirect rules |
| `tblShortURLGeoRedirects` | 🌍 Geo-based redirect rules |
| `tblShortURLAgeGates` | 🔞 Age verification gate configuration |

#### 📊 Analytics

| Table | Purpose |
| --- | --- |
| `tblActivityLog` | 📊 Request/redirect logging (InnoDB, structured geo/UA columns; monthly partitioning available but **not enabled**) + CueRCode scan attribution (`scanSource`, `qrCodeExternalID`) |
| `tblDailyClickCounts` | 🗓️ One number per link per UTC day for clicks with no `tblActivityLog` row (Do Not Track, Global Privacy Control, logging off) and for clicks whose rows the purge deleted. No personal data; never deleted (#256, D-044). See "Daily click counts" below |
| `tblErrorLog` | 🐛 PHP errors with backtrace |
| `tblContactMessages` | 📬 One row per contact form message (#352): name, email address, subject, text, whether the email went (`emailStatus`), which copy of the site took it (`sourceCopy`), when, and who marked it handled. No IP address or browser details. Deleted after `retention.contact_message_months` (12; 0 = never) by the clean-up, by a global administrator, or by erasing the account with that confirmed address |
| `tblScheduledJobRuns` | ⏰ One row per call that ran the timed jobs (#178): when (UTC), how long, which jobs, what started it (`triggerSource`: `dreamhost`, `github`, `webcron` or `unspecified`), the result (`ok`, `partial`, `error`, `skipped`) and the job reports' counts only, never request numbers. Written by the address `/cron` whatever `analytics.log_activity` says; rows older than 180 days are removed when a run is recorded. Read by the staff page `/staff/timed-jobs`. See `web/_sql/schema/045_scheduled_job_runs.sql` and `web/_functions/timed_jobs.php`. Existing databases: migration `051`. |
| `tblUpgradeLedger` | 📒 Which SQL steps (schema, procedure, seed, migration, data-move and action files) have been applied to this database (#383, W3, D-121, D-125 to D-130, D-133): one row per step with its identifier (`stepID`, for example `migration:060_upgrade_ledger`), kind, file name, the SHA-256 of the file (`fileChecksum`, line endings made the same), status (`stepStatus`: `started`, `done`, `failed`, `interrupted`, `baseline` for a database taken as already having the step, `adopted` for one found in place, `skipped`), start and finish time, how long it took, how many statements ran (`statementsDone`), who ran it and how (`appliedByUserUID`, `appliedVia`), which copy, which run, the code version and commit, and one short cleaned sentence about the outcome (`outcomeMessage`, quoted values and addresses masked). It never holds statement text or data values. No foreign keys, on purpose (an erased account or a pruned run must not block it). A step still `started` when its run has ended or gone quiet is `interrupted`. Written by `web/_functions/setup/ledger.php`, which also creates the table itself if migration `060` has not run. `web/_sql/schema/060_upgrade_ledger.sql`; existing databases: migration `060`. |
| `tblUpgradeRuns` | 🔒 One row per install or upgrade run, and the **run lock**: the row holding `lockSlot = 1` is the lock, and a unique key on `lockSlot` lets only one row hold it (rows that ended hold NULL). `heartbeatAt` and `heartbeatCount` are renewed by the holder; with no heartbeat for 10 minutes (`G2ML_LEDGER_STALE_SECONDS`) another run may take it over, but only when asked (the takeover is one `UPDATE ... WHERE runID = ... AND lockSlot = 1 AND the heartbeat still stale`, so of two callers exactly one wins). Only a SHA-256 of the holder's secret is stored (`lockTokenHash`). **Why a table row and not `GET_LOCK`:** `GET_LOCK` ends with the connection, so it cannot span a run that carries on over many web requests, and a shared host may refuse it; a row works wherever the database works. All times are the database clock (UTC). Same schema file and migration as `tblUpgradeLedger`. |

#### 📡 API

| Table | Purpose |
| --- | --- |
| `tblAPIKeys` | 🔑 API key storage and metadata. Whether a key may be made or used also depends on the organisation's plan having API access (#328; see `docs/API.md`). Seed `083_api_plan_access_translations.sql` holds the words for it. `revokedAt` and `revokedByUserUID` say when a key was withdrawn and by whom (#438; existing databases: migration `066_api_key_withdrawal.sql`); the account link is emptied if that account goes, and the key stays |
| `tblAPIIdempotency` | 🔁 Safe retries of API creates (#440): see the section below. Rows are kept; stored replies are emptied |
| `tblAPIRequestLog` | 📋 API request audit trail. `requestId` is the id the reply carried (#437). The index on key, status and time keeps the rate limiter from reading refused calls (#449). Existing databases: migration `065_api_request_log.sql` |

#### 📄 LinksPage

| Table | Purpose |
| --- | --- |
| `tblLinksPages` | 📄 LinksPage definitions per user/org |
| `tblLinksPageItems` | 🔗 Individual links on a LinksPage |
| `tblLinksPageTemplates` | 🎨 Template definitions (5 system templates) |

#### 💰 Payments

| Table | Purpose |
| --- | --- |
| `tblSubscriptionTiers` | 📊 Tier definitions (Free/Basic/Premium/Enterprise) |
| `tblSubscriptions` | 📝 User/org subscriptions |
| `tblPayments` | 💳 Payment transaction records |
| `tblPaymentDiscounts` | 🏷️ Per payment method discounts |

#### ⚖️ Legal / Compliance

| Table | Purpose |
| --- | --- |
| `tblConsentRecords` | ✅ GDPR/CCPA consent tracking |
| `tblDataDeletionRequests` | 🗑️ Data subject deletion requests. `linkChoice` (`off` by default, `30_days`, `90_days`, `1_year`, `forever`) records what happens to the person's short links at erasure (#246); `orgChoice` (`remove`, `keep`, or NULL when not answered) what happens to an organisation they are the only member of (#247, D-031); `orgChoiceOrgHandle` which organisation that answer, or the waiting question, is about, `orgChoiceAskedAt` when the question was asked (the first time, if asked again), `orgChoiceAnsweredAt` when the answer was given (none for a `remove` from the deadline, D-116), and `orgChoiceLeftOrgs` a JSON list of organisations the person left but asked to have removed (#379, D-113, D-115, migration `059`; NULL on rows saved before it); `orgChoiceTokenHash` and `orgChoiceDeadline` hold the one-off e-mailed question while it waits (D-040) |

> 🔗 **Short links when an account is erased (#246, owner decisions D-017 and D-021).**
> One choice, stored in `tblDataDeletionRequests.linkChoice`, is applied by
> `g2ml_applyLinkChoiceOnErasure()` (`web/_functions/data_rights.php`) inside
> the erasure transaction, not when the request is made. It uses the existing
> `tblShortURLs` columns, so `sp_lookupShortURL` is unchanged: `off` sets
> `isActive = 0`; a period sets `endDate` to that long after erasure unless an
> earlier date is already there; `forever` changes neither. Links already off
> stay off. A link in an organisation (not `[default]`) that still has another
> active member is the organisation's: the choice does not touch it. Every link
> the person created loses `createdByUserUID` and `createdViaAPIKeyUID`; their
> own links also lose `title` and `urlNotes`. `destinationURL` and the UTM
> columns are kept. The activity log is covered by #247 (below).

> 🔒 **What account erasure removes and keeps (#247).** `g2ml_anonymiseUserData()`
> (`web/_functions/data_rights.php`) runs in one transaction; a failure rolls it
> all back and the request stays `pending` so it is retried, and running it
> again on an erased account changes nothing. Values that grow are cut to fit
> their column, the text matching uses no pattern engine, and a stand-in email
> or username somebody already holds gets a random part, so nothing a person
> typed can block it.
>
> - **Removed:** on `tblUsers` the email (a stand-in address), `username`
>   (`[erased-<userUID>]`), names, password hash, avatar, every token and
>   two-factor value, `lastLoginIP`/`lastLoginAt`, `userNotes`,
>   `suspendedReason`; `timezone`/`locale` go back to the defaults and
>   `displayPrefs` is emptied (#354), as are
>   `termsAcceptedAt` and `termsVersion` (#355). The
>   person's `tblUserSessions`, `tblUserSocialLogins` and `tblUserPassKeys`
>   rows are deleted. Their own `tblAPIKeys` rows are deleted after their
>   `tblAPIRequestLog` rows lose IP, browser string and request body; a key
>   made in a team (an organisation with another active member) is kept,
>   switched off and renamed `[erased]`, and its log rows lose only IP and
>   browser string. A kept key that was still on is also dated as withdrawn,
>   and each of their keys' names is replaced in the records of making and
>   withdrawing it (#438). `tblConsentRecords` loses IP, browser string and
>   `sessionID`. `tblOrgInvitations` rows sent to their address are deleted.
>   `tblDataDeletionRequests.requestReason` is cleared and their export files
>   are deleted from disk. `tblLinksPages` and `tblShortURLs` as above; every
>   link keeps its short code and `destinationURL`, even when switched off
>   (owner decision D-030).
> - **Activity log:** rows with their `userUID` lose the connection details
>   (`G2ML_ERASURE_ACTIVITY_IDENTITY_SET`: IP, browser, system, device,
>   referrer, location), the path, and the link to them; `logData` is kept but
>   loses their address and page addresses. Rows recording something they did
>   to somebody else (`G2ML_ERASURE_AUDIT_ACTIONS`, for example
>   `staff_link_disabled` or `change_org_member_role`) keep the link to the
>   emptied account. A `destinationURL` on their rows goes unless the link is a
>   team's. A click row (`redirect`) keeps the columns of the link owner's
>   statistics and the location (`G2ML_ERASURE_ACTIVITY_CLICK_SET`, owner
>   decision 7 on #243). API-made `create_link` rows (logged without a
>   `userUID`) for links they made lose the connection details, and for their
>   own links the address. Any other row whose `logData`, path or referrer
>   holds their address has the address replaced with `[erased]`, matched as a
>   whole address (`%XX` sequences are read as the character they stand for)
>   so `jimbob@`, `o'bob@`, `jim+bob@` or `o%27bob%40` is never touched. Only
>   a row that is their own signed-out action
>   (`G2ML_ERASURE_OWN_SIGNED_OUT_ACTIONS`: registering, signing in, a
>   password reset, an e-mail to them, naming them in `email` or
>   `recipient`) also loses the connection details; a click or page view
>   that merely carries the address keeps the link owner's statistics. Rows
>   about their LinksPages, including pages they deleted earlier, lose the
>   slug, in `logData` and in `requestPath`. Old history moved from the
>   previous system (#317) and linked to them loses `logData.logUser` and
>   `logData.custAPIKey` (owner decision D-038).
> - **Error log:** their rows lose `userUID`, IP, web address and headers, and
>   their address and username in the text; other rows have the address
>   replaced, and a row with no `userUID` recorded on one of their own
>   signed-out pages (`/register`, `/login`, `/forgot-password`,
>   `/reset-password`, `/verify-email`) also loses IP and headers.
> - **An organisation whose only active member they are** (not `[default]`;
>   checked again at erasure): `tblDataDeletionRequests.orgChoice` (D-031,
>   migration `047`) says `remove` or `keep`, and `orgChoiceOrgHandle`
>   (#379, migration `059`) which organisation it is about. An answer is
>   never used for another organisation: if the person has moved and is now
>   the only member of another one, they are asked about that one. A
>   `remove` answered about an organisation they left (listed in
>   `orgChoiceLeftOrgs` while they are asked) still removes it at erasure
>   or on the link, but only if nobody else has been in it since they
>   answered: nobody active now, nobody joined by invitation since
>   (`tblOrganisations.lastJoinedAt`), and no other account in it created
>   or changed since, all checked under the same locks as the removal
>   (D-113, D-115; activity log `org_choice_left_removed`). `keep`, or no
>   answer by the deadline, changes nothing about it (D-116). The same check
>   applies to the organisation they are still in, on a stored `remove` and
>   on the deadline (D-119), measured from when they were asked
>   (`orgChoiceAskedAt`). A link
>   answer is taken only if the link and the organisation shown are still the
>   same. Rows saved before `059` record no organisation: an old `keep` is
>   kept, an old `remove` is not used and they are asked again, an old
>   question answered on its page is saved with the organisation it showed,
>   and one left to its deadline on an erased account removes nothing
>   (activity log `org_choice_unconfirmed`; the person is told to contact us,
>   D-114). If they were never asked (they
>   became the only member after asking, or asked before the question
>   existed), the account is still erased on time and they are e-mailed a
>   one-off link to `/organisation-choice` on the main site of the
>   environment (D-040); only `orgChoiceTokenHash` (SHA-256) and
>   `orgChoiceDeadline` are stored, never the address. The question is asked
>   before the erasure transaction, each step committed on its own (token
>   first, then the e-mail), so a later failure never kills the link and a
>   re-run never sends twice or to the stand-in address. If it cannot be
>   sent (or the address fails the e-mail check), the erasure waits and is
>   retried for `gdpr.org_choice_send_retry_days` (default 7) from the first
>   failure (`orgChoiceSendFailedAt`); then the account is erased anyway, the
>   question counts as unanswered (a deadline with no token), and the
>   administrator is told in the activity log (`org_choice_undelivered`) and
>   the error log, without the address (D-047). A failed erasure sets
>   `lastAttemptAt`, and the job takes never-tried requests first, so a stuck
>   one never fills its batch. The page works without an account, once, rate-limited by
>   `security.org_choice_max_per_ip_per_hour`; no answer within
>   `gdpr.org_choice_wait_days` (default 30) is settled as `remove` by the
>   retention job (and its page-load hook) whatever the retention switch
>   says. Remove sets `orgName` to `[DELETED]`, sets `removedAt` (the only
>   marker the follow-up job uses), clears description, notes, logo, website,
>   domain and fallback address, cancels pending invitations and replaces the
>   name in the log. Its links are never deleted and keep their QR
>   connections (`qrCodeExternalID`, `qrCodeUUID`, `qrCodeLinkedAt`). Only the
>   links the remover chose to keep working (`tblShortURLs.keptByDeletionRequestUID`
>   is their request) stay on, for the chosen period; every other link of the
>   organisation, including links left by members erased earlier, is switched
>   off at once (D-041). Once none of its links works (`isActive = 1` or
>   `staffPreviousIsActive = 1`, and not past `endDate`), the links still
>   marked on are set to `isActive = 0`, the organisation's `isActive` becomes
>   0, its `tblOrgDomains` rows are deleted, and each `tblOrgShortDomains` row
>   becomes a blocked entry (`blockedAt` set, switched off, token, default and
>   page pointer cleared, D-039): `sp_lookupShortURL` still finds it, so it
>   never falls back to g2my.link codes, the redirect page shows "not found",
>   the unique key stops anyone else adding it, and the dashboard refuses to
>   verify, change or delete it. The retention job finishes this later for an
>   organisation whose links were still working at erasure.
> - **Kept, on purpose:** the empty `tblUsers` row and the deletion request
>   (the record that erasure was asked for and done); consent type, given or
>   not, method, notice version, jurisdiction and dates (to show consent was
>   asked properly — needs legal review); invitations the person sent (the
>   invited person's data, and the team keeps working, D-022);
>   `tblFormAttempts` (a one-way scrambled IP, or for wrong passwords a scrambled
>   account number and password hash; deleted after a day); a team organisation and everything it holds.
> - **Not reached:** the server's PHP error log file, backups, search-engine
>   and browser copies, email already sent.
>
> **A new install starts with the clean-up off (#253, D-064), and activity
> records are not anonymised by age (D-065).** Seed `020` sets
> `retention.enforcement_enabled`, `retention.activity_log_anonymise_days` and
> `retention.activity_log_purge_days` to `0`. So `tblActivityLog.ipAddress`,
> `requestUserAgent` and everything else in a row are kept with no time limit;
> account erasure is unchanged. Migration `052`, run at launch after the owner
> has confirmed the old data moved correctly, switches the clean-up on and turns
> an old default of `90` into `0`. A number above `0` set by an administrator
> still anonymises (`ipAddress` and `requestUserAgent` only) or deletes rows.
> The IP address in `tblUsers.lastLoginIP` has no time limit. With the clean-up
> on, it also deletes whole rows (#346, D-062; settings from seed `098`, `0` =
> never): `tblErrorLog` after `retention.error_log_days` (90);
> `tblOrgInvitations` rows not accepted, `retention.dead_invitation_days` (30)
> after `expiresAt` (cancelling is not dated); `tblConsentRecords` after
> `retention.consent_record_years` (6), a person's only choice included.
> `tblContactMessages` rows go after `retention.contact_message_months` (12,
> seed `099`, #352), and account erasure deletes those whose `senderEmail` is
> exactly the account's confirmed address (the data export includes them).
> `tblUserSessions` rows go once expired and
> `tblAPIRequestLog` rows after `api.request_log_retention_days`. The Privacy
> Policy reads the same settings (`web/_functions/legal_facts.php`), the same on
> every copy of the site: a timer counts only with a token, and erasure only in
> real mode with an active recorded account. Its wording needs legal review.
>
> The activity-log clean-up sweep (`g2ml_retentionAnonymiseActivityLog()`,
> `web/_functions/cron.php`) now treats a row that still has a browser string
> even when its IP is already `0.0.0.0`.

> ✅ **LinksPages are covered by data export and erasure (fixed 2026-09-21, issue #219).**
> `g2ml_requestDataExport()` and `g2ml_anonymiseUserData()`
> (`web/_functions/data_rights.php`) used to work only against
> `tblUsers`/`tblShortURLs`/`tblConsentRecords`/`tblUserSessions` — they never
> touched `tblLinksPages` or `tblLinksPageItems`. That meant a subject-access
> export left out a person's own LinksPage profile pages entirely (a GDPR
> Article 20 gap), and deleting an account left their LinksPage published —
> still showing their real name, bio, avatar and links — because nothing ever
> removed it (a GDPR Article 17 gap). The export now includes a
> `linkspages` section (slug, title, bio, avatar, colours, font, social
> links, published state, the `hasCustomHTML`/`hasCustomCSS` flags and, since
> **#366** (decision D-096), the person's own `customHTML` and `customCSS`) and a
> `linkspage_items` section (each
> link's title, URL, description, icon, age-gate flag and sort order), both
> scoped to the requesting user's own pages only. Deletion now removes the
> user's `tblLinksPages` rows inside the same transaction as the rest of the
> anonymisation; their items go with them through `FK_item_page` (`ON DELETE
> CASCADE`), and a custom domain that had designated one of those pages as
> its root has that designation cleared through `FK_short_domain_linkspage`
> (`ON DELETE SET NULL`). The domain then behaves as if no page had ever been
> chosen: its bare address redirects to the site's fallback address
> (`redirect.fallback_url`), and an unknown path gets the not-found page
> unless the organisation has set its own fallback address (`orgFallbackURL`),
> in which case the visitor is redirected there — see
> `web/_sql/schema/032_linkspage.sql`.
>
> ✅ **Review round 1 (2026-09-21) also updated the Delete Account and Export
> pages themselves** — `web/Go2My.Link/_admin/public_html/pages/privacy/
> delete/index.php` and `.../export/index.php` — to say, in plain words, that
> LinksPages are part of what gets deleted and part of what gets exported.
> Before this, the code carried out both correctly but neither page told the
> person about it, so someone could delete their account without knowing
> their public lnks.page address would stop working. See seed
> `029_linkspage_privacy_translations.sql` for the new strings.
>
> ⚠️ **Known trade-off, not yet solved (tracked as #244):** deleting a
> LinksPage frees its slug immediately, so anyone can register the same
> `lnks.page/<slug>` right away and receive whatever traffic the deleted
> person's old links still send it. This is not new — deleting a page by
> hand already does the same thing — and it is tracked as a follow-up rather
> than fixed here, because holding a freed slug back for a cooling-off
> period is a product decision (how long, whether it also applies to manual
> deletes), not a one-line code change.

#### 🌍 Translation

| Table | Purpose |
| --- | --- |
| `tblLanguages` | 🌐 Supported languages |
| `tblTranslations` | 🔤 Translation strings per language |

## 👤 User Roles & Account Types

### 🏷️ Account Types (Multi-Type Model)

Users can hold **multiple account types** simultaneously via the `tblUserAccountTypes` junction table. Account types are org-scoped and support optional expiry and audit trails.

The four **system account types** map to the legacy role hierarchy:

| Account Type ID | Display Name | Role Level | Legacy Role | System? |
| --- | --- | --- | --- | --- |
| `anonymous` | Anonymous | 0 | ⚪ Anonymous | ✅ |
| `user` | User | 1 | 🟢 User | ✅ |
| `admin` | Admin | 2 | 🟠 Admin | ✅ |
| `global-admin` | Global Admin | 3 | 🔴 GlobalAdmin | ✅ |

### 🔄 Effective Role (Backward Compatibility)

The `tblUsers.role` ENUM column is retained as a cached **"effective role"** — the highest-privilege account type the user holds. This column is automatically kept in sync by `syncEffectiveRole()` whenever account types change, ensuring `hasMinimumRole()` continues to work without modification. A grant can run out without anything calling that function, so every check that decides access works the role out from the grants as it reads it (`web/_functions/effective_role.php`, #382); the stored column is written back when the person is next seen on the live site and by the timed job. Do not trust the stored column on its own.

### 📖 Legacy Role Hierarchy

| Role | Level | Description |
| --- | --- | --- |
| 🔴 `GlobalAdmin` | Highest | Full org control (domains, members, SSO, billing, all links) |
| 🟠 `Admin` | High | Link management + member management (limited) |
| 🟢 `User` | Standard | Create links only (modify if permitted) |
| ⚪ `Anonymous` | Lowest | Basic link creation, no management |

## ⚙️ Settings System

Settings use a dictionary pattern with scope hierarchy:

```text
Resolution order: User > Organisation > System > Default
```

- **📌 Default:** Defined in `tblSettings` (`settingDefault` column)
- **🖥️ System:** System-level override (`settingValue` column)
- **🏢 Organisation:** Per-org override
- **👤 User:** Per-user override

🔒 Sensitive settings (where `isSensitive = 1`) are encrypted with AES-256-GCM using the `ENCRYPTION_SALT` from `auth_creds.php`.

🚦 Three System settings added by #212 hold the per-IP-per-hour ceiling for each rate-limited public form: `security.register_max_per_ip_per_hour` (seeded `10` — offices and schools share one address), `security.contact_max_per_ip_per_hour` and `security.password_reset_max_per_ip_per_hour` (both seeded `5`). Setting any of them to `0` switches that form's limit off. See `web/_sql/seeds/057_form_rate_limit_settings.sql`.

🚧 `maintenance.enabled` switches maintenance mode on, and `maintenance.until` (seed `127`, `0` means no end time) holds when a timed pause ends. See [ARCHITECTURE.md](ARCHITECTURE.md).

📨 #293 added `security.verify_resend_max_per_ip_per_hour` (seeded `5`, `0` means no limit) for asking for a new email-confirmation link. See `web/_sql/seeds/093_unfinished_controls.sql`.

## 🧩 Feature Registry for LinksPage (LP-01, #216)

### 📋 Two kinds of feature

Some features are only on some plans. There are two ways the code decides who gets what:

| Kind of feature | Where the plan values live | How the code checks it |
| --- | --- | --- |
| **Older features** (link limits, analytics, API access, custom HTML …) | A fixed column on `tblSubscriptionTiers`, such as `hasAnalytics` or `maxLinks` | `g2ml_canUseFeature()` / `g2ml_checkLimit()` in `web/_functions/entitlements.php` |
| **New features** (everything the LinksPage programme adds) | One row per feature in `tblFeatures` (the feature registry), plus one row per plan in `tblTierFeatures` | `g2ml_featureAllowed()` / `g2ml_featureLimit()` in the same file |

What the older limits do at launch (#209, checked 2026-11-28):

- `maxLinks` (50 on Free) is the limit on switched-on links (`isActive = 1`, including ones past their end date). `web/Go2My.Link/_functions/link_limit.php` checks it when `createShortURL()` makes a link and when the dashboard's edit page switches one back on (#327, decision D-024). So does `PUT /api/v1/urls/{code}` with `"is_active": true` (#441).
  - An organisation's links are counted together against its plan.
  - A person's links in no organisation (the `[default]` organisation) are counted for that person alone, against the Free plan: the active plan with the lowest `sortOrder`, read with the pricing engine off or on. This includes a link an organisation member makes on the home page while signed in (D-035). Links outside an organisation with no owner (made without an account) are not limited.
  - Global administrators are not limited: neither while signed in and acting, nor for any link a global administrator owns, in an organisation or not (which covers the API).
  - A new link is refused at the limit even if it is to be created switched off.
  - Counting and writing happen under a database lock named after the person or organisation (`GET_LOCK`), so two requests cannot both take the last place. A request that waits more than 5 seconds is refused with a "try again" message (the API answers 503 for a single create).
  - If the plan, the owner or the count cannot be read, the link is allowed and the error log says so (D-037). People and organisations are treated alike. A failed lock query is logged too, but the count is still made, without the lock, and the link is refused at the limit.
  - Removing a staff block (#325) restores the link without counting, so it can leave an owner above the limit (D-036).
- `maxCustomDomains` (0 on Free) is checked when a short domain is added.
- `hasAnalytics` (off on Free in the seed) is **not checked**: a Free organisation gets the statistics pages. What they show is limited by the statistics window below. `hasAPIAccess` is checked (#328; see `docs/API.md`).

### 🗓️ The statistics window (#259)

The registry feature `analytics.retention_days` says how many days of statistics a plan may **see**. Nothing is deleted or changed because of it.

| Plan | Free | Basic | Premium | Enterprise | A plan with no row |
| --- | --- | --- | --- | --- | --- |
| Days (`analytics.retention_days`) | 30 | 90 | 365 | No limit | 30 (the registry default) |
| Country figures (`analytics.geo_country`) | No | Yes | Yes | Yes | No (the registry default) |

- The rows come from seed `018` (fresh install) or migration `049` (existing database). To change a number, change that one `tblTierFeatures` row; the pricing and help pages say "30 days" in words, so change those too if Free changes.
- Read by `g2ml_analyticsWindowDays()` in `web/_functions/analytics.php`, the same with the pricing engine off or on. People in no organisation get Free's window. Global administrators have no limit.
- Applied to the Analytics page, the CSV download, both API analytics routes, `click_count` in the API's link replies, the click figures on the dashboard home, My Links and the edit page, and the click counts in a person's own data export (D-048, still to be confirmed by the legal review). The staff screen is not limited.
- Country figures (D-046) are left off the Analytics page, and the CSV download and the API answer `403`, unless the plan includes them.
- If the plan cannot be read, the dashboard shows 30 days and hides country figures, and the error log says so (D-045). This is the opposite of the limits on creating things. The API answers `503` instead, so that a program does not take the shorter window as the truth (#434).
- Windowed counts add `tblActivityLog` rows to `tblDailyClickCounts` (#256, see "Daily click counts" below), so they include Do Not Track and Global Privacy Control visits and times when `analytics.log_activity` was off. Such visits made before migration `050` were never dated and are only in the all-time counter.
- A new page or route that shows statistics must apply it itself: the query functions do not.

New features deliberately do **not** get a new column. Adding a column for every feature means a schema change and a deploy each time; the registry means the owner moves a feature between plans by changing **one row**, with no code change:

```sql
UPDATE tblTierFeatures
   SET valueBoolean = 1
 WHERE tierID = 'basic'
   AND featureUID = (SELECT featureUID FROM tblFeatures
                      WHERE featureSlug = 'linkspage.hide_branding');
```

A change takes effect on the next page view: the checks run when a setting is saved **and** again when the public page is shown, so a customer who moves to a cheaper plan loses the extra straight away, with no clean-up job.

### 📈 API requests a day per plan

Free 100, Basic 5,000, Premium 50,000, Enterprise 75,000 (D-169). The number is held twice: in
`tblSubscriptionTiers.maxAPIRequestsPerDay` and in the plan's `api.requests_per_day` row of `tblTierFeatures`.
Keep the two the same when you change one. Fresh installs get them from seeds `001` and `018`; an existing
database gets the Enterprise number from migration `063`.

### 🔌 Works with the pricing engine off or on

The registry tables belong to the pricing engine (`web/_sql/schema/036_pricing_engine.sql`), whose master switch `billing.pricing_engine_enabled` ships **off**. The two new functions give the **same answer either way**:

- With the switch **off**, they ask `g2ml_pricingResolveOrgTier()` in `web/_functions/pricing.php` directly. That function never checks the switch itself.
- With the switch **on**, the organisation's tier already carries the same resolved values.

In both cases the same rows are merged in the same order: the registry default, then the plan's row, then any per-organisation override in `tblOrgFeatureOverrides`.

> 🐛 **Fixed in LP-01:** three switches could never actually be turned on: the master switch, and the two usage-metering switches (`billing.usage_metering_enabled` and `billing.usage_event_log_enabled`). They are `boolean` settings, `getSetting()` returns a real PHP `true` for them, and `pricing.php` compared the value with the text `'1'`. The switches now work. They are still seeded **off**, and turning any of them on is a separate owner decision.

#### ⚠️ Before deploying LP-01: check that all three switches are still off

Until now, a stored "on" value (`1`, `true`, `yes` or `on`) was silently ignored because of the bug above. After this release it takes effect straight away. So if anyone ever set one of these directly in the live database, deploying would quietly switch the pricing engine or usage metering on. No admin screen writes these settings, so only a direct database edit could have done it, but it costs one query to be sure:

```sql
SELECT settingID, settingScope, settingScopeRef, settingValue
  FROM tblSettings
 WHERE settingID IN ('billing.pricing_engine_enabled',
                     'billing.usage_metering_enabled',
                     'billing.usage_event_log_enabled');
```

Every row returned should have `settingValue` = `0`. No rows at all is also fine, because a missing setting counts as off. The code only reads the `System` and `Default` rows here, but a row at any level that is not `0` is worth asking about. If one is not `0`, ask the owner whether it was meant, and set it back to `0` before deploying unless they say otherwise.

The same check is step 1 of the deploy steps in [DEPLOYMENT.md](DEPLOYMENT.md) ("Migration `021` — the LinksPage feature registry") and owner action **A10** in [PRE_LAUNCH_CHECKLIST.md](../PRE_LAUNCH_CHECKLIST.md), which are the pages followed during a deploy.

### 🛡️ What happens when something goes wrong

| Situation | `g2ml_featureAllowed()` (yes/no) | `g2ml_featureLimit()` (numbers) |
| --- | --- | --- |
| The `[default]` organisation, or a GlobalAdmin | ✅ Allowed | ✅ Unlimited |
| A database or system error | ❌ Denied, and one line in the error log | ✅ Allowed, unlimited |
| A feature name that is not in the registry (usually a typo) | ❌ Denied, and one line in the error log | ✅ Allowed, unlimited, and one line in the error log |
| A plan with no row for the feature | The registry default (off for every LinksPage feature) | The registry default |

The statistics window is the one exception: it is read with
`g2ml_featureLimitOrFallback()`, which on a fault gives the shortest window
(30 days) and hides country figures (#259, decision D-045).

The yes/no check fails **closed** on purpose: every feature behind it is an optional extra on a page that still works without it, so a fault can only hide a paid extra — it can never block creating a link, a redirect or a login. The number check fails **open**, like the older `g2ml_checkLimit()`, because a limit only ever blocks creating something, and a fault in this system must never block a legitimate action.

To read a limit's value rather than test a count against it (for example how many days of statistics a plan may see), call `g2ml_featureLimit($org, 'linkspage.analytics_retention_days', 0)` and use `['limit']`. `null` means unlimited. (That LinksPage feature is separate from the links' `analytics.retention_days` above, and nothing reads it yet.)

A LinksPage whose organisation was deleted has a `NULL` `orgHandle`. Callers pass `''` in that case, which resolves to the Free plan; they never skip the check.

### 📋 The registered features and their proposed plan values

These values are a **proposal for the owner to confirm** (issue #216). Each one is a single row and can be changed later without any code change.

| Feature name (`featureSlug`) | Free | Basic | Premium | Enterprise | Built in |
| --- | --- | --- | --- | --- | --- |
| `linkspage.hide_branding` | No | Yes | Yes | Yes | LP-03 |
| `linkspage.seo` | No | Yes | Yes | Yes | LP-04 |
| `linkspage.click_tracking` | Yes | Yes | Yes | Yes | LP-05 |
| `linkspage.analytics_retention_days` | 30 days | 90 days | 365 days | All time | LP-06 |
| `linkspage.scheduled_links` | No | Yes | Yes | Yes | LP-07 |
| `linkspage.password_protect` | No | No | Yes | Yes | 🔜 not built yet |
| `linkspage.image_upload` | No | Yes | Yes | Yes | 🔜 not built yet |
| `linkspage.verified_badge` | No | No | Yes | Yes | 🔜 not built yet |
| `linkspage.lead_capture` | No | No | Yes | Yes | ❌ needs legal sign-off |
| `linkspage.tracking_pixels` | No | No | Yes | Yes | ❌ needs legal sign-off |
| `linkspage.embeds` | No | No | Yes | Yes | 🔜 not built yet |
| `linkspage.all_templates` | Yes | Yes | Yes | Yes | describes today; not enforced through the registry |
| `linkspage.agegate` | Yes | Yes | Yes | Yes | describes today; not enforced through the registry |
| `linkspage.custom_domain` | No | Yes | Yes | Yes | describes today; not enforced through the registry |

### 📁 Files

- 🗄️ **Fresh installs:** `web/_sql/seeds/023_linkspage_feature_registry.sql`
- 🚢 **Databases installed before it:** `web/_sql/migrations/021_linkspage_feature_registry.sql` (the same statements; safe to run more than once). Run migration `020` first, **even on a database that already has it**: a re-run is the only thing that corrects the master switch's stored description, which used to say the pricing tables were "completely inert" with the switch off. The deploy steps, including the check that migration `019` is in place first, are in [DEPLOYMENT.md](DEPLOYMENT.md) ("Migration `021` — the LinksPage feature registry").
- 🔧 **The checks:** `web/_functions/entitlements.php` — `g2ml_featureAllowed()`, `g2ml_featureLimit()`
- 🔧 **The merge rules:** `web/_functions/pricing.php` — `g2ml_pricingResolveOrgTier()`

Re-running the seed or the migration never overwrites a plan value someone has changed since; it only refreshes each feature's description.

> ✅ **MariaDB (Dreamhost) — fixed 2026-09-21, issue #183.** Schema `036` used to fail to create `tblTierFeatures` on MariaDB 11.4 (its generated column `effectiveFromKey` was refused). Without that table no plan had any LinksPage extra: the yes/no check denied them all (short links, redirects and logins were never affected — they do not use this table). The fix replaces a `CAST` the schema used to rely on with a plain `TIMESTAMP` literal, which both MariaDB and MySQL accept; confirmed by importing the full schema into a throwaway MariaDB 11.4 container with 0 errors. `.github/workflows/mariadb-import.yml` now checks the fresh-install files — `web/_sql/schema`, `web/_sql/procedures`, `web/_sql/seeds` — against MariaDB 11.4 on every change under `web/` or `tests/`, and since #330 also runs the whole database suite against that MariaDB on PHP 8.4 (`.claude/programme/run-tests.sh` runs it on MySQL 8.4 and MariaDB 11.4 locally, see `tests/README.md`), but it does **not** import `web/_sql/migrations` as a whole (the suite runs only migrations `044` and `046` against old-shaped tables), so a MariaDB-only fault written into a migration still needs checking by hand, and the workflow is a warning check, not a required one (a red result does not by itself block a pull request). Still check that `tblTierFeatures` exists after installing on the real production database before relying on these features — that workflow proves MariaDB 11.4 in general, not the exact point release Dreamhost runs.

## 🔧 Stored Procedures

Located in `web/_sql/procedures/`.

| Procedure | Purpose |
| --- | --- |
| `sp_lookupShortURL` | 🔍 Resolve short code with alias chain (max 3 hops), date validation, domain lookup |
| `sp_logActivity` | 📝 Insert structured activity log entry |
| `sp_generateShortCode` | 🎲 Generate unique random alphanumeric short code |

🔇 **A database error now propagates (#197).** Both procedures used to
catch every SQL error inside the procedure itself, and each folded it into
a different existing outcome: `sp_generateShortCode` turned it into the
same `NULL` it already returns after running out of attempts, and
`sp_lookupShortURL` turned it into a bare `status='error'` with no further
detail. Either way, a wrong collation, a missing table or a permissions
problem was indistinguishable from ordinary bad luck, and the real MySQL
message was thrown away. Both procedures now let a genuine error reach
PHP, where `dbCallProcedure()` (`web/_functions/db_query.php`) logs the
real MySQL message; their normal, non-error outcomes (`not_found`,
`expired`, running out of random codes to try, and so on) are unchanged.

## 🛡️ Staff Block on Short Links (#325)

A global administrator can switch any short link off (owner decision D-023).
`tblShortURLs` records this in `staffDisabledAt` (UTC time, empty when there is
no block), `staffDisabledByUserUID`, `staffDisableReason` and
`staffPreviousIsActive`. Switching off also sets `isActive` to 0. While the
block is there `sp_lookupShortURL` returns `staff_disabled` with no fallback
address, so an organisation cannot send the blocked link's visitors somewhere
else, and the information page shows no destination (D-027). The check
`CK_url_staff_disabled_off` stops `isActive` being set back to 1 while the block
is there, whichever code tries.

Removing the block puts `isActive` back to `staffPreviousIsActive` (D-026). My
Links, the edit page, the API's delete and account erasure set that value to 0
when they switch off a blocked link, so it stays off. Erasure also applies a
"keep for a period" end date to a blocked link that was on before the block.

Every block and removal is written to `tblActivityLog` (`staff_link_disabled`,
`staff_link_unblocked`), even when activity logging is switched off. Existing
databases: `web/_sql/migrations/046_staff_link_switch.sql`, after `044`.

## 🧽 Erasing a Short Link (#447)

An app with the `urls:erase` permission can have a link it made through the API erased (owner
decisions D-165 and D-170). The row stays in `tblShortURLs`, emptied, with `erasedAt` set, so that
its code is never used again; `sp_lookupShortURL` answers `not_found` for it. The check
`CK_url_erased_empty` stops it being switched on or filled in again. `tblLinkErasures` holds one
row per erasure (who asked and when, nothing that was erased); the daily limit
(`api.link_erasures_per_day`) is counted from it, and the timed job uses it to finish clearing the
link's history. Code that reads links leaves erased ones out with `g2ml_linkNotErasedSQL()`, and
`tests/unit/link_erased_readers_test.php` fails when a new file forgets. Existing databases:
migration `064_link_erasure.sql`, then the procedure, then the code.

## 🔎 What Changed Since a Time (#441)

`GET /api/v1/urls?updated_since=` reads `tblShortURLs.updatedAt`, which every change to a link moves on and a
click deliberately does not (D-144). Changing only a link's tags moves it too. The index
`IDX_url_org_updated` (`orgHandle`, `updatedAt`) serves it; existing databases: migration
`068_link_updated_index.sql`.

## 🔁 Safe Retries of API Creates (#440)

`tblAPIIdempotency` holds one row for each API create call that sent an `Idempotency-Key` header: the key,
a fingerprint of the header's value and of the request, what happened, and (for a success only) the reply's
data, so that a repeat is answered the same way. `activeKeyHash` is set while the name is taken; the unique
key over (`apiKeyUID`, `activeKeyHash`) stops two calls claiming one name. **No row is ever deleted.** After
24 hours, or after a refusal, `activeKeyHash` becomes `NULL` and `replyData` is emptied. `replyData` is also
emptied when its link is erased or its owner's account is erased. The work is in
`web/_functions/api_idempotency.php`. Existing databases: migration `067_api_idempotency.sql`.

## 🗓️ Daily Click Counts (#256)

Owner decision D-044 and #243 decisions 7 and 30. Schema
`web/_sql/schema/050_daily_click_counts.sql`; existing databases:
`web/_sql/migrations/050_daily_click_counts.sql`.

**What is stored.** `tblDailyClickCounts` holds one row per link per UTC day:
`orgHandle`, `shortCode`, `statDate`, and two numbers.

- `unloggedClicks`: clicks that wrote no `tblActivityLog` row. The redirect
  (`web/G2My.Link/public_html/index.php`) adds 1 with one statement on the
  primary key when the visitor asked not to be tracked (Do Not Track or Global
  Privacy Control while `analytics.respect_dnt` is on, or
  `compliance.always_assume_dnt` on), when `analytics.log_activity` is off, or
  when writing the log row failed. The decision is
  `g2ml_redirectShouldLog()` in `web/_functions/dnt.php`, the same test
  `logActivity()` makes; the write is `g2ml_analyticsCountUnloggedClick()` in
  `web/_functions/analytics.php`. A failure is written to the error log and the
  visitor is still sent on.
- `purgedClicks`: clicks whose `tblActivityLog` rows the purge later deleted.

**What is not stored.** No IP address, location, browser, device, referring
page, time of day or account, and for such a visit the IP address is not looked
up. Before #256 a visitor sending only Global Privacy Control still had their
location looked up, because the redirect checked only the Do Not Track header.

**How counts use it.** A count over a period is the `tblActivityLog` rows
(`logAction` `redirect`, `logStatus` `success`) plus `unloggedClicks` and
`purgedClicks` for each whole UTC day from the day the period starts to the day
it ends. No click is in both. `g2ml_analyticsTotals()` (which also reports the
added part as `totalOnlyClicks`), `g2ml_analyticsClicksOverTime()`,
`g2ml_analyticsTopLinks()`, `g2ml_analyticsLinkClicksSince()` and
`g2ml_analyticsUserClicksSince()` all add it, so the Analytics page, the CSV
download, the API totals and `click_count`, the dashboard and link counts and
the data download include it. The breakdowns, the human/bot split and the
distinct-IP figure do not: nothing else is known about these clicks.

**Counts are never lost.** The age clean-up (off unless a number of days is set, D-065) only blanks IP addresses and
browser details and keeps the rows. The purge (`retention.activity_log_purge_days`,
`0` and so off at launch) works one whole UTC day at a time and, in one
transaction, locks the day's rows, adds that day's clicks per link to
`purgedClicks` and then deletes them; if it cannot keep the counts it deletes
nothing (`g2ml_retentionPurgeActivityLogDay()` in `web/_functions/cron.php`). A
row can stay up to one day longer than the setting (D-050). Only the scheduled
endpoint purges, under the job's advisory lock; the page-load fallback never
does. Each count reads the log and the daily table in one statement, so it
sees a purged day either before or after the purge, never half way. Nothing
deletes from `tblDailyClickCounts`, account erasure included: it holds no
personal data.

**Not done here (left on #256).** Daily counts by country, device, referrer,
browser and operating system; counting bots separately in the daily numbers;
and a job that rolls the existing history into daily rows. None is needed for
the counts to be right, because the detailed rows are kept and the purge keeps
the counts before it deletes anything.

## 🚀 Migration Strategy

Migration scripts are located in `web/_sql/migrations/`.

### 📋 Migration Sequence

Run by `web/_sql/move_old_data.php` (#317), which checks the old tables first
(`web/_sql/dry_run.sql`) and verifies everything after
(`web/_sql/verify_old_data_move.sql`). Every step is safe to run again, never
merges into or overwrites a row the new site already has, and lists every old
row it leaves behind, with the reason.

0. 🧾 **Record tables** (`000`) — `tblLegacyImportMap` (each old row brought
   across and what it became; an old account is recorded by a SHA-256 of its
   username — still personal data, kept so that a second run never brings an
   erased person back) and `tblLegacyImportSkipped` (each old row
   left behind, with its reason). They exist only in a database the move has
   run in, and should be dropped once the move is finished for good.
1. 🏢 **Organisations** (5 records) — preserve `custOrgHandle`
2. 👤 **Users** (7 records) — invalidate all passwords, map roles
3. 🏷️ **Categories** (4 records) — add organisation FK
4. 🔗 **Short URLs** (480 records) — preserve `urlUID`, set `isActive=1`, map org FK, set the owner (`createdByUserUID`) and the g2my.link code (`sharedShortCode`)
5. ⚙️ **Settings** (23 definitions + 1 value) — only those the new site does not have
6. 👥 **Account types** (`008`) — for the old accounts only
7. 📊 **Activity Log** (about 621K records in the 2026-12-08 export) — all of it, copied exactly, in batches
8. ⏭️ **Skip** `tblQRCodes` (handled by separate first-party QR service)
9. ⏭️ **Skip** `tblLicenses` (legacy NetPLAYER)

### 🚀 Zero-Downtime Cutover

1. 🚢 Deploy new redirect engine to staging subdomain
2. ▶️ Run migration scripts against new database
3. ✅ Test all 480 URLs against staging environment
4. 🌐 DNS cutover (old domains → new service)
5. ⏳ Old service remains active during DNS propagation
6. 🗑️ Decommission old service after verification

## 📐 Conventions

### 🏷️ Naming

- 📋 Table names: `tblPascalCase` (e.g., `tblShortURLs`, `tblUserSessions`)
- 📋 Column names: `camelCase` (e.g., `shortCode`, `createdAt`, `isActive`)
- 🔑 Foreign keys: `FK_{child}_{parent}` naming convention
- 📇 Indexes: `IDX_{table}_{column}` naming convention
- 🔧 Stored procedures: `sp_camelCase` (e.g., `sp_lookupShortURL`)

### 🔢 Data Types

- 🔑 Primary keys: `INT UNSIGNED AUTO_INCREMENT` or `CHAR(36)` UUID
- ✅ Booleans: `TINYINT(1)` with 0/1 values
- 🕐 Timestamps: `DATETIME` with UTC timezone
- 🔗 URLs: `TEXT` (not VARCHAR, to support long URLs)
- 🌐 IP addresses: `VARCHAR(45)` (supports IPv6)
- 📄 JSON data: `JSON` column type where appropriate

### 🔒 Security

- ✅ All queries use MySQLi prepared statements
- ❌ No raw SQL string concatenation
- 🔐 Sensitive columns encrypted with AES-256-GCM
- 🔑 Passwords hashed with Argon2id (bcrypt fallback)

## 📚 Related Documentation

- 📋 [ARCHITECTURE.md](ARCHITECTURE.md) — System architecture overview
- 📡 [API.md](API.md) — API endpoint reference
- 🚢 [DEPLOYMENT.md](DEPLOYMENT.md) — Deployment and hosting guide
