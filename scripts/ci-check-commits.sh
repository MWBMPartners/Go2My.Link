#!/bin/sh
# =============================================================================
# scripts/ci-check-commits.sh
# =============================================================================
# Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
# All rights reserved.
#
# This source code is proprietary and confidential.
# Unauthorised copying, modification, or distribution is strictly prohibited.
#
# WHAT THIS DOES
#
# Checks the first line of each commit message against the Conventional Commits
# form the project uses (.llm-rules/standards/B12-releases.md, #341):
#
#   type: summary          type(area): summary          type(area)!: summary
#
# The types are feat, fix, docs, style, refactor, perf, test, build, ci, chore
# and revert. Merge commits are not checked. Only the first line is checked, not
# the wording of the summary or the rest of the message.
#
# USAGE
#
#   sh scripts/ci-check-commits.sh <base commit> <head commit> [branch name] [author]
#
# Checks the commits that <head> has and <base> does not. A branch whose name
# starts "backport/", on a pull request opened by github-actions[bot], is let
# through: its commit repeats the message GitHub gave a merge, which does not
# follow the form. The branch name alone is not enough, since anyone can choose
# it.
#
# Exit status: 0 passed, 1 failed, 2 used wrongly or git could not list them.
# =============================================================================

set -eu

if [ "$#" -lt 2 ]
then
    echo "Usage: sh scripts/ci-check-commits.sh <base> <head> [branch name]" >&2
    exit 2
fi

BRANCH_NAME="${3-}"
AUTHOR="${4-}"

case "${AUTHOR}:${BRANCH_NAME}" in
    "github-actions[bot]:backport/"*)
        echo "Commit message check skipped: '${BRANCH_NAME}' is an automatic branch."
        exit 0
        ;;
esac

if ! COMMITS=$(git log --no-merges --format='%H %s' "$1..$2")
then
    echo "Commit message check: git could not list the commits from $1 to $2." >&2
    exit 2
fi

# A few commits already on the shared working branch have first lines in the wrong
# form and cannot be reworded without rewriting history, which is not allowed.
# Their full hashes are listed, each with a reason, in .github/lint/commit-message-exceptions.txt (one
# per line, "#" starts a comment). They are skipped; nothing else is.
EXCEPTIONS_FILE=".github/lint/commit-message-exceptions.txt"
if [ -f "${EXCEPTIONS_FILE}" ]
then
    # Keep the exact full hashes only (comments and blank lines are dropped).
    HASHES=$(grep -E '^[0-9a-f]{40}([[:space:]]|$)' "${EXCEPTIONS_FILE}" | cut -c1-40 || true)
    for HASH in ${HASHES}
    do
        COMMITS=$(printf '%s\n' "${COMMITS}" | grep -v "^${HASH} " || true)
    done
fi

if [ -z "${COMMITS}" ]
then
    echo "Commit message check passed: there are no commits to check."
    exit 0
fi

PATTERN='^[0-9a-f]+ (feat|fix|docs|style|refactor|perf|test|build|ci|chore|revert)(\([^()]+\))?!?: [^ ]'

# grep exits 1 when every line matches the pattern, which is the good case.
BAD=$(printf '%s\n' "${COMMITS}" | grep -Ev "${PATTERN}" || true)

if [ -n "${BAD}" ]
then
    echo "Commit message check failed. These first lines are not in the form \"type(area): summary\":"
    printf '%s\n' "${BAD}" | sed 's/^/    /'
    exit 1
fi

echo "Commit message check passed."
exit 0
