# D-170 — What an app may erase through the API

- **Date:** 2026-12-24
- **Issue:** #447
- **Question:** If staff have blocked a link (for abuse, say), may an app still erase it? And which links may an app erase through the API?
- **Answer:** No, refuse while staff have it blocked. Only links made through the API.
- **Rules out:** Erasing a blocked link while the block stands, and erasing links made on the website, imported or made by staff through the API.
- **Where it is implemented:** `web/_functions/link_erasure.php` and `web/Go2My.Link/public_html/api/v1/handlers/erasures.php`. Built on top of [D-165](D-165-apps-may-erase-links-with-their-own-permission.md). The empty row is kept so the code is never used again, and click counts stay, as activity records are not removed ([D-065](D-065-activity-records-are-not-anonymised-by-age.md)); account erasure still keeps link destinations ([D-030](D-030-erased-link-addresses-kept.md)). Those three records are not changed.
- **Related records (owner, 2026-12-24):** erasing a link may delete its related records (tags, schedules, redirect rules), because an erasing request counts as legally required under the "keep records, flag them" rule. The emptied link and the erasure record stay.
- **Supersedes:** nothing.
