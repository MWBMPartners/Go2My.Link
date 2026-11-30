# D-074 — The short-link checking page keeps its countdown, with a way to stop it

- **Date:** 2026-11-30
- **Issue:** #337
- **Question:** When the optional destination check (off by default) cannot reach a link's destination, a warning page moves the visitor on to it after 5 seconds. The accessibility standard fails a page that moves by itself with no way to stop it. What should it do?
- **Answer:** Keep the countdown, make it much longer (for example 30 seconds) and add a button that stops it.
- **Rules out:** Waiting for a click with no countdown; leaving the 5-second countdown with no way to stop it.
- **Where it is implemented:** Being built (#337).
- **Supersedes:** nothing
