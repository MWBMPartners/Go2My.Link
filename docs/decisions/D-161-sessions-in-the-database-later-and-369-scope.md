# D-161 — Sessions move into the database later; #369 keeps the home page session and leaves the other two sites

- **Date:** 2026-12-16
- **Issue:** #369, #433
- **Question:** (1) Should the go2my.link home page, which has the shorten-a-link form, start a session? (2) Should g2my.link and lnks.page also start sessions only where needed? (3) Should sessions be stored in the database instead of files?
- **Answer:** (1) The home page keeps its session, so the form's protection stays as strong as today. (2) g2my.link and lnks.page stay as they are for now. (3) Yes, but as a later update: before the full public launch, not in the first release (issue #433).
- **Rules out:** A weaker header-only check on the home form. Changing the other two sites before launch.
- **Where it is implemented:** #369 (D-159) in progress; database sessions not yet built.
- **Supersedes:** [D-159](D-159-start-sessions-only-where-needed.md) in part: only that the home page and the other two sites are left out of it.
