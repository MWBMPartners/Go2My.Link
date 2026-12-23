# D-077 — Display choices follow the device, then the server or profile; cookies only after acceptance

- **Date:** 2026-11-30
- **Issue:** #354
- **Question:** Where should a visitor's display choice (light, dark and similar) be kept, especially after they refuse cookies?
- **Answer:** Follow the device settings by default; after a refusal remember a different choice on the server until the browser closes; save it on the profile for signed-in people; after acceptance remember it for a year as now.
- **Rules out:** Permanent storage on the device after a refusal; forgetting the choice on every page.
- **Where it is implemented:** To be built (#354).
- **Supersedes:** D-061 in part (a refused theme is now remembered on the server for the visit)
