# D-136 — The Codex review is done when a new version is ready to upload and put in place

- **Date:** 2026-12-13
- **Issue:** #243
- **Question:** The review by Codex (the other AI system) of Claude's recent work stopped when its usage allowance ran out. Should a new Codex review start once the current fixes are committed?
- **Answer:** Not yet. In the owner's words: "Lets only do the codex review when we're ready to upload and implement a new version."
- **Rules out:** Running Codex after each piece of work, or as soon as the current fixes are committed. It does not drop the review: it happens before a new version is uploaded and put in place. Reviews by a fresh Opus helper still happen after each piece of work.
- **Where it is implemented:** `CLAUDE.md`, `.claude/memory/working-rules.md`, `docs/PLAN.md`, `.github/HANDOFF.md`.
- **Supersedes:** nothing. Narrows the standing rule about when the review by a different AI system happens.
