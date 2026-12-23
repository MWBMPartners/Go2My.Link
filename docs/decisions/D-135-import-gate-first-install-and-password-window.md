# D-135 — What "first install" means for the import gate, and how long a typed password lasts

- **Date:** 2026-12-09
- **Issue:** #389, #383
- **Question:** No question was asked of the owner. Applied from the owner's fail-closed principle (when unsure, refuse) after an independent review of D-134's gate found its first-install test too loose and its password window too short for a long import.
- **Answer:** (1) "First install" means the install lock is absent AND the users table holds nothing except global administrator accounts and accounts the import itself brought in; for a web request it also needs the install token, HTTPS and not being a test copy. Any other user row means the site is not a first install, so a global administrator who re-typed their password is needed. (2) A typed password counts for 15 minutes and each allowed import step renews that window, up to 8 hours since the password was typed; after that it must be typed again. (3) The gate refuses unless the connection is on the site's own database.
- **Rules out:** Treating "no global administrator row" as enough to call a site a first install; stopping a long copy every 15 minutes for the password.
- **Where it is implemented:** `web/_functions/setup/old_import_gate.php` and the command-line route in `web/_sql/move_old_data.php`. The wizard must add the token, HTTPS, test-copy, wrong-password limiting and two-step sign-in checks (the gate does not check two-factor sign-in or a forced password reset).
- **Supersedes:** nothing. Clarifies D-134 without changing it.
