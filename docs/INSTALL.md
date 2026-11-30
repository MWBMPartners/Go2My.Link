# 🧰 Go2My.Link — Installation Guide

> A browser-based installer stands up a fresh Go2My.Link deployment for **all
> three components** (Go2My.Link, G2My.Link, Lnks.page), which share one
> database and a single server-wide credentials file.

## 📋 Prerequisites

- PHP 8.4 or newer. Tested on 8.4, 8.5 and 8.6 (8.4 is the minimum). Dreamhost must offer PHP
  8.4 or newer with `mysqli`, `openssl`, `mbstring` and Argon2id password hashing
  (`PASSWORD_ARGON2ID`). Whether Dreamhost offers 8.6 is not confirmed.
  The installer's requirements step shows a warning line, without stopping, when the PHP is a
  pre-release (for example an 8.6 release candidate) or newer than the tested versions. A PHP
  older than 8.4 still stops it.
- An **empty MySQL/MariaDB database** already created in your hosting panel
  (on Dreamhost: *Goodies → MySQL Databases*). Note its host (e.g.
  `mysql.yourdomain.com`), name, user, and password.

  > 🚨 **The database's collation matters — a lot.** A collation is the rule
  > the database uses to compare two pieces of text. Ours must be
  > `utf8mb4_unicode_ci`, and hosting panels usually create a database with
  > whatever the server's own default is instead — which is something else.
  >
  > **The installer now checks this itself** (#196): at the "test database
  > connection" step below, it queries the database's own collation and, if
  > it is wrong, tries to correct it — `ALTER DATABASE ... CHARACTER SET
  > utf8mb4 COLLATE utf8mb4_unicode_ci`. If your database user cannot do
  > that (common on shared hosting, where a panel-created user is often
  > scoped to reading/writing data only, not altering the database itself),
  > the installer refuses to move on to importing anything and shows you the
  > exact SQL to run instead. You do not have to check this by hand first —
  > but if you would rather fix it in the panel before you start, here is the
  > same check:
  >
  > ```sql
  > SELECT DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA
  > WHERE SCHEMA_NAME = 'your_database_name';
  > ```
  >
  > If that does not say `utf8mb4_unicode_ci`:
  >
  > ```sql
  > ALTER DATABASE `your_database_name`
  >   CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
  > ```
  >
  > **Why this matters so much.** The tables all state their own collation, so
  > they are fine either way. The two stored procedures are not: a variable
  > inside a stored procedure takes the *database's* collation, so a different
  > utf8mb4 collation (`utf8mb4_0900_ai_ci`, say) makes comparing a variable
  > against a column fail with "illegal mix of collations", and what you
  > actually see is every attempt to create a link with a generated short
  > code failing (a custom alias is not affected) with "Failed to generate a
  > unique short code. Please try again." A `sp_generateShortCode` imported
  > from files older than #197 still catches that error and returns
  > nothing, with nothing in any log explaining why; the current procedure
  > file removed that handler, so the same error now reaches
  > `dbCallProcedure()`, which logs it — re-import it (see
  > [DEPLOYMENT.md](DEPLOYMENT.md)). Both stored procedures now also convert the variable
  > to utf8mb4 and state the collation explicitly on every such comparison,
  > as a second, independent safeguard — but the database itself should
  > still be right. See issues #196 and #197, and
  > [DEV_NOTES.md](../DEV_NOTES.md) → "Database collation (required)".
  >
  > Our own `web/_sql/schema/000_create_database.sql` sets the right collation,
  > but only when it is the thing creating the database. If the panel made it
  > first, `CREATE DATABASE IF NOT EXISTS` does nothing and the wrong collation
  > stays — which is exactly the case the installer's own check above catches.
- The repository deployed so that `web/_auth_keys/` is **writable** by PHP and
  **outside** every public web root (it already sits above each
  `public_html/`). The automatic deploy does not upload this folder, so on a
  new server the installer creates it; for that, `web/` itself must be
  writable (or create the folder by hand).
- Each component directory (`Go2My.Link/`, `G2My.Link/`, `Lnks.page/` —
  the parent of each `public_html/`) is also **writable** by PHP: the
  installer creates a `.auth/` subdirectory (`0700`) under each one to hold
  that component's thin credential include, and it is untracked/excluded
  from every deploy mirror, so it will not already exist on a fresh deploy.

## 🚀 Running the installer

1. Deploy the codebase (the installer lives at
   `web/Go2My.Link/public_html/install/`).
2. Browse to **`https://go2my.link/install/`**. The installer **requires HTTPS**
   (it refuses to accept a password over plain HTTP) and is **proof-of-control
   gated**: on first load it writes a one-time token to
   `web/_auth_keys/.install_token` on the server, which you must read off disk
   and paste into the wizard — so nobody who cannot read the server filesystem
   can drive it.
3. Work through the wizard:
   1. **Requirements** — environment checks, then paste the installer token.
   2. **Database** — enter the connection details; the installer tests them
      live.
   3. **Import** — imports every schema table, stored procedure, and seed file
      into your database. It is safe to run again if it stopped part way.
   4. **Admin** — create the system-wide **GlobalAdmin** account. If an earlier
      attempt got this far but never finished (for example the browser session
      ran out), work through the steps again and enter the **same** username,
      email and password: the installer recognises the account and carries on.
      Any other details are refused, so a second GlobalAdmin cannot be made.
   5. **Finish** — the installer **generates fresh encryption keys**, writes the
      shared `web/_auth_keys/auth_creds.php`, ensures each component includes
      it, and locks itself. If any of these files cannot be written, it says
      which one, does **not** lock itself, and lets you press the button again.
      Encryption keys already in an existing credentials file are kept.

The installer writes **one** shared credentials file
(`web/_auth_keys/auth_creds.php`); each component's
`<Component>/.auth/auth_creds.php` simply includes it, so all three sites
use the same database and keys automatically. Concretely, at the **Finish**
step the installer, per component:

- creates `<Component>/.auth/` (`0700`) if it does not already exist, and
- writes `<Component>/.auth/auth_creds.php` (`0600`) — a thin
  `require_once` of the shared file above — **only if that file is not
  already present** (an existing thin include is never overwritten).

At the same step, if nothing yet says which copy of the site this is, the
installer writes `web/.g2ml-channel` containing `live`, but only if the folder is
named `live` or you opened the installer on a live address. Otherwise it shows a
notice, and for a live site you create the file yourself. **Only a live copy runs
timed jobs, clean-ups and the breach response, or saves site-wide settings**; see
[DEPLOYMENT.md](DEPLOYMENT.md) → "How the software knows which copy it is".

## 🔒 After installation (do this immediately)

1. **Delete the entire `install/` directory** from the web root.
2. Confirm `web/_auth_keys/auth_creds.php` is outside the web root and not
   world-readable (the installer writes it `0600`).
3. Sign in to the admin dashboard at **`https://admin.go2my.link/`** with the
   GlobalAdmin account you created.
4. Bot protection (Turnstile or reCAPTCHA) is switched on by database
   settings in `tblSettings`. Fill in **both** keys of one provider
   (`captcha.turnstile_site_key` and `captcha.turnstile_secret_key`, or the two
   `captcha.recaptcha_*` keys). With only one of the pair, every form that uses
   the CAPTCHA refuses. It also refuses while the provider cannot be reached.
   Turnstile is used if both pairs are filled in. Try each form in a browser
   afterwards.
   The admin dashboard has no settings page yet, and nothing reads the
   third-party key constants in `auth_creds.php`.
5. 🛡️ **Behind a reverse proxy?** Only then, define the OPTIONAL
   `TRUSTED_PROXIES` constant in `auth_creds.php` (comma-separated proxy
   IPs/CIDRs). Left undefined (the Dreamhost default), `g2ml_getClientIP()`
   ignores forged `X-Forwarded-For` / `X-Real-Ip` headers and uses
   `REMOTE_ADDR`, so audit logging and per-IP rate limits cannot be spoofed.

> ⚠️ The installer refuses to run once `web/_auth_keys/.installed` exists: it
> then answers a plain "404 Not Found" to every request and shows nothing
> else. To re-run it intentionally, remove that lock file first — only on a
> host you control. Delete the `install/` folder after installing either way.

## 🧯 Manual / fallback setup

If you cannot use the web installer (e.g. you prefer importing SQL via
phpMyAdmin or the Dreamhost panel), see [`docs/MIGRATION_PLAN.md`](MIGRATION_PLAN.md)
and [`docs/DATABASE.md`](DATABASE.md).

> 🔤 **This path skips the installer's own collation check.** Check the
> database's collation yourself, before importing anything — see the box
> above, or [DEV_NOTES.md](../DEV_NOTES.md) → "Database collation
> (required)" — because nothing on this path will catch it for you (#196).

After importing `web/_sql/schema/*`, `web/_sql/procedures/*`, and
`web/_sql/seeds/*`:

0. For a live site, create `web/.g2ml-channel` containing the single word
   `live`. Without it, timed jobs and clean-ups never run, site-wide settings
   cannot be saved and the breach response is refused.

1. Copy the template — `auth_creds.php` itself is gitignored and will not
   exist on a fresh deploy:

   ```bash
   cp web/_auth_keys/auth_creds.example.php web/_auth_keys/auth_creds.php
   ```

2. Fill in the DB constants and generate the two encryption keys with:

   ```bash
   php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"   # run twice
   ```

3. Manually create each component's thin include — the installer's
   auto-create step is skipped entirely on this path, and without it none of
   the three sites will boot:

   ```bash
   mkdir -m 0700 Go2My.Link/.auth G2My.Link/.auth Lnks.page/.auth
   ```

   Then, in each `<Component>/.auth/auth_creds.php`, add a single
   `require_once` of the shared `web/_auth_keys/auth_creds.php` file (relative
   to that component's directory), and set the file to `0600`.
