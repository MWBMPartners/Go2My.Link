#!/bin/sh
# Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
# All rights reserved.
#
# This source code is proprietary and confidential.
# Unauthorised copying, modification, or distribution is strictly prohibited.

# Rebuilds the Swagger UI files of /api/docs/swagger/ (D-162). Needs Node.js 20
# or newer and the npm registry. Nothing here is needed on the web server.
# Usage: sh scripts/swagger-ui-build/build.sh
set -eu # Stop at the first failure.

cd "$(dirname "$0")" # Work in this folder, wherever it was called from.
npm ci --ignore-scripts --no-audit --no-fund # Exactly the locked versions; no package may run its own install script.
node build.mjs # Make the files.
