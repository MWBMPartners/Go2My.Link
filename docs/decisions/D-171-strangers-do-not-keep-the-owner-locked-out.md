# D-171 — Strangers' wrong passwords do not keep the owner locked out

- **Date:** 2026-12-24
- **Issue:** #455
- **Question:** None was asked. After a lock ran out, one wrong password locked the account again, so anybody who knew the email address could keep its owner out. How is that stopped without making passwords easier to guess?
- **Answer:** Applied from [D-137](D-137-wizard-lockout-never-keeps-the-owner-out.md) (a stranger never keeps the owner out). A connection the account has signed in from has its own limit and is not held by the account lock. Other connections keep the lock, which now starts counting again when it runs out. Daily limits per account are 80 wrong passwords from unknown connections and 20 from known ones: together 100, about what the old lock let through. The setup wizard no longer looks at the sign-in page's lock. The figures are the builder's choice, not an owner's answer, and can be changed.
- **Rules out:** Only resetting the count when a lock ends (it would allow about five times as many guesses). The owner on a new connection during an attack is still refused; the way in is a password reset.
- **Where it is implemented:** `web/_functions/auth.php`, `web/_functions/form_rate_limit.php` and `web/_functions/setup/wizard_access.php`.
- **Supersedes:** nothing. Adds to D-137.
