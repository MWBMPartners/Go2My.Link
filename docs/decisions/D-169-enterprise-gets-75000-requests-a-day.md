# D-169 — Enterprise gets 75,000 API requests a day

- **Date:** 2026-12-23
- **Issue:** #452
- **Question:** The top plan (Enterprise) falls back to 5,000 requests a day, while the cheaper Premium plan gets 50,000. What should Enterprise get?
- **Answer:** 75,000 a day.
- **Rules out:** Enterprise having no daily figure of its own. The per-minute limit, and the standard figure for other plans with none, do not change.
- **Where it is implemented:** `web/_sql/seeds/001_subscription_tiers.sql` and `web/_sql/migrations/063_enterprise_api_daily_limit.sql`.
- **Supersedes:** [D-164](D-164-keep-todays-api-request-limits.md) in part: for the Enterprise daily figure only.
