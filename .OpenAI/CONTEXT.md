<!-- GENERATED FILE — do not edit. Copied from the root CLAUDE.md by scripts/sync-ai-context.sh. -->
<!-- Links below are relative to the REPOSITORY ROOT, not to this .OpenAI/ folder. Edit CLAUDE.md instead. -->

# CLAUDE.md — Go2My.Link

> Project context entry point. This file auto-loads on **any** machine/platform
> that opens the repo, so the project's Claude memory/history travels via git.
> (Personal/global preferences still come from `~/.claude/CLAUDE.md` where present.)
> Codex gets the same context through the root [AGENTS.md](AGENTS.md) and `.OpenAI/` — a copy of
> this file and `.claude/memory/`, refreshed by `sh scripts/sync-ai-context.sh`. Edit the Claude
> side, then run that script.

@.llm-rules/00-core-rules.md

## The owner's standing rules

The owner's LLM Standing Rules apply here (adopted by decision D-051). The copy is in [.llm-rules/](.llm-rules/README.md), with personal details removed because this project is public (D-052). Where this file differs on purpose: the handoff stays at `.github/HANDOFF.md`, and routine clashes when combining work are fixed and reported rather than asked about (D-055). No more than 3 helper agents run at once, and after 5 rounds of review that are still not clean, ask the owner.

## Read these first

- 🤝 **[.github/HANDOFF.md](.github/HANDOFF.md)** — live session pick-up point: what's done, in-flight, decisions pending, next steps. **Start here** — it is kept current every session; the docs below can lag it. It is the project's **one** handoff; never create a second, and never write it at the repository root (the root `HANDOFF.md` is the dev-team plugin's scratch card and is ignored by git). *(Moved from the repository root to `.claude/` on 2026-09-21, then to `.github/HANDOFF.md` on 2026-09-22 — owner decision 17, #243.)*
- 🗳️ **[docs/decisions/](docs/decisions/README.md)** — the owner's decisions, one file each. **Search it (and issue #243) before asking any question.**
- 🎯 **[docs/GOALS.md](docs/GOALS.md)** · 🧰 **[docs/REQUIREMENTS.md](docs/REQUIREMENTS.md)** · 🗺️ **[docs/PLAN.md](docs/PLAN.md)** — what the project is for and what "done" means; what is needed to build, install and run it; the order of the remaining work and which model tier does each step.
- 🧭 **[.claude/memory/working-rules.md](.claude/memory/working-rules.md)** — the **standing working rules** (plain English, handoff kept current as you go, how to plan/build/review, cross-system review until clean, steps after each task, documentation sweep, one branch and one pull request, what to do when an AI service runs out). Read before starting work.
- 🧠 **[.claude/memory/MEMORY.md](.claude/memory/MEMORY.md)** — current state, file map, gotchas, open-issue ranges.
- 🔧 **[.claude/memory/patterns.md](.claude/memory/patterns.md)** — coding conventions (esp. the strict **no-shorthand** rule for all languages).
- 🕓 **[.claude/HISTORY.md](.claude/HISTORY.md)** — chronological work log.
- 📋 **[.claude/ProjectBrief_Chat.claude](.claude/ProjectBrief_Chat.claude)** — product vision / intended scope.
- 📁 **[.claude/README.md](.claude/README.md)** — how this portable context is structured and synced.

## Project at a glance

- **Product:** Go2My.Link — URL shortener by MWBM Partners Ltd (MWservices). 3 components/domains: **go2my.link** (main, A), **g2my.link** (shortlinks, B), **lnks.page** (LinksPage, C).
- **Stack:** PHP 8.4 or newer (tested on 8.4, 8.5 and 8.6; 8.4 is the minimum), MySQLi only (prepared statements), Bootstrap 5.3, vanilla JS. **Dreamhost shared hosting** (no Composer/CLI assumed).
- **State:** not kept here. Where the work is: **`.github/HANDOFF.md`**; what is built and what is not in the first version: **`docs/GOALS.md`**.
- **GitHub Project #4** (MWBMPartners org) — keep it maintained; create issues for all work and close with commit refs.

## Non-negotiable house rules (see patterns.md for the full list)

- 🗣️ **Plain, everyday English in everything a human reads** — chat replies, code comments, commit messages, issue and pull-request text, all `.md` docs, in-app help, and any string shown to a user. Explain it the way you would to a capable colleague who does not work on this system: ordinary words, short sentences, the "why" not just the "what", technical terms spelled out in plain words the first time. More words are fine if they make the meaning clearer. When reporting on work, say plainly what is finished, what is not, and what was not checked. This changes how work is *explained*, never how rigorous the work itself is. Full rule: [patterns.md → Plain, Everyday English](.claude/memory/patterns.md).
- 🚫 **No shorthand notation** in any language: no PHP alternative syntax / ternary / Elvis / short-echo / short-open-tag; no JS ternary / `||` default / braceless ifs / one-line arrows. Use full `if/else` with braces (Allman). No `??`, `??=` or `match`, and a comment on every line that does something: new and changed lines follow every rule (D-053). Older code was converted under #336 (finished 2026-12-16); old lines that were not otherwise changed need one comment per group of lines, not one per line (D-156). A check that allows no problems now enforces the shorthand ban, the header and function comments, and the group comments.
- 🗄️ **MySQLi only**, prepared statements for every query; InnoDB + utf8mb4_unicode_ci; sensitive values AES-256-GCM encrypted. DB credentials live only in the shared `web/_auth_keys/auth_creds.php` (never committed); each component's `.auth/auth_creds.php` (dot-prefixed — a deliberate exception, see patterns.md) is a thin include of it.
- ♿ **WCAG 2.2 AA** built-in (D-054, #337) (labelled as `compliance` in issues — there is no `accessibility` label). 🌍 All UI strings via `__('key')`. 🌓 Dark/light via `data-bs-theme`.
- 🔍 **Lint everything**; fix all errors/warnings. 📝 `.md` files use the emoji vocabulary in patterns.md.
- 💾 **Commit and push each finished piece of work to the working branch** (the one branch that will later reach `alpha` through a single pull request, opened when the owner says so). *(Changed 2026-09-21 by the owner — it used to be "commit, don't push".)* Never push directly to `alpha`/`beta`/`release-candidate`/`main` without an explicit instruction; never force-push, hard-reset or change a remote without an explicit instruction, and never run any other destructive git operation (deleting branches, discarding uncommitted work, rewriting history) without an explicit go-ahead. 🔒 Never write/commit real credentials.
- 📦 **One update pull request per target branch** (D-146): dependency and security updates for a branch are combined into a single pull request, never one each.
- 👤 **Never write the owner's real name** — use the GitHub username `Salem874` everywhere.
- 🧠 **Three tiers, each with a model and an effort level** (owner, 2026-11-18): **gather** facts with Sonnet or Haiku at **medium** effort (may run in parallel); **analyse and plan** with **Opus at high** effort, one agent at a time; **implement** with Sonnet or Haiku at **medium** effort (Opus only when genuinely complex). Checking never uses a weaker model than the building. Other tools use the closest equivalents — see [working-rules.md](.claude/memory/working-rules.md) rule 4.
- 🔎 **The polish check** (rule 14 in working-rules.md): nothing a visitor sees may look thrown together — own titles and share tags, the boring pages (404, empty, loading, error), no debug output or dev files, works at every screen size, consistent components, no dead controls. The parts a machine can check are unit tests (`tests/unit/site_polish_test.php`), run before every commit and in CI on pull requests and on pushes to alpha, beta, release-candidate and main; the rest is a browser run on the pages touched before reporting visitor-facing work, and on the whole site before each pull request.
- 🔁 **Every change is reviewed by a different AI system from the one that built it** (Claude Code's work by Codex, and the other way round), round after round until a review comes back clean. **When:** the Codex review is done when a new version is ready to upload and put in place, not after each piece of work (D-136); a fresh Opus helper still reviews each piece. See [working-rules.md](.claude/memory/working-rules.md) rules 6 and 13.

## Standing Rule: keep records, flag them, don't delete (owner directive, 2026-12-24)

This applies to every session and every AI tool.

**Unless legally required, database records are not removed.** Flag them instead (inactive, expired, revoked and so on, as fits), and log on the record:

- when it was first created,
- when it was last updated,
- when it was deactivated,
- when it expired.

**Why:** it allows far more for troubleshooting, debugging and tracing.

**Reading of "legally required" (Claude's, not the owner's words):** where data protection law requires personal data to go (an erasure request, or the end of a stated keeping time), empty the personal data and keep the flagged record with its dates.
