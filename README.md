# 🔗 Go2My.Link

A comprehensive URL shortening web service by **MWBM Partners Ltd** (t/a MWservices).

> Successor to the internal "MWlink" service — now expanded into a full-featured, multi-domain platform.

---

## 📋 Overview

Go2My.Link is a URL shortening platform comprising three interconnected web properties:

| Domain | Component | Purpose |
| --- | --- | --- |
| 🌐 [go2my.link](https://go2my.link) | 🏠 Main Website (A) | Public face, sign-up, short link creation |
| 🔧 [admin.go2my.link](https://admin.go2my.link) | 📊 Admin Dashboard (A) | User/org dashboard, link management, settings |
| 🔗 [g2my.link](https://g2my.link) | 🔀 Redirect Engine (B) | Default domain for shortened URLs |
| 📄 [lnks.page](https://lnks.page) | 📑 LinksPage (C) | LinkTree-like customisable link listing pages |

---

## 🧭 Start here

| Question | Where |
| --- | --- |
| What is it for, and what does "done" mean? | [docs/GOALS.md](docs/GOALS.md) |
| What is needed to build, install and run it? | [docs/REQUIREMENTS.md](docs/REQUIREMENTS.md) |
| What is left to do, in what order? | [docs/PLAN.md](docs/PLAN.md) |
| Where is the work right now? | [.github/HANDOFF.md](.github/HANDOFF.md) |
| What has the owner decided? | [docs/decisions/](docs/decisions/README.md) |
| How is it installed? | [docs/INSTALL.md](docs/INSTALL.md) |
| How do new versions reach a copy, and how are they signed? | [docs/UPDATES.md](docs/UPDATES.md) |

---

## 🚀 Features

What the first version does and leaves out is in [docs/GOALS.md](docs/GOALS.md).

### ✅ Implemented

- 🔗 **URL Shortening** — Random short codes, anonymous + authenticated creation, copy-to-clipboard
- 🔀 **Redirect Engine** — Fast redirect resolution via stored procedure, DNT respect, destination validation
- 🔑 **Authentication** — Registration, login (with adaptive CAPTCHA), logout, email verification, password reset
- 🔐 **Session Management** — Database-backed sessions, multi-device tracking, remote revoke
- 🖥️ **Admin Dashboard** — Link CRUD (create/edit/list/delete), profile settings, password change, session management
- 🎨 **Display settings** — light or dark, high contrast, colour-blind friendly colours and reduced movement on go2my.link and the dashboard; g2my.link and lnks.page follow the visitor's device, and a person's LinksPage keeps its owner's colours (#354)
- ♿ **Accessibility** — built towards WCAG 2.2 AA, which is [not yet met in full](docs/ACCESSIBILITY_AUDIT_2.2.md); skip-to-content, ARIA live regions
- 🌍 **i18n** — Translation-ready `__()` function, locale detection, interim Google Translate widget
- 🔒 **Security** — Argon2id hashing, SHA-256 token storage, CSRF protection, account lockout, rate limiting
- 📧 **Transactional Email** — Multipart MIME (text/plain + AMP + HTML), dark mode, preheader text, modern headers
- 🚨 **Breach Response** — GlobalAdmin mass credential reset, session revocation, ENCRYPTION_SALT rotation, batch notification emails
- 📝 **Static Pages** — About, Features, Pricing, Contact (with email), Legal (Terms, Privacy, Cookies)
- 🔍 **URL Info** — Public short code lookup with masked destination, status badges
- 📐 **JSON Schema Validation** — Schema definitions (draft 2020-12) with pure-PHP validator for API responses and database JSON
- 🏢 **Organisations** — Create/manage organisations, member invitations (email with tokenised accept), role enforcement, custom domain DNS verification, short domain management
- 🛡️ **DNT/GPC** — Do Not Track & Global Privacy Control detection, CSP headers, HSTS, custom error pages
- 🍪 **Cookie Consent** — GDPR opt-in/opt-out jurisdiction detection, consent banner, preferences modal, consent API
- 🔐 **Data Rights** — GDPR Article 15-22 compliance: data export, deletion requests, anonymisation, privacy dashboard
- 📜 **Legal Documents** — Terms of Use, Privacy Policy, Cookie Policy, Copyright Notice, Acceptable Use Policy
- 📱 **PWA** — Progressive Web App manifests and service workers for all 3 web properties
- 🔒 **Pre-Release Audit** — Security hardening (XSS, SQLi, open redirect), WCAG refinements, W3C compliance, email template contrast
- 🎨 **Logo Integration** — SVG + PNG `<picture>` fallback in navbar, footer, and all landing pages
- 🌐 **Landing Pages** — Dark mode, footer pinning, vertical centering (the automatic reload and countdown ring were removed for WCAG 2.2, #337)

---

## 🛠️ Tech Stack

| Layer | Technology |
| --- | --- |
| 🐘 **Backend** | PHP 8.4 or newer, tested on 8.4, 8.5 and 8.6 (MySQLi, prepared statements only) |
| 🗄️ **Database** | MariaDB (what the live host runs) or MySQL 8.0+ (InnoDB, utf8mb4, stored procedures) |
| 🎨 **Frontend** | HTML5, CSS3, Bootstrap 5.3, Font Awesome 6 (no jQuery) |
| 📈 **Charts** | Chart.js 4.4, Leaflet.js (planned) |
| 🚢 **Hosting** | Dreamhost Shared Hosting (no CLI/Composer) |
| 🤖 **CI/CD** | GitHub Actions: tests, standards and quality checks, signed release, SFTP upload (see [docs/CI_CHECKS.md](docs/CI_CHECKS.md)) |

---

## 📁 Repository Structure

```text
Go2My.Link/
├── 🎨 assets/BrandKit/          ← Full brand kit: logos, icons, favicons, PWA icons, press kit
├── 🤖 .claude/                  ← Claude AI context (project brief, plans, memory)
├── 🤖 .OpenAI/                  ← Codex context (generated copy of .claude/ — see AGENTS.md)
├── ⚙️ .github/workflows/        ← CI/CD (tests, standards, quality checks, release, SFTP upload)
├── 📚 docs/                     ← ARCHITECTURE, DATABASE, API, DEPLOYMENT, LEGAL_REVIEW.md, privacy/data-inventory.md
├── 🌐 web/
│   ├── ⚙️ _functions/           ← Shared PHP functions (about 70 files)
│   ├── 📦 _includes/            ← Shared templates + email templates
│   ├── 📦 _libraries/           ← Master copies of the libraries (Bootstrap, FA, Chart.js, MaxMind reader); Bootstrap and FA are copied into the vendor/ folder of go2my.link, the dashboard and g2my.link, Chart.js into the dashboard's js/vendor/
│   ├── 📐 _schemas/             ← JSON Schema definitions (api, database, external)
│   ├── 🗄️ _sql/                 ← Schema, migrations, seeds, stored procedures
│   ├── 🏠 Go2My.Link/           ← Component A (Main Website + Admin Dashboard)
│   │   ├── public_html/         ← go2my.link web root (+ img/ for logos)
│   │   ├── public_html_landing/ ← "Coming Soon" landing page
│   │   └── _admin/public_html/  ← admin.go2my.link web root (+ img/ for logos)
│   ├── 🔗 G2My.Link/            ← Component B (Redirect Engine)
│   │   ├── public_html/         ← g2my.link web root (+ img/ for logos)
│   │   └── public_html_landing/ ← "Coming Soon" landing page
│   └── 📑 Lnks.page/            ← Component C (LinksPage)
│       ├── public_html/         ← lnks.page web root (+ img/ for logos)
│       └── public_html_landing/ ← "Coming Soon" landing page
├── 📝 CHANGELOG.md
├── 📊 PROJECT_STATUS.md
├── 🗒️ DEV_NOTES.md
└── 📋 README.md
```

---

## ⚙️ Development

### 📌 Prerequisites

- 🐘 PHP 8.4 or newer (tested on 8.4, 8.5 and 8.6; 8.4 is the minimum). Dreamhost must offer PHP 8.4 or newer with `mysqli`, `openssl`, `mbstring` and Argon2id. Whether Dreamhost offers 8.6 is not confirmed.
- 🗄️ MariaDB or MySQL 8.0+ (full list: [docs/REQUIREMENTS.md](docs/REQUIREMENTS.md))
- 🖥️ Visual Studio Code (recommended) with FTP Sync extension
- 🔀 Git

### 🏁 Getting Started

1. Clone the repository:

   ```bash
   git clone https://github.com/MWBMPartners/Go2My.Link.git
   ```

2. Copy the auth credentials template — `auth_creds.php` itself is gitignored
   and does **not** exist on a fresh clone; only the example template is
   tracked:

   ```bash
   cp web/_auth_keys/auth_creds.example.php web/_auth_keys/auth_creds.php
   ```

   > ⚠️ The app loads `auth_creds.php` directly (there is no
   > `auth_creds.local.php` mechanism — do not create one, it is never
   > `require`d). See [`docs/INSTALL.md`](docs/INSTALL.md) for the full
   > setup-wizard-driven setup, including the per-component
   > `<Component>/.auth/auth_creds.php` thin includes each site needs to boot.

3. Edit `web/_auth_keys/auth_creds.php` with your database credentials.

   > 🔤 **Check the database's collation before importing anything.** It
   > must be `utf8mb4_unicode_ci`, not whatever your MySQL/MariaDB server's
   > own default is. See [DEV_NOTES.md](DEV_NOTES.md) → "Database collation
   > (required)" for the check and the fix (#196).

4. Import the database schema from `web/_sql/schema/` (23 files, in filename order). On a server the setup wizard does steps 4 to 6 for you ([docs/INSTALL.md](docs/INSTALL.md)); do them by hand only for a throwaway local database.

5. Import the two stored procedures from `web/_sql/procedures/`. Without `sp_lookupShortURL`, no short link redirects.

6. Run the seed scripts from `web/_sql/seeds/` (96 files, in filename order). [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md) lists them and says which migrations an existing database also needs.

7. Point your web server document roots to the appropriate `public_html/` directories.

### 🌿 Branch Strategy

- `alpha` → `beta` → `release-candidate` → `main` (`main` is the live code)
- Work happens on a working branch and reaches `alpha` through a pull request

### 🚀 Releasing

A release is the whole platform, signed, made by the **"🚀 Create Release"** GitHub Actions workflow. A person starts it;
nothing else does. `main` makes stable versions; `release-candidate`, `beta` and `alpha` make pre-releases. The tag is
`v<version>+build<N>`, taken from `web/_functions/version.php`. It needs a signing key that has not been made yet:
see [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md#-making-a-signed-release-384). How releases reach a copy, and what the signature does and does not protect against, is in [docs/UPDATES.md](docs/UPDATES.md).

---

## 📋 Project Management

- 📌 **GitHub Project:** [Go2My.Link Development](https://github.com/orgs/MWBMPartners/projects/4)
- 🐛 **Issues** are the record of what is and is not done

---

## ⚖️ License

Proprietary — MWBM Partners Ltd. All rights reserved.

## 🔗 Links

- 🏢 **Organisation:** [github.com/MWBMPartners](https://github.com/MWBMPartners)
- 📌 **Project Board:** [Go2My.Link Development](https://github.com/orgs/MWBMPartners/projects/4)
- 📝 **Changelog:** [CHANGELOG.md](CHANGELOG.md)
- 📊 **Old status report (historical):** [PROJECT_STATUS.md](PROJECT_STATUS.md)
- 🗒️ **Dev Notes:** [DEV_NOTES.md](DEV_NOTES.md)
