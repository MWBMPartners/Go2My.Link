# D-131 — The wizard reads the old database live, even on another server, through a temporary copy

- **Date:** 2026-12-08
- **Issue:** #383 (work item W8), and the new issue for this stage (see the plan)
- **Question:** No question was asked: the owner stated this requirement.
- **Answer:** The first-time install wizard has a stage where the owner types the old MWlink database's server, port, user name, password and database name. It reads the old records as they are at that moment and brings them into the new database, so a new install starts with the newest data. The wizard copies the old tables it needs into a temporary database on the new server through a read-only, encrypted connection, runs the existing check, move and verification on that copy, can bring newer records as often as needed, and empties the temporary database at the end. The password is kept only for the run, encrypted, and is never written anywhere.
- **Rules out:** Importing the export file (D-010 and D-105 still apply); rewriting the move's SQL for a second server; keeping the old password after the stage; copying old passwords or the old API key, licence and QR code tables.
- **Where it is implemented:** Not yet built. Plan: `docs/plans/2026-12-08-installer-live-import-from-old-database.md`.
- **Supersedes:** nothing. Adds to D-128 (the wizard does the move) and to D-105 (the move reads the live old database, now also on another server).
