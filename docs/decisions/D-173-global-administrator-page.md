# D-173 — A staff page to add and remove global administrators

- **Date:** 2026-12-24
- **Issue:** #457
- **Question:** There is no way to add a second global administrator except editing the database; should there be a small staff page for it?
- **Answer:** Yes, build it, as its own issue (asked with [D-172](D-172-emergency-access.md)).
- **What was built:** `/staff/global-administrators`, for global administrators only. It adds an existing account that is switched on, confirmed, not suspended, not erased and not waiting to be erased, removes the end date from a role that has one, or removes the role (also from oneself). The person doing it types their own password again. The change is recorded before it is made, even with activity logging off, and the person changed (first) and then every global administrator are e-mailed, saying who made the change, after the page has been sent. These details are the builder's choice and can be changed.
- **The rule that protects the last one:** a removal is refused unless at least one other global administrator is left who can sign in today, is not waiting to be erased, and whose role has no end date. Changes are made one at a time under a database lock.
- **Sign-ins:** both adding and removing sign the person out everywhere, so an old sign-in never gains or keeps global powers.
- **Old API keys:** making somebody a global administrator lets any API keys of theirs that are still switched on work again, including keys that had stopped because the person lost a role or moved organisation. The page says so.
- **Records:** nothing is deleted. A removed role stays as a switched-off row in `tblUserAccountTypes`.
- **Rules out:** changing global administrators from a test copy, making a new account from the page, and removing the last one.
- **Does not cover:** other ways an account can stop being a usable global administrator. A global administrator asking for their own account to be erased is covered below.
- **Where it is implemented:** `web/_functions/global_admin.php` and `web/Go2My.Link/_admin/public_html/pages/staff/global-administrators/`.
- **Supersedes:** nothing.

## Added 2026-12-25: the only global administrator's erasure is held (#461)

- **Question:** The last global administrator can ask for their own account to be erased, and nothing stops it. What should happen?
- **Answer:** Hold it: accept the request, tell the person to appoint another global administrator first, and erase the account once they have.
- **What "the only one" means:** the account is a global administrator now, and no other global administrator can be relied on (able to sign in, not waiting to be erased, and with no end date on the role). It is the rule that stops a removal, above. So if two global administrators both ask to be erased, both are held until a third is appointed or one of them cancels.
- **How it works:** the request is stored as an ordinary waiting one, so the person can still cancel it. The page and the confirmation e-mail say why it waits. It is checked again when the timed job carries erasures out, under the same database lock as adding and removing a global administrator. The job counts it as "held", not as failed, and tries again on each run. These details are the builder's choice and can be changed.
- **Open point for the legal review (D-014):** data-protection law gives a time limit for answering an erasure request (in the UK and EU, normally one month). A hold has no end by itself, so the wording and the practice need checking.
- **Where it is implemented:** `web/_functions/global_admin_rules.php` and `web/_functions/data_rights.php`.
