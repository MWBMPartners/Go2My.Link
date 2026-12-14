#!/bin/sh
# =============================================================================
# scripts/ci-check-changelog.sh
# =============================================================================
# Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
# All rights reserved.
#
# This source code is proprietary and confidential.
# Unauthorised copying, modification, or distribution is strictly prohibited.
#
# WHAT THIS DOES
#
# Fails when a set of changes does not touch CHANGELOG.md (#341). It compares
# the head commit with the point where it left the base commit, which is what a
# pull request shows.
#
# USAGE
#
#   sh scripts/ci-check-changelog.sh <base commit> <head commit> [branch name] [author]
#       [repository the branch is in] [this repository] [branch being merged into]
#
# Automatic pull requests are let through, because nobody writes a changelog
# entry on them. Both the branch name and the pull request's author must match,
# since anyone can choose a branch name:
#
#   "dependabot/..." opened by dependabot[bot]
#   "backport/..."   opened by github-actions[bot]
#
# A backport pull request opened with the BACKPORT_TOKEN secret is in the name
# of the token's owner, a person. It is let through only when ALL of these are
# true:
#
#   - its branch is in this repository, not a copy (fork) of it;
#   - its branch is named "backport/security/<target>-pr-<number>", as
#     backport-dependencies.yml names it, and it is merging into that <target>;
#   - every commit in it was committed by github-actions[bot];
#   - it only edits existing workflow files, and in them only "uses:" lines
#     pinned to a full commit fingerprint, for the same actions as before.
#
# Anything else is checked like any other pull request.
#
# Exit status: 0 passed, 1 failed, 2 used wrongly or git could not compare.
# =============================================================================

set -eu

if [ "$#" -lt 2 ]
then
    echo "Usage: sh scripts/ci-check-changelog.sh <base> <head> [branch] [author] [head repository] [repository] [base branch]" >&2
    exit 2
fi

BRANCH_NAME="${3-}"
AUTHOR="${4-}"
HEAD_REPOSITORY="${5-}"
THIS_REPOSITORY="${6-}"
BASE_BRANCH="${7-}"

# Succeeds only when the changes from $1 to $2 do nothing but move action pins
# in existing workflow files.
only_action_pins_changed()
{
    # One line per changed file: old and new file type, fingerprints, what happened, name.
    if ! files=$(git diff --raw --no-renames "$1...$2")
    then
        return 1
    fi

    # Nothing changed is not a backport.
    if [ -z "${files}" ]
    then
        return 1
    fi

    # Every file must be an ordinary workflow file that was edited (not added,
    # removed or given a different file type).
    tab=$(printf '\t')
    file_pattern="^:100644 100644 [0-9a-f.]+ [0-9a-f.]+ M${tab}\.github/workflows/[A-Za-z0-9._-]+\.ya?ml\$"
    if printf '%s\n' "${files}" | grep -Ev "${file_pattern}" >/dev/null
    then
        return 1
    fi

    # The changed lines, each written as: sign, file name, line.
    if ! patch=$(git diff --no-renames --no-ext-diff --no-textconv --no-color --unified=0 "$1...$2")
    then
        return 1
    fi

    lines=$(printf '%s\n' "${patch}" | awk '
        /^diff --git / { in_change = 0; file = $3; next }
        /^@@/          { in_change = 1; next }
        in_change == 1 && /^[-+]/ { print substr($0, 1, 1) " " file " " substr($0, 2) }
    ')

    if [ -z "${lines}" ]
    then
        return 1
    fi

    # Every changed line must be "uses: owner/action@<40 characters>  # version".
    line_pattern='^[-+] [^ ]+ [[:space:]]*(-[[:space:]]+)?uses:[[:space:]]*[A-Za-z0-9._/-]+@[0-9a-f]{40}([[:space:]]+#.*)?[[:space:]]*$'
    if printf '%s\n' "${lines}" | grep -Ev "${line_pattern}" >/dev/null
    then
        return 1
    fi

    # The actions named on the removed lines must be the ones on the added
    # lines, file by file, so no action can be added, dropped or swapped.
    name_pattern='s/^[-+] ([^ ]+) [[:space:]]*(-[[:space:]]+)?uses:[[:space:]]*([^@]+)@.*$/\1 \3/'
    removed=$(printf '%s\n' "${lines}" | sed -n '/^-/p' | sed -E "${name_pattern}" | sort)
    added=$(printf '%s\n' "${lines}" | sed -n '/^+/p' | sed -E "${name_pattern}" | sort)

    if [ "${removed}" != "${added}" ]
    then
        return 1
    fi

    return 0
}

# Succeeds only for a pull request that backport-dependencies.yml made.
is_token_backport()
{
    # The branch must be in this repository. An empty name never matches.
    if [ -z "${THIS_REPOSITORY}" ]
    then
        return 1
    fi

    if [ "${HEAD_REPOSITORY}" != "${THIS_REPOSITORY}" ]
    then
        return 1
    fi

    # The branch name must be the workflow's, for the branch being merged into.
    case "${BASE_BRANCH}" in
        alpha|beta|release-candidate)
            ;;
        *)
            return 1
            ;;
    esac

    if ! printf '%s\n' "${BRANCH_NAME}" | grep -Ex "backport/security/${BASE_BRANCH}-pr-[0-9]+" >/dev/null
    then
        return 1
    fi

    # The workflow commits as github-actions[bot]. A commit added by a person
    # carries their own address, and then the changelog is asked for.
    if ! committers=$(git log --no-merges --format='%ce' "$1..$2")
    then
        return 1
    fi

    if printf '%s\n' "${committers}" | grep -Fvx '41898282+github-actions[bot]@users.noreply.github.com' >/dev/null
    then
        return 1
    fi

    only_action_pins_changed "$1" "$2"
}

case "${AUTHOR}:${BRANCH_NAME}" in
    "dependabot[bot]:dependabot/"*|"github-actions[bot]:backport/"*)
        echo "Changelog check skipped: '${BRANCH_NAME}' is an automatic branch."
        exit 0
        ;;
esac

if is_token_backport "$1" "$2"
then
    echo "Changelog check skipped: '${BRANCH_NAME}' is a backport that only moves action pins."
    exit 0
fi

if ! CHANGED=$(git diff --name-only "$1...$2")
then
    echo "Changelog check: git could not compare $1 with $2." >&2
    exit 2
fi

if printf '%s\n' "${CHANGED}" | grep -Fx 'CHANGELOG.md' >/dev/null
then
    echo "Changelog check passed: CHANGELOG.md was changed."
    exit 0
fi

echo "Changelog check failed: CHANGELOG.md was not changed."
echo "Add a plain-English line under \"Unreleased\"."
exit 1
