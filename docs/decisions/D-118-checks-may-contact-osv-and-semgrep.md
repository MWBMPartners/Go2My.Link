# D-118 — Two checks may contact osv.dev and semgrep.dev

- **Date:** 2026-12-01
- **Issue:** #341
- **Question:** One new check sends the names and versions of copied libraries to osv.dev; another takes its scan rules from semgrep.dev. No passwords or keys are sent. Acceptable?
- **Answer:** Yes, both.
- **Rules out:** Dropping either check for contacting an outside service.
- **Where it is implemented:** Being built (#341).
- **Supersedes:** nothing
