#!/usr/bin/env bash
#
# Copyright (c) 2026 MWBM Partners Ltd (MWservices).
# All rights reserved.
#
# This source code is proprietary and confidential.
# Unauthorised copying, modification, or distribution is strictly prohibited.
#
# =============================================================================
# Go2My.Link — read the shared list of protected paths (#384, piece U3)
# =============================================================================
#
# Sourced by scripts/sftp-deploy.sh. The format of the list, and which folder
# its patterns start from, are written at the top of
# web/_functions/protected_paths.txt. Works with the old bash 3.2 too.
#
# @package    Go2My.Link
# @subpackage Scripts
# =============================================================================

# Usage: g2ml_load_protected_paths FILE
# Fills the arrays EXCLUDES and INCLUDES. Returns 1 (and the caller must stop)
# when the file cannot be read, holds something unexpected, or a list is empty.
g2ml_load_protected_paths()
{
    local file="$1"    # The list.
    local line=""      # One line of it.
    local section=""   # The section the line is under.

    EXCLUDES=()        # Never uploaded, never removed.
    INCLUDES=()        # Exceptions to EXCLUDES.

    if [[ ! -r "${file}" ]]
    then
        return 1       # No list.
    fi

    # "|| [[ -n ... ]]" keeps a last line that has no line break.
    while IFS= read -r line || [[ -n "${line}" ]]
    do
        line="${line%$'\r'}"   # Drop a Windows line ending.

        case "${line}" in
            '' | '#'*)         # Empty, or a comment.
                continue
                ;;
            '[exclude]' | '[include]' | '[release-only]')
                section="${line}"   # A new section.
                continue
                ;;
        esac

        # A quote would break out of the quoting in the lftp command file; a
        # space or "~" is not allowed by the PHP reader either.
        case "${line}" in
            *"'"* | *'"'* | *' '* | *'~'* | *$'\t'*)
                return 1
                ;;
        esac

        case "${section}" in
            '[exclude]')
                EXCLUDES+=("${line}")
                ;;
            '[include]')
                INCLUDES+=("${line}")
                ;;
            '[release-only]')
                ;;             # The upload does not use these.
            *)
                return 1       # A pattern before any heading.
                ;;
        esac
    done < "${file}"

    if [[ "${#EXCLUDES[@]}" -eq 0 || "${#INCLUDES[@]}" -eq 0 ]]
    then
        return 1               # An empty list would protect nothing.
    fi

    return 0
}
