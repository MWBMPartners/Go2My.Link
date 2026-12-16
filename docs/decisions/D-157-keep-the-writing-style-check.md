# D-157 — The writing-style check stays on as a gate

- **Date:** 2026-12-16
- **Issue:** #336
- **Question:** All code now follows the stricter writing rules and the check that counted problems finds none. Keep the check running on every push, or delete it?
- **Answer:** Keep it. It stays as a gate that allows zero problems (`php scripts/ci-house-style.php`).
- **Rules out:** Deleting the check and relying on people to notice banned shortcuts.
- **Where it is implemented:** `scripts/ci-house-style.php`, `.github/lint/house-style-baseline.json` (empty), CI.
- **Supersedes:** nothing. It confirms the safe default applied on 2026-12-15; D-053 is unchanged.
