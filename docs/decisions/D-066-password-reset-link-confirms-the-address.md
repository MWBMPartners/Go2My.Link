# D-066 — Using a password-reset link also confirms the e-mail address

- **Date:** 2026-11-30
- **Issue:** #350
- **Question:** Someone who never clicked the confirmation link uses the e-mailed password-reset link. Should that count as confirming the address?
- **Answer:** Yes: setting a new password from the e-mailed link marks the address confirmed.
- **Rules out:** Requiring a separate confirmation click afterwards.
- **Where it is implemented:** Being built with #350.
- **Supersedes:** nothing. Adds to D-063
