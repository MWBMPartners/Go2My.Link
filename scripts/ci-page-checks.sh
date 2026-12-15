#!/bin/sh
# =============================================================================
# scripts/ci-page-checks.sh
# =============================================================================
# Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
# All rights reserved.
#
# This source code is proprietary and confidential.
# Unauthorised copying, modification, or distribution is strictly prohibited.
#
# The checks on the pages scripts/ci-rendered-pages.php has built and is still
# serving (#341): HTML validity, an accessibility scan, and a speed check. All
# three run even when one fails.
#
# NEEDS: G2ML_PAGES_DIR (set by ci-rendered-pages.php) and G2ML_TOOLS_DIR, a
# folder with vnu-jar, pa11y-ci and @lhci/cli installed by npm. The
# browser is the one CHROME_PATH names.
#
# LIMITS: the W3C Nu checker needs Java, which the runner has. The
# scan uses axe's WCAG A and AA rules and cannot judge everything. The speed
# figures come from a build machine and the test web server, so they only show
# large changes; nothing is uploaded anywhere.
#
# The speed check only warns (decision D-117): it prints a GitHub warning and
# never changes the exit status.
#
# Exit status: 0 when HTML validity and accessibility pass, 1 otherwise.
# =============================================================================

set -u

failed=""
tools="${G2ML_TOOLS_DIR:?G2ML_TOOLS_DIR is not set}/node_modules/.bin"
pages="${G2ML_PAGES_DIR:?G2ML_PAGES_DIR is not set}"

echo "== HTML validity (W3C Nu checker) =="
# vnu.jar sits in the vnu-jar package, two folders above the .bin folder.
vnu="${tools}/../vnu-jar/build/dist/vnu.jar"
java -jar "${vnu}" --errors-only --filterfile .github/lint/vnu-filter.txt "${pages}"/html/*.html || failed="${failed} html"

echo "== Accessibility (pa11y-ci with axe) =="
"${tools}/pa11y-ci" --config "${pages}/pa11y-ci.json" || failed="${failed} accessibility"

echo "== Speed (Lighthouse CI), public pages =="
set --
# The home, sign-in and pricing pages only: each takes a while.
while IFS= read -r url
do
    case "${url}" in
        */|*route=login|*route=pricing)
            set -- "$@" "--url=${url}"
            ;;
    esac
done < "${pages}/public-urls.txt"

speed=""
if [ "$#" -eq 0 ]
then
    speed="no public page was built, so speed was not measured"
else
    "${tools}/lhci" collect --config=.github/lint/lighthouserc.json "$@" || speed="the pages could not be measured"
    "${tools}/lhci" assert --config=.github/lint/lighthouserc.json || speed="a target was missed or could not be checked"
fi

if [ -n "${speed}" ]
then
    # https://docs.github.com/en/actions/reference/workflow-commands-for-github-actions
    echo "::warning::Speed check (warning only): ${speed}."
fi

if [ -n "${failed}" ]
then
    echo "Checks that did not pass:${failed}"
    exit 1
fi

echo "HTML validity and accessibility passed."
