# D-168 — The API says "try again" when a plan cannot be read

- **Date:** 2026-12-23
- **Issue:** #434
- **Question:** If a database fault means a customer's plan cannot be read, should the API show the last 30 days of statistics, or say it is temporarily unavailable?
- **Answer:** The API says it is temporarily unavailable and to try again. The website still shows 30 days.
- **Rules out:** An app mistaking a shortened answer for the full one.
- **Where it is implemented:** `web/_functions/api_ratelimit.php` and the API handlers (#434).
- **Supersedes:** [D-045](D-045-plan-fault-shows-30-days.md) in part: for the API only.
