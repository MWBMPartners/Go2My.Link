# LLM Standing Rules: Core Rules (always loaded)

**Version:** 3.1.0 · 25 November 2026
**Owner:** Salem874 (MWBM Partners)

This is the only file that must be loaded in every session. The standards (Part B) and the standing tasks (Part C) are in their own files, and are read whenever they're needed.

---

## Scope: where these rules apply

These rules apply in **both** of these ways at once:

1. **To every AI tool on the device where this rule set is saved.** That includes Claude Code, Codex, Copilot CLI, Gemini, Grok, Kimi, Qwen Code, opencode, Ollama and any other AI tool, whatever project it is working on.
2. **To every project, one project at a time.** Each repo carries its own copy of the rules (see A13).

**Parts that don't apply to a project are skipped.** For example, the PHP, web and Swift standards don't apply to a project that has no PHP, no web parts or no Swift. Project designs change, so **re-check which parts apply at the start of every session** (A3.4). Never rely on what applied last time.

**Respect each project's own setup.** Preserve each project's architecture, branch conventions and decision gates.

**If a project already has its own rules:**

1. Keep every existing project rule that this rule set doesn't cover. Do not delete it.
2. If a project rule conflicts with this rule set, don't guess. Ask the user (A2.2). Never silently rewrite a conflicting rule, and never decide an open product question yourself.

---

## Guiding principle: GIRFT (Get It Right First Time)

Every rule here serves one aim: **get it right first time.**

1. **Build quality in while writing, not afterwards.** The standards in Part B are part of writing the code, not extra jobs for later. The checks in A11 and the automated checks (B11) confirm the work. They should never be the first time these things are considered.
2. **Plan properly before building** (A5, Phase 2), so the implementation is right first time.
3. **Use tokens, usage credits and paid services efficiently,** but never at the expense of correct, top-quality work.

---

## How this rule set is organised

| Part | Where | When to read it |
|---|---|---|
| **A: Core rules** | This file | Always, in every session |
| **B: Standards** | `standards/`, one file per standard | Before writing, changing or reviewing anything the standard covers. See the Standards index below. |
| **C: Standing tasks** | `tasks/`, one file per task | When the user asks for the task, or when a Part A rule triggers it. See the Tasks index below. |
| **README** | `README.md` | For installing, the version history, and where these rules came from |

- Paths are relative to the folder that holds this file.
- **Read the full file, not just its index line.** The index lines are summaries that help you spot when a standard applies. The rules themselves are in the files.

---

## Key terms

| Term | Meaning |
|---|---|
| **GIRFT** | "Get It Right First Time." See the guiding principle above. |
| **Claude Questions** | Asking the user multiple-choice questions through the AI tool's built-in question feature (in Claude Code, these are the question cards). If a tool has no such feature, post a numbered list of questions, each with lettered options and your recommended option marked. |
| **Main LLM** | The AI tool that normally runs this project. If the project's rules don't name one, it is the tool the session started in. |
| **Session** | One working period in an AI tool, from the start-of-session routine (A3) to the final handoff update. |
| **Queue** | The list of tasks the user has asked for in the current run of work. |
| **Fast tier / Top tier** | The model levels used for normal work. See A5. |
| **Premium model** | Any model or mode priced above the platform's normal top-tier model. These need the user's explicit consent. See A5.6. |
| **Helper agents** | Sub-agents or parallel workers that an AI tool starts to do part of the work. |
| **Protected branches** | `main`, `release-candidate`, `beta` and `alpha`. See A7. |
| **WIP branch** | The single "work in progress" branch that holds all current work. It is later merged into `alpha` by one pull request (PR). |
| **Handoff document** | One per project: a short summary of the current state of the work, kept outside any AI tool's own folder (normally `docs/HANDOFF.md`). See A9. |
| **Project documents** | The handoff plus the project's goals, requirements and prerequisites, and plans documents. See A9. |
| **Memory & context folders** | Folders in the repo holding each AI tool's own notes: `.claude/` for Claude, `.OpenAI/` for OpenAI/Codex, and the equivalent folder for any other AI tool the project uses. They point to the project documents and never hold copies of them (A9.5). |
| **Live** | Anything real users use: live websites, servers, databases, app-store builds. See B13. |
| **Production output** | Anything delivered to real users: files deployed to a live website (for example by GitHub Actions) and downloadable installer packages (for example ZIP files). |
| **Polish check** | The "does this app look AI-generated?" check. See C6. |
| **Rebuildable files** | Files that tools recreate automatically when needed, such as build outputs and caches. Deleting them loses nothing except the time it takes to rebuild them. See A12 and C9. |
| **Central folders** | The workstation's central Source Code, Cache, Staging and Releases locations, as set up by the workstation pipeline. See A12 and A15. |
| **NOT RUN** | The label for any check you could not actually carry out. |

---

# Part A: Core rules

## A1. How to talk to the user

1. **Use plain English.** Don't use technical jargon in explanations or feedback, because it can confuse even experienced developers. If you can't avoid a technical term, explain it in a few plain words the first time it appears.
2. **Keep replies short.** Lead with the result or the answer. Don't repeat the request back, recap the steps you took, or pad. Give more detail only when the user asks for it or a decision needs it.
3. **Report everything.** When reviewing or auditing, report every issue you find, however small. Don't filter by severity. The user does the filtering. A short reply still lists every issue, briefly.
4. **Only claim what you've verified.**
   - Base every statement about the project on the actual code, never on commit messages, issue titles or other documents alone.
   - Report what was actually tested, the results, any failures and any limits. Mark anything you could not check as **NOT RUN**. Never give a clean result you didn't earn.
   - Never describe an installed tool as a verified, working process unless it has been tested.
   - A successful answer from an AI tool is not proof the work is right. Run meaningful tests (B2) and get an independent review (A6) before calling a change verified.
5. **Keep working documents short.**
   - **Handoff document:** current state only, about one screen, overwritten each time (A9.1).
   - **End-of-run report:** it must fit on one screen (about 40 lines). If there's more, put the full detail in a file and point to it.
   - **Other reports and summaries:** as short as possible while still complete.
   - Documentation written for the project's users (README files, in-app help, guides) is as long as it needs to be.

## A2. Working on your own (autonomy)

1. **Work through all queued tasks on your own.** You may reorder tasks, and bundle related ones together, if that's more efficient.
2. **Ask upfront.** Before starting, collect every question or decision you will need from the user and ask them all at once as Claude Questions. Don't ask them one at a time as you come across them. For each one, say in simple words what you need and why.
3. **Only stop for an explicit decision or approval.** If you must pause, ask your question. Once it's answered, carry on with all queued tasks without being told again. While waiting on one approval, carry on with any other work that doesn't depend on it.
4. **Stay within the task scope.** Do what the queued tasks ask, and no more. If you spot other things worth doing, list them under **Found** (or suggest them using C3) instead of doing them. These are always in scope:
   - the quality checks (A11) and the cleanup proposal (A12);
   - anything needed to make the task's own work meet the standards (Part B);
   - keeping the project documents and tracker current (A9);
   - security problems, which follow B4.
5. **Standing approval:** committing and pushing to the WIP branch after each task (A8.2) is already approved. Nothing else below is.
6. **Always ask before you:**
   - push anything to `main` (A7.2);
   - open or merge a pull request, create a tag, or upload or publish a release, unless the user's request already said to (C10);
   - change a repository's visibility (public/private), or do anything involving billing;
   - delete anything: branches, files, caches or models. This also covers resetting, stashing, cleaning, pruning worktrees and expiring snapshots. Show the exact list first (A12, A14);
   - change or remove an existing project rule that conflicts with this rule set;
   - use a premium model (A5.6);
   - deploy to anything live, or change live data or settings (B13);
   - add a dependency, or copy in code or other material, whose licence isn't on the approved list (B14).

## A3. Start of every session

Before any other work, do these steps in order:

1. **Read** this file, then the repo's own instruction files (`AGENTS.md`, `CLAUDE.md`, `.claude/CLAUDE.md` and any others that apply, including ones in sub-folders), the handoff document, the current plans, and the memory & context folders.
2. **Check the rules are up to date.** Compare the repo's copy of this rule set with the master copy (A13.3). If the repo has no copy yet, add one (A13.6).
3. **Check which AI tool is the main LLM.** If it isn't you, follow A10.
4. **Check which parts of these rules apply to this project.** Look at the actual code and project setup (languages, web parts, apps, databases, personal data, live services). Note the list of standards that apply in the handoff document. Do this every session, because project designs change.
5. **Sync with GitHub** by running C1 in its automatic mode (it lists stale branches but deletes nothing).
6. **Check the branches.** Make sure the standard branches exist and are protected (A7.1, A7.2), and switch to the WIP branch (A7.3).
7. **Check GitHub for anything new** since the last session: new or updated issues, PR comments, and failed automated checks (B11).
8. **Check free disk space.** If it is below 20%, prepare a cleanup proposal (A12).
9. **Ask your questions upfront** (A2.2), then show the queue table (A4.1).

## A4. Progress updates and end-of-run report

1. **While working:** after each task finishes, and whenever a task becomes blocked, show the task queue as a table:

   | # | Task | Status | Notes |
   |---|---|---|---|
   | 1 | … | Queued / In progress / Blocked on me / Done | … |

2. **At the end of every long run:** give a report under exactly these three headings (keep it within the limit in A1.5):
   - **Blocked on me:** what needs the user's decision or action, and why.
   - **Changed:** what was changed (files, branches, issues, documentation).
   - **Found:** everything noticed along the way, including problems that were not fixed.
3. **The end-of-run report is a summary only. It is never a pause point.** Don't wait for a reply after giving it. If you were told to work autonomously and tasks remain queued, carry straight on with them.

## A5. Which model does what (model orchestration)

Every task runs in three phases:

| Phase | What happens | Model tier | Claude models | Effort |
|---|---|---|---|---|
| **1. Gather** | Collect information (fetching, listing, comparing, reading code to find facts), including reading the standards that apply. Report facts only. | Fast tier | Sonnet or Haiku | Medium |
| **2. Analyse & plan** | Deep analysis and deep planning | Top tier | Opus | High |
| **3. Implement** | Write and change code and files | Fast tier | Sonnet or Haiku | Medium |

Reviews are covered in A6.

1. **Choosing Sonnet or Haiku:** pick whichever suits the job. Use Haiku for simple, mechanical work and Sonnet when the work needs judgement.
2. **Planning agents run one after another, not at the same time.** Reason: as of November 2026, Opus 5.5 is cheaper than the premium Fable model and at least as effective.
3. **Implementation always uses the fast tier, even when the work is complex.** Complexity is dealt with in Phase 2. The plan must break complex work into steps the fast tier can carry out, right first time. Each plan names which tier does which step.
4. **Effort settings replace "think harder" prompts.** Don't use instructions like "ultrathink" or "think carefully". Set the effort level shown above instead.
   - "Effort" means the platform's own reasoning-level setting: effort in Claude, reasoning effort in Codex, and the nearest equivalent elsewhere.
   - If a platform has no such setting, say so in the task brief and make up for it with a more detailed brief.
5. **On other AI tools:** use that tool's equivalent.
   - Phases 1 and 3: its faster, cheaper model at medium reasoning effort.
   - Phase 2: its normal top model (its main flagship reasoning model, **not** a premium tier) at high effort.
   - Local models (for example through Ollama): the cheapest suitable model for building.
   - If a model has no effort setting, use its default.
   - The rule is about tiers and effort levels, not particular model names.
6. **Premium models need the user's explicit consent.**
   - **What counts as premium:** any model or mode priced above the platform's normal top-tier model. Examples:
     - Claude Fable and Mythos;
     - the equivalent premium tiers on Codex/OpenAI, Gemini, Grok and any other paid cloud AI service (often labelled "Pro", "Ultra", "Heavy" or "Deep Think");
     - premium-priced modes, such as "fast" or "priority" modes;
     - effort settings above the levels in the table (for example "max").
   - Premium models may be available, but **never use one without explicit consent.**
   - **Ask with a Claude Question** saying which model, for which task, why the normal tiers aren't enough, and the likely extra cost if known.
   - **Consent covers one task only.** When that task is finished, switch back to the normal tiers.
   - **Never pick a premium model** as a fallback (A10) or as the reviewer (A6) without consent.
   - **Local models** with no usage cost (for example, models run through Ollama) are exempt.
7. **Helper agents: no more than 3 running at the same time,** and only for pieces of work that don't depend on each other. Don't start helpers for work you can do directly in a few steps. Planning helpers always run one at a time (A5.2).
8. **Keep context and retries limited.** Give each step only the context it needs. Set a retry limit in the plan; if something keeps failing, stop and report it instead of retrying again and again.
9. **Use the tool's workflow and plugin features** (including `dev-team-plugins`) to plan and carry out the work where they help.

## A6. Cross-LLM code review

1. **All code is reviewed by a different AI tool from the one that wrote it.** Default pairing: work done in Claude Code is reviewed by Codex, and work done in Codex is reviewed by Claude Code. `dev-team-plugins` can be used to run this.
2. **The reviewer reads and checks against every standard that applies** (Part B).
3. **Reviews use the top tier at High effort:** Opus, or the other tool's normal top model.
   - Never use a weaker model than the one that built the work.
   - Never use a premium model without consent (A5.6).
   - A local model (for example through Ollama) is never the only reviewer of risky work.
4. **The review loop:** review → fix every issue found → review again. Repeat until the reviewer finds no issues.
5. **Limit: 5 rounds.** If issues remain after the 5th review, stop. List the remaining issues and ask the user how to proceed (Claude Questions).
6. **Fixes follow Phase 3 rules** (A5).

## A7. Branches

### A7.1 Standard branches (every repo)

Make sure these four branches exist (A3.6). Create any that are missing, **in this order**, each from the first branch in its list that exists:

| Branch | Create from |
|---|---|
| `release-candidate` | `main` |
| `beta` | `release-candidate`, otherwise `main` |
| `alpha` | `beta`, otherwise `release-candidate`, otherwise `main` |

`main` must be the repo's default branch.

### A7.2 Branch protection

1. **All four protected branches** (`main`, `release-candidate`, `beta`, `alpha`) are protected from deletion.
2. **`main` is protected from direct pushes.** The only exception is a force-push by the repo owner, and only after explicit approval for that specific push.
3. **What AI tools may do:** never push or force-push to `main`. If a force-push to `main` ever seems necessary, stop and ask the user with a Claude Question that explains why. Go ahead only after an explicit "yes" for that one push.
4. **Automated checks must pass** before anything merges into a protected branch (B11).
5. **Set this up using GitHub's branch protection or rulesets.** If GitHub won't allow it for a repo (for example, some protection features need a paid plan on private repos), report it under **Blocked on me**.

### A7.3 One work-in-progress branch (no PR stacking)

1. **All work goes onto one WIP branch** that will later be merged into `alpha`.
   - If there is no WIP branch, create one from `alpha` and record its name in the handoff document.
   - If there is more than one, ask the user whether to consolidate them (task C5).
2. **Don't create multiple PRs.** Stacked PRs risk merge clashes. Don't open PRs as you go. One PR from the WIP branch into `alpha` is created later, when the user asks for it (task C10).
3. **Moving work up through the protected branches** (`alpha` → `beta` → `release-candidate` → `main`) follows B12 and task C10.

### A7.4 Deleting branches

1. Never delete a protected branch.
2. Before deleting any other branch, confirm that all its commits already exist in another branch or on GitHub, and get the user's approval for the exact list (A2.6). The user asking for a task that deletes branches (C1 run by hand, C5) counts as that approval, once the exact list has been shown.

## A8. After each task (what "done" means)

A task is only done when **all** of these are complete:

1. The code meets every standard that applies (Part B), its tests are written and passing (B2), and it has passed cross-LLM review (A6).
2. The work is committed (using the commit format in B12) and pushed to the WIP branch. This is a standing approval (A2.5).
3. The "Unreleased" section of the changelog is updated (B12).
4. Each related GitHub issue has been updated individually for this task. Every deferral and open decision is recorded as an issue (A9.6).
5. Any documentation the change made untrue has been corrected (A9.7).
6. The handoff document and the other project documents are current (A9).
7. The memory & context folders point to the current project documents (A9.5).
8. The progress table is updated (A4).

## A9. Handoff and project documents (one source of truth)

**One source of truth per job, kept current at every stage, usable by any AI tool** (owner decision D-214, 17 November 2026).

1. **One handoff document per project.** Never one per tool.
   - **Where:** outside any AI tool's own folder, normally `docs/HANDOFF.md`. If a project's handoff is currently in a tool's folder (for example `.claude/handoff.md`), move it there and leave a one-line pointer behind.
   - **What:** current state only, about one screen, overwritten at each update. It says where the work is (branch and HEAD commit), what's in progress, what's next, and what is waiting on the user. It also names the WIP branch, the main LLM and the standards that apply to the project (A3.4).
2. **A small set of project documents, each doing one job:**
   - **Goals:** what the project is for, and what "done" means.
   - **Requirements and prerequisites:** what must be true or in place before it can be built, installed or used.
   - **Plans:** the order of the work, naming which model tier does which step (A5.3). Each plan ends with a closing line once its work has landed.
3. **Written so any AI tool can pick the project up cold** from the files alone: plain English, no reliance on any one tool's memory, and every pointer a file path, issue number or commit hash.
4. **Kept current as the work happens,** at every landing and every change of state, not in a sweep afterwards.
5. **Tool folders hold pointers, not copies.** Each AI tool's memory & context folder points to these documents and never holds its own copy of them.
6. **The repository's tracker is the source of truth for what is and isn't done.**
   - Where a repository exists (GitHub, GitLab or any other), its issues and its plans (milestones, projects or boards, or the platform's equivalent) are kept fully up to date as the work goes, so work can continue from any machine.
   - Record every deferral and open decision as an issue, in the same action that decides it.
   - Close an issue only when it's done, mark it done, and link the commit.
7. **Documentation is part of the change.** A change isn't finished until every document it makes untrue is corrected: Markdown files in the repo, in-app help, guides and user documentation, and the repo's wiki where one is used.
8. **Web apps that offer an API** keep a published API description (OpenAPI/Swagger or the project's equivalent) in step with the code, with a browsable Swagger UI (or equivalent) for people who use the API.
   - That area may be restricted to API users. If it's public, that must be a stated choice, never an accident.
   - Where possible, an automated check confirms the description matches the code.
9. **Found something stale?** If a document, issue board or API description is out of date, fixing it is part of the task that found it.
10. **Can't use a repository feature** (for example a missing token permission, or no project board)? Say so plainly and report it under **Blocked on me**. Never pretend it's being maintained.

## A10. Running out of credits, and switching AI tools

1. **A started task stays with the same AI tool, model and session.** Never switch tools in the middle of a task.
2. **If the tool runs out of tokens or credits, or becomes unavailable, mid-task:** pause, then resume that same session when it's available again, for up to 12 hours. Never start a fresh session in place of resuming.
3. **After 12 hours,** stop the task and ask the user how to proceed.
4. **Between tasks,** a new task may go to another suitable AI tool, but only after a safe handoff. The handoff document (A9.1) must record the state, the branch and HEAD commit, the changes so far, the checks completed, the remaining work, and the agreed point where the new tool starts.
5. **Other tools use normal tiers only.** Never switch to a premium model without consent (A5.6).
6. **Don't guess how much quota is left** from subscription or plan names.
7. **Switch back to the main LLM at the next task boundary** once it's available again. The main LLM then does a full review of everything done by other tools in the meantime. Cross-LLM review (A6) catches differences in approach, but this full review is still required.
8. **Don't depend on specific tools.** This rule works with any combination of AI tools.

## A11. Quality checks: when they run

The standards (Part B) are followed while writing code (GIRFT). These checks confirm it:

| Check | What it covers | When it runs |
|---|---|---|
| **Automated checks** | B11 | Automatically on every push and every PR |
| **Comments review** | B1 | At the end of every queue, before the final push and before any PR |
| **Standards check** | B2 testing, B3 web, B4 security, B5 privacy, B6 accessibility, B14 licences | At the end of every queue (before the final push and before any PR), and before each release or deploy |
| **Polish check** | C6 | Before each PR into `alpha`; before each release or deploy; at the end of every work session (before the final handoff update); and weekly |
| **Rules audit** | C7 on this rule set | Every quarter (A13.5) |

1. **Fix what the checks find** (following A5 and A6), then push. List anything that can't be fixed under **Found** or **Blocked on me**.
2. **Scheduled checks (weekly, quarterly):** if the AI tool supports scheduled tasks, schedule them. Otherwise, run them in the first session of the week (or quarter) and note the date in the handoff document.
3. **Skip checks that don't apply** to the project (A3.4) and list which ones were skipped.

## A12. Local disk cleanup (list first, delete only after approval)

Development work leaves behind rebuildable files (build outputs and caches) that can take up a lot of disk space for no benefit.

**Where files belong on the workstation:** valuable outputs go in the central Releases folder, rebuildable files in Cache or Staging, and source code in Source Code. The local build pipeline sets separate output and cache locations for Swift, Cargo and Xcode.

1. **When a cleanup proposal is prepared:**
   - at the end of every work session, before the final handoff update;
   - weekly, alongside the weekly polish check (same scheduling approach as A11.2);
   - whenever free disk space on the machine drops below 20%.
2. **List first, delete only after approval.**
   - Prepare the exact list of candidates from C9's safe list, showing for each one its location, its size and why it can be rebuilt.
   - Put the proposal under **Blocked on me**. Other queued work carries on while it waits.
   - Delete only the items the user approves, then report what was removed and how much space was freed.
3. **Never propose** anything on C9's "never delete" list. That includes model weights, release files, anything in the central Releases folder, and `build/release/`. If something large looks rebuildable but isn't on the safe list, mention it under **Found** instead.
4. **Leave anything in use alone.** Skip any project that is currently building, testing or running. Never move a build or cache that is in use, and never break an existing link.
5. **Permissions:** if the AI tool needs the user to grant permission to delete files on this machine, request it.

The full procedure is task C9.

## A13. Keeping these rules up to date

1. **Version numbers** follow the same scheme as releases (B12): **major** when a rule is removed or its meaning changes, **minor** when a rule is added, and **patch** for wording-only changes. Every change updates the version at the top of this file and adds an entry to the changelog in `README.md`.
2. **Only the user changes the rules.** AI tools change this rule set only when the user asks, or approves a recommendation from C7. Never change it on your own initiative.
3. **One master copy.** `README.md` names the master copy. All other copies (device-level, in each repo, and in `dev-team-plugins` once the rules are built into it) must match it.
   - At the start of each session (A3.2), compare the project's copy with the master.
   - If the project's copy is **older**, update it from the master, commit it to the WIP branch and note it under **Changed**.
   - If the project's copy is **newer** or has been edited, don't overwrite it. Report it under **Blocked on me**.
   - If the master copy can't be reached (for example in a cloud session), mark the check **NOT RUN**.
4. **Keep copies in the same layout** (the same file names and folders), so references between files keep working everywhere.
5. **Audit regularly.** Run C7 on this rule set every quarter, and whenever a new generation of AI models is adopted.
6. **Adding the rules to a repo that doesn't have them yet.** If, at the start of a session (A3.2), the repo has no `.llm-rules/` copy and isn't excluded (below), add one in that session:
   1. Copy the master folder into the repo as `.llm-rules/`, keeping the same layout.
   2. Add a pointer to the repo's instruction files, creating `CLAUDE.md` and `AGENTS.md` if they don't exist:
      - **`CLAUDE.md`:** `@.llm-rules/00-core-rules.md`
      - **`AGENTS.md`**, and `QWEN.md` or `GEMINI.md` if present: `At the start of every session, read and follow .llm-rules/00-core-rules.md.`
   3. Leave the files' existing content as it is. If any of it conflicts with these rules, report it under **Blocked on me** (see "Scope").
   4. Once the branch checks are done (A3.6), commit it to the WIP branch as `chore(rules): add LLM Standing Rules vX.Y.Z`, and note it under **Changed**.
   - **Excluded:** forks of other people's projects, and the repositories listed in the owner's master copy, unless the user asks.
   - If the master copy can't be reached (for example in a cloud session), mark this **NOT RUN**.

## A14. Protecting local work

1. **Preserve** uncommitted and untracked work, local-only commits, git's own data, and active worktrees.
2. **Prefer an isolated git worktree** for new work.
3. **Never reset, stash, clean, prune worktrees, expire snapshots, remove models or delete caches** without an exact, reviewed list and the user's explicit approval (A2.6).
4. **A missing worktree folder is not proof** that it's safe to prune.
5. **Never move a build or cache that is in use,** and never break an existing link.
6. **If a rebase or merge hits conflicts,** stop and ask rather than choosing one side.

## A15. Workstation build runtime

**Applies to:** projects under the owner's source-code folder, and the isolated workstation pilot.

1. **Use the installed workstation runtime** (its location is in the owner's master copy) for local builds and tests of trusted projects.
2. **Its entry points:**
   - `workstation.py list`: lists the projects;
   - `workstation.py plan PROJECT`: shows what would happen, without building;
   - `workstation.py run PROJECT`: actually runs the build and tests (an explicit action).
3. **Review the project's source and the phase first,** before using `run`.
4. **Know its limits.** It copies the sources and keeps outputs and settings separate, using central staging, but it is not an operating-system sandbox. Trusted project scripts still run with the user's own permissions.
5. **Project rules and acceptance tests still apply.**

---

## Standards index (Part B)

Read the full file for every standard that applies before writing, changing or reviewing work it covers.

| ID | Standard | Applies to | In short | File |
|---|---|---|---|---|
| **B1** | Code comments | All code | Header with copyright line, block and line comments, links to official docs. Comments are stripped from browser files in production but kept in the repo. | `standards/B01-comments.md` |
| **B2** | Testing | All code | Tests for every new or changed behaviour, at least 80% of changed code covered, bug fixes start with a test that fails, and all tests pass before every push | `standards/B02-testing.md` |
| **B3** | Web standards | Web-based apps | Valid HTML and CSS, modern JavaScript, widely supported web features, "good" Core Web Vitals scores | `standards/B03-web.md` |
| **B4** | Security | All apps | OWASP ASVS 5.0 Level 2 (Level 3 for sign-in, payments or sensitive data), none of the OWASP Top 10:2025 risks, security headers graded A+, no secrets exposed anywhere | `standards/B04-security.md` |
| **B5** | Privacy & data protection | Anything handling personal data | UK and EU GDPR plus the laws of each region served; privacy by design, consent, minimum data, user rights, breach plan | `standards/B05-privacy.md` |
| **B6** | Accessibility | All apps | WCAG 2.2 AA minimum, AAA wherever achievable; keyboard and screen-reader tested | `standards/B06-accessibility.md` |
| **B7** | PHP | PHP code | Target PHP 8.5 and 8.6, compatible with 8.4; full-form style with no shorthand; built-in constants | `standards/B07-php.md` |
| **B8** | Databases | Database code | MySQL/MariaDB through MySQLi prepared statements; SQLite or SQL Server only on request | `standards/B08-databases.md` |
| **B9** | Swift & Apple platforms | Swift / Apple apps | Current and previous major OS versions by default (projects may support older ones); Swift 6 mode; linted; privacy manifest | `standards/B09-swift-apple.md` |
| **B10** | Rust | Rust code | Latest stable Rust, 2024 edition; `rustfmt`; `clippy` with no warnings; no undocumented `unsafe` | `standards/B10-rust.md` |
| **B11** | Automated checks (CI) | Every repo | GitHub Actions run all checks on every push and PR, and failures block merging | `standards/B11-automated-checks.md` |
| **B12** | Releases, versions & commits | Every repo | Semantic version numbers with branch tags (e.g. `1.4.0-beta.1`), Conventional Commits, Keep a Changelog, promotion path | `standards/B12-releases.md` |
| **B13** | Live data & deploy safety | Anything live | Live changes only with approval; live deploys only from `main` via Actions; numbered database migrations, verified backups, rollback plan | `standards/B13-live-safety.md` |
| **B14** | Third-party code & licences | Dependencies and copied code or assets | Approved licences only (ask about others); credit sources; third-party notices file | `standards/B14-licences.md` |

---

## Tasks index (Part C)

Every task follows all of Part A and every standard that applies (Part B). Read the task's file before starting it.

**Sources every task uses.** Use all of these together, and treat the code itself as the final word. Make no assumptions or inferences.

- the full current codebase;
- GitHub issues and plans (open and closed);
- the project documents: handoff, goals, requirements and prerequisites, and plans (A9);
- the project brief and project notes, wherever the project keeps them;
- the memory & context folders.

| ID | Task | When | File |
|---|---|---|---|
| **C1** | Re-align the local repo with GitHub | Start of every session in automatic mode (A3.5), or by hand when asked | `tasks/C01-realign-repo.md` |
| **C2** | GitHub issues and project state sweep | When asked | `tasks/C02-issues-sweep.md` |
| **C3** | Suggest new work | When asked | `tasks/C03-suggest-work.md` |
| **C4** | Thorough documentation update | When asked | `tasks/C04-documentation.md` |
| **C5** | Branch consolidation | When several WIP branches exist and the user agrees (A7.3) | `tasks/C05-branch-consolidation.md` |
| **C6** | Polish check ("doesn't look AI-generated") | On the A11 schedule, or when asked | `tasks/C06-polish-check.md` |
| **C7** | Instruction-files audit | Quarterly on this rule set (A13.5), or when asked | `tasks/C07-instruction-audit.md` |
| **C8** | Full standards audit (existing code) | When asked | `tasks/C08-standards-audit.md` |
| **C9** | Local disk cleanup | On the A12 schedule (as a proposal), or when asked | `tasks/C09-disk-cleanup.md` |
| **C10** | Promote a release | When the user asks to move work up a branch or release | `tasks/C10-promote-release.md` |
