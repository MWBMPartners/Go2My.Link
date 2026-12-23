# LLM Standing Rules

**Version:** 3.1.0 · 25 November 2026
**Owner:** Salem874 (MWBM Partners)

Standing rules for every AI coding tool. Start with `00-core-rules.md`; read the files in `standards/` and `tasks/` when the core rules say to.

## About this copy

This project is public, so this copy has the personal details removed (owner decision D-052, see `docs/decisions/`): the owner's name is replaced by their GitHub username, folder paths and the names of other repositories are left out, and the install notes and history are not included. **The rules themselves are unchanged.** The master copy is kept privately by the owner. When comparing the two under rule A13.3, these removals are expected: compare the version numbers and the wording of the rules. Only the owner changes the rules.

---

## Version numbers

Versions follow A13.1: **major** when a rule is removed or its meaning changes, **minor** when a rule is added, and **patch** for wording-only changes. Every copy shows its version at the top of `00-core-rules.md`.

## Changelog

### 3.1.0 (25 November 2026)

**Added**
- Repos get the rules automatically: the first AI session in a repo without `.llm-rules/` adds it to the WIP branch (A13.6). Some repositories are excluded.

**Changed**
- The four original prompt files and the v1.1 single file moved to `_archive (superseded - do not use)`.

### 3.0.1 (25 November 2026)

**Fixed**
- Restored "the project brief and project notes" to the sources every task uses (Tasks index). It was dropped by mistake in 3.0.0.

### 3.0.0 (25 November 2026)

Merged in the previous all-projects "Shared development workstation instructions" (from Codex and Copilot CLI), and settled four conflicts between them and version 2.0.0.

**Changed**
- **Disk cleanup is now a proposal:** list first, delete only after approval (A12, C9). Replaces automatic deletion.
- **Handoff document:** one per project, outside any tool's folder (normally `docs/HANDOFF.md`), current state only, about one screen (A9). Replaces `.claude/handoff.md` with a History section.
- **Running out of credits:** never switch tools mid-task. Pause and resume for up to 12 hours, then ask. Switch tools only between tasks, after a safe handoff (A10).
- **Reviews** use the top tier at High effort, never weaker than the build model; a local model is never the only reviewer of risky work (A6.3).
- **C1** only lists stale branches when it runs automatically; it deletes them only when run by hand (C1, A7.4).

**Added**
- Project documents and tracker as one source of truth (A9, from D-214).
- Protecting local work (A14) and the workstation build runtime (A15).
- Approval needed for PRs, merges, tags, release publishing, repository visibility, billing and any deletion (A2.6). Pushing to the WIP branch after each task is a standing approval (A2.5).
- Report what was actually tested; an AI answer is not acceptance (A1.4).
- Effort-setting definition, local-model building, limited context and retries (A5).
- AI tools' own security rules (B4.6), no unsafe self-hosted runners (B11), verified off-device backups (B13.5).

### 2.0.0 (25 November 2026)

**Changed**
- Split the single file into an always-loaded core file, one file per standard (`standards/`) and one file per task (`tasks/`). Nothing was removed.
- Scope: the rules apply both to every AI tool on the device and to each project, with relevance re-checked every session (A3.4).
- On non-Claude tools, planning uses the tool's normal top model, not its most capable (premium) one (A5.5).

**Added**
- Short replies (A1.2), short working documents (A1.5), staying within the task scope (A2.4), start-of-session routine (A3), premium-model consent (A5.6), helper-agent limit (A5.7), keeping the rules up to date (A13).
- Standards: testing (B2), privacy (B5), Swift and Apple (B9), Rust (B10), automated checks (B11), releases (B12), live safety (B13), licences (B14).
- Task C10: promote a release.

### 1.1.0 (25 November 2026)

**Added**
- GIRFT as the guiding principle.
- Standards: code comments, web standards, security, accessibility.
- End-of-run report is never a pause point.
- Local disk cleanup (with `build/release/` always kept).
- Task C8: full standards audit.

**Changed**
- Polish check: "default public version or preview domain" wording.

### 1.0.0 (25 November 2026)

- First consolidation of the four source prompt files.
