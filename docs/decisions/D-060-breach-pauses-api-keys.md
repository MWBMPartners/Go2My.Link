# D-060 — The breach response pauses API keys until the owner sets a new password

- **Date:** 2026-11-29
- **Issue:** #344
- **Question:** The breach response cancels passwords and signs everyone out, but API keys (secret codes a customer's software uses) keep working. What should it do to them?
- **Answer:** Pause them: a person's keys stop at once and work again after that person sets a new password.
- **Rules out:** Destroying every key; offering a choice each time.
- **Where it is implemented:** To be built (#344).
- **Supersedes:** nothing
