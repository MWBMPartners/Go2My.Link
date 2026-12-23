# D-162 — The test console is built by us with a fixed DOMPurify

- **Date:** 2026-12-23
- **Issue:** #421
- **Question:** The test console (Swagger UI 5.36.0, the official file) carries DOMPurify 3.4.17, with two known faults (GHSA-qm7q-q8h9-jg8q, GHSA-hrxw-jjj6-2g2j). No official release carries a fixed copy. Keep accepting them, or build the file ourselves?
- **Answer:** Rebuild with the fix.
- **Rules out:** Keeping the old copy. Keeping our own build for good: go back to the official file once a Swagger UI release carries a fixed DOMPurify (3.5.0 or newer).
- **Where it is implemented:** `scripts/swagger-ui-build/` and `web/Go2My.Link/public_html/api/docs/swagger/`.
- **Supersedes:** nothing. It narrows D-151, whose acceptance of the faulty copy inside the console no longer applies.
