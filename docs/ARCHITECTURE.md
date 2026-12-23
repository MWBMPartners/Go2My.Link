# Go2My.Link — Architecture

> Technical architecture overview for the Go2My.Link platform.

## 📋 System Overview

Go2My.Link is a URL shortening platform comprising three interconnected web properties, sharing a common PHP backend and MySQL database.

### 🧩 Components

| Component | Domain | Role |
| --- | --- | --- |
| **A — 🌐 Main Website** | [go2my.link](https://go2my.link) | Public face, short link creation, API |
| **A — ⚙️ Admin Dashboard** | [admin.go2my.link](https://admin.go2my.link) | User/org dashboard, link management, settings |
| **B — 🔗 Shortlink Domain** | [g2my.link](https://g2my.link) | Redirect engine for shortened URLs |
| **C — 📄 LinksPage** | [lnks.page](https://lnks.page) | Customisable LinkTree-like link listing pages |

### 🗺️ Component Dependency Graph

```
           ┌──────────────────────┐
           │   Shared Layer       │
           │  (_auth_keys,        │
           │   _includes,         │
           │   _functions,        │
           │   _libraries)        │
           └──────┬───────────────┘
                  │
      ┌───────────┼───────────────┐
      │           │               │
      ▼           ▼               ▼
 ┌─────────┐ ┌─────────┐  ┌──────────┐
 │  Comp A  │ │  Comp B  │  │  Comp C  │
 │go2my.link│ │g2my.link │  │lnks.page │
 └─────────┘ └─────────┘  └──────────┘
```

All three components include the shared layer via PHP `require_once` with portable paths using `dirname(__DIR__)` and `DIRECTORY_SEPARATOR`.

## 🚢 Hosting Environment

- **Provider:** Dreamhost Shared Hosting
- **Constraints:**
  - ❌ No CLI access (no Composer, no npm, no artisan)
  - 📦 Libraries come from the repository: the automatic upload sends
    `web/_libraries/` and replaces or removes server copies to match it, so add
    or change a library in the repository, not on the server (the GeoIP `.mmdb`
    database is the exception)
  - 🌐 CDN-first with local fallback for all third-party assets
  - ⚙️ `.htaccess` with `AllowOverride All` supported
- **Staging:** the live, alpha, beta and release-candidate copies are separate
  complete copies of `web/` on the server (`live/`, `alpha/`, `beta/`, `rc/`),
  each with its own credential files and uploads. Alpha, beta and rc are test
  sites that share the live database. See [DEPLOYMENT.md](DEPLOYMENT.md).
- **Document roots** in each component:
  - 🟢 `public_html/` — the site itself, in every copy
  - 📄 `public_html_landing/` — Pre-launch landing page
  - 🔀 `public_html_redir/` — Redirection (limited use)

## 📁 Directory Structure

```
web/
├── _auth_keys/          ← Server-wide credentials (outside web root)
├── _includes/           ← Server-wide shared includes (headers, footers, nav)
├── _functions/          ← Server-wide shared functions (DB, security, i18n)
├── _libraries/          ← Server-wide master copies of libraries (Bootstrap, Font Awesome, etc.)
├── _uploads/            ← Server-wide uploads (not web-accessible)
├── _backups/            ← Server-wide backups (not web-accessible); upgrade backups in upgrade/, kept 7 days
├── _sql/                ← Database schema, migrations, seeds, procedures
│   ├── schema/          ← Table definitions
│   ├── migrations/      ← Data migration scripts
│   ├── seeds/           ← Default/sample data
│   └── procedures/      ← Stored procedures
├── Go2My.Link/          ← Component A
│   ├── _admin/          ← Admin/Dashboard application
│   │   └── public_html/ ← Admin web root (admin.go2my.link)
│   ├── .auth/           ← Component-specific credential overrides
│   ├── _includes/       ← Component-specific includes
│   ├── _functions/      ← Component-specific functions
│   ├── _libraries/      ← Component-specific libraries
│   ├── public_html/     ← Production web root (go2my.link)
│   └── ...              ← Other web roots
├── G2My.Link/           ← Component B (same sub-structure)
└── Lnks.page/           ← Component C (same sub-structure)
```

### 🔒 Private Directories

Server-side directories are not web-accessible. Most are prefixed with `_`
(e.g. `_includes/`, `_functions/`, `_libraries/`); each component's own
credential-override directory is dot-prefixed `.auth/` (renamed from
`_auth_keys/` to distinguish it from the shared, server-wide
`web/_auth_keys/`). Both patterns are blocked via `.htaccess` rules
(defence-in-depth, since they already sit outside every `public_html/` web root):

```apache
RewriteRule ^\.auth/ - [F,L]
RewriteRule ^_includes/ - [F,L]
RewriteRule ^_functions/ - [F,L]
RewriteRule ^_libraries/ - [F,L]
```

## 🛠️ Tech Stack

| Layer | Technology | Notes |
| --- | --- | --- |
| 🖥️ Backend | PHP 8.4 or newer (tested on 8.4, 8.5 and 8.6) | No framework; custom modular architecture |
| 🗄️ Database | MariaDB 10.4+ or MySQL 8.0+ (InnoDB, utf8mb4) | MySQLi only (no PDO) |
| 🎨 Frontend | HTML5, CSS3, Bootstrap 5.3 | Responsive; the target is WCAG 2.2 AA (not yet met in full) |
| 📜 JavaScript | Plain JavaScript, Chart.js (Leaflet.js is planned, not yet used) | AJAX with graceful no-JS fallback |
| 🎭 Icons | Font Awesome 6 | CDN with local fallback |
| 🚢 Hosting | Dreamhost Shared Hosting | No CLI/Composer |

### 🕐 Time Zone

Both halves of the stack run in UTC: the database session (`web/_functions/db_connect.php`
sends `SET time_zone = '+00:00'` right after connecting — see
[DATABASE.md](DATABASE.md)) and PHP itself, whose default zone
`web/_includes/page_init.php` forces to UTC near the start of that file,
before anything in it reads the clock (`web/Go2My.Link/_admin/public_html/setup/index.php`
does the same, independently, since the setup wizard does not load
`page_init.php`). Before this (#214), PHP followed whatever zone php.ini
named, which on shared hosting is usually the host's own local zone rather
than UTC — a value written under one zone and read back, or compared,
under the other could then disagree by however far the server clock sat
from UTC. Two examples of what made this a security bug rather than a
display quirk: the breach-response cooldown (written with `gmdate()`, read
back with `strtotime()`) and session expiry (written with `date()`,
checked against `NOW()` in SQL). Every timestamp that PHP's own clock
functions or MySQL's `NOW()` write from now on is UTC as a result — this
does not reach values already stored before this change under a
different host zone, or dates a user typed in directly (a link's start
and end dates are saved exactly as entered, with no zone conversion).
A database time read back and re-formatted still prints
the same digits as before; a time formatted straight from PHP's own
clock — the footer's copyright year, the debug panel's query times, the
"at" times in security emails — now prints in UTC instead of the host's
previous local zone, until per-user time zone display is built (a
separate, not-yet-built piece of work).

## 🔀 Request Flow

### 🔗 URL Shortening (Component A)

```
User → go2my.link → page_init.php → router.php → controller → response
                        │
                        ├── Session start
                        ├── DB connection (db_connect.php)
                        ├── Settings load (settings.php)
                        ├── Error handler registration
                        └── Environment detection
```

### 🚧 Maintenance mode

`page_init.php` calls `g2ml_maintenanceEnforce()` (`web/_functions/maintenance.php`).
It is on when the System setting `maintenance.enabled` is set, or while the copy
holds the flag file `_auth_keys/.maintenance` (which carries an end time, or 0 for
none). While on: the main site still shows pages but answers forms and the API's
writes with 503 and `Retry-After`; the dashboard shows the maintenance page; short
links and `lnks.page` are never paused; `/cron` and the occasional clean-ups skip.
The setup wizard does not load `page_init.php`, so it stays reachable and can
switch maintenance off.

### ↪️ Short URL Redirect (Component B)

```
User → g2my.link/{code} → .htaccess → index.php?code={code}
                                          │
                                          ├── Extract short code
                                          ├── Determine org from domain
                                          ├── Resolve short code (alias chains, max 3 hops)
                                          ├── Check date-range validity + isActive
                                          ├── Optional: Validate destination URL
                                          ├── Log activity
                                          └── 302 Redirect (or error page)
```

### 📄 LinksPage (Component C)

```
User → lnks.page/{slug} → .htaccess → index.php?slug={slug}
                                          │
                                          ├── Resolve slug to user/org
                                          ├── Load template
                                          ├── 18-or-older step (if any link is marked adult)
                                          ├── Render links page
                                          └── Log activity

User → partner's verified domain (root, or a path that is not a short code)
       → G2My.Link index.php → linkspage_fallback.php
                                          │
                                          ├── Load the domain's chosen page
                                          ├── 18-or-older step (the same code)
                                          └── Render links page
```

The 18-or-older step is `g2ml_linkspageApplyAgeGate()` in
`web/Lnks.page/_functions/linkspage_public.php`. Any address that shows a page
to the public must call it first (#229). Its cookies belong to one address, so a
visitor confirms once on each. The owner's preview in the dashboard does not
ask: only the signed-in owner can see it.

## 🔒 Security Architecture

### 🔑 Authentication

- **Password hashing:** Argon2id (bcrypt only as a fallback where PHP lacks Argon2id)
- **Session management:** PHP native sessions with secure configuration. The
  session cookie's Domain attribute is worked out per component by
  `g2ml_sessionCookieDomain()` (`web/_functions/session.php`, used by
  `page_init.php` Step 7): in production it is `.go2my.link` only for
  components that are actually under go2my.link (the main site and
  admin.go2my.link, so those two keep sharing the login cookie), and
  host-only (empty Domain) for everything else, including g2my.link and
  lnks.page. A browser only ever accepts a cookie whose Domain is the
  page's own host or a real parent of it — go2my.link is not a parent of
  g2my.link or lnks.page, they are separate registrable domains — so
  before this was fixed (#217), those two hosts never kept a session in
  production at all, which broke the LinksPage age-gate's session-backed
  CSRF check and looped visitors back to the interstitial every time.
- **2FA:** TOTP with QR provisioning + recovery codes
- **PassKey:** WebAuthn registration/authentication
- **Social login:** OAuth 2.0 (Microsoft, Apple, Google, Facebook, Yahoo, Amazon)
- **SSO:** MS365 (Azure AD), Google Workspace, WordPress

> 📝 **Note:** Authentication is implemented in Phase 4: User System — Auth & Dashboard.

### 🏷️ Account Types & Role Hierarchy

Users can hold **multiple account types** simultaneously via the `tblUserAccountTypes` junction table (org-scoped). The `tblUsers.role` ENUM column is retained as a cached "effective role" (highest privilege), kept in sync by `syncEffectiveRole()`. A grant can run out without anything calling that function, so every check that decides access works the role out from the grants as it reads it (`web/_functions/effective_role.php`, #382); the stored column is written back when the person is next seen on the live site and by the timed job. Do not trust the stored column on its own. This ensures the existing `hasMinimumRole()` hierarchy (Anonymous < User < Admin < GlobalAdmin) works without modification. See `web/_functions/account_types.php` for the full API.

### 🔐 Encryption

- **Algorithm:** AES-256-GCM
- **Key management:** ENCRYPTION_SALT in `auth_creds.php` (outside web root)
- **Usage:** Sensitive database values (`isSensitive` flag in settings dictionary)

### 🛡️ Input Security

- ✅ CSRF tokens on all forms
- ✅ Prepared statements for all SQL queries (MySQLi)
- ✅ Input sanitisation functions
- ✅ Content Security Policy (CSP) headers
- ✅ HTTPS enforcement via `.htaccess`

### 🗄️ Browser Storage of Private Pages

Pages for a signed-in visitor, every dashboard response (downloads included) and
pages opened with a one-time token are sent with `Cache-Control: no-store, private`,
so the browser does not keep a copy. `web/_functions/cache_headers.php` decides, and
`page_init.php` sends the headers after `session_start()`, which sends cache headers
of its own. A response that sets its own `Cache-Control` must use the same value.
Other public pages and static files are not changed by this.

### 🔧 Credential Override Pattern

```php
// Per-component auth_creds.php can override server-wide values:
define('DB_NAME', 'component_specific_db');  // Override BEFORE include

// Server-wide auth_creds.php uses guards:
if (!defined('DB_NAME')) {
    define('DB_NAME', 'default_database');
}
```

## ♿ Accessibility (Cross-Cutting)

WCAG 2.2 AA is the target (D-054). It is [not yet met in full](ACCESSIBILITY_AUDIT_2.2.md). The foundations:

- ✅ Semantic HTML5 elements
- ✅ ARIA landmarks on all layout sections
- ✅ Skip-to-content link on every page
- ✅ Keyboard navigation with visible focus indicators
- ✅ Colour contrast: 4.5:1 (normal text), 3:1 (large text)
- ✅ Display settings: light or dark, high contrast, colour-blind friendly colours, reduced movement (go2my.link and dashboard)
- ✅ g2my.link and lnks.page follow the device only; see [ACCESSIBILITY.md](ACCESSIBILITY.md) (#354)
- ✅ Screen reader compatible (ARIA live regions for dynamic content)

## 🌍 i18n / Translation (Cross-Cutting)

- ✅ All UI strings use `__('key')` translation function
- ✅ English (en-GB) as base language
- ✅ RTL language support
- ⏳ Interim: Google/Bing/AI translation widget
- 🔜 Formal translations in Phase 10

## 🐛 Error Handling

| Error Type | Destination | Method |
| --- | --- | --- |
| 🔴 PHP errors/exceptions | `tblErrorLog` | Custom error handler |
| 📊 Activity/requests | `tblActivityLog` | Activity logger |
| 🐛 Debug info | Browser (signed-in global administrator only) | Always on alpha, beta and local; `?debug=true` on the live site ([D-011](decisions/D-011-debug-panel-global-admin.md)) |
| 👤 User-facing errors | Branded error pages | Graceful fallback |

## 📚 Related Documentation

- 🗄️ [DATABASE.md](DATABASE.md) — Database schema and migration details
- 📡 [API.md](API.md) — API endpoint reference
- 🚢 [DEPLOYMENT.md](DEPLOYMENT.md) — Deployment and hosting guide
- 🔐 [privacy/data-inventory.md](privacy/data-inventory.md) — Personal-data inventory and breach handling
