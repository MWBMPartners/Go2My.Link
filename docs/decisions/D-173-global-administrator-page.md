# D-173 — A staff page to add and remove global administrators

- **Date:** 2026-12-24
- **Issue:** #457
- **Question:** There is no way to add a second global administrator except editing the database; should there be a small staff page for it?
- **Answer:** Yes, build it, as its own issue (asked with [D-172](D-172-emergency-access.md)).
- **What was built:** `/staff/global-administrators`, for global administrators only. It adds an existing account that is switched on, confirmed, not suspended, not erased and not waiting to be erased, or removes the role (also from oneself). The person doing it types their own password again. The change is recorded before it is made, even with activity logging off, and every global administrator and the person changed are e-mailed after the page has been sent. These details are the builder's choice and can be changed.
- **The rule that protects the last one:** a removal is refused unless at least one other global administrator is left who can sign in today, is not waiting to be erased, and whose role has no end date. Changes are made one at a time under a database lock.
- **Sign-ins:** both adding and removing sign the person out everywhere, so an old sign-in never gains or keeps global powers.
- **Records:** nothing is deleted. A removed role stays as a switched-off row in `tblUserAccountTypes`.
- **Rules out:** changing global administrators from a test copy, making a new account from the page, and removing the last one.
- **Does not cover:** other ways an account can stop being a usable global administrator, above all a global administrator asking for their own account to be erased. That route does not yet check whether they are the last one.
- **Where it is implemented:** `web/_functions/global_admin.php` and `web/Go2My.Link/_admin/public_html/pages/staff/global-administrators/`.
- **Supersedes:** nothing.
