# D-125 — The release signing key is held by GitHub first, later by the owner

- **Date:** 2026-12-01
- **Issue:** #384
- **Question:** Who keeps the secret key that signs releases for the install button? First answer: "Both options". Asked then how a site should decide which signatures it accepts if both are possible.
- **Answer:** Store the key in GitHub initially; later migrate to one the owner holds and use it to run a command that signs updates.
- **Rules out:** Needing the owner's command for each release now; a per-site choice of trusted keys for now.
- **Where it is implemented:** Not yet built (#384). The design must allow changing the key later.
- **Supersedes:** nothing
