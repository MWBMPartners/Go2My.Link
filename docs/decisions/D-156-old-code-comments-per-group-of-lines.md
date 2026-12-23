# D-156 — Old code gets a comment on every group of lines, not every line

- **Date:** 2026-12-15
- **Issue:** #336
- **Question:** D-053 says all existing code must follow the stricter writing rules before launch, including "a comment on every line that does something". A count found about 26,600 such lines in 206 of 241 files with no comment of their own, and even code written after D-053 does not meet it. How should that one part apply to old code?
- **Answer:** All new and changed lines get a comment of their own, including every line the conversion touches. Old code that is not otherwise changed gets one real comment on each group of lines (the lines between blank lines), and an automatic check counts groups with no comment until the count reaches zero. Everything else in D-053 stands: no `??`, `??=`, `match`, ternary or alternative syntax anywhere, a copyright header on every file and a comment above every function.
- **Rules out:** Writing about 25,000 line-by-line comments into old code before launch. Leaving old code below the rule (a comment per group is still required).
- **Where it is implemented:** the conversion pieces and the house-style check (issue #336).
- **Supersedes:** [D-053](D-053-convert-all-code-before-launch.md) in part: only "a comment on every line that does something" for old code that is not otherwise changed; the rest of D-053 still holds.
