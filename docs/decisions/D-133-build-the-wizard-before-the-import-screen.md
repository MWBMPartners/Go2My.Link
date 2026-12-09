# D-133 — The new setup wizard is built first; the live-import screen goes into it

- **Date:** 2026-12-09
- **Issue:** #383, #389
- **Question:** The code behind the live old-database import is built and tested, but there is no screen to type the old database details into. Should the screen be added to today's single-page installer now, or wait until the new setup wizard (#383) exists and go into that?
- **Answer:** Wait and build the new wizard first. The import screen (work item L7, the wizard's old-data stage W8) is built inside the wizard, not in today's `install/index.php`.
- **Rules out:** Adding a second, temporary import step to the old installer. The old installer is not extended for this.
- **Where it is implemented:** Not yet built. Order: W1, then W2 and W3, then W4, W7a and W7b (the minimum for a first install), then W8 with L7. The rest of the #383 plan (W5, W6, W7c, W9, W10) and the update pieces (U1 to U8) follow. Plan: `docs/plans/2026-12-01-install-upgrade-and-updater.md` and `docs/plans/2026-12-08-installer-live-import-from-old-database.md`.
- **Supersedes:** nothing. Adds to D-128 and D-131. The command-line route (L8) stays available as the back-up way to run the import in the meantime.
