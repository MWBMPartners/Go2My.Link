# D-112 — Test sites use live values for settings that write into shared records

- **Date:** 2026-12-01
- **Issue:** #158
- **Question:** Some settings change what is written into shared records the live site trusts (the adult website list that decides the age question, the Terms version saved on new accounts, the characters and length of new short codes). How should they behave on test sites?
- **Answer:** Always live's: test sites cannot change them, as with security and money settings.
- **Rules out:** The stricter of both values, and letting a test site change them.
- **Where it is implemented:** Being built (#158).
- **Supersedes:** nothing (narrows D-056)
