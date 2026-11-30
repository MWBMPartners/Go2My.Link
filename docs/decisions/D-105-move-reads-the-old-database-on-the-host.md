# D-105 — The data move reads the old database already on the host; the export is never uploaded

- **Date:** 2026-11-30
- **Issue:** #318
- **Question:** The install guide told the owner to load an export of the old database into the hosting if that was all there was, against D-010 ("never uploaded"). Which is right?
- **Answer:** The move reads the old database already on the hosting. The upload step is removed; nothing leaves the owner's computer.
- **Rules out:** Uploading the old export to the hosting.
- **Where it is implemented:** Being written (#318).
- **Supersedes:** nothing
