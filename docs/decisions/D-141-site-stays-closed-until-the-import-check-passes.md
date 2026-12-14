# D-141 — Finishing set-up does not open the site while an import has not passed its check

- **Date:** 2026-12-14
- **Issue:** #389
- **Question:** While old data is imported during first set-up, the main site is closed to visitors (short links still work). If set-up is finished before the import has passed its check, what should happen?
- **Answer:** The site stays closed, showing the maintenance page, until the check passes or somebody presses "Open the site to visitors now".
- **Rules out:** Opening the site automatically when set-up is finished.
- **Where it is implemented:** Built already (maintenance mode, `d9a45bf`).
- **Supersedes:** nothing.
