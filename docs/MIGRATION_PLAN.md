# 🚀 Go2My.Link — Migration Execution Plan & Launch Checklist

> Reference and launch checklists for moving from the legacy MWlink service to the new Go2My.Link platform and launching v1.0.0.

🧰 **The steps to follow, in order, are in [INSTALL.md](INSTALL.md)**, which
brings the new installation and the old data move together. This plan explains
what the files do and holds the checklists.

## 📋 Document Info

| Property | Value |
| --- | --- |
| **📅 Created** | 2026-02-23 |
| **📌 Phase** | Phase 6 (Pre-Launch) |
| **🔗 Related Issue** | [#67 — Migration execution plan and launch checklist](https://github.com/MWBMPartners/GoToMyLink/issues/67); the old data move made runnable and tested in #317 |
| **📄 See Also** | [DEPLOYMENT.md](DEPLOYMENT.md), [DATABASE.md](DATABASE.md) |

---

## 1️⃣ Pre-Migration Checklist

Complete **all** items before beginning the migration:

### 🗄️ Database

- [ ] Back up the old MWlink database (a full export). Today it is called
      `mwtools_mwlink`; this plan calls it OLD_NAME, because nothing depends
      on its name any more (#317)
- [ ] Keep the backup in two places you control, on your own devices; it is
      never uploaded (D-010)
- [ ] Verify the backup by loading it into the throwaway database of the
      practice run ([INSTALL.md](INSTALL.md), step 9). ⚠️ Export files can
      contain `DROP TABLE` and `USE` lines, and the old and new databases share
      table names
- [ ] Create the new database on Dreamhost (any name; this plan calls it
      NEW_NAME, and the setup wizard and the data move are told it)
- [ ] 🚨 Both databases on the **same database host** (on Dreamhost: the same
      database host name). A **new database user with a new password** is made
      for the new site and given read access to the old database; **never reuse
      the old service's user**, whose password leaked (D-015, #93). The data
      move reads the old database and writes the new one through one
      connection, so it cannot work across two servers
- [ ] Confirm the server is MySQL 8.0+ or MariaDB 10.4+ (Dreamhost runs
      MariaDB; the move is tested on MySQL 8.4 and MariaDB 11.4)
- [ ] Confirm InnoDB storage engine is available

### 📁 Application Files

- [ ] All 25 schema files (`web/_sql/schema/` — `000`, `010`–`015`, `020`–`021`, `030`–`036`, `044`, `045`, `046`, `050`, `055`, `057`, `060`, `064`, `067`) are current and tested
- [ ] All 105 seed files (`web/_sql/seeds/`, listed in Phase C below) are current and tested
- [ ] Both stored procedures (`web/_sql/procedures/sp_generateShortCode.sql`, `sp_lookupShortURL.sql`) are current — ⚠️ `sp_logActivity.sql` no longer exists (DELETED; direct `INSERT` now)
- [ ] The old data move's files (`web/_sql/migrations/000`–`004`, `006`–`008`, run by `web/_sql/move_old_data.php` — there is no `005`) pass their check against the real export (`--step=check`, Phase D). The schema catch-up files (`009`–`021`, `042`, `043`, `044`, `045` onwards) are for databases made from older files; see Phase D and `docs/DEPLOYMENT.md`
- [ ] After installing: the setup wizard wrote `auth_creds.php` and made the encryption keys; a private copy is kept ([INSTALL.md](INSTALL.md), steps 22 and 23)
- [ ] CAPTCHA keys configured (Turnstile or reCAPTCHA): both the site key and the secret key, then each form tried in a real browser (#334; INSTALL.md step 41)

### 🚨 Server Steps Around the Cutover

- [ ] 🚨 **The `live/` copy has its credentials.** The app starts only from
      `live/<Comp>/.auth/auth_creds.php` plus the shared
      `live/_auth_keys/auth_creds.php`, and the automatic upload creates
      neither. The setup wizard makes both, and needs go2my.link pointing at the
      copy to do it; `g2my.link` waits until the data has moved
      ([`INSTALL.md`](INSTALL.md), steps 14 to 22).
- [ ] 🚨 **#93 — legacy database password: note it now, act later.**
      `web/G2My.Link/public_html_legacy/dbConfig.php` still holds a
      real-looking live database credential (untracked and gitignored). **The old
      live site uses it, so do not change the password, delete the user or remove
      `public_html_legacy` before the cutover.** Do all of that at
      [INSTALL.md](INSTALL.md) step 49, after the last run of the data move
      (owner decision D-015; D-102).

### 🌐 Infrastructure

- [ ] `go2my.link` and `admin.go2my.link`: DNS and HTTPS certificates in place
      **before** the setup wizard ([INSTALL.md](INSTALL.md), step 5)
- [ ] `g2my.link`: **change nothing** while the old service answers there; its
      web folder, PHP version and certificate are set at the switch (INSTALL.md,
      step 45)
- [ ] `lnks.page` configured in the Dreamhost panel
- [ ] `.htaccess` files deployed to all `public_html/` directories
- [ ] PHP version set to 8.4 or 8.5 for each domain when it is pointed at the new
      copy (8.6 only after checking it; checklist A28)

### 🧪 Testing

- [ ] Run the check before moving against the real export on a throwaway
      local database first (owner decision D-010):
      `php web/_sql/move_old_data.php --old-db=OLD_NAME --new-db=NEW_NAME --step=check`
      (it runs `web/_sql/dry_run.sql`; see Phase D)
- [ ] PHP lint passes on all files: `php-parallel-lint web/`
- [ ] Test new database schema import on a staging database first

---

## 2️⃣ Migration Execution Steps

> ⏱️ **Estimated time:** 1-2 hours, plus the activity history (about 63
> batches of 10,000 rows, for about 621,000 rows in the 2026-12-08 export; on this host you run file 09 in phpMyAdmin once per batch,
> see [INSTALL.md](INSTALL.md), Part 4).

> 🧭 **Phases A–C are what the setup wizard does** (`admin.go2my.link/setup/`,
> [INSTALL.md](INSTALL.md), Part 3): it builds every schema, procedure and seed
> file into the database you name, records each step, then creates the first
> administrator. It is the only way to install the site. The lists below are
> reference only: they show what the wizard runs, in order, and are not
> instructions to follow. Phase D, the old data move, comes after the wizard.

### Phase A: Schema & Seeds (New Database)

The files the wizard runs, **in order** (each starts with
``USE `mwtools_Go2MyLink`;``; the wizard skips that line, and
`000_create_database.sql`'s `CREATE DATABASE`, and uses the database you name):

```
Step A1:   web/_sql/schema/000_create_database.sql
Step A2:   web/_sql/schema/010_core_settings.sql
Step A3:   web/_sql/schema/011_core_subscription_tiers.sql
Step A4:   web/_sql/schema/012_core_organisations.sql
Step A5:   web/_sql/schema/013_core_users.sql
Step A6:   web/_sql/schema/014_org_invitations.sql
Step A7:   web/_sql/schema/015_account_types.sql
Step A8:   web/_sql/schema/020_shorturls_categories_tags.sql
Step A9:   web/_sql/schema/021_shorturls_advanced_redirects.sql
Step A10:  web/_sql/schema/030_analytics.sql
Step A11:  web/_sql/schema/031_api.sql
Step A12:  web/_sql/schema/032_linkspage.sql
Step A13:  web/_sql/schema/033_payments.sql
Step A14:  web/_sql/schema/034_legal_compliance.sql
Step A15:  web/_sql/schema/035_translations.sql
Step A16:  web/_sql/schema/036_pricing_engine.sql
Step A17:  web/_sql/schema/044_form_attempts.sql
Step A18:  web/_sql/schema/045_scheduled_job_runs.sql
Step A19:  web/_sql/schema/046_contact_messages.sql
Step A20:  web/_sql/schema/050_daily_click_counts.sql
Step A21:  web/_sql/schema/055_test_copy_values.sql
Step A22:  web/_sql/schema/057_test_copy_access.sql
Step A23:  web/_sql/schema/060_upgrade_ledger.sql
Step A24:  web/_sql/schema/064_link_erasures.sql
Step A25:  web/_sql/schema/067_api_idempotency.sql
```

⚠️ **A7 (`015_account_types.sql`) is not optional** — its absence was
previously undocumented here, but Phase D's `008_migrate_account_types.sql`
hard-depends on the `tblAccountTypes` / `tblUserAccountTypes` tables it
creates and will fail without it (see that migration's own header).

### Phase B: Stored Procedures

```
Step B1: web/_sql/procedures/sp_generateShortCode.sql
Step B2: web/_sql/procedures/sp_lookupShortURL.sql
```

⚠️ B2 stops, on purpose, on a database that does not have `tblShortURLs.erasedAt`: a new install has it from
step A8; an existing database needs migration `064` first.

⚠️ **Historical:** `sp_logActivity.sql` was **DELETED** — it does not exist
in `web/_sql/procedures/` any more. The application performs a direct
`INSERT` into `tblActivityLog` instead (`web/_functions/activity_logger.php`).
Only **2** stored procedures exist today; do not attempt to import a third.

### Phase C: Seed Data

```
Step C1:   web/_sql/seeds/001_subscription_tiers.sql
Step C2:   web/_sql/seeds/002_default_organisation.sql
Step C3:   web/_sql/seeds/003_default_settings.sql
Step C4:   web/_sql/seeds/004_linkspage_templates.sql
Step C5:   web/_sql/seeds/005_languages.sql
Step C6:   web/_sql/seeds/006_phase3_settings.sql
Step C7:   web/_sql/seeds/007_phase4_settings.sql
Step C8:   web/_sql/seeds/008_phase5_settings.sql
Step C9:   web/_sql/seeds/009_phase6_settings.sql
Step C10:  web/_sql/seeds/010_phase6_translations.sql
Step C11:  web/_sql/seeds/011_account_types.sql
Step C12:  web/_sql/seeds/012_email_settings.sql
Step C13:  web/_sql/seeds/013_cuercode_settings.sql
Step C14:  web/_sql/seeds/014_redirect_ssrf_settings.sql
Step C15:  web/_sql/seeds/015_api_settings.sql
Step C16:  web/_sql/seeds/016_utm_tracking_settings.sql
Step C17:  web/_sql/seeds/017_geolocation_settings.sql
Step C18:  web/_sql/seeds/018_pricing_feature_registry.sql
Step C19:  web/_sql/seeds/019_pricing_settings.sql
Step C20:  web/_sql/seeds/020_cron_gdpr_settings.sql
Step C21:  web/_sql/seeds/021_missing_ui_translations.sql
Step C22:  web/_sql/seeds/022_help_translations.sql
Step C23:  web/_sql/seeds/023_linkspage_feature_registry.sql
Step C24:  web/_sql/seeds/029_linkspage_privacy_translations.sql
Step C25:  web/_sql/seeds/057_form_rate_limit_settings.sql
Step C26:  web/_sql/seeds/058_truthful_marketing_translations.sql
Step C27:  web/_sql/seeds/059_link_destination_translations.sql
Step C28:  web/_sql/seeds/064_linkspage_avatar_icon_translations.sql
Step C29:  web/_sql/seeds/065_linkspage_manage_error_translations.sql
Step C30:  web/_sql/seeds/066_org_members_unknown_action_translation.sql
Step C31:  web/_sql/seeds/067_dashboard_access_translations.sql
Step C32:  web/_sql/seeds/068_small_fixes_translations.sql
Step C33:  web/_sql/seeds/069_home_meta_description_translation.sql
Step C34:  web/_sql/seeds/070_offline_page_translations.sql
Step C35:  web/_sql/seeds/071_form_feedback_translations.sql
Step C36:  web/_sql/seeds/072_accessibility_translations.sql
Step C37:  web/_sql/seeds/073_linkspage_layout_translations.sql
Step C38:  web/_sql/seeds/074_destination_check.sql
Step C39:  web/_sql/seeds/075_linkspage_announcement_translations.sql
Step C40:  web/_sql/seeds/076_shared_g2my_codes_translations.sql
Step C41:  web/_sql/seeds/077_deletion_link_choice_translations.sql
Step C42:  web/_sql/seeds/079_staff_link_switch_translations.sql
Step C43:  web/_sql/seeds/080_erasure_complete_translations.sql
Step C44:  web/_sql/seeds/081_dead_link_page_translations.sql
Step C45:  web/_sql/seeds/082_plans_and_pricing_translations.sql
Step C46:  web/_sql/seeds/083_api_plan_access_translations.sql
Step C47:  web/_sql/seeds/084_link_limit_translations.sql
Step C48:  web/_sql/seeds/085_visitor_limit_translations.sql
Step C49:  web/_sql/seeds/086_statistics_window_translations.sql
Step C50:  web/_sql/seeds/087_captcha_translations.sql
Step C51:  web/_sql/seeds/089_error_page_translations.sql
Step C52:  web/_sql/seeds/090_daily_click_counts_translations.sql
Step C53:  web/_sql/seeds/091_data_export_write_translations.sql
Step C54:  web/_sql/seeds/092_timed_jobs_screen.sql
Step C55:  web/_sql/seeds/093_unfinished_controls.sql
Step C56:  web/_sql/seeds/094_privacy_retention_translations.sql
Step C57:  web/_sql/seeds/095_breach_key_pause_translations.sql
Step C58:  web/_sql/seeds/096_cookie_choice_translations.sql
Step C59:  web/_sql/seeds/097_email_confirmation_translations.sql
Step C60:  web/_sql/seeds/098_old_record_periods.sql
Step C61:  web/_sql/seeds/099_contact_messages.sql
Step C62:  web/_sql/seeds/100_user_time_zone_translations.sql
Step C63:  web/_sql/seeds/102_timed_jobs_problem_notice.sql
Step C64:  web/_sql/seeds/103_masked_log_address_words.sql
Step C65:  web/_sql/seeds/104_checking_page_countdown.sql
Step C66:  web/_sql/seeds/106_display_settings_translations.sql
Step C67:  web/_sql/seeds/107_security_record_words.sql
Step C68:  web/_sql/seeds/108_test_copy_warning.sql
Step C69:  web/_sql/seeds/109_sign_up_terms_translations.sql
Step C70:  web/_sql/seeds/110_test_gate_translations.sql
Step C71:  web/_sql/seeds/111_cookie_list_translations.sql
Step C72:  web/_sql/seeds/112_session_signout_org_link_words.sql
Step C73:  web/_sql/seeds/113_accessibility_statement_translations.sql
Step C74:  web/_sql/seeds/114_display_help_words.sql
Step C75:  web/_sql/seeds/115_data_export_contents_words.sql
Step C76:  web/_sql/seeds/116_signin_length.sql
Step C77:  web/_sql/seeds/117_policy_storage_words.sql
Step C78:  web/_sql/seeds/118_captcha_settings_words.sql
Step C79:  web/_sql/seeds/119_data_download_copy_words.sql
Step C80:  web/_sql/seeds/120_terms_next_sign_in_words.sql
Step C81:  web/_sql/seeds/121_test_copy_values_words.sql
Step C82:  web/_sql/seeds/122_org_choice_organisation_words.sql
Step C83:  web/_sql/seeds/123_test_signin_choice.sql
Step C84:  web/_sql/seeds/124_followups_sign_out_and_devices_words.sql
Step C85:  web/_sql/seeds/126_expiry_and_signout_words.sql
Step C86:  web/_sql/seeds/127_maintenance_mode.sql
Step C87:  web/_sql/seeds/128_cuercode_staff_words.sql
Step C88:  web/_sql/seeds/129_privacy_direct_contact_words.sql
Step C89:  web/_sql/seeds/130_upgrade_notice_words.sql
Step C90:  web/_sql/seeds/131_updates_screen_words.sql
Step C91:  web/_sql/seeds/132_org_choice_unnamed_words.sql
Step C92:  web/_sql/seeds/134_erasure_and_contact_wording.sql
Step C93:  web/_sql/seeds/135_leaked_password_check.sql
Step C94:  web/_sql/seeds/136_maxmind_credit.sql
Step C95:  web/_sql/seeds/137_product_name_spelling.sql
Step C96:  web/_sql/seeds/138_help_lookup_wording.sql
Step C97:  web/_sql/seeds/139_session_cookie_wording.sql
Step C98:  web/_sql/seeds/140_link_erasure.sql
Step C99:  web/_sql/seeds/141_emergency_access_words.sql
Step C100: web/_sql/seeds/142_global_admin_page_words.sql
Step C101: web/_sql/seeds/143_link_creates_limit.sql
Step C102: web/_sql/seeds/144_api_key_notice_words.sql
Step C103: web/_sql/seeds/145_api_write_scope_words.sql
Step C104: web/_sql/seeds/146_invitation_limits.sql
Step C105: web/_sql/seeds/147_create_unknown_words.sql
```

⚠️ **All 105 must be loaded, in filename order.** The numbers have gaps (there
is no `024`–`028`, `030`–`056`, `060`–`063`, `078`, `088`, `101`, `105`, `125` or `133`); that is expected. Many
features read settings these seeds define, and the later ones hold the words
the pages show, so most pages without their seed show key names instead of
text.
This list matches `docs/DEPLOYMENT.md` → New Installation, step 4, as at
2026-12-24; if the two ever differ, the files in `web/_sql/seeds/` win.

### Phase D: The Old Data Move (#317)

> Owner decisions: **D-002** (the new install brings the old links and
> accounts), **D-010** (the owner supplies an export; it is tested on a
> throwaway local database first and never uploaded), **D-018** (all the old
> history comes across, copied exactly), **D-003** (g2my.link codes), **D-015**
> (the old database user is changed or deleted straight after the move).

#### 🧾 What is needed first

- The new database installed by the setup wizard from
  **today's** files. Every data-move file stops at once if the selected
  database is not a Go2My.Link database with today's schema.
- **Either** the old database already on the host, on the **same database
  server**, readable by the **new** site's database user (see the checklist in
  section 1), for the by-hand way; **or** a read-only user on the old server
  (which may be another server) and an empty temporary database on the new
  server, for the wizard's way (below). **The export file is never uploaded or
  imported on the host** (D-010); it is only for the practice run on your own
  computer.
- There is **no command line on the host**, so the real move is run either by
  the setup wizard (D-128, D-131) or by hand in phpMyAdmin
  ([INSTALL.md](INSTALL.md), Part 4), from files made on your own computer. The
  program below is for the practice run (D-010), or a host that does have
  command-line PHP.

#### 🧙 Through the wizard, from another server (D-128, D-131)

The setup wizard has an "old data" stage (`web/_functions/setup/old_stage.php`
and its screens). In plain words it:

1. connects to the old database with a read-only user and the details you type
   (encrypted by default, the certificate checked);
2. **copies** the seven old tables it needs into an empty **temporary database**
   on the new server, a batch at a time, so a closed browser or a stopped request
   can carry on later;
3. runs the **same** check (`dry_run.sql`), move files and verification
   (`verify_old_data_move.sql`) that the by-hand way runs, on that copy. Not one
   line of those files is changed for this; the old database's name in them is
   swapped for the temporary database's name when they are read;
4. offers "Bring newer records" to catch up with what the old service recorded
   since the copy was taken, then runs the check and move again;
5. **empties the temporary database** and forgets the old connection details at
   "Finish the old-data import".

Who may run it, and how the old password is held, are in
[INSTALL.md](INSTALL.md) (Part 4, way A) and [DEPLOYMENT.md](DEPLOYMENT.md)
("Bringing the old data across"). It has been tested only with **invented** data
on two throwaway database servers, not with the real data, not on the host and
not in a browser. The by-hand way stays as the back-up (D-128).

#### ▶️ One command

From a checkout of the repository, where command-line PHP can reach both
databases (on the owner's host it cannot: use [INSTALL.md](INSTALL.md),
Part 4):

```bash
php web/_sql/move_old_data.php --old-db=OLD_NAME --new-db=NEW_NAME --links-owner=Salem874
```

Both database names are given there and nowhere else: no file is edited.
`--new-db` can be left out on a host that has command-line PHP (the owner's does
not, D-103), where it is read from the shared
`web/_auth_keys/auth_creds.php` the setup wizard wrote (`DB_NAME`, with
`DB_HOST`, `DB_USER`, `DB_PASS`, `DB_PORT`). For a throwaway local database,
set `G2ML_MOVE_DB_HOST`, `G2ML_MOVE_DB_PORT`, `G2ML_MOVE_DB_USER` and
`G2ML_MOVE_DB_PASS` instead. `--step=check`, `--step=move` and `--step=verify`
run one part only. The program prints every table each step produces. Its
exit code:

- **0** — every step it ran finished, and, if it ran the verification, that
  said PASS or PASS (accepted). (`--step=check` or `--step=move` alone ends
  with 0 without any verification having run.)
- **1** — a step stopped (the check before moving, a migration file, or the
  connection), or the verification said FAIL.
- **2** — it was used wrongly: an unknown or misspelt option (refused before
  anything connects), a bad database name, or no credentials to connect with.
- **3** — the verification said **NEEDS YOUR DECISION** (below).

`--links-owner=Salem874` names the account that owns the old links that had
**no organisation** (owner decision **D-028**, which rules out leaving them
without an owner) and the links of any organisation with **no administrator**
(**D-140**). Leave it out and they have no owner, and the verification
says NEEDS YOUR DECISION; a later run with the option still gives them their
owner (see "Who owns the old links").

`--accept-link-decisions` and `--accept-history-decisions` are for after the
owner has read the verification's lists: each accepts one kind of question as
it is (see "The verification's three results").

`--accept-request-data` is for before the move. The old history rows carry a
column of "all the original data sent as part of the request" (`logReqData`),
which is copied exactly like everything else (D-018). The check counts how
many old rows hold a password-like word in it (`pass`, `pwd`, `secret`, `token`
or `key`, in any capitals; the words also match harmless text such as
`keep-alive`, `monkey`, `keyboard`, `compass` or `bypass`, so the count can be higher than the number of real secrets). It
shows only that number, never a value. When the number is above 0 the check
stops until the owner has read it and given this option. If the owner would
rather not bring those values across, that is a new decision.

#### 🔢 What it runs, in order

| Step | File | What it does |
| --- | --- | --- |
| Check | `web/_sql/dry_run.sql` | Changes nothing. **Stops with an error** naming the problem when the old tables are not the shape the move needs: a missing table or column, the wrong kind of value, an empty or repeated key, an old value longer than its new column (counting the "[Migrated from MWlink]" put in front of notes; nothing is ever cut short), or an unread old column that looks as if it switches rows off or says whether they are confirmed, or old request data holding password-like words that the owner has not accepted with `--accept-request-data` (only a count is shown). Also lists the old columns no script reads, and counts what the move will leave behind. The move never starts when this stops. |
| D1 | `web/_sql/migrations/000_prepare_old_data_move.sql` | Creates the two record tables `tblLegacyImportMap` (what has been brought across, and what it became) and `tblLegacyImportSkipped` (what has not, and why). |
| D2 | `web/_sql/migrations/001_migrate_organisations.sql` | Organisations, and each one's own short web address (trusted as `verified`, #160). |
| D3 | `web/_sql/migrations/002_migrate_users.sql` | Accounts. Every password must be reset (the old ones were plain text). Never merged into an account that already exists. |
| D4 | `web/_sql/migrations/003_migrate_categories.sql` | Link categories. |
| D5 | `web/_sql/migrations/004_migrate_shorturls.sql` | Short links: owner, number, code, destination, alias, UTM values, dates; `createdVia = 'import'`; and each link's g2my.link code by the rule of migration `044` (D-003). |
| D6 | `web/_sql/migrations/006_migrate_settings.sql` | Settings, only those the new site does not have at all. |
| D7 | `web/_sql/migrations/008_migrate_account_types.sql` | The account type of each old account (admin or user). Only adds what is missing; touches no other account. |
| D8 | `web/_sql/migrations/007_migrate_activity_log.sql` | The activity history, **all of it, copied exactly** (D-018), 10,000 rows per run; each row is linked to the account its old username belongs to when that account came across; the program repeats it until nothing is left (about 63 runs for about 621,000 rows in the 2026-12-08 export, and growing). |
| Verify | `web/_sql/verify_old_data_move.sql` | Changes nothing. Counts every kind of old row against what was brought and what was listed (none may be neither), lists every old row left behind with its old details, lists the things a person must look at (below), and compares every copied history row with its old row, value by value. It allows for, and counts, the deliberate clean-ups after the move, only on the rows they apply to (see Phase E). Ends with one line: PASS, NEEDS YOUR DECISION or FAIL (below). |

Each file is one transaction: a file that fails changes nothing, and the
files before it stay done. **Every step is safe to run again**: a row brought
across once is never brought again, never overwritten from the old data, and
never brought back after it has been deleted in the new site (a person who
deletes their account is not brought back by a second run). The only later
changes the move makes to rows it brought are to links: filling in an empty
g2my.link code, and giving an owner to a link it brought with none while
nobody has changed that link (see "Who owns the old links"). Every history
row is recorded once copied, so an old history row numbered below ones
already copied (for example one added since an earlier run) is still copied.

**Running it again** (D-018): the same run reads the old database as it is now.
(An updated export is only for another practice run.) Old rows that are new come
across; old rows that changed are **not** copied over the new site's rows, but
listed by
the verification for a person to decide: "Links that now differ from the old
row" (code, destination, alias) and "Other rows that now differ from the old
row" (organisations: name, web address, domain, fallback address; short web
addresses; accounts: email, first and last name, organisation; categories:
name, description, fallback address; settings: the value). **Not compared:**
notes, dates, UTM values, yes/no flags, link titles and categories, roles and
owners. A change to an old row that was left behind is not compared either;
that row is simply listed again.

#### 🚦 The verification's three results

- **FAIL** — an old row is neither brought nor listed, or the history is not
  complete and exact. Exit code 1.
- **NEEDS YOUR DECISION** — every row is accounted for, but an old link that
  worked does not work here: left behind (for any reason except having no
  code or no destination, which never worked), left off g2my.link, or (D-028,
  D-140) a moved link has no owner; or history rows look cleaned by
  the age clean-up while its switch is off, or copied history rows are
  gone (Phase E). Exit code 3. Decide each one, or accept them as they are
  (below).
- **PASS** (or **PASS (accepted)**) — nothing is left to decide.

The two kinds of question are accepted separately, once the owner has read
them: `--accept-link-decisions` for the link questions (sections 2 and 3) and
`--accept-history-decisions` for the history questions (section 4). The result
is PASS (accepted) only when every kind that has questions is accepted; the
overall line shows how many of each there are and which were accepted. The
verification also counts, for information only, copied history rows that
still hold an erased person's email address (a row copied by a later run
after the erasure); it does not change the result.

#### 🚫 What is left behind, and listed instead

Nothing is ever merged or overwritten. These old rows stay behind, each listed
with its reason in `tblLegacyImportSkipped` and, with the old details beside
it, by the verification:

| Reason | Meaning |
| --- | --- |
| `handle-taken` | An organisation made in the new site already has this handle (ignoring capitals). Its old members and links stay behind too (`org-not-moved`). |
| `domain-taken` | The organisation came across, but its short web address is already used here by another organisation (for example `g2my.link` itself). |
| `org-not-moved` | The row's organisation did not come across. (Organisation handles are matched ignoring capitals, as the old database did, so an account, category, link or setting naming `Acme` belongs to the organisation `acme`; it is stored with the organisation's own spelling.) |
| `no-username` / `no-email` | An old account with no username, or no email address (it could never set a password, because every password must be reset). |
| `username-taken` / `email-taken` | An account made in the new site already has this username or email (ignoring capitals). **This is how an old account with the same email as the setup wizard's administrator is handled**: it is listed, never merged (before #317 it would have quietly renamed the administrator). The detail gives the new account's number. |
| `no-id` | An old category with no ID. |
| `id-taken` | A category made in the new site already has this ID in the same organisation. (A **link** whose old number is taken is not left behind: it comes with a new number, listed by the verification as "Links with a new number"; nothing refers to a link by its number.) |
| `code-taken` | A link made in the new site already has this code in the same organisation. **Its destination is not changed** (before #317 it would have been quietly replaced). |
| `no-code` / `no-destination` | An old link with no code, or with neither a destination nor an alias. |
| `duplicate-in-old` | Two old rows that the new site cannot tell apart (codes, usernames or emails that differ only in capitals; two values of one setting). The first (lowest number, or first username in exact character order) comes across. |
| `setting-exists` | The new site already has this setting; the new one is kept. |
| `user-scope` | An old per-account setting: it refers to an old account number, which means somebody else here. |

**The old `[default]` organisation is never left behind as `handle-taken`**
(D-138, #403). The old service had its own `[default]`, the same name as the new
site's own organisation. It joins the new `[default]`: the new one keeps its
name, settings and notes, and the old one's accounts, categories and links move
into it. Its old administrator comes across as an ordinary user, because an
administrator of `[default]` would run the whole site. Its old short web address
becomes an extra (not the main), verified address of `[default]`, so old links
keep working there and no customer can claim it. Its links count as having no
organisation for their owner, so they go to `--links-owner` (D-028). The
verification's section "3f" shows the accounts, categories and links it brought
and what happened to the address.

Two more lists in the verification need a person, though nothing is missing:

- **Links left off g2my.link** because another link holds the code there
  (D-003). Each needs a new code or a short web address for its organisation.
  A default-organisation link in this list worked on the old service and does
  **not** work now.
- **Links with no owner** (next section).

#### 👤 Who owns the old links

A link shows in "My Links" and in a person's data export only when it has an
owner (`createdByUserUID`). The old tables, as far as the scripts know them,
do not record who made a link, so migration `004` works it out:

- a link of an organisation → that organisation's **administrator**, who can
  then edit it (owner decision **D-140**). An administrator is an active, not
  suspended account of the organisation with the Admin role (a staff grant
  that has run out does not count). With several, the one the old service
  named (`custAdminUsername`) wins; otherwise the lowest account number;
- a link of an organisation with **no** administrator → the account named with
  `--links-owner=Salem874` (D-140, the same account as D-028);
- a link with no organisation (or of the old `[default]`) → that same named
  account (D-028);
- nobody when no account is named and no administrator exists.

The named account must be active, not suspended and in `[default]`. Each link
the move brings without an owner is marked with a fingerprint of it as the
move left it (organisation, code, destination, alias, on or off). Every later
run applies the rule again to the marked links that still match their
fingerprint and still have no owner, for example after `--links-owner` was
forgotten. A link someone has changed, or whose owner was erased, is never
handed to anybody; it must be given an owner by hand.

**An administrator who arrives later** (owner decision **D-144**). When a link
goes to the named account only because its organisation has no
administrator, the move notes it. A later run that finds an administrator
passes the link on, unless anything about it has changed since: destination,
title, notes, category, dates, on or off, UTM values, tags, owner, or its
"last updated" time (a click does not move that time). A link staff have
switched off is left alone. No other owner is ever changed. The check after
moving lists, in section **3h**, every moved link still held by somebody who
is not an administrator although its organisation has one.

The check before moving counts the old links of organisations with and without
an administrator (an estimate: an account left behind for another reason can
move a link from the first count to the second). The check after moving lists
who owns the moved links, counted per organisation (section 3g), and asks for
a decision about any with no owner.

Links with no owner still work and still count clicks for their
organisation.

#### ✋ By hand (no PHP on the command line)

`--write-sql=FOLDER` writes numbered copies of every file with the old
database's name filled in. The steps for running them are in
[INSTALL.md](INSTALL.md), steps 12 and 27 to 39, with a check after each file
and a stop rule. This is the route for the owner's host.

#### 🧩 Migration `044` and the schema catch-up files

- **`044_shared_g2my_codes.sql` is no longer needed after `004`**: `004` now
  gives the links it brings their g2my.link code by the same rule (#289, #317).
  Running `044` afterwards is harmless. `044` no longer names a database: it
  works on the selected one.
- **`009`–`019`** patch columns, keys and checks that today's schema files
  already have. On a database **made by the setup wizard from today's files**
  none is to be run, including `016` and `019`: schema
  `011_core_subscription_tiers.sql` already creates
  `tblSubscriptionTiers.hasCustomHTML` and `010_core_settings.sql` already
  creates `settingScopeRefKey`, and `009`, `010` and `019` stop with an error.
  They are only for a database built up from **older** files, in this order.
- **Which files still name a fixed database.** Only the data move's files
  (`000`–`004`, `006`–`008`, `dry_run.sql`, `verify_old_data_move.sql`) and
  `044` work on the selected database. **Every other migration** (`009`–`021`,
  `042`, `043` and `045` onwards) still starts with ``USE `mwtools_Go2MyLink`;`` and
  so only works on a database of that name unless that line is removed. Every
  schema and seed file starts with the same line too; the setup wizard skips it and
  uses the database you name.
- **Other catch-up files after `019`** are covered in `docs/DEPLOYMENT.md`. A
  database made by the setup wizard from today's files does not need them
  (`052`, below, is a launch step).

```
Step D9:  web/_sql/migrations/009_cuercode_qr_integration.sql       ⚠️ SKIP if Phase A/B/C imported today's schema fresh — NOT idempotent, ERRORS if the CueRCode columns already exist
Step D10: web/_sql/migrations/010_org_invite_pending_key.sql        ⚠️ SKIP if genuinely fresh — NOT idempotent, ERRORS if pendingKey already exists
Step D11: web/_sql/migrations/011_api_request_log_index.sql        (idempotent no-op if already applied)
Step D12: web/_sql/migrations/012_api_request_log_ip_index.sql     (idempotent no-op if already applied)
Step D13: web/_sql/migrations/013_short_domain_verification.sql    (idempotent; also grandfathers pre-existing domains to 'verified')
Step D14: web/_sql/migrations/014_activitylog_analytics_indexes.sql (idempotent no-op if already applied)
Step D15: web/_sql/migrations/015_org_short_domain_linkspage.sql   (idempotent no-op if already applied)
Step D16: web/_sql/migrations/016_linkspage_custom_html.sql        🚨 MANDATORY on an older database — see below
Step D17: web/_sql/migrations/017_apikey_prefix_unique.sql         (idempotent no-op if already applied)
Step D18: web/_sql/migrations/018_deprecate_org_domains.sql        (Part 1 only — table COMMENT; Part 2 is a manual, owner-reviewed audit, never auto-run)
Step D19: web/_sql/migrations/019_settings_scope_dedupe.sql        🚨 MANDATORY on an older database — see below
```

Later catch-up files are described in
[DEPLOYMENT.md](DEPLOYMENT.md). One of them is a **launch step** rather than a
repair, for new and existing databases alike:
`052_retention_on_at_launch.sql` switches the clean-up of old records on and
changes the old 90-day anonymise period to 0, so that activity records are not
anonymised by age (D-065). A new install starts with the clean-up off (D-064).
Run it only after the owner has confirmed the old data moved correctly (#253;
checklist row A51).
`054_display_prefs.sql` adds the column that keeps a signed-in person's display
choice (#354; checklist row A63); run it on every existing database.
`056_terms_acceptance.sql` adds when each new account accepted the Terms and
which version (#355; checklist row A65); run it after `054`, before the new code.
Accounts moved from the old system are left empty, and are asked to accept the
Terms and confirm they are 16 or over at their next sign-in (#365, D-095;
checklist row A78); their short links keep working meanwhile.
`058_signin_length.sql` adds the two "Keep me signed in" columns to
`tblUserSessions` (#368; checklist row A74); run it on every existing database,
before or after the upload. Sign-ins that exist when it runs carry on unticked.
`059_org_choice_organisation.sql` adds which organisation each organisation
answer or e-mailed question is about, when it was asked and answered, the organisations the
person left but asked to have removed, and when somebody last joined an
organisation (#379, D-113, D-115; checklist row A80); run it on every
existing database with the upload. Requests already saved record none and are
read the safest way (see `docs/DEPLOYMENT.md`, "Migration `059`").

🚨 **On a database made from older files, `016` and `019` are MANDATORY:**

- **`016_linkspage_custom_html.sql`** — without it, `tblSubscriptionTiers.hasCustomHTML`
  does not exist; `g2ml_getOrgTier()`'s lookup query then errors and the
  function **fails OPEN**, silently disabling ALL tier gating (link/domain/API
  limits + feature flags) for every organisation platform-wide.
- **`019_settings_scope_dedupe.sql`** — without it, duplicate System-scope
  `tblSettings` rows can coexist (the old UNIQUE key treats NULL as distinct),
  and `getSetting()` may read whichever stale/ambiguous duplicate the query
  happens to return first for platform-wide kill-switches and feature toggles.

`009` and `010` are the opposite case: they are **NOT idempotent** and will
**error** if run against a database that already has their fix (i.e. one
provisioned from today's schema/seed files) — confirm via
`SHOW COLUMNS`/`SHOW CREATE TABLE` before running them if there is any doubt
about this database's schema history.

#### 🔐 Straight after the move

- Read every list the verification printed, and decide each row (#317).
- Switch `g2my.link`, run the move one last time, then delete the old service's
  database user or change its password (owner decision **D-015**, #93). The new
  user stays, but its access to the old database is removed
  ([INSTALL.md](INSTALL.md), steps 45 to 49).
- The move cannot be run again after that (D-018 reruns happen before it). The
  two record tables may then be dropped.

#### 🌐 The old database on another server (back-up route 2, work item L8)

When the old database is on a different server from the new one, the move cannot
read both in one statement. The command-line program can first copy the old
tables it needs into a temporary database on the new server, then run the move
and the check on that copy. Run it on your own computer, not on the host.

```bash
php web/_sql/move_old_data.php --copy-from-old --old-host=OLD_HOST --old-user=READER \
  --old-db=OLD_NAME --temp-db=TEMP_NAME --new-db=NEW_NAME --then-move
```

- **Privacy of the new-server connection.** The database password and every copied
  record travel to the NEW server, and when you run the program on your own computer
  that means across the internet. So the connection to the new server is encrypted:
  `--new-encryption=verify` is the default for a remote host, which checks the
  server's certificate (give the certificate file with `--new-ca-file=PATH` if the
  system list does not have it). On this computer (`localhost`, `127.0.0.1`, `::1`
  or a local socket) the default is `none`, because nothing leaves the computer.
  `--new-encryption=noverify` encrypts without checking the certificate and prints a
  warning. `--new-encryption=none` on a remote host is allowed only when you type it,
  and it prints a warning that the data would be readable on the network. After
  connecting, the program checks that the session really is encrypted.
- **Old-server encryption.** `--old-encryption` is `verify` unless you choose
  otherwise. Only `none` needs `--old-private-network`; `noverify` does not.
- **Who may run it (owner decisions D-134 and D-135).** The steps that write into the site
  (`--step=move`, `--step=all`, `--copy-from-old`, `--then-move` and `--finish`) run
  only (a) on a first install: `web/_auth_keys/.installed` is not there and the users table
  holds only global administrators and accounts the import itself brought in (rows of
  `tblLegacyImportMap`), or (b) for a global administrator on a site in use, whose user name and
  password come from `G2ML_ADMIN_USER` and `G2ML_ADMIN_PASSWORD` or are typed when asked (the
  password with the typing hidden, never on the command line). The connection must be on the
  `--new-db` database. `--step=check` and `--step=verify` only read, so they stay open. Any doubt
  (a database error, an unreadable lock file) refuses. A refusal changes nothing and exits with 4.
  The check is `g2ml_oldImportAllowed()` in `web/_functions/setup/old_import_gate.php`. It is a
  second line of defence: anyone who can run the program already holds database credentials, and it
  does not replace the wizard's own sign-in.
- **The old password is never put on the command line.** Set `G2ML_OLD_PASSWORD`
  for the run, or leave it out and the program asks for it, with the typing hidden.
  If the program is stopped with Ctrl+C, it puts the terminal's typing back on
  (where the PHP `pcntl` extension is present). A program killed with `kill -9` cannot
  do that; then run `stty echo` in the same terminal.
- `--then-move` runs the check, the move and the verification on the temporary
  copy. Add the Phase D options (`--links-owner`, `--accept-columns` and so on) as needed.
- `--finish` empties the temporary database. It connects to the old server again,
  read-only, because the copier needs the list of columns it copied. Delete the
  temporary database in the hosting panel afterwards.
- Exit codes: 0 done; 1 stopped (the copy failed or the old database does not fit);
  2 used wrongly; 3 needs your decision (an old column needs `--accept-columns=TABLE.COLUMN`);
  4 refused (not a first install and no global administrator, D-134).
- **Not yet run end to end over two servers.** The two-server tests exist
  (work item L6: `scripts/test-two-server.sh`, `tests/two_server/`, see
  `tests/README.md`), but this command-line entry itself has not yet been run
  end to end over two real servers. Only its refusals and option checks are
  tested by the unit tests.

**Decision applied from the owner's privacy principle (recorded as
[D-132](decisions/D-132-copy-route-encrypts-the-new-server-link.md); it adds to D-131).** The copy from an old
server runs on the owner's computer, so the connection to the new server must be
encrypted with the certificate checked by default. A plain connection is allowed only
on this computer, or when the owner types the setting by name, and then a warning
is printed. Recorded here because the decision came from the owner's standing
principle that personal data must not cross a network readable, not from a
question put to the owner.

### Phase E: Activity Log

The activity history is no longer a separate, optional step: it is step D8
of the move (owner decision **D-018**: all of it, copied exactly), and the
program repeats it until every row is copied. The fields go where the header
of `007_migrate_activity_log.sql` lists. Three new columns must hold a value:
an old row with no action, no IP address or no date gets a stand-in
(`unknown`, `0.0.0.0`, `1970-01-01 00:00:00`), and the old column's name is
listed in `logData.legacyReplaced` (the old date, when there was one, in
`logData.legacyActivityStart`), so the original can always be told apart. The
old secret keys (`custAPIKey`) are kept in `logData`, exactly as they were.
The four old history columns that earlier versions did not read (found in the
2026-12-08 export) are copied too, into `logData` under their own names, as the
old text: `toolVerBuildTime` and `requestLastUpdate` (times, `YYYY-MM-DD
HH:MM:SS`, a zero time as `0000-00-00 00:00:00`), `logReqIPHex` (the old IP
address in hex form) and `logReqData` (the original request data, which may
hold sign-in details or keys; see `--accept-request-data`; for an erased person's rows it arrives as `[erased]`, D-038). An empty (NULL) old
value is stored as a JSON null, like the other copied values; empty text stays
empty text. A history copied by an older version of step 007 does not have
them, and the verification then says those rows differ (such a history can
only exist in a test database). Each row is linked (`userUID`) to the account its old username belongs to,
when that account came across.

**Changes made on purpose after the move, which the verification allows —
only these, only on these rows, in exactly this form** (section 4 of
`verify_old_data_move.sql` and the header of `007_migrate_activity_log.sql`
say the same):

| Who | On which rows | Exactly what |
| --- | --- | --- |
| The age clean-up (`web/_functions/cron.php`), only if a period is set | Rows dated older than `retention.activity_log_anonymise_days` (0, the default, = never: D-065) | IP address set to `0.0.0.0`; browser details (`requestUserAgent`) emptied |
| Erasing a moved person (owner decision **D-038**, built in #247: `g2ml_eraseMovedHistory()` and `g2ml_eraseActivityLog()` in `web/_functions/data_rights.php`) | That person's rows: those whose old username belongs to an account the move brought that is now erased (`isActive = 0`). Erasure removes `userUID` from most rows, so the old username, through the import record, is how the row is traced | `logData.logUser`, `logData.custAPIKey`, `logData.logReqIPHex` (the old IP address in hex form) and `logData.logReqData` (the original request data, which probably repeats the key, username and browser details) set to exactly the text `[erased]` when they were not empty (an empty one stays empty); IP address `0.0.0.0`; browser details emptied. On rows that are **not clicks** (`logAction` other than `redirect`), also the referring page, request path and destination emptied; a click keeps them |
| The same erasure, its search for the person's email address | **Any** row | The address replaced with `[erased]` inside `logData`, the request path and the referring page. Accepted when the new value contains `[erased]`, the old value held the old email address of an erased moved account (plain, or with `@` written `%40`), and the two are identical once that address and `[erased]` are taken out, ignoring capitals. #247's exact word-boundary rules cannot be repeated in SQL, so this is the closest check; a value mentioning two erased people, or an address the person changed to after the move, shows as a difference |

**When the age clean-up is switched off.** Its master switch is
`retention.enforcement_enabled` (off as seeded). A row blanked the way the
clean-up blanks it, on a row old enough, cannot be told apart from one
blanked while the switch was on earlier, so when the switch is off now such
rows make the result **NEEDS YOUR DECISION**, never FAIL; when it is on they
are expected. A blanked row that is **not** old enough, and not explained by
an erasure, is a difference (FAIL) whatever the switch says.

**Copied rows that are gone.** The move never deletes a history row. A copied
row missing here counts as "deleted by the clean-up" when the switch is on,
the purge (`retention.activity_log_purge_days`, off by default) is set and the
row is older than its limit; any other missing copied row makes the result
NEEDS YOUR DECISION. An old row never copied is FAIL ("run step 007 again").

**Copied after an erasure.** A later run of the move copies a new old
row of an account that is already erased in the erased form straight away,
as above. It does **not** replace an erased person's email address inside
somebody else's row copied after the erasure: such a mention arrives as it
was in the old data.

Anything else, on any row, is a difference and the verification says FAIL.
If #247 changes the form it writes, change section 4 of
`verify_old_data_move.sql` and migration 007 with it. The verification
reports how many rows were cleaned by erasure and by the clean-up.

If step 007 stops with "the history record is in the old format", the
database was used with the first version of #317's step 007 (a test database
only); the header of `007_migrate_activity_log.sql` says how to start the
history again.

The old history does **not yet show in the statistics pages**: they count only
rows with `logAction = 'redirect'`, `logStatus = 'success'` and an
`orgHandle`, and the old rows have no `orgHandle` (the old history does not
say which organisation each row belongs to). The check before moving lists the
old actions and outcomes with their counts, so this can be decided once the
real export is in (see the next section).

### ❓ What only the real export can confirm

Nothing in the repository or its history describes the old tables apart from
the move scripts themselves. **Since 2026-12-08** the table definitions (not any
row) of the owner's export have been read, and the plan of that date
([plans/2026-12-08-installer-live-import-from-old-database.md](plans/2026-12-08-installer-live-import-from-old-database.md),
section 3) says what they show: the seven tables and the columns the move reads
are there; every date the move reads is a `TIMESTAMP` (so assumption 11's fear of
local times in `DATETIME` columns does not apply, and the copy must set both
connections to UTC); every table is MyISAM with `utf8mb4_unicode_ci` columns
(assumption 10); `custOrgHandle` may be empty; `settingsScope` may also hold an
empty text or `[Default]` (assumption 7, which `006` already handles); and four
`tblActivityLog` columns the move first did not read are now carried into the
history exactly as they are (D-018; they are in `007` and the verification),
while `urlReferer` and the category notes are still not read and are listed by
the check. That reading was not repeated here, so check the plan if you need a detail. Lengths of
real values, empty or repeated keys, and how the old service wrote its clicks
still only the check before moving can show. The scripts' assumptions, which the check before
moving tests precisely and the test copy (`tests/fixtures/legacy_mwlink_fixture.sql`,
invented data) follows, are:

1. **The tables and columns.** The seven tables read (`tblCustomerOrg`,
   `tblCustomers`, `tblCategories`, `tblShortURLs`, `tblSettingsDictionary`,
   `tblSettings`, `tblActivityLog`) and the 81 columns listed in
   `dry_run.sql` section 2 exist with those names.
2. **The kinds of value.** Link and activity numbers (`urlUID`, `logUID`) are
   whole numbers; dates are dates (the activity date a date and time without
   fractions of a second); the two yes/no columns are whole numbers; nothing
   copied is binary.
3. **The keys.** Organisation handles, organisations' short web addresses,
   category IDs and setting names are unique ignoring capitals; usernames are
   unique; link and activity numbers are unique and never empty.
4. **The lengths.** Every old value fits its new column (the check lists the
   longest of each).
5. **Who made each link.** Assumed not recorded, hence the owner rule above.
   If the check's "old columns the move does not read" shows a column that
   does record it, `004` should use it instead.
6. **What `custAdminUsername` holds**: the username of the organisation's
   administrator, who is also one of its accounts.
7. **What `settingsScope` and `settingsGroup` hold**: `System`,
   `Organisation` (with the organisation's handle as the group) or `User`.
8. **What the old activity words mean**: whether old clicks are recorded as
   `redirect` / `success`, and whether the old history should be made to show
   in the statistics (needs `orgHandle` worked out from each row's code and
   domain; not done in #317).
9. **That codes were case-sensitive in the old service**: if two old links of
   one organisation differ only in capitals, only one can come across.
10. **Collations and engine** (`docs/DATABASE.md`: MyISAM, utf8mb4). The move
    compares old and new text the new database's way whatever the old
    collation is, so this only matters if a column is not utf8mb4 and holds
    characters the conversion cannot keep.
11. **The time zone of the old dates.** The move copies every date and time
    as the old database shows it, with the session set to UTC, and the new
    site reads every stored time as UTC. If the old service stored local
    (UK) times in DATETIME columns, every old time is out by an hour in
    summer. A TIMESTAMP column is converted to UTC on the way, which is right.
    Since #353 the dashboard shows stored times in each person's own zone, still
    reading them as UTC, so this affects what is shown as well as when links
    start and stop.
12. **How the old service answered on g2my.link.** The move assumes links with
    no organisation opened on `g2my.link`, and that an organisation's links
    opened on its own short web address only. Links of an organisation with
    no verified short address are put on `g2my.link` (D-003), where they may
    not have opened before; links of an organisation with its own address are
    not, even if the old service also answered them on `g2my.link`.
13. **No on/off or confirmation columns.** The move switches every old link
    on. Accounts arrive switched on and with their email treated as
    **confirmed** (`emailVerified = 1`), so the password-reset email works:
    owner decision **D-034**, which rules out importing accounts switched off.
    If the export has an unread column whose name suggests a row is switched
    off, deleted, suspended or unconfirmed (words such as active, status,
    deleted, suspended, verified or confirmed), the check before moving stops
    and lists it:
    - for an **account** column, do not switch accounts off (D-034): look at
      what it says, then accept it with `--accept-columns=tblCustomers.NAME`
      (by hand: `SET @g2ml_dry_accept_columns = 'tblCustomers.NAME';` before
      the check), or ask the owner if it shows something D-034 did not
      foresee, such as deleted accounts;
    - for a **link, organisation or category** column, read it: either teach
      the move to use it, or accept it the same way as harmless.
14. **What `logUser` holds in the history**: assumed to be the old username.
    When it matches an account the move brought, the history row is linked to
    that account (`userUID`), so the account's export and erasure find it.
    Erasing that person strips their old username, key, IP address and
    browser details from those rows (owner decision **D-038**, built in #247;
    exactly as in the table in Phase E). Until #247 is merged, erasure blanks
    the IP address only. A history row copied before its account came across
    is not linked afterwards.

**Personal data in the record tables.** `tblLegacyImportMap` records an old
account by a SHA-256 of its old username. That is still personal data (it can
be matched against the old username) and erasure does not remove it, on
purpose: it is what stops a second run bringing an erased person back. Drop
both record tables once the move is finished for good.

## 3️⃣ Post-Migration Verification

### ✅ Data Integrity Checks

The verification at the end of the move (`web/_sql/verify_old_data_move.sql`,
or `php web/_sql/move_old_data.php --old-db=OLD_NAME --step=verify`) replaces
the hand-written count queries this section used to list. It must end with
`5. Overall | PASS`, or `PASS (accepted)` once the owner has accepted the link
lists (see "The verification's three results" in Phase D). Read its lists even then (section 2 of its output: every
old row left behind; section 3: links that differ, links with no owner, links
left off g2my.link, names filled in).

The new site's own contents, which the move does not touch, can still be
checked by hand:

```sql
SELECT COUNT(*) AS `total_settings` FROM `tblSettings`;
SELECT COUNT(*) AS `total_translations` FROM `tblTranslations`;
SELECT COUNT(*) AS `total_tiers` FROM `tblSubscriptionTiers`;      -- expect 4
SELECT COUNT(*) AS `total_languages` FROM `tblLanguages`;          -- expect 10
```

### 🔗 URL Resolution Testing

Test a random sample of migrated short URLs:

1. Select 10 random URLs: ``SELECT `shortCode`, `destinationURL` FROM `tblShortURLs` ORDER BY RAND() LIMIT 10;``
2. Once `g2my.link` points at the new copy, visit `https://g2my.link/{shortCode}` for each
3. Verify redirect goes to the correct `destinationURL`
4. Check that click counters increment in `tblShortURLs`

### 🏢 Organisation Domain Verification

For each migrated organisation with custom domains:

1. Verify `tblOrgShortDomains` entries exist with correct default flags
   (migration `001_migrate_organisations.sql` populates this table only —
   `tblOrgDomains` is a separate, ⚠️ **DEPRECATED (GT-6)** table that the
   legacy-data migration never touches; see `docs/DATABASE.md`)
2. Confirm migrated domains show `verificationStatus = 'verified'` —
   migration `001` now **grandfathers** every pre-existing short domain to
   `'verified'` (#160), since it was already live and serving traffic on the
   legacy platform and must not be forced to re-prove DNS ownership at
   cutover. Only `verified` + active domains are routable
   (`domain_resolver.php`), so this is what makes migrated partner domains
   resolve immediately rather than 404 until each org re-verifies.
3. Test custom domain resolution if DNS is already configured

---

## 4️⃣ DNS Cutover Plan

### 📅 Timing

- **When:** Weekday, early morning UTC (minimal traffic)
- **Duration:** Allow 48 hours for full DNS propagation
- **Rollback window:** only until [INSTALL.md](INSTALL.md) step 49, when the old
  database user is deleted straight after the last move run (D-015). There is no
  fixed number of hours; keep the old service in place until then

### 🔄 Preparation (24 Hours Before)

Only for a domain whose DNS record has to move (not `g2my.link` before its
switch):

1. Reduce its DNS TTL to **300 seconds** (5 minutes)
2. Wait for the old TTL to expire (typically 24 hours)
3. Verify the reduced TTL is propagated: `dig +short go2my.link`

### 🔀 Cutover Steps

The order is set in [INSTALL.md](INSTALL.md): go2my.link and
admin.go2my.link first, **with DNS and certificates in place before the
setup wizard** (INSTALL.md, steps 5 and 14); `g2my.link` only after the data move
has passed (step 45), then the move is run once more. Until then change nothing
about `g2my.link`, including its DNS settings.

For each domain, at its turn:

1. **Update the A record** to the Dreamhost IP, if it does not already point there
2. **Verify CNAME** for `admin.go2my.link` → `go2my.link`
3. **Check the certificate** (Let's Encrypt, from the Dreamhost panel) before
   using the domain; the setup wizard needs it for `go2my.link`
4. **Test HTTPS**: certificates must be valid
5. **Test redirects**: `http://` must redirect to `https://`
6. **Test short URL resolution** once `g2my.link` has switched:
   `https://g2my.link/abc123` must redirect correctly

### 📊 DNS Propagation Monitoring

Check propagation status every 2 hours for the first 12 hours:

```bash
# Check A record propagation
dig +short go2my.link
dig +short g2my.link
dig +short lnks.page

# Check HTTPS is working
curl -sI https://go2my.link | head -5
curl -sI https://g2my.link/test | head -5
```

### ⏪ Post-Propagation (48+ Hours)

1. Restore DNS TTL to default (3600 seconds / 1 hour)
2. Confirm all domains resolve correctly from multiple locations
3. Decommission the old hosting only after step 49 (keep the old database and
   backups for at least 30 days)

---

## 5️⃣ Rollback Procedure

If critical issues are discovered after migration:

### 🗄️ Database Rollback

There is **no maintenance mode**: the setting `maintenance.enabled` exists, but
no code reads it. To stop the new site, change the web folders in the panel.

1. Possible only **before** [INSTALL.md](INSTALL.md) step 49 (the old service's
   database user is still there). Put back `g2my.link`'s old web folder, old PHP
   version and every other setting noted in step 45. The old service still uses
   the old database, which the data move only reads. Links made on the new site
   will not open on the old one.
2. A failed move file is cured by fixing the cause and running it again. **Never
   restore a database backup while `g2my.link` points at the new site**; the only
   restore after a switch is after step 1, and it loses what was made since the
   backup (INSTALL.md, "Starting the move again"). Never import the old export on
   the host (D-010, D-105).

### 🌐 DNS Rollback

1. Revert A records to old hosting IP
2. Wait for DNS propagation (5 minutes if TTL was reduced)
3. Verify old service is responding

### 📁 Application Rollback

1. `git revert` to the last known-good commit
2. Re-deploy via SFTP
3. Verify the application is functioning

### 📝 Incident Documentation

After any rollback:

1. Document the issue in `DEV_NOTES.md`
2. Create a GitHub issue for the root cause
3. Determine fix before re-attempting migration

---

## 6️⃣ Post-Launch Monitoring

### ⏱️ First 4 Hours (Active Monitoring)

Check every **30 minutes**:

- [ ] `tblErrorLog` — No new critical errors
- [ ] `tblActivityLog` — Request patterns look normal
- [ ] All 3 domains responding with HTTPS
- [ ] Short URL redirects working (test 3 random URLs)
- [ ] Login flow working (test forgot-password email delivery)
- [ ] Cookie consent banner appearing for new visitors
- [ ] Display settings page saves each choice; g2my.link and lnks.page follow the device

### 📅 First 24 Hours

Check every **2 hours**:

- [ ] Dreamhost server access logs — No 500 errors
- [ ] Dreamhost server error logs — No PHP fatal errors
- [ ] SSL certificates valid on all domains
- [ ] DNS resolution stable from multiple geographic locations

### 📅 First 7 Days

Check **daily**:

- [ ] Error log trends — No recurring issues
- [ ] Activity log volume — Consistent with expected traffic
- [ ] All migrated URLs still resolving correctly
- [ ] Email delivery working (verification, password reset)
- [ ] No user reports of broken links

---

## 7️⃣ Launch Checklist

> ✅ Complete all items before announcing the launch.

### 🗄️ Database & Data

- [ ] New database created and schema imported
- [ ] All seed data loaded (subscriptions, settings, languages, translations)
- [ ] All stored procedures installed
- [ ] The old data move run against the old database on the host (Phase D, D-105),
      with the links owner set to `Salem874` by the
      `SET @g2ml_move_links_owner` line (D-028, D-140), and `verify_old_data_move.sql` ends
      with `5. Overall | PASS` (or `PASS (accepted)`), by hand in phpMyAdmin
      ([INSTALL.md](INSTALL.md), Part 4)
- [ ] Every list it prints read and decided: old rows left behind, links left
      off g2my.link, links with no owner, links that differ (#317)
- [ ] All ~480 URLs, ~7 users (passwords invalidated), ~5 organisations, ~4
      categories and the whole activity history accounted for (the
      verification's counts)
- [ ] Old database user changed or deleted (D-015, #93)
- [ ] 🚨 `tblSubscriptionTiers.hasCustomHTML` exists (without it tier limits silently stop). A new install has it; only a database from older files needs migration `016`
- [ ] 🚨 `SHOW INDEX FROM tblSettings WHERE Key_name = 'UQ_setting_scope' AND Column_name = 'settingScopeRefKey';` returns one row. A new install has it (running `019` there errors); only a database from older files needs `019`

### 🌐 Infrastructure

- [ ] DNS A records pointing to Dreamhost for all 3 domains
- [ ] Admin subdomain CNAME configured
- [ ] SSL certificates active and valid on all domains
- [ ] HTTPS enforcement working (HTTP → HTTPS redirect)
- [ ] HSTS headers present in responses

### 🔒 Security

- [ ] `auth_creds.php` has production credentials
- [ ] `ENCRYPTION_SALT` is a unique 64-character hex string
- [ ] `auth_creds.php` not accessible via browser (returns redirect)
- [ ] Private folders are not served: asking each domain for
      `/_auth_keys/auth_creds.php`, `/.auth/auth_creds.php` and
      `/_functions/security.php` gives a refusal, a "not found" page or the
      domain's fallback, never the file's contents (these folders sit outside
      every web directory)
- [ ] 🚨 `live/<Comp>/.auth/auth_creds.php` confirmed present on all 3
      components, with `live/_auth_keys/auth_creds.php` (§1, "Server Steps Around
      the Cutover")
- [ ] 🚨 #93 — after the last move run (INSTALL.md step 49): old database user
      deleted or its password changed, and `public_html_legacy/` removed from the
      server
- [ ] CSP headers present on all domains
- [ ] CSRF protection working on all forms
- [ ] Rate limiting active on URL creation and login
- [ ] Account lockout working after failed login attempts

### 🏷️ The live copy is marked as live (#158)

Do both at the switch-over. Without them account erasure and data retention can
stop without anything on screen saying so.

- [ ] 🚨 `live/.g2ml-channel` exists on the server and contains the single word
      `live` (in a set-up without the automatic upload: `web/.g2ml-channel`).
- [ ] 🚨 One real call to the timed-job address returns `200`. This needs
      timed jobs switched on and a token made on the staff page
      `https://admin.go2my.link/staff/timed-jobs` (#178); until then it
      answers `404` whatever the file says, so repeat this check on the day the
      jobs are switched on. `job=retention` runs only the clean-up jobs, as far
      as their own settings allow, never account erasure:

```bash
read -rs TOKEN
curl -sS -w '\n%{http_code}\n' -H "X-G2ML-Cron-Token: ${TOKEN}" \
  'https://admin.go2my.link/cron?job=retention'
```

  The answer must end with `200` and show `"environment": "production"` (or
  `"status": "skipped"` if a run is already going).

- [ ] No new "This copy is not marked as live" row in `tblErrorLog`.

### 🖥️ Application

- [ ] Homepage loads and URL shortening form works
- [ ] Registration → Email verification → Login flow works
- [ ] Dashboard shows correct link counts
- [ ] Link creation, editing, and deletion work
- [ ] Short URL redirects work on g2my.link
- [ ] Info/preview page works at `/info/{code}`
- [ ] All static pages load (about, features, pricing, contact)
- [ ] Organisation creation and management works

### ⚖️ Compliance

- [ ] Cookie consent banner appears for new visitors
- [ ] Cookie preferences modal works (accept/reject/customise)
- [ ] DNT/GPC headers respected (non-essential tracking suppressed)
- [ ] Privacy dashboard accessible (consent, export, deletion)
- [ ] Data export generates downloadable JSON
- [ ] All 5 legal pages load with full content (terms, privacy, cookies, copyright, AUP)
- [ ] Legal pages display correct version numbers

### 📱 PWA & Accessibility

- [ ] PWA manifest.json loads on all 3 domains
- [ ] Service worker registers without errors
- [ ] Skip-to-content link works (Tab key on page load)
- [ ] All forms have associated labels
- [ ] Screen reader can navigate all pages
- [ ] Every choice on the Display settings page works

### 🐛 Monitoring

- [ ] `tblErrorLog` logging PHP errors correctly
- [ ] `tblActivityLog` logging requests correctly
- [ ] Debug output shown only to a signed-in global administrator (`?debug=true`)
- [ ] External uptime monitoring configured (UptimeRobot or similar)

---

## 📚 Related Documentation

- 📋 [DEPLOYMENT.md](DEPLOYMENT.md) — Hosting and deployment procedures
- 🗄️ [DATABASE.md](DATABASE.md) — Database schema reference
- 📋 [ARCHITECTURE.md](ARCHITECTURE.md) — System architecture overview
- ♿ [ACCESSIBILITY.md](ACCESSIBILITY.md) — Accessibility standards
- 🌍 [TRANSLATION.md](TRANSLATION.md) — Translation guide
