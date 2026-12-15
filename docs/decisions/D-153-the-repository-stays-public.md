# D-153 — The repository stays public

- **Date:** 2026-12-15
- **Issue:** #341
- **Question:** D-142 says the repository stays private. GitHub reports it is public today, and its record shows it was made public on 22 February 2026. Should it stay public or become private?
- **Answer:** It stays public. The owner chose this after being told what each choice means: installed copies can download updates without a password, GitHub's security scans are free, and the update signing key can be put behind the owner's approval; making it private would lose those or need extra work.
- **Rules out:** Making the repository private for now. Treating the repository as private anywhere in the documents or the security set-up.
- **Where it is implemented:** nothing to change on GitHub (it is already public). Documents that said "private" are corrected with this decision (`docs/SECURITY_AUTOMATION.md` and the handoff).
- **Supersedes:** [D-142](D-142-private-repository-free-security-tools-only.md) in part: the free tools it chose stay in use; only "stays private" and "rules out making it public" no longer hold.
