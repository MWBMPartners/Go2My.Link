# 🧠 Go2My.Link Project Memory

> 🚦 **2026-09-23 — read this first, then [.github/HANDOFF.md](../../.github/HANDOFF.md).**
> A **build programme** (59 items when agreed; 63 in the build plan as at 2026-11-02) is under way on branch `feat/2026-09-21-linkspage-and-sweep`, agreed
> with the owner on 2026-09-21/22 after comparing LinksPage with Linktree, Beacons and about twenty
> other "link in bio" services. **The owner's 45 decisions are GitHub issue #243 and are binding.**
> The plan, the build order and what is already done are in
> [.claude/programme/build-plan.json](../programme/build-plan.json) (with a schema and a unit test);
> each item's full plan is posted on its own GitHub issue; `.claude/programme/README.md` says how to
> run the next batch.
>
> **Headline decisions that change the product:** no tier feature is hard-coded any more — tiers,
> features (yes/no or a number), per-organisation exceptions, prices and coupons are all edited in a
> new GlobalAdmin screen, and the public pricing page is generated from that data; people without an
> organisation count as the Free plan and can buy a paid plan in their own name; Free = 50 active
> links + 30 days of visible statistics; analytics counts are kept for ever while IP addresses are
> removed after 90 days (configurable, and the privacy policy reads the number from the setting);
> the pricing engine's switch becomes environment-aware because all three components share ONE
> database.
>
> **Twelve pieces already finished and pushed** — see the handoff for the list with commit IDs. Among
> them: the pricing engine's on/off switch never worked (it compared a yes/no setting against the
> text "1"); the schema could not install on MariaDB, which the live host runs; LinksPage save bugs
> lost social links and stored the font as "0"; avatars and icons could never display; data export
> and erasure ignored LinksPages entirely. The handoff also lists the GDPR gaps this found
> (#244–#247) and the traps that cost time.
>
> **2026-11-02:** the site polish sweep (#277–#288) and the security review for CVE-2026-111497
> (#302) are finished and pushed; the 59-item programme resumes after them. What changed, and the
> traps it found, are in **"Site polish sweep"** near the end of this file.
>
> **Deep analysis and planning now use Opus, one agent at a time** (owner, 2026-09-23 — it used to be
> Fable first). **Codex must be told its model on this machine:** `-c model="gpt-6-astra"`.

> 📦 **Portable copy** — this directory is the repo-tracked mirror of the Claude
> project memory so it travels to every machine/platform via git. See
> [.claude/README.md](../../.claude/README.md) for how it maps to the device-local auto-memory.
> Last synced: **2026-07-19**.

> 🚨 **2026-07-19 (supersedes everything below — read this first, then [HANDOFF.md](../../.github/HANDOFF.md)):**
> **A lost-work event and recovery happened.** Work done 2026-07-09→18 lived on an unpushed
> branch on another device; ~59 issues were closed citing commits that turned out not to
> exist once the branch was recovered and **rebased** onto the 9 commits the remote had
> gained independently — all those SHAs changed. 42 issues got a "commit references
> remapped" comment with their live SHAs. Treat any commit SHA cited in notes dated
> 2026-07-09→18 below as **historical/possibly stale** — the code they describe is real and
> in-tree, but the exact hash may have changed under rebase.
> Since reconciliation, four more issues were found + fixed: **#156** SFTP deploy was
> broken 100% (lftp parsed the `|` in `--exclude '(^|/)…'` regexes as a pipe operator,
> aborting all four mirror phases — fixed by single-quoting; it failed closed, nothing was
> ever uploaded/deleted). **#158** with deploy working, a dry run showed **47 removals**
> against live Dreamhost (`_auth_keys/`, `private_html/`, and a live brand-assets site at
> the SFTP root) — fixed by dropping `--delete` from the Phase-2 mirror + directory excludes;
> **deploy is currently DISARMED** (`vars.SFTP_ENABLED=false`). **#159** `phpstan.neon` used
> PHPStan 1.x-only keys, so the pinned 2.2.4 aborted on config while `continue-on-error: true`
> hid it — CI had been running **zero** static analysis; repaired, plus `dynamicConstantNames`
> for the per-entry-point `G2ML_*` constants. **#160** migration `001` inserted migrated short
> domains without `verificationStatus` (defaulted `pending`, router requires `verified` — every
> migrated partner domain would 404); fixed by grandfathering. Also: the `_auth_keys/` → `.auth/`
> rename had no live-server migration step and the installer never created `.auth/` — both fixed.
> PR **#157** re-aligned `main`/`alpha` (they had diverged with neither a superset) and landed
> the #156 fix. **Open issues: 32 of 160 total** (verify via `gh issue list`, counts drift).
> **CI is now 5 workflows:** `ci.yml` (Frontend/Backend gate — PHP lint + PHPStan L5 hard-fail
> since #159/#76; PHPCS advisory), `lint.yml` (actionlint), `php-lint.yml`, `release.yml`,
> `sftp-deploy.yml` (armed but disarmed via the `SFTP_ENABLED` var — see above).
> Still outstanding: **#93** (rotate the leaked legacy DB credential — MANUAL), the live
> `.auth/` rename, DB cutover incl. mandatory migrations **016** + **019**, legal sign-off on 5
> `{{LEGAL_REVIEW_NEEDED}}` docs, SIGNula/billing need owner credentials.

> 🏁 **2026-07-18 launch-prep close-out (supersedes the 2026-07-09/10 notes just below):**
> 20 commits (`feab6b1`→`cc3e2e7`); **open issues 61 → 28**. ~22 built-but-open issues closed
> with evidence (#38–#50 cluster, #75, #91, #92, #120, #135–#138, #145–#147) + a hygiene/a11y/db
> cluster fixed and closed (#109/#110/#112/#114–#119/#126/#128/#150 + #44 CSV export + #117
> No-Shorthand sweep). **PHPStan is now an enforced CI gate** (`phpstan.neon` fixed for 2.x;
> 45 shipping-code L5 errors → 0, root-caused, no baseline/ignore) — the phpcs half (~9,700
> findings) is deferred to follow-up **#153**, so #76 stays open for that half only. Two real
> bugs found+fixed along the way: `public_html_landing/index.php` blank logo `alt`
> (`$siteName` undefined) and a dead date-range-preset "active" highlight in the analytics
> dashboard (string-vs-int compare). New follow-ups filed: **#151** (UTM as an analytics
> dimension), **#152** (xlsx export), **#153** (phpcs). **Run migration
> `019_settings_scope_dedupe.sql`** on any existing DB before deploying (also: `sp_logActivity`
> removed, a DB now has 2 stored procedures, not 3). **Correction:** the leaked legacy
> `public_html_legacy/dbConfig.php` is already gone from disk (deleted ~2026-07-10, outside
> tracked work) — **#93 stays open**, the credential still needs actual rotation; do not infer
> it was rotated. See [HANDOFF.md](../../.github/HANDOFF.md) for the full close-out detail.

> 🚀 **[Launch Plan 2026-07-09](../../docs/LAUNCH_PLAN_2026-07-09.md)** — Fable-5 strategic launch & roadmap plan (11 sections: verdict, API arch, CueRCode contract, SIGNula OIDC, custom-domain DNS, tier ladder, Component C, exec backlog P0–P4). **Read this for current direction.**
> 🤝 **[HANDOFF.md](../../.github/HANDOFF.md)** — session pick-up point: what's done, in-flight, decisions pending, next steps.
> 📑 [Audit 2026-06-04](audit-2026-06-04.md) — full deployment-readiness audit; A+B launchable after fixes, C unbuilt; issues #93–#120 filed.
> 🗄️ [Installer, schema & CueRCode 2026-06](installer-schema-cuercode-2026-06.md) — the old web installer (since replaced by the setup wizard) + 2 critical schema fixes + CueRCode dynamic-QR integration; issues #121–#128.
> 🕓 [HISTORY.md](../HISTORY.md) — chronological work log.

> ⚠️ **2026-07-09 current state (supersedes the 2026-06-05 notes below):** the
> `autopilot/2026-06-05` + `hardening/cycle-2` runs reached **VERIFY PASS / COMPLETE**
> (merged PR #130; cycle-2 = commit `46fe7a5`). **~19–24 launch-hardening issues are
> fixed in CODE but still OPEN on GitHub** — close them with commit refs. A+B are
> **code-complete for launch**. Found + fixed **3 launch-blockers** (#135 login
> `avatarURL`→`avatarPath`, #136 registration missing `NOT NULL username`, #138 GDPR export
> non-existent cols) + a column-audit sweep (0 remaining P0). Closed 21 verified-fixed issues;
> filed 6 enhancement issues (#139–144).
> 🎉 **P1 API milestone shipped (2026-07-10):** #38 framework (key auth/scopes/DB rate-limit/log/
> envelope — `web/_functions/api_auth.php` + `api_ratelimit.php`, `public_html/api/v1/`) → #39
> endpoints (URL CRUD/bulk/list + org, BOLA-safe) → #145 CueRCode wiring (QR-link create/re-point/
> scan attribution; `createShortURL()` + `logActivity()` extended) → #75 OpenAPI 3.1 + self-hosted
> Redoc at `/api/docs`. All security-reviewed; 244 unit / 74 integration green. **CueRCode integrates
> via `/api/v1` with a `qr:link`-scoped key.**
> **Since shipped (2026-07-10):** #40 key UI, #91 custom domains, #41/#42 analytics, #146 premium-tier
> entitlement gating, #92 UTM, #147 CSRF fix, and **Component C (LinksPage) 6/6 COMPLETE** (#45 renderer,
> #48 mgmt UI, #47 picker+preview, #46 custom-domain fallback, #50 age-gate, #49 custom-HTML/WYSIWYG on
> Opus — DOM sanitiser + `script-src 'none'` CSP + premium-gated + kill-switch off). **⚠️ #49 deploy notes:**
> run **migration 016** before deploying to an existing DB (else `getOrgTier` fails-open, all gating off);
> keep custom-HTML OFF (default) until a security sign-off (highest XSS surface). **Remaining dev needs owner
> input:** SIGNula OIDC endpoints/creds, multi-provider billing (Stripe/PayPal/SIGNula keys), final tier
> naming/currency. ✅ API adversarial security cycle DONE (`bad789a`, 1 Medium fixed; residuals #149).
> ✅ geo #43 DONE (`89fb2e1`). **Owner ops/legal deferred:** #93 cred rotation, 480-URL migration (+ assign tiers — Free tier
> now enforced), legal sign-off, push/review the branch.
> **🌍 #43 IP geolocation shipped (2026-07-10):** vendored pure-PHP `MaxMind\Db\Reader`
> (maxmind-db/reader-php v1.13.1, Apache-2.0) at `web/_libraries/maxminddb/` — NO ext-maxminddb
> C extension required. `web/_functions/geolocation.php` — `g2ml_geolocateIP()` behind the
> `analytics.geolocation_enabled` setting (OFF by default) AND a file-exists check on the
> `.mmdb` (`analytics.geoip_db_path`, seed `017_geolocation_settings.sql`) — a total no-op,
> byte-identical redirect, when either is off/absent (proven by test). `logActivity()` INSERT
> extended to 26 bound columns (countryCode/regionCode/cityName trailing #23→26). Country added
> to the `g2ml_analyticsBreakdown()` dimension whitelist + a dashboard doughnut widget. CI fetch:
> `scripts/fetch-geoip.sh` + `sftp-deploy.yml` (uses the `MAXMIND_LICENSE_KEY` org secret; `.mmdb`
> is git-ignored, deployed via its own non-`--delete` mirror step so a failed fetch never wipes a
> working production database). **`analytics.geolocation_enabled` must be turned on manually,
> post-deploy, only after confirming the database landed.** 502 unit / 171 integration green.
> See **[HANDOFF.md](../../.github/HANDOFF.md)** for the live pick-up point. Do **NOT** merge stale local `main`
> (would resurrect the legacy engine + #93 credential file).

## 📋 Project Overview

- **Product:** Go2My.Link (URL shortening service) by MWBM Partners Ltd (MWservices)
- **Repo:** https://github.com/MWBMPartners/Go2My.Link
- **Tech Stack:** PHP 8.4 or newer (tested on 8.4, 8.5 and 8.6; 8.4 is the minimum), MySQL (MySQLi only), Bootstrap 5.3, HTML5/CSS3
- **Hosting:** Dreamhost shared hosting (no CLI/Composer)
- **3 Domains:** go2my.link (main, Component A), g2my.link (shortlinks, Component B), lnks.page (LinksPage, Component C)
- **Current state (2026-07-19):** A + B are code-complete for launch. **C (LinksPage) is BUILT** (6/6, #45–#50) — renderer, custom-domain fallback, templates, management UI, sanitised custom-HTML, age gate; custom-HTML is premium-gated with a kill switch OFF pending security sign-off. Public API v1, analytics/dashboard/CSV export, IP geolocation (gated off), UTM capture/forward (gated off), custom domains, and premium-tier entitlement gating are all BUILT too. Remaining work is owner-blocked (see the banner above and [HANDOFF.md](../../.github/HANDOFF.md)).

## 🏗️ GitHub Project Management

- **Org-level Project:** "Go2My.Link Development" (project #4, MWBMPartners org)
  - URL: https://github.com/orgs/MWBMPartners/projects/4
  - **Must be maintained throughout development** — update issue statuses as work progresses
- **160 issues total, 32 open** (measured 2026-07-19 via `gh issue list`; re-check, these drift fast) across **8 milestones** (Phase 5–11 + **v1.0.0 — Launch Hardening**, #13 — Phases 0–4 predate milestone tracking)
  - #1–#92: original build (≈59 closed / open count folded into totals above)
  - **#93–#128:** deployment-readiness audit + schema-review findings (2026-06-04) — mostly closed with commit refs since; **#93** (cred rotation) and **#127** (orgHandle decision) still open
  - **#129–#153:** launch-prep cycle (2026-07-09/10/18) — API, analytics, Component C, entitlements, CI hardening; open ones are owner-triage/for-consideration (#139–144, #149, #151–153)
  - **#154–#160:** CI/deploy hardening (2026-07-19) — see the top banner; #158/#159/#160 still open (deploy re-arm, phpstan follow-up, cutover checklist)
- Milestone assignment: launch-blocking/high/medium audit + schema items → **v1.0.0 — Launch Hardening** (#13); low/roadmap → v1.1.0+
- Labels: phase-0..11, component-A/B/C/shared/api/database, tier-1..4, priority-*, security, bug, infrastructure, compliance, documentation, etc. (NB: **no `accessibility` label** — WCAG work uses `compliance`)
- **Issue protocol:** Create issues for all bugs/features, close with commit refs, update project board

## 📊 Build Plan & Progress (Restructured 2026-02-23)

| Phase | Version | Name | Status |
|---|---|---|---|
| 0 | v0.1.0 | Scaffolding | ✅ Complete (7 issues) |
| 1 | v0.2.0 | Database | ✅ Complete (5 issues) |
| 2 | v0.3.0 | PHP Framework | ✅ Complete (11 issues) |
| 3 | v0.4.0 | Core Product | ✅ Complete (10 issues) |
| 4 | v0.5.0 | User System: Auth & Basic Dashboard | ✅ Complete (4 issues) |
| 5 | v0.6.0 | Organisation Management | ✅ Complete (1 issue) |
| **6** | **v0.7.0** | **Compliance, Legal & Pre-Launch** | ✅ Complete (v0.7.0 + v1.0.0-rc tagged) |
| — | **v1.0.0-rc** | **PRE-RELEASE CANDIDATE** | ✅ Tagged |
| — | **v1.0.0 — Launch Hardening** | **Audit + schema remediation (#13)** | ✅ Dev-side work complete on `launch-prep/2026-07-09`; remaining items are owner actions (see `.github/HANDOFF.md`) |
| 7 | v1.1.0 | API & Analytics | ✅ Complete — API framework/endpoints/keys/docs (#38–40, #75), analytics + dashboard + CSV export (#41/#42/#44), geolocation (#43, gated off), UTM (#92, gated off) |
| 8 | v1.2.0 | LinksPage | ✅ Complete (6/6, #45–#50) — Component C is BUILT, not scaffolding |
| 9 | v1.3.0 | Advanced Redirects | 🔜 6 issues (#51–56, post-launch) |
| 10 | v1.4.0 | Advanced Authentication (SIGNula) | 🔜 4 issues |
| 11 | v1.5.0 | Payments & Subscriptions (SIGNula) | 🔜 4 issues |

**Key restructuring (2026-02-23):** org mgmt (Phase 5) + legal/compliance (Phase 6) → v1.0.0-rc; post-launch phases reordered to prioritise API & Analytics; Advanced Auth and Payments deferred to SIGNula (Phases 10-11).

## 🚦 Launch Readiness

> ⚠️ **Historical snapshot below is the 2026-06-04 audit verdict** — superseded by the
> 2026-07-19 banner at the top of this file and by [HANDOFF.md](../../.github/HANDOFF.md). Kept for
> the record. Current one-liner: **A + B are code-complete for launch; Component C is BUILT**
> (not "not built" as this snapshot says); the launch-hardening branch was merged (PR #130,
> then #157 re-aligned `main`/`alpha`); remaining blockers are owner actions (#93 cred
> rotation, DB cutover, legal sign-off, SIGNula/billing credentials), not dev work.

- **Component A (go2my.link):** 🟡 ready-with-fixes. **Component B (g2my.link):** 🔴 was blocked (legacy DB password + 2 schema bugs) — fixes applied on the branch. **Component C (lnks.page):** ⛔ not built — must NOT be advertised beyond its coming-soon landing page.
- Fix branch **`audit/launch-hardening-2026-06-04`** (commits `6897165`, `9f58807`) — not yet pushed/merged.
- 🔴 **Outstanding manual action (#93):** rotate the plaintext legacy DB credential that was in `web/G2My.Link/public_html_legacy/dbConfig.php` (never committed to git; now gitignored; treat as compromised) and remove/archive that legacy dir.
- See [audit-2026-06-04](audit-2026-06-04.md) and [installer-schema-cuercode-2026-06](installer-schema-cuercode-2026-06.md) for detail; reports in `docs/AUDIT_2026-06-04.md` and `docs/SCHEMA_REVIEW_2026-06-04.md`.

## 🧰 First installation (the setup wizard since #383 W7b; the old `install/` installer is removed)

- **Setup wizard:** `web/Go2My.Link/_admin/public_html/setup/index.php`, screens and work in `web/_functions/setup/install_screens.php` and `install_steps.php`, access rules in `wizard_access.php`. Check, database, build (plan engine), first administrator, finish (lock).
- **Credential model:** the 3 components share ONE server-wide `web/_auth_keys/auth_creds.php`; each component's `<Component>/.auth/auth_creds.php` (dot-prefixed, renamed from `_auth_keys/` — see #160 and patterns.md) is a thin `require_once` include of it. The setup wizard writes the shared file and now also `mkdir`s each component's `.auth/` (0700) when absent (#160 — previously a fresh install couldn't bootstrap). The wizard's lock/token files stay at the shared `web/_auth_keys/.installed` / `.install_token` — unaffected by the rename.
- **GlobalAdmin creation:** `g2ml_hashPassword()` (Argon2id) + INSERT into `tblUsers` (role `GlobalAdmin`, org `[default]`) + `tblUserAccountTypes` (accountTypeID `global-admin`).
- Docs: `docs/INSTALL.md`. Runtime files `_auth_keys/.install_token` + `.installed` (shared) and each component's `.auth/auth_creds.php` are gitignored/untracked.
- ⚠️ **Live-server cutover gap (#160):** the rename has no live-server migration step yet — the production host still has the old `<Component>/_auth_keys/` dirs. The one-off fix is 3 `mv`s (`_auth_keys` → `.auth` per component); see .github/HANDOFF.md.

## 🎨 Display Modes (#354)

- No theme button any more. Four settings (colour scheme auto/light/dark, contrast, colour-blind friendly colours, movement) are chosen on the **Display settings** page (`/display`, main site and dashboard; form in `web/_includes/display_form.php`, rules in `web/_functions/display.php`). Read from the account, then the `g2ml_theme` cookie (only with optional cookies allowed), then the session, then the device (D-077 to D-082). `header.php` prints them on `<html>` as `data-bs-theme` and `data-g2ml-*`; "auto" is switched to dark before first paint by a small inline script. `js/theme.js` stores nothing (follows the device in "auto" and deletes the old local-storage item). Navbar and footer stay pinned dark. g2my.link and lnks.page follow the device only (`web/_functions/device_display.php`, D-079); the API pages read the same choice through `web/_includes/api_docs_display.php` (D-097). Full pattern: patterns.md, "Display Modes Pattern".

## 🚀 Phase 3 — Core Product (key files)

- Component B resolvers: `web/G2My.Link/_functions/redirect_resolver.php`, `domain_resolver.php`
- Component B error pages: `web/G2My.Link/public_html/404.php`, `expired.php`, `validating.php`
- Component B handlers: `web/G2My.Link/public_html/robots.php`, `favicon.php` (now falls back to `img/logo.png`)
- URL creation: `web/Go2My.Link/_functions/shorturl_create.php` (`createShortURL`, `rateLimit`, `verifyCaptcha`)
- API: `web/Go2My.Link/public_html/api/create/index.php` (POST JSON, CSRF, server-side CAPTCHA, no-JS fallback)
- Homepage form: `web/Go2My.Link/public_html/pages/home.php` + `js/app.js` (AJAX + copy)
- Static pages: about, features, pricing, contact, legal/{terms,privacy,cookies}
- Info page: `web/Go2My.Link/public_html/pages/info/index.php` (short code lookup)
- Settings seed: `web/_sql/seeds/006_phase3_settings.sql`

## 📡 Phase 7 — API & Analytics (early work, key files)

- **Email modernization:** `web/_functions/email.php` — multipart MIME (text/plain + AMP + HTML), dark mode, preheader, modern headers (#88)
- **Breach response:** `web/_functions/breach_response.php` — 6 functions (#89)
- **Breach admin page:** `web/Go2My.Link/_admin/public_html/pages/security/breach-response.php`
- **AMP templates:** `web/_includes/email_templates/amp/` (8 AMP4Email templates)
- **Settings seed:** `web/_sql/seeds/012_email_settings.sql`
- **Auth changes:** `loginUser()` checks `forcePasswordReset`, stores token in `$_SESSION`
- **Security audit:** issues #79–#90 created and closed (CRLF injection, path traversal, TOCTOU, transaction wrapping) — re-verified intact by the 2026-06-04 audit
- **UTM tracking (#92):** ✅ **SHIPPED** (`ea857f1`, 2026-07-10), settings-gated, OFF by default. Capture: `g2ml_extractTrackingParams()`; forward: `g2ml_appendUtmToDestination()` — both in `web/G2My.Link/_functions/redirect_resolver.php` + Component B `public_html/index.php`; settings seed `016_utm_tracking_settings.sql` (`redirect.forward_utm_params`, `analytics.capture_tracking_params`). #92 CLOSED. **Residual:** captured UTM lands in `tblActivityLog.logData` (JSON blob), not yet an indexed analytics dimension or dashboard breakdown — tracked in follow-up **#151**.
- **API framework (#38/#39):** ✅ **SHIPPED** and CLOSED, along with key-management UI (#40), OpenAPI 3.1 + self-hosted Redoc docs (#75), and CueRCode wiring (#145). See the header block above and [HANDOFF.md](../../.github/HANDOFF.md) for detail rather than duplicating here.

## 🔗 CueRCode Dynamic-QR Integration (2026-06, schema-ready)

- CueRCode is a separate first-party QR service. "Dynamic QR" = a QR encodes a Go2My.Link short code; editing the short URL's destination changes where the QR points. **No local `tblQRCodes`** — the QR record lives in CueRCode; it authenticates via `tblAPIKeys`.
- **Schema hooks (folded into base schema so fresh installs are ready):**
  - `tblShortURLs`: `createdVia` ENUM (incl. `cuercode`), `createdViaAPIKeyUID` (FK→`tblAPIKeys`, `ON DELETE SET NULL`, constraint added at end of `031_api.sql`), `qrCodeExternalID`, `qrCodeExternalUUID` (UNIQUE), `qrCodeLinkedAt`
  - `tblActivityLog`: `scanSource`, `qrCodeExternalID` (scan attribution)
  - Settings: `cuercode.*` (off by default) — seed `web/_sql/seeds/013_cuercode_settings.sql`
- **Migration (for already-deployed DBs):** `web/_sql/migrations/009_cuercode_qr_integration.sql` (clean, additive; the workflow-generated first draft was buggy `$$`-quoting and was replaced).
- Empirically verified on MySQL 9.6 (fresh import + migration on a pre-CueRCode schema). See [[installer-schema-cuercode-2026-06]].

## 🔑 Phase 4 — User System: Auth & Dashboard (key files)

- Auth engine: `web/_functions/auth.php` · Session: `web/_functions/session.php` · Email: `web/_functions/email.php`
- Email templates: `web/_includes/email_templates/` (8 HTML + 8 AMP)
- Auth pages: `web/Go2My.Link/public_html/pages/` (login, register, logout, forgot-password, reset-password, verify-email)
- Dashboard: `web/Go2My.Link/_admin/public_html/pages/` (home, links/{index,create,edit}, profile/{index,sessions})
  - ⚠️ link **edit** had a `notes`→`urlNotes` column bug (broke editing) — fixed on branch (#94)
- Password hashing: `g2ml_hashPassword()` / `g2ml_verifyPassword()` in `web/_functions/security.php` (Argon2id; bcrypt fallback)

## 🏢 Phase 5 — Organisation Management (key files)

- Core functions: `web/_functions/org.php` (18+ functions) · Invitation schema: `web/_sql/schema/014_org_invitations.sql`
- Settings seed: `web/_sql/seeds/008_phase5_settings.sql` · Email template: `org_invitation.php`
- Dashboard pages: `web/Go2My.Link/_admin/public_html/pages/org/` · Public accept: `pages/invite/index.php`
- Key permission: `canManageOrg($orgHandle)` — Admin of org OR GlobalAdmin
- Single-org model: `tblUsers.orgHandle` (`[default]` for unassigned)
- ⚠️ `UQ_org_email_pending` includes `status` → blocks re-invite cycles (#122, on branch backlog)

## ⚖️ Phase 6 — Compliance, Legal & Pre-Launch (key files) ✅

- DNT/GPC: `web/_functions/dnt.php` · Cookie consent: `cookie_consent.php` + `web/_includes/cookie_banner.php`
- Data rights: `data_rights.php` · Consent API: `api/consent/index.php` · Privacy dashboard: `_admin/.../privacy/`
- Legal pages: `legal/{terms,privacy,cookies,copyright,acceptable-use}/index.php` (`{{LEGAL_REVIEW_NEEDED}}` placeholders; need professional review)
- Settings seed: `009_phase6_settings.sql` · PWA: `manifest.json` + `sw.js` (A/Admin/C) · WCAG audit done
- Migration plan: `docs/MIGRATION_PLAN.md` + `web/_sql/dry_run.sql`
- Translations: en-GB seed (about 3,100 keys, spread over many seed files); 9 locales deferred (#71)
- **Releases tagged:** v0.7.0, v1.0.0-rc

## 🏷️ Account Types (Multi-Type Support)

- `tblAccountTypes` (reference) + `tblUserAccountTypes` (junction, org-scoped). System IDs: `anonymous`, `user`, `admin`, `globaladmin`.
- Effective role cache: `tblUsers.role`, synced by `syncEffectiveRole()`. Schema `015_account_types.sql`; seed `011_account_types.sql`; functions `web/_functions/account_types.php` (`assignAccountType()` takes nullable `grantedByUserUID`, no caller-permission check).

## 🚀 CI/CD & Releases

**5 workflows** in `.github/workflows/` as of 2026-07-19:

- **`ci.yml` ("CI"):** the required gate (`Frontend (ubuntu-latest)` + `Backend (ubuntu-latest)` status checks on the main-branch ruleset — job names are fixed, don't rename). Backend = PHP lint (`parallel-lint`) + **PHPStan level 5, now a hard gate** (`continue-on-error: false` — fixed by #159/#76, see the top banner: it was silently not running before). PHP_CodeSniffer steps remain `continue-on-error: true` (advisory; #153 tracks conformance).
- **`lint.yml` ("Lint Workflows"):** `actionlint` over the workflow YAML files (added by #154/#155).
- **`php-lint.yml`:** standalone PHP Lint workflow — uses `parallel-lint` (NOT `php-parallel-lint`) via `shivammathur/setup-php@v2`.
- **`release.yml`:** signed releases of the whole platform, started by hand only (#384 U4); no per-component releases. Needs the owner's signing key and `release` environment first (docs/DEPLOYMENT.md).
- **`sftp-deploy.yml`:** the real lftp/Dreamhost mirror pipeline (4 phases). Fixed #156 (unquoted `|` in exclude regexes made lftp treat it as a pipe, aborting every run). **Currently DISARMED** (`vars.SFTP_ENABLED=false`) pending #158 (the `--delete` mirror would wipe live `_auth_keys/`, `private_html/`, and an unrelated brand-assets site at the SFTP root).
- **OpenAPI/Swagger docs:** self-hosted Redoc at `/api/docs`, issue #75 — BUILT (Phase 7).

## 🗄️ Database — key facts & gotchas

- New DB: `mwtools_Go2MyLink` (InnoDB, utf8mb4_unicode_ci). Schema in `web/_sql/schema/` (23 files, `000` to `060`), procedures in `procedures/`, seeds in `seeds/`, data-migrations in `migrations/`.
- Redirect hot path: `sp_lookupShortURL` + `tblShortURLs.UQ_shortcode_org (shortCode, orgHandle)`.
- **Fixed on branch (2026-06-04, verified on MySQL 9.6):** `sp_lookupShortURL` declared its EXIT HANDLER before variable DECLAREs (proc wouldn't compile → broke all B redirects); `033_payments.sql` had `tblPayments` FK to `tblPaymentDiscounts` before that table was created (aborted import).
- Stored procedures use `DELIMITER //`; schema files begin with `USE mwtools_Go2MyLink;` and `000_create_database.sql` has `CREATE DATABASE`. `sp_logActivity` was **removed** (#126, dead code — the app does a direct INSERT) — a correctly-provisioned DB now has **2** stored procedures, not 3; `dry_run.sql` matches.
- Schema-review findings #121/#123/#124/#125/#126/#128 are all **closed** (fixed on branch); **#127** (orgHandle-vs-orgUID FK decision) remains open pending an owner/dev tech-debt call.
- **⚠️ Mandatory pre-cutover migrations (new DB deploys onto an existing schema):** `016` (custom-HTML gating — else `getOrgTier` fails-open and ALL tier gating silently disables) and `019` (System-scope settings dedupe). Also `001` was fixed (#160) to grandfather migrated short domains as `verified` — previously they landed `pending` and every migrated partner domain would 404 against `domain_resolver.php`'s `verificationStatus === 'verified'` check.

## 🗄️ Existing Data to Migrate

- 480 short URLs, 5 orgs, 7 users (plaintext passwords → force-reset), 4 categories, 429K activity-log rows (optional, batched). Skip `tblLicenses` (legacy NetPLAYER) and `tblQRCodes` (separate service). Migrations need zero-date guards (#123).

## 📁 Key Directory Notes

- Component A: `web/Go2My.Link/` (NOT `GoToMy.Link`) · Admin: `web/Go2My.Link/_admin/public_html/` → admin.go2my.link
- Shared: `web/_functions`, `web/_includes`, `web/_sql`, `web/_schemas`, `web/_auth_keys` (shared credential file only — per-component dirs are `.auth/`, see Installer section)
- BrandKit: `web/assets/BrandKit/` · Web logos: `web/{component}/public_html/img/logo.{svg,png}`
- Landing pages: `web/{component}/public_html_landing/index.php`
- ⚠️ Non-shipping web-root variants exist (`public_html_dev_alpha/_dev_beta/_redir/_landing`, and the untracked `public_html_legacy`) — hygiene risk (#112, #20-era).

## 📡 File map additions (2026-07-19) — API, analytics, Component C, entitlements, geo, tests

These were built in the 2026-07-09/10/18 launch-prep cycle but were missing from this map:

- **API framework (#38/#39/#40/#75):** `web/_functions/api_auth.php` (key auth, scopes, `hash_equals`), `api_ratelimit.php` (DB rate-limit), `web/Go2My.Link/public_html/api/v1/` (front controller + endpoint handlers: URL CRUD/bulk/list + org, `/analytics`), `web/Go2My.Link/_admin/public_html/pages/api-keys/` (key-management UI). OpenAPI 3.1 spec + self-hosted Redoc at `/api/docs`; vendored Redoc under `web/_libraries/` (post-CVE-2024-57083 version). `web/_schemas/api/` holds the JSON schemas.
- **Analytics (#41/#42/#44):** `web/_functions/analytics.php` (time-bucketed aggregates), `web/Go2My.Link/_admin/public_html/pages/analytics/` (Chart.js dashboard, theme-aware), `web/Go2My.Link/_admin/public_html/analytics-export.php` (CSV export: built in memory, then sent), `web/_sql/schema/030_analytics.sql`, index migration `014_activitylog_analytics_indexes.sql`.
- **IP geolocation (#43, gated OFF):** `web/_functions/geolocation.php` (`g2ml_geolocateIP()`), vendored pure-PHP `MaxMind\Db\Reader` at `web/_libraries/maxminddb/` (no C extension needed), seed `web/_sql/seeds/017_geolocation_settings.sql`, CI fetch `scripts/fetch-geoip.sh`.
- **UTM capture/forward (#92, gated OFF):** in `web/G2My.Link/_functions/redirect_resolver.php` + Component B `public_html/index.php`; seed `016_utm_tracking_settings.sql`.
- **Premium-tier entitlements (#146):** `web/_functions/entitlements.php` (fail-open; enforces `maxLinks`/API-daily/domain-cap from `tblSubscriptionTiers`).
- **Component C — LinksPage (#45–#50, 6/6 BUILT):** `web/Lnks.page/` is the live component (public_html/index.php resolves a handle to a rendered page — no longer a coming-soon placeholder); `web/Lnks.page/_functions/linkspage_{resolver,renderer}.php`; shared `web/_functions/{linkspage_manage,html_sanitiser,adult_content}.php`; custom-domain fallback `web/G2My.Link/_functions/linkspage_fallback.php`; management UI `web/Go2My.Link/_admin/public_html/pages/linkspage/`. `customHTML`/WYSIWYG (#49) is DOM-allowlist-sanitised, `script-src 'none'` CSP, premium-gated, **kill switch OFF by default** pending security sign-off — the product's highest stored-XSS surface.
- **CueRCode wiring (#145):** QR-link create/re-point/scan attribution folded into `createShortURL()` + `logActivity()`; authenticates via a `qr:link`-scoped API key (no local `tblQRCodes`).
- **Tests:** `tests/unit/` (DB-free; for the current counts run `php tests/run.php`, see the handoff) and `tests/integration/` (DB-backed, skips cleanly with no DB) — see `tests/README.md` for the throwaway-MySQL one-liner.

## 🧹 Site polish sweep (2026-10-05 → 2026-11-02) — what changed and the traps

The owner asked for a check of all three sites for anything that looks unfinished. The findings are
issues #277–#295 (#289–#295 are design questions for later); the commits are in the handoff's
Finished table. Things a future session needs to know:

- **Pages run before the header (#278).** Both Go2My.Link front controllers (the main site and the
  dashboard) run the page into a buffer and print `header.php` afterwards (g2my.link and lnks.page
  do not use `header.php`), so a page sets its own `$pageTitle`, `$pageDesc`, status code and
  redirects. Never print anything from a page before that buffer is taken.
- **The dashboard keeps byte-identical copies** of `css/style.css`, `js/theme.js`, `js/app.js`,
  `js/cookie-consent.js` and `js/forms.js` (#279, #286). Change the main site's file, then copy it
  over the dashboard's; `tests/unit/dashboard_assets_test.php` fails if they differ. Links from the
  dashboard to the main site go through `g2ml_mainSiteURL()`.
- **Library fallbacks (#285):** Bootstrap and Font Awesome come from the CDN first, with copies in a
  `vendor/` folder in go2my.link, the dashboard and g2my.link (lnks.page has none; g2my.link's own
  error and holding pages carry the fallbacks). The `onerror` handler puts the replacement in the failed tag's place; it relies on the
  CSP's `'unsafe-inline'` (DEV_NOTES.md). jQuery is gone. `library_fallbacks_test.php` checks them.
- **`/pages/...` answers the branded 404** (an `.htaccess` rule, #285). PHP's own `require` of page files is not affected.
- **Service workers (#283):** go2my.link's and the dashboard's cache static files only, never pages.
  lnks.page has an old `sw.js` and `manifest.json` that nothing registers or links (noted on #305); the offline page's text comes
  from `web/_includes/offline_page.php` (`g2ml_offlinePageText()`), with a thin `offline.php` on go2my.link and the dashboard.
- **Sign-in and messages (#281):** a one-time message survives a redirect with `g2ml_flashSet()` /
  `g2ml_flashTake()`; where to go after signing in is checked by `g2ml_safePostLoginRedirect()`.
- **Search and sharing (#282):** a canonical address is printed only on a normal (200) page that is
  not `noindex`; go2my.link and lnks.page each have `robots.txt` and a `sitemap.xml` checked against
  `web/_schemas/external/sitemap-0.9.xsd` (the dashboard has `robots.txt` only, and g2my.link serves
  its `robots.txt` from `robots.php`). The legal pages have a hub at `/legal` (#284).
- **Contrast (#287):** the navigation bar is a constant deep blue in both modes. `style.css` uses CSS
  `color-mix()` for hover and pressed colours; only the `.bg-primary` rule is wrapped in `@supports`,
  so browsers from before 2023 keep its plain colour but lose some button fills (see the table at
  the top of `style.css`).
- **Seeds `067`–`073`** were added; seed `004` must be re-imported after the code is uploaded
  (DEPLOYMENT.md, checklist A19–A25; A26 is #285's `vendor` short-code check).
- **CI runs on Node 24** (#302, the Brotli "HTTP2Shell" review); `no_brotli_decoding_test.php` fails
  if anything mentions Brotli or `Accept-Encoding`, or turns on cURL's decoding of compressed
  responses.
- **The polish check is standing rule 14** (#288); its automatic part is `site_polish_test.php`.
- **Refusing a dashboard page (#306):** never ask `requireAuth()` for a role above `'User'`; its
  refusal is a bare page with no menu. Check the role and call `g2ml_renderAccessDenied()` (or
  `g2ml_renderOrgAccessDenied()` on organisation pages), then `return`. A unit test scans for it.
- **Trap — browsers' Accept header names `application/xml`** on every page load and form submit.
  Do not read it as an API client asking for XML; `g2ml_apiCreateWantsStructured()` shows how (#306).
- **Trap — no DNS in some cloud containers:** two tests in `link_destination_test.php` look up
  `example.com` and `en.wikipedia.org` and fail where host names do not resolve. The code is fine; see tests/README.md.
- **Trap — rewriting `build-plan.json` with a JSON library** re-escapes over a hundred lines. Edit it
  as text.

## 🐘 PHP 8.6 readiness (2026-11-18 → 2026-11-23, #308) — what changed and the traps

Supported: PHP 8.4 or newer, tested on 8.4, 8.5 and 8.6 (8.4 is the minimum). Baseline when this section was written (2026-11-23): 1069 unit and
241 database tests on each of PHP 8.4.27, 8.5.12 and 8.6.0. Seeds: 37 (`074` added). The rules for
supporting several versions are in `patterns.md` and `DEV_NOTES.md`.

- **New files:** `web/_functions/url_ascii.php` (pure-PHP punycode and the letters-in-links
  conversion, #309); `web/_functions/php_support.php` (how well a PHP version is supported; used by
  the installer's warning); `scripts/php-lint.sh` (the strict lint: any deprecation, warning or
  notice fails); `scripts/ci-php-run.sh` (runs a CI step on the host PHP or inside our own image);
  `tests/docker/Dockerfile` (the test image).
- **Settings:** `redirect.enforce_destination_check` (seed `074`, off): when on, a short link that
  fails the stricter link check is refused when followed; the failure is logged whatever the setting.
- **Trap — stock `php:8.x-cli` images lack `mysqli`** (and the 8.6 release-candidate image lacked
  `mbstring`). Build the test image from `tests/docker/Dockerfile`; the 88 failures first seen on 8.6
  were this, not the code.
- **Trap — two test runs at once** remove each other's database unless `G2ML_TEST_DB_CONTAINER` and
  `G2ML_TEST_NET` give them different names.
- **Trap — the pinned `setup-php` (v2.37.2) still lists 8.6 as a nightly build.** The CI 8.6 legs use
  our own image and check that `php -v` says exactly 8.6.x.
- **Trap — `@` does not stop an exception.** The deprecated `ping()` threw on a dropped connection
  under strict mysqli errors; `g2ml_dbConnectionIsAlive()` replaces it.
- **Trap — an attribute on a class constant:** `#[\Override]` there is a fatal error on 8.4 and 8.5.
  `#[\NoDiscard]` is safe (an unknown attribute is ignored on 8.4).
- **Trap — PHPStan 2.2.4 caps `phpVersion` at 8.5.99** (#310).
- **Fatal-error backtraces** come from `error_get_last()['trace']` on 8.5+; only file, line and
  function names are logged, never arguments (`_g2ml_fatalErrorBacktrace()`).

## 📌 Standing Practices (Apply Every Session)

> 🧭 **The full standing working rules are in [working-rules.md](working-rules.md)** (revised
> 2026-09-22): plain English, the handoff kept current as you go, strongest model for planning and
> cheapest capable model for building, helper plugins, cross-system review until clean, steps after
> each task, the documentation sweep, autonomy, progress tables, one branch and one pull request,
> and what to do when an AI service runs out. The short list below is kept for quick reference.

1. **🏗️ GitHub Project Board** — Update org-level project (#4) as work progresses
2. **📝 Documentation** — Keep updated: README.md, CHANGELOG.md, PROJECT_STATUS.md, DEV_NOTES.md, the in-app Help section, and the API description (`openapi.yaml` → Redoc `/api/docs/` + Swagger UI `/api/docs/swagger/`)
3. **🧠 Claude Context** — Keep `.claude/` files current (this portable memory, ProjectBrief, plans, [HISTORY.md](../HISTORY.md))
4. **🤖 Codex Context** — Keep `.OpenAI/` current by running `sh scripts/sync-ai-context.sh` after editing `.claude/` or `CLAUDE.md` (a GitHub check fails if it is forgotten); update the root `AGENTS.md` by hand when a rule it summarises changes. *(Folder renamed from `.openai/` on 2026-09-21.)*
5. **🚫 .gitignore** — Dynamically maintain as new tools introduced
6. **🔗 PR Linking** — When closing issues, link the corresponding PR
7. **💾 Commit and push** — Commit **and push** each finished piece of work to the working branch (changed 2026-09-21; it used to be "commit, don't push"). One pull request to `alpha` later, when the owner says so — never stacked
8. **✅ Issue Closure Protocol** — Check task checkboxes, add closing comment with commit/PR links, update board
9. **🚫 No Shorthand** — No shorthand notation in ANY language — see [patterns.md](patterns.md)
10. **🔍 Lint Everything** — Thorough syntax/lint/static analysis on ALL changes; fix all errors/warnings/recommendations
11. **🤝 Handoff** — Keep [.github/HANDOFF.md](../../.github/HANDOFF.md) current as the work happens (the one handoff — never a second copy)
12. **🔁 Cross-system review** — Every change reviewed by a different AI system from the builder, until a round is clean; say so plainly when the usual reviewer is unavailable

## 🔧 Key Conventions

- See [patterns.md](patterns.md) for PHP/CSS/JS/SQL coding conventions
- 📝 All `.md` files use emojis for visual readability (vocabulary in patterns.md)
