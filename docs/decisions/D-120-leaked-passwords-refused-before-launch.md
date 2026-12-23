# D-120 — New passwords are checked against known leaked passwords before launch

- **Date:** 2026-12-01
- **Issue:** #351
- **Question:** Should a new password be checked against the public list of passwords leaked in other breaches (the usual service, Have I Been Pwned, receives only the first five characters of a scrambled form)?
- **Answer:** Add it before launch: listed passwords are refused; if the service cannot be reached the password is accepted and the failure noted.
- **Rules out:** Leaving the check until after launch, or never.
- **Where it is implemented:** Being built (#351).
- **Supersedes:** nothing
