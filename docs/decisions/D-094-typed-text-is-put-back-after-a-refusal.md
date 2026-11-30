# D-094 — Typed text is put back after a form is refused for being open too long

- **Date:** 2026-11-30
- **Issue:** #337
- **Question:** When a form is refused because it was open too long, should what was typed be put back?
- **Answer:** Yes (never passwords), after checking the request came from the site itself.
- **Rules out:** Throwing the typed text away.
- **Where it is implemented:** Being built (#337).
- **Supersedes:** nothing
