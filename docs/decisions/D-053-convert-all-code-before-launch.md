# D-053 — All existing code is brought up to the stricter code-writing rules before launch

- **Date:** 2026-11-29
- **Issue:** #336
- **Question:** The standing rules ban `??` and `match` and want a comment on every line; the project allowed simple `??` and block comments. Which code should the stricter rules apply to?
- **Answer:** All of it: convert everything before launch.
- **Rules out:** Applying them only to new and changed code, or keeping the project style as an exception.
- **Where it is implemented:** To be built (#336).
- **Supersedes:** D-001 in part (this work is now before launch)
