#!/usr/bin/env bash
#
# Copyright (c) 2026 MWBM Partners Ltd (MWservices).
# All rights reserved.
#
# This source code is proprietary and confidential.
# Unauthorised copying, modification, or distribution is strictly prohibited.
#
# =============================================================================
# Go2My.Link — build a release from one commit (#384, piece U3)
# =============================================================================
#
# Usage: sh scripts/build-release.sh --out=FOLDER --key-id=ID --min-from=VERSION
# The other options are listed at the top of scripts/release-build.php, which
# does the work. It needs git and PHP with zip. Never run it on the hosting.
#
# @package    Go2My.Link
# @subpackage Scripts
# =============================================================================

set -eu

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"    # Where this script is.

# TZ=UTC: a zip stores clock time, so every machine must use the same clock.
TZ=UTC exec php "${SCRIPT_DIR}/release-build.php" "$@"
