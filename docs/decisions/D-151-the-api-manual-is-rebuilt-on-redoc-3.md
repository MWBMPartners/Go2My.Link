# D-151 — The API reference manual is rebuilt on Redoc 3

- **Date:** 2026-12-14
- **Issue:** #421
- **Question:** The reference manual page (Redoc 2) carries a copy of DOMPurify with known faults and no 2.x release fixes it. Rebuild on Redoc 3, remove the page, or keep it for launch?
- **Answer:** Rebuild it on Redoc 3, redoing and re-testing the colours and accessibility fixes. The test console (Swagger UI) is updated as well.
- **Rules out:** Removing the manual page; launching with the old copy. The newest releases still carry DOMPurify 3.4.17, whose two known faults need a setting neither page uses; that is accepted until a release carries a newer one.
- **Since:** 2026-12-23: the copy is now Redoc 3.4.2, which carries no DOMPurify. What was accepted here now applies only to the copy inside the Swagger UI console (3.4.17 then; fixed the same day by D-162).
- **Where it is implemented:** `web/Go2My.Link/public_html/api/docs/`.
- **Supersedes:** nothing.
