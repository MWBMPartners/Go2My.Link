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
#
# Automatic pull requests are let through, because nobody writes a changelog
# entry on them. Both the branch name and the pull request's author must match,
# since anyone can choose a branch name:
#
#   "dependabot/..." opened by dependabot[bot]
#   "backport/..."   opened by github-actions[bot]
#
# Exit status: 0 passed, 1 failed, 2 used wrongly or git could not compare.
# =============================================================================

set -eu

if [ "$#" -lt 2 ]
then
    echo "Usage: sh scripts/ci-check-changelog.sh <base> <head> [branch name]" >&2
    exit 2
fi

BRANCH_NAME="${3-}"
AUTHOR="${4-}"

case "${AUTHOR}:${BRANCH_NAME}" in
    "dependabot[bot]:dependabot/"*|"github-actions[bot]:backport/"*)
        echo "Changelog check skipped: '${BRANCH_NAME}' is an automatic branch."
        exit 0
        ;;
esac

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
