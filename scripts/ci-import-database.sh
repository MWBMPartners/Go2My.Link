#!/bin/sh
# =============================================================================
# scripts/ci-import-database.sh
# =============================================================================
# Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
# All rights reserved.
#
# This source code is proprietary and confidential.
# Unauthorised copying, modification, or distribution is strictly prohibited.
#
# Imports a fresh database into the throwaway MySQL service of a CI job, in the
# order docs/INSTALL.md gives: schema, then procedures, then seeds (#341).
# For CI only. It connects to 127.0.0.1:3306 as root; the password comes from
# the MYSQL_PWD environment variable. Run it from the repository root.
# =============================================================================

set -eu

# Every import reads its file as UTF-8. Without the flag the client picks its own default (latin1 in the MySQL image), which can garble non-ASCII seed text (#395).
for folder in web/_sql/schema web/_sql/procedures web/_sql/seeds
do
    # The shell sorts the names a pattern matches.
    for sqlFile in "${folder}"/*.sql
    do
        echo "Importing ${sqlFile}"
        mysql --host="127.0.0.1" --port="3306" --user="root" --default-character-set=utf8mb4 < "${sqlFile}"
    done
done
