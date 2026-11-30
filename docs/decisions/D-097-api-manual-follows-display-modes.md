# D-097 — The API manual page follows the display modes

- **Date:** 2026-11-30
- **Issue:** #354
- **Question:** The API manual at /api/docs/ honours reduced motion but always shows light colours, even when the device or Display settings ask for dark or high contrast. What should it do?
- **Answer:** Make it follow them too, by supplying those colours to the tool that draws it.
- **Rules out:** Leaving it light with a link to the other API page.
- **Where it is implemented:** Being built (#354).
- **Supersedes:** nothing
