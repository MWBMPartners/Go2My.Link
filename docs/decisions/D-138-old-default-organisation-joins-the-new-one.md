# D-138 — The old system's [default] organisation joins the new [default] organisation

- **Date:** 2026-12-13
- **Issue:** #317
- **Question:** No question was asked of the owner. A practice run with the real export found that the old database has its own `[default]` organisation and nothing in it moves, because the new database already has one.
- **Answer:** Applied from D-002 (the old data comes across) and the owner's principle never to leave data behind: the old `[default]` organisation is the same thing as the new one, so its links, account and categories move into the new `[default]`. Links with no owner go to the owner's account (D-028).
- **Rules out:** Leaving those links, the account and the categories behind.
- **Where it is implemented:** Not yet built.
- **Supersedes:** nothing.
