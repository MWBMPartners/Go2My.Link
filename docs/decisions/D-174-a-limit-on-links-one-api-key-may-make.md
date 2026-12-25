# D-174 — A limit on how many links one API key may make

- **Date:** 2026-12-24
- **Issue:** #439
- **Question:** One bulk call can make 100 links but counts as one request, so one key could make about 6,000 links a minute. Should there be a separate limit on how many links a key may make?
- **Answer:** Yes, 1,000 links an hour for each key. The number can be changed, and the limit can be switched off.
- **Rules out:** Counting only requests. The request limits of [D-164](D-164-keep-todays-api-request-limits.md) and [D-169](D-169-enterprise-gets-75000-requests-a-day.md) are not changed.
- **Where it is implemented:** the setting `api.link_creates_per_hour` (seed `web/_sql/seeds/143_link_creates_limit.sql`), `g2ml_apiCreateLimitOpen()` and `g2ml_apiCreateLimitClose()` in `web/_functions/api_ratelimit.php` (they hold a database lock for the key while the links are made; `g2ml_apiCreateLimitWait()` does the counting), and `_g2ml_apiUrlsOpenCreateRoom()` in `web/Go2My.Link/public_html/api/v1/handlers/urls.php`, which both create routes use. 0 switches it off; any other number below 100 counts as 100.
- **Supersedes:** nothing.
