#!/bin/sh
#
# Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
# All rights reserved.
#
# This source code is proprietary and confidential.
# Unauthorised copying, modification, or distribution is strictly prohibited.
#
# =============================================================================
# Go2My.Link — the hidden pass for a test copy's static files (#357, D-087)
# =============================================================================
#
# Run by scripts/sftp-deploy.sh on a COPY of web/ that is about to be uploaded
# to alpha, beta or release-candidate. It:
#
#   1. makes a new long random code (64 hexadecimal characters) for this upload;
#   2. replaces the marker line "# G2ML-TEST-PASS-RULE" in each web root's
#      .htaccess with a rule that refuses any file the web server would serve
#      without PHP (pictures, styles, scripts), unless the browser sends the
#      cookie G2ML_TEST_PASS_<COPY> holding that code. .well-known/ (the
#      security contact and certificate renewal) stays open. PHP files are left
#      to PHP, which applies the full check (web/_functions/test_gate.php);
#   3. writes the code to the file named as the third argument, which the
#      upload puts at the top of the copy as .g2ml-static-pass, where PHP reads
#      it to give the cookie to people it lets in.
#
# For the live copy it does NOTHING and says so: the live copy is never gated.
# Every check fails loudly (exit 1), so a failure stops the upload instead of
# leaving a test copy open.
#
# Usage: sh scripts/test-copy-pass.sh CHANNEL WEB_FOLDER PASS_FILE
#   CHANNEL     live, alpha, beta or rc
#   WEB_FOLDER  the copy of web/ to change (never the checkout itself)
#   PASS_FILE   where to write the code
#
# @package    Go2My.Link
# @subpackage Scripts
# =============================================================================

set -eu

# The web roots whose .htaccess must carry the rule.
ROOTS="Go2My.Link/public_html Go2My.Link/_admin/public_html G2My.Link/public_html Lnks.page/public_html"

# The marker line each of them holds.
MARKER="# G2ML-TEST-PASS-RULE"

# Stop with a message.
fail()
{
    echo "::error::$1" >&2
    exit 1
}

if [ "$#" -ne 3 ]
then
    fail "test-copy-pass.sh needs three arguments: CHANNEL WEB_FOLDER PASS_FILE."
fi

CHANNEL="$1"
WEB="$2"
PASS_FILE="$3"

case "${CHANNEL}" in
    live)
        # The live copy is never gated: change nothing, write nothing.
        echo "The live copy gets no hidden-pass rule."
        exit 0
        ;;
    alpha)
        COOKIE="G2ML_TEST_PASS_ALPHA"
        ;;
    beta)
        COOKIE="G2ML_TEST_PASS_BETA"
        ;;
    rc)
        COOKIE="G2ML_TEST_PASS_RC"
        ;;
    *)
        fail "Unknown copy '${CHANNEL}'. Only live, alpha, beta and rc are known."
        ;;
esac

if [ ! -d "${WEB}" ]
then
    fail "The folder ${WEB} is not there."
fi

# 32 random bytes, written as 64 lower-case hexadecimal characters.
CODE="$(od -An -tx1 -N32 /dev/urandom | tr -d ' \n')"

case "${CODE}" in
    *[!0-9a-f]*)
        fail "The random code has unexpected characters."
        ;;
esac

if [ "${#CODE}" -ne 64 ]
then
    fail "The random code is not 64 characters long."
fi

for ROOT in ${ROOTS}
do
    FILE="${WEB}/${ROOT}/.htaccess"

    if [ ! -f "${FILE}" ]
    then
        fail "${ROOT}/.htaccess is missing, so this test copy cannot be protected."
    fi

    COUNT="$(grep -c -x "${MARKER}" "${FILE}" || true)"

    if [ "${COUNT}" != "1" ]
    then
        fail "${ROOT}/.htaccess must hold the line '${MARKER}' exactly once (found ${COUNT})."
    fi

    # The rule, one line at a time. The cookie must be the whole value: the
    # code is followed by ";" or the end of the header.
    awk -v marker="${MARKER}" -v cookie="${COOKIE}" -v code="${CODE}" '
        $0 == marker {
            print "# G2ML-TEST-PASS-RULE written for this test copy by scripts/test-copy-pass.sh (#357)"
            print "RewriteCond %{REQUEST_URI} !^/\\.well-known/"
            print "RewriteCond %{REQUEST_FILENAME} -f"
            print "RewriteCond %{REQUEST_FILENAME} !\\.php$"
            print "RewriteCond %{HTTP_COOKIE} !(^|;\\s*)" cookie "=" code "(;|$)"
            print "RewriteRule ^ - [F]"
            next
        }
        { print }
    ' "${FILE}" > "${FILE}.g2ml-new"

    mv "${FILE}.g2ml-new" "${FILE}"
    chmod 644 "${FILE}"

    # Prove the rule is there before anything is uploaded: the whole line,
    # compared as plain text.
    EXPECTED='RewriteCond %{HTTP_COOKIE} !(^|;\s*)'"${COOKIE}=${CODE}"'(;|$)'

    if ! grep -q -x -F "${EXPECTED}" "${FILE}"
    then
        fail "The hidden-pass rule was not written to ${ROOT}/.htaccess."
    fi

    if grep -q -x "${MARKER}" "${FILE}"
    then
        fail "The marker line is still in ${ROOT}/.htaccess."
    fi
done

printf '%s\n' "${CODE}" > "${PASS_FILE}"
chmod 644 "${PASS_FILE}"

if [ "$(cat "${PASS_FILE}")" != "${CODE}" ]
then
    fail "The hidden-pass code could not be written to ${PASS_FILE}."
fi

echo "The hidden-pass rule was written for the ${CHANNEL} copy."
