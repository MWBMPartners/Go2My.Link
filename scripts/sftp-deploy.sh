#!/usr/bin/env bash
#
# Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
# All rights reserved.
#
# This source code is proprietary and confidential.
# Unauthorised copying, modification, or distribution is strictly prohibited.
#
# =============================================================================
# Go2My.Link — upload web/ to one channel's own folder on the server (#158)
# =============================================================================
#
# Run by .github/workflows/sftp-deploy.yml. Owner set-up steps are in
# docs/DEPLOYMENT.md.
#
# THE LAYOUT ON THE SERVER
#
#   SFTP_BASE_PATH is a folder used only by this service
#   (docs/decisions/D-007-deploy-separate-folder.md). Inside it, every channel
#   has its own complete copy of web/ (D-019-test-sites-own-copy.md):
#
#       branch main              ->  SFTP_BASE_PATH/live/
#       branch alpha             ->  SFTP_BASE_PATH/alpha/
#       branch beta              ->  SFTP_BASE_PATH/beta/
#       branch release-candidate ->  SFTP_BASE_PATH/rc/     (manual run only)
#
#   The release-candidate copy is a test site with its own address
#   (docs/decisions/D-032-release-candidate-own-copy.md).
#
#   Every other ref is refused. Nothing falls back to "live". The code finds
#   its shared folders by climbing up from the file that is running, so each
#   copy only ever reads its own shared code, credentials, uploads and
#   installer lock.
#
# TEST COPIES ARE PRIVATE (#357, D-087)
#
#   For alpha, beta and release-candidate only, the upload is made from a
#   private copy of web/ in which scripts/test-copy-pass.sh has written the
#   "hidden pass" rule into each web root's .htaccess, with a new random code
#   for every upload. The same code goes to the server as .g2ml-static-pass,
#   before any program file. If either step fails, nothing is uploaded. The
#   live copy is uploaded straight from web/ and never gets the rule.
#
# WHAT IT WILL NOT DO
#
#   * It will not connect to a server whose identity is not listed in
#     SFTP_KNOWN_HOSTS.
#   * It will not upload into a folder that lacks the marker file
#     .g2ml-service-folder (so a wrong SFTP_BASE_PATH stops the run).
#   * It deletes server files only inside the folders in OWNED_FOLDERS below.
#
# INPUTS (environment variables)
#   DEPLOY_REF        full git ref, for example refs/heads/main
#   DEPLOY_EVENT      "push" or "workflow_dispatch"
#   DEPLOY_DRY_INPUT  the manual run's dry_run box; only the exact text
#                     "false" turns a manual run into a real upload
#   SFTP_HOST, SFTP_USER, SFTP_BASE_PATH, SFTP_KNOWN_HOSTS   required
#   SFTP_PORT                                                optional (22)
#   SFTP_KEY or SFTP_PASSWORD                                one is required
#
# @package    Go2My.Link
# @subpackage Scripts
# =============================================================================

set -euo pipefail

# Files holding secrets (key, password, command files) are made private. The
# setting is changed back to 022 before the upload, because lftp applies it to
# the permissions of what it puts on the server.
umask 077

MARKER_NAME=".g2ml-service-folder"
MARKER_TEXT="go2mylink-service-folder"

# Folders (relative to web/) that only this upload writes to. Server files that
# are not in the repository ARE REMOVED from these, apart from the names in
# EXCLUDES. Do not add a folder that holds nothing but .gitkeep: it looks empty
# to the upload, which would then remove the server's copy.
OWNED_FOLDERS=(
    "_functions"
    "_includes"
    "_libraries"
    "_schemas"
    "_sql"
    "Go2My.Link/_functions"
    "Go2My.Link/_admin/public_html"
    "Go2My.Link/public_html"
    "G2My.Link/_functions"
    "G2My.Link/public_html"
    "Lnks.page/_functions"
    "Lnks.page/public_html"
)

# The lists of paths never uploaded and never removed (EXCLUDES, except as
# INCLUDES says) are in ONE file shared with the release build and the site's
# own checks: web/_functions/protected_paths.txt (#384, U3). They are loaded
# below, once fail() exists.

fail()
{
    echo "::error::$1"
    exit 1
}

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "${SCRIPT_DIR}/.."

# Load EXCLUDES and INCLUDES from the shared list. Without it nothing may be
# uploaded, because the server's own files would not be protected.
# shellcheck source=scripts/protected-paths.sh
. "${SCRIPT_DIR}/protected-paths.sh"

if ! g2ml_load_protected_paths "web/_functions/protected_paths.txt"
then
    fail "The shared list web/_functions/protected_paths.txt is missing or broken. Nothing was uploaded or removed."
fi

# -----------------------------------------------------------------------------
# Which copy, and is this a rehearsal?
# -----------------------------------------------------------------------------
case "${DEPLOY_REF:-}" in
    refs/heads/main)  CHANNEL="live" ;;
    refs/heads/alpha) CHANNEL="alpha" ;;
    refs/heads/beta)  CHANNEL="beta" ;;
    refs/heads/release-candidate) CHANNEL="rc" ;;
    *) fail "No copy on the server belongs to '${DEPLOY_REF:-}'. Only the branches main, alpha, beta and release-candidate are uploaded." ;;
esac

DRY=""
if [[ "${DEPLOY_EVENT:-}" == "workflow_dispatch" ]]
then
    if [[ "${DEPLOY_DRY_INPUT:-}" != "false" ]]
    then
        DRY="--dry-run"
    fi
elif [[ "${DEPLOY_EVENT:-}" != "push" ]]
then
    fail "Unexpected event '${DEPLOY_EVENT:-}'. Only a push or a manual run uploads."
fi

if [[ "${CHANNEL}" == "rc" && "${DEPLOY_EVENT}" != "workflow_dispatch" ]]
then
    fail "The release-candidate copy is uploaded by a manual run only."
fi

# -----------------------------------------------------------------------------
# Settings. Anything missing or odd stops the run before any connection.
# -----------------------------------------------------------------------------
HOST="${SFTP_HOST:-}"
LOGIN="${SFTP_USER:-}"
PORT="$(printf '%s' "${SFTP_PORT:-}" | tr -d '[:space:]')"
BASE="${SFTP_BASE_PATH:-}"
KEY="${SFTP_KEY:-}"
PASSWORD="${SFTP_PASSWORD:-}"
KNOWN_HOSTS="${SFTP_KNOWN_HOSTS:-}"

if [[ ! "${HOST}" =~ ^[A-Za-z0-9][A-Za-z0-9.-]*$ ]]
then
    fail "The secret SFTP_HOST is missing or is not a plain server name."
fi

if [[ ! "${LOGIN}" =~ ^[A-Za-z0-9_][A-Za-z0-9._-]*$ ]]
then
    fail "The secret SFTP_USER is missing or has unexpected characters."
fi

if [[ -z "${PORT}" ]]
then
    PORT="22"
fi

if [[ ! "${PORT}" =~ ^[1-9][0-9]{0,4}$ ]]
then
    fail "The secret SFTP_PORT is not a port number."
fi

if [[ "${PORT}" -gt 65535 ]]
then
    fail "The secret SFTP_PORT is not a port number."
fi

while [[ "${BASE}" == */ ]]
do
    BASE="${BASE%/}"
done

if [[ ! "${BASE}" =~ ^/?[A-Za-z0-9_][A-Za-z0-9._/-]*$ ]]
then
    fail "The secret SFTP_BASE_PATH is missing or is not a plain folder path (letters, numbers, . _ - and /)."
fi

# One leading slash is taken off before wrapping, or a full path such as
# /home/user/folder would look as if it held "//" and be refused.
case "/${BASE#/}/" in
    */../*) fail "The secret SFTP_BASE_PATH must not contain a '..' part." ;;
    */./*)  fail "The secret SFTP_BASE_PATH must not contain a '.' part." ;;
    *//*)   fail "The secret SFTP_BASE_PATH must not contain '//'." ;;
esac

if [[ "${BASE}" =~ ^/home/[^/]+$ ]]
then
    fail "The secret SFTP_BASE_PATH is a whole home folder. Give the folder used only by this service."
fi

if [[ -z "${KNOWN_HOSTS//[[:space:]]/}" ]]
then
    fail "The secret SFTP_KNOWN_HOSTS is missing. It pins the server's identity; see docs/DEPLOYMENT.md."
fi

AUTH="key"
if [[ -z "${KEY//[[:space:]]/}" ]]
then
    AUTH="password"
    if [[ -z "${PASSWORD}" ]]
    then
        fail "Neither SFTP_KEY nor SFTP_PASSWORD is set."
    fi

    case "${PASSWORD}" in
        *'"'* | *\\* | *$'\n'* | *$'\r'*)
            fail "SFTP_PASSWORD contains a double quote, a backslash or a line break, which cannot be passed safely. Use SFTP_KEY, or change the password."
            ;;
    esac
fi

WORK="$(mktemp -d)"
trap 'rm -rf "${WORK}"' EXIT

printf '%s\n' "${KNOWN_HOSTS}" | tr -d '\r' > "${WORK}/known_hosts"

HOST_LOOKUP="${HOST}"
if [[ "${PORT}" != "22" ]]
then
    HOST_LOOKUP="[${HOST}]:${PORT}"
fi

if ! ssh-keygen -F "${HOST_LOOKUP}" -f "${WORK}/known_hosts" > /dev/null 2>&1
then
    fail "SFTP_KNOWN_HOSTS has no entry for the server in SFTP_HOST (and SFTP_PORT). The entry must use exactly the same name; see docs/DEPLOYMENT.md."
fi

# -----------------------------------------------------------------------------
# The SSH command lftp uses. "StrictHostKeyChecking=yes" with our own list, and
# no other list, means an unknown or changed server is refused. -F /dev/null
# ignores any SSH settings file on the machine.
# -----------------------------------------------------------------------------
SSH_COMMAND="ssh -a -x -F /dev/null -o StrictHostKeyChecking=yes"
SSH_COMMAND="${SSH_COMMAND} -o UserKnownHostsFile=${WORK}/known_hosts -o GlobalKnownHostsFile=/dev/null"

if [[ "${AUTH}" == "key" ]]
then
    printf '%s\n' "${KEY}" | tr -d '\r' > "${WORK}/deploy_key"
    SSH_COMMAND="${SSH_COMMAND} -i ${WORK}/deploy_key -o IdentitiesOnly=yes -o BatchMode=yes"
    LOGIN_PASSWORD=""
else
    SSH_COMMAND="${SSH_COMMAND} -o PubkeyAuthentication=no -o NumberOfPasswordPrompts=1"
    LOGIN_PASSWORD="${PASSWORD}"
fi

SSH_COMMAND="${SSH_COMMAND} -p ${PORT}"

# Start an lftp command file: settings, then the connection.
# cmd:fail-exit stops at the first command that fails, so a failed upload fails
# the run instead of passing silently.
write_header()
{
    {
        echo "set cmd:fail-exit yes"
        echo "set net:timeout 20"
        echo "set net:max-retries 3"
        echo "set net:reconnect-interval-base 5"
        echo "set net:reconnect-interval-multiplier 1"
        echo "set sftp:auto-confirm no"
        echo "set sftp:connect-program \"${SSH_COMMAND}\""
        printf 'open -u "%s,%s" sftp://%s:%s\n' "${LOGIN}" "${LOGIN_PASSWORD}" "${HOST}" "${PORT}"
    } > "$1"
}

# -----------------------------------------------------------------------------
# Is this really the service folder? Read the marker file the owner put there.
# -----------------------------------------------------------------------------
write_header "${WORK}/marker.lftp"
{
    echo "get \"${BASE}/${MARKER_NAME}\" -o \"${WORK}/marker\""
    echo "bye"
} >> "${WORK}/marker.lftp"

if ! lftp -f "${WORK}/marker.lftp"
then
    fail "Could not read ${MARKER_NAME} in the folder named by SFTP_BASE_PATH. Either the server's identity or the login was refused, or the marker file or folder is not there. Nothing was uploaded or removed."
fi

if ! grep -qx "${MARKER_TEXT}[[:space:]]*" "${WORK}/marker" 2> /dev/null
then
    fail "${MARKER_NAME} does not contain the line '${MARKER_TEXT}'. Nothing was uploaded or removed."
fi

TARGET="${BASE}/${CHANNEL}"

# -----------------------------------------------------------------------------
# Never overwrite a copy that updates itself (#384, U8, D-124).
#
# A copy that is updated with the dashboard's install button has the file
# _auth_keys/.update-mode on the server, holding "install-button". The upload
# must not touch such a copy, or the two routes would fight over the same
# files. A missing file, or "github-upload", means the normal route. Anything
# else, or a listing that fails for any reason other than "no such folder",
# stops the run: when unsure, change nothing. This only reads; it also runs on
# a rehearsal, so the rehearsal tells the truth.
# -----------------------------------------------------------------------------
write_header "${WORK}/route-list.lftp"
{
    echo "cls -1 \"${TARGET}/_auth_keys/\""
    echo "bye"
} >> "${WORK}/route-list.lftp"

ROUTE_LIST_STATUS=0
lftp -f "${WORK}/route-list.lftp" > "${WORK}/route-list.out" 2> "${WORK}/route-list.err" || ROUTE_LIST_STATUS=$?

ROUTE="github-upload"
if [[ "${ROUTE_LIST_STATUS}" -ne 0 ]]
then
    if ! grep -qiE 'no such file|not found|does not exist' "${WORK}/route-list.err"
    then
        fail "Could not look for the route marker ${TARGET}/_auth_keys/.update-mode (the listing failed for a reason other than a missing folder). Nothing was uploaded or removed."
    fi
elif grep -qE '(^|/)\.update-mode$' "${WORK}/route-list.out"
then
    write_header "${WORK}/route-get.lftp"
    {
        echo "get \"${TARGET}/_auth_keys/.update-mode\" -o \"${WORK}/route\""
        echo "bye"
    } >> "${WORK}/route-get.lftp"

    if ! lftp -f "${WORK}/route-get.lftp" > /dev/null 2>&1
    then
        fail "The route marker ${TARGET}/_auth_keys/.update-mode is there but could not be read. Nothing was uploaded or removed."
    fi

    ROUTE="$(head -c 64 "${WORK}/route" | tr -d '[:space:]')"
fi

case "${ROUTE}" in
    github-upload)
        ;;
    install-button)
        fail "The ${CHANNEL} copy is updated with the dashboard's install button (_auth_keys/.update-mode says install-button), so the upload will not overwrite it. Nothing was uploaded or removed. To go back to the GitHub upload, use 'Go back to the GitHub upload' on the dashboard's Updates screen, or delete that file."
        ;;
    *)
        fail "The route marker ${TARGET}/_auth_keys/.update-mode says something this script does not know. Nothing was uploaded or removed."
        ;;
esac

echo "Copy on the server: ${CHANNEL}"
if [[ -n "${DRY}" ]]
then
    echo "DRY RUN: nothing will be uploaded or removed."
fi

if [[ -n "${GITHUB_OUTPUT:-}" ]]
then
    {
        echo "channel=${CHANNEL}"
        echo "auth=${AUTH}"
        if [[ -n "${DRY}" ]]
        then
            echo "dry=yes"
        else
            echo "dry=no"
        fi
    } >> "${GITHUB_OUTPUT}"
fi

# -----------------------------------------------------------------------------
# Build the upload.
# -----------------------------------------------------------------------------
EXCLUDE_FLAGS=""
for pattern in "${EXCLUDES[@]}"
do
    # Single quotes: lftp reads an unquoted "|" as a pipe (#156).
    EXCLUDE_FLAGS="${EXCLUDE_FLAGS} --exclude '${pattern}'"
done
# The exceptions must come after every exclude, or they have no effect.
for pattern in "${INCLUDES[@]}"
do
    EXCLUDE_FLAGS="${EXCLUDE_FLAGS} --include '${pattern}'"
done

# Check every owned folder before anything is sent: an empty or missing source
# folder must never be mirrored with removal switched on.
for folder in "${OWNED_FOLDERS[@]}"
do
    if [[ ! -d "web/${folder}" ]]
    then
        fail "web/${folder} is not in the checkout. Nothing was uploaded or removed."
    fi

    if [[ -z "$(find "web/${folder}" -type f ! -name .gitkeep -print -quit)" ]]
    then
        fail "web/${folder} holds no files. Nothing was uploaded or removed."
    fi
done

# -----------------------------------------------------------------------------
# A test copy is uploaded from a private copy of web/ carrying the hidden-pass
# rule (#357). The live copy is uploaded straight from web/, untouched.
# -----------------------------------------------------------------------------
SOURCE="web"
PASS_FILE=""

if [[ "${CHANNEL}" != "live" ]]
then
    # -p keeps each file's permissions and times, so unchanged files are not
    # uploaded again and nothing ends up private on the server.
    if ! (umask 022 && cp -Rp web "${WORK}/web")
    then
        fail "Could not make the private copy of web/ for the ${CHANNEL} test copy. Nothing was uploaded or removed."
    fi

    PASS_FILE="${WORK}/static-pass"

    if ! sh scripts/test-copy-pass.sh "${CHANNEL}" "${WORK}/web" "${PASS_FILE}"
    then
        fail "Could not write the hidden-pass rule for the ${CHANNEL} test copy, so it would be left open. Nothing was uploaded or removed."
    fi

    SOURCE="${WORK}/web"
fi

write_header "${WORK}/deploy.lftp"

# The file that tells the application which copy it is. Only a copy marked
# "live" runs timed jobs and clean-ups.
printf '%s\n' "${CHANNEL}" > "${WORK}/channel"
chmod 644 "${WORK}/channel"

# What arrived: the commit, the branch and the time, for the setup wizard to show
# (#383 W9). GitHub Actions sets GITHUB_SHA; elsewhere git is asked.
COMMIT="${GITHUB_SHA:-}"
if [[ -z "${COMMIT}" ]]
then
    if ! COMMIT="$(git rev-parse HEAD 2> /dev/null)"
    then
        COMMIT="unknown"
    fi
fi
{
    printf 'commit=%s\n' "${COMMIT}"
    printf 'branch=%s\n' "${DEPLOY_REF#refs/heads/}"
    printf 'uploaded=%s\n' "$(date -u '+%Y-%m-%dT%H:%M:%SZ')"
} > "${WORK}/build"
chmod 644 "${WORK}/build"

{
    if [[ -z "${DRY}" ]]
    then
        echo "mkdir -p -f \"${TARGET}\""
        # Before any code, so that new code never runs without it.
        echo "put \"${WORK}/channel\" -o \"${TARGET}/.g2ml-channel\""

        # A test copy's hidden pass, also before any code (#357). A failed put
        # stops the run here (cmd:fail-exit), before anything else is sent.
        if [[ -n "${PASS_FILE}" ]]
        then
            echo "put \"${PASS_FILE}\" -o \"${TARGET}/.g2ml-static-pass\""
        fi

        # Removed first and written last, so a partly finished upload never
        # leaves a note naming a commit that did not all arrive.
        echo "rm -f \"${TARGET}/.g2ml-build\""
    fi

    # Step 1: add and update everything under web/. Removes nothing.
    echo "mirror --reverse --verbose ${DRY} --no-empty-dirs ${EXCLUDE_FLAGS} \"${SOURCE}/\" \"${TARGET}\""

    # Step 2: in the owned folders only, remove what the repository no longer has.
    for folder in "${OWNED_FOLDERS[@]}"
    do
        echo "mirror --reverse --delete --verbose ${DRY} --no-empty-dirs ${EXCLUDE_FLAGS} \"${SOURCE}/${folder}/\" \"${TARGET}/${folder}\""
    done

    # The GeoIP database (#43): only when this run fetched one, and never with
    # removal, so a failed download leaves the server's database alone.
    if [[ -s "web/_libraries/maxminddb/GeoLite2-Country.mmdb" ]]
    then
        echo "mirror --reverse --verbose ${DRY} --no-empty-dirs \"web/_libraries/maxminddb/\" \"${TARGET}/_libraries/maxminddb\""
    fi

    # What arrived (#383 W9). Last: cmd:fail-exit means it is only reached
    # when everything before it worked.
    if [[ -z "${DRY}" ]]
    then
        echo "put \"${WORK}/build\" -o \"${TARGET}/.g2ml-build\""
    fi

    echo "bye"
} >> "${WORK}/deploy.lftp"

if [[ -n "${DRY}" ]]
then
    echo "A real run also writes ${CHANNEL}/.g2ml-channel containing '${CHANNEL}'."
    echo "A real run also writes ${CHANNEL}/.g2ml-build (commit, branch and time) after the upload."

    if [[ -n "${PASS_FILE}" ]]
    then
        echo "A real run also writes ${CHANNEL}/.g2ml-static-pass, the hidden pass for static files."
    fi
fi

# From here on, new files on the server must be readable by the web server:
# folders 755, files 644. The command file made above stays private.
umask 022

# The sed removes "user:password@" from any address lftp prints.
if lftp -f "${WORK}/deploy.lftp" 2>&1 \
    | sed -E 's#sftp://[^/ ]*@#sftp://#g' \
    | tee "${WORK}/deploy.log"
then
    STATUS=0
else
    STATUS=$?
fi

echo ""
echo "===== REMOVALS (lines of the log above that remove something) ====="
if ! grep -E '^(rm|rmdir) |^Removing old ' "${WORK}/deploy.log"
then
    echo "(no removal lines found)"
fi
echo "===== END OF REMOVALS ====="

if [[ "${STATUS}" -ne 0 ]]
then
    fail "The upload stopped with an error (lftp exit status ${STATUS}). The copy on the server may be only partly updated."
fi
