# D-075 — The breach response is refused on test sites

- **Date:** 2026-11-30
- **Issue:** #158
- **Question:** The breach response cancels every password, signs everyone out, pauses API keys and e-mails all users, and also appears on test sites that use the live database. Should test sites refuse it?
- **Answer:** Yes: the page can be opened there but nothing runs; it is run from the live site only.
- **Rules out:** Allowing it from a test site after a warning.
- **Where it is implemented:** Being built (#158).
- **Supersedes:** nothing
