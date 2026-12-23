# D-152 — The API manual has no outside menu and fetches no outside logo

- **Date:** 2026-12-14
- **Issue:** #421
- **Question:** The rebuilt API reference manual (Redoc 3) shows a Copy / "More actions" menu that offers "Open in Claude" and "Open in ChatGPT", and fetches Redoc's logo from Redocly's server on every visit. Keep them?
- **Answer:** Hide the menu. Block the logo and hide the empty picture, keeping the written link that names Redoc.
- **Rules out:** Offering to open the manual in outside AI services; any request from this page to another company's server.
- **Where it is implemented:** `web/Go2My.Link/public_html/api/docs/` (`init.js`, `.htaccess`, `redoc-theme.css`), and the Privacy Policy sentence in seed `129`.
- **Supersedes:** nothing.
