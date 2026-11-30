# D-083 — A failed sign-in for an unknown address keeps the disguised e-mail form

- **Date:** 2026-11-30
- **Issue:** #348
- **Question:** When someone tries to sign in with an e-mail address that has no account, the record keeps the visitor's internet address and a disguised form of the typed address (first letter, domain and a secret code) with no time limit; the address's owner has no account to ask for removal. What should be kept? (Visitors who asked not to be tracked have no address kept at all.)
- **Answer:** Keep the disguised form, as built.
- **Rules out:** Recording nothing about the typed address for tracked visitors.
- **Where it is implemented:** Being built (#348). Needs the legal review's approval (#322).
- **Supersedes:** nothing
