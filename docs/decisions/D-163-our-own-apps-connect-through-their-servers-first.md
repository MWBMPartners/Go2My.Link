# D-163 — Our own apps connect through their own servers first, CueRCode first, all treated the same

- **Date:** 2026-12-23
- **Issue:** #443
- **Question:** How should our own apps (CueRCode, iHymns, NetPLAYERapp) reach the API, which comes first, and do they all get the treatment planned for CueRCode?
- **Answer:** Through each app's own server first; phones and browsers calling us directly is a later stage. CueRCode first. Every one of our own apps gets its own organisation, API access, no link limit and a protected service account.
- **Rules out:** A secret key inside a phone or browser app. A new public sign-in method in the first stage.
- **Where it is implemented:** Planned in #443; not built yet for apps other than CueRCode.
- **Supersedes:** nothing.
