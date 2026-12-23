# D-144 — An administrator who arrives on a later run takes over the unedited links

- **Date:** 2026-12-14
- **Issue:** #405
- **Question:** An organisation had no administrator when the old data was moved, so its links went to `Salem874`. If a later run of the move finds an administrator, do those links pass to them?
- **Answer:** Yes, except links edited since the move, which stay with `Salem874`.
- **Rules out:** Changing an owner set by hand or an erased owner; moving links that have no organisation of their own (D-028 keeps them with `Salem874`); changing a link staff have blocked; touching anything the move did not bring. Where the data cannot prove that a link was given only for lack of an administrator and has not been edited since, it stays and is listed.
- **Where it is implemented:** `web/_sql/migrations/004_migrate_shorturls.sql` (step 3b; the note `tblShortURLs:standIn` in `tblLegacyImportMap`, no new column), `web/_sql/verify_old_data_move.sql` (section 3h), and the click counter in `web/G2My.Link/public_html/index.php`, which now keeps the link's "last updated" time.
- **Supersedes:** nothing. Adds to D-140.
