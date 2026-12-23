# D-107 — A global administrator chooses which anti-robot service is used

- **Date:** 2026-12-01
- **Issue:** #374
- **Question:** Today whichever of Cloudflare Turnstile or Google reCAPTCHA has both keys filled in is used, Turnstile first. Is that enough?
- **Answer:** Add a chooser, so both sets of keys can be kept and switched between.
- **Rules out:** Choosing the service only by which keys are filled in.
- **Where it is implemented:** Being built (#374).
- **Supersedes:** nothing
