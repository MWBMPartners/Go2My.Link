# D-171 — Strangers' wrong passwords do not keep the owner locked out

- **Date:** 2026-12-24
- **Issue:** #455
- **Question:** None was asked. After a lock ran out, one wrong password locked the account again, so anybody who knew the email address could keep its owner out. How is that stopped without making passwords easier to guess?
- **Answer:** Applied from [D-137](D-137-wizard-lockout-never-keeps-the-owner-out.md) (a stranger never keeps the owner out). A connection the account has signed in from, since its password was last changed, has its own limit and is not held by the account lock. Once it has used that limit it is treated like any other connection. Other connections keep the lock, which now starts counting again when it runs out. The day's limit per account comes from the lock-out setting: one wrong password for each lock-out period in a day and never more than 96. A fifth is kept for known connections (19 by default) and the rest is for strangers (77). If the setting allows fewer than 2 a day, no counts are used and everything works as before. The setup wizard no longer looks at the sign-in page's lock. The figures are the builder's choice, not an owner's answer, and can be changed.
- **The cost:** A day's allowance can now be used much faster. After a lock runs out an attacker gets five tries again, not one, so at the default settings all 77 strangers' guesses can be made in under four hours (the old lock allowed about 20 in that time, and about 96 across the day). The total in a day is not higher, but the guessing is bunched together.
- **Rules out:** Only resetting the count when a lock ends (it would allow about five times as many guesses). The owner on a new connection during an attack is still refused; the way in is a password reset.
- **Where it is implemented:** `web/_functions/auth.php`, `web/_functions/form_rate_limit.php` and `web/_functions/setup/wizard_access.php`.
- **Supersedes:** nothing. Adds to D-137.
