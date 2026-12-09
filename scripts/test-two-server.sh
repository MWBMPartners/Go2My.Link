#!/bin/sh
# scripts/test-two-server.sh — the two-server tests for the installer's live
# import from the old MWlink database (work item L6 of
# docs/plans/2026-12-08-installer-live-import-from-old-database.md, #383).
#
# WHAT IT DOES
#   For each pair of database engines it starts, on one private Docker network:
#     - an OLD server, with a self-signed certificate and its own clock zone
#       (+05:00), standing in for the old MWlink server;
#     - a NEW server (it has the same certificate), standing in for the new
#       site's database server;
#     - a PLAIN server (MariaDB with encryption switched off), standing in for
#       an old server that offers no encryption.
#   Then, for each PHP version, it runs tests/run_two_server.php in a PHP
#   container on the same network. That runner has the tests of
#   tests/two_server/: real TLS, read-only protection, resuming, the whole
#   flow over two servers, "two routes, one result", and the private-address
#   rule. Every database and row in them is invented.
#
# It is a separate script because the normal database suite
# (tests/run_integration.php) runs against ONE server. That runner never looks
# in tests/two_server/, and tests/run_two_server.php skips cleanly (exit 0, and
# says so) when the second server is not there.
#
# SETTINGS (all optional)
#   G2ML_TS_PAIRS         engine pairs as OLD,NEW separated by spaces.
#                         Default: "mysql:8.4,mysql:8.4 mariadb:11.4,mysql:8.4
#                         mysql:8.4,mariadb:11.4 mariadb:11.4,mariadb:11.4"
#                         (the two in the middle are the mixed pairs).
#   G2ML_PHP_VERSIONS     PHP versions to run. Default: "8.4". The images
#                         g2ml-php:<version>-test are built by
#                         .claude/programme/run-tests.sh (or see
#                         tests/README.md); this script builds a missing one
#                         the same way.
#   G2ML_TS_PREFIX        start of every container and network name.
#                         Default: g2ml-ts. Give another one to run two copies
#                         at once.
#   G2ML_DOCKER_EXTRA_ARGS  extra words put on every "docker run" of PHP.
#
# CLEAN-UP
#   Every container (with its storage volume, "docker rm -f -v"), the network
#   and the temporary certificate folder this script makes are removed when it
#   ends, also when it is stopped. It touches nothing it did not name itself.
#
# Usage: sh scripts/test-two-server.sh
# The last line is "=== OVERALL exit=N ===" (0 only if every run passed).
set -u
SCRIPT_DIR=$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd -P)
REPO=$(CDPATH='' cd -- "${SCRIPT_DIR}/.." && pwd -P)
PREFIX="${G2ML_TS_PREFIX:-g2ml-ts}"
PAIRS="${G2ML_TS_PAIRS:-mysql:8.4,mysql:8.4 mariadb:11.4,mysql:8.4 mysql:8.4,mariadb:11.4 mariadb:11.4,mariadb:11.4}"
PHP_VERSIONS="${G2ML_PHP_VERSIONS:-8.4}"
EXTRA_ARGS="${G2ML_DOCKER_EXTRA_ARGS:-}"
NET="${PREFIX}-net"
OLD="${PREFIX}-old"
NEW="${PREFIX}-new"
PLAIN="${PREFIX}-plain"
LOG_PREFIX="/tmp/${PREFIX}"
# The throwaway password of the old server's root account (it is not secret:
# the server lives for a few minutes on a private network and holds invented
# rows).
OLD_ROOT_PASSWORD="Invented-Root-Pass-9"
OVERALL=0
CERTS=""
cd "${REPO}" || exit 2

# Takes away everything this script made. Safe to run twice.
cleanup() {
    docker rm -f -v "${OLD}" "${NEW}" "${PLAIN}" >/dev/null 2>&1
    docker network rm "${NET}" >/dev/null 2>&1
    if [ -n "${CERTS}" ] && [ -d "${CERTS}" ]; then
        rm -rf "${CERTS}"
    fi
}
trap 'cleanup; exit 130' INT TERM HUP

# The command-line client of an engine: "mariadb" or "mysql".
client_for() {
    case "$1" in
        mariadb:*)
            echo "mariadb"
            ;;
        *)
            echo "mysql"
            ;;
    esac
}

# Starts one database server and waits until the FINAL server answers (the
# image first runs a temporary one; see .claude/programme/run-tests.sh).
#   $1 name  $2 image  $3 root password ("" for none)  $4... extra server words
start_server() {
    NAME="$1"
    IMAGE="$2"
    PASSWORD="$3"
    shift 3
    if [ -n "${PASSWORD}" ]; then
        docker run -d --name "${NAME}" --network "${NET}" \
            -e "MYSQL_ROOT_PASSWORD=${PASSWORD}" -e "MARIADB_ROOT_PASSWORD=${PASSWORD}" \
            -v "${CERTS}":/certs:ro \
            "${IMAGE}" --character-set-server=utf8mb4 --collation-server=utf8mb4_unicode_ci "$@" >/dev/null
    else
        docker run -d --name "${NAME}" --network "${NET}" \
            -e MYSQL_ALLOW_EMPTY_PASSWORD=yes -e MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=yes \
            -v "${CERTS}":/certs:ro \
            "${IMAGE}" --character-set-server=utf8mb4 --collation-server=utf8mb4_unicode_ci "$@" >/dev/null
    fi
    TRIES=0
    until docker logs "${NAME}" 2>&1 | grep -q "Version:.*port: 3306"; do
        TRIES=$((TRIES + 1))
        if [ "${TRIES}" -gt 120 ]; then
            echo "${NAME} (${IMAGE}) did not start"
            return 1
        fi
        sleep 2
    done
    CLIENT=$(client_for "${IMAGE}")
    TRIES=0
    # PROBE_FLAGS is empty, or "--skip-ssl" for the server that has no encryption
    # (the MariaDB client otherwise insists on it). It is meant to split into words.
    # shellcheck disable=SC2086
    until docker exec "${NAME}" "${CLIENT}" ${PROBE_FLAGS:-} -uroot "-p${PASSWORD}" -e "SELECT 1" >/dev/null 2>&1; do
        TRIES=$((TRIES + 1))
        if [ "${TRIES}" -gt 120 ]; then
            echo "${NAME} (${IMAGE}) stopped answering after it said it was ready"
            return 1
        fi
        sleep 1
    done
    return 0
}

# Builds the test image for a PHP version if it is not already there.
ensure_image() {
    if docker image inspect "g2ml-php:$1-test" >/dev/null 2>&1; then
        return 0
    fi
    echo "building image g2ml-php:$1-test (first time only)"
    if docker build -q -t "g2ml-php:$1-test" --build-arg "PHP_TAG=$1-cli" - < tests/docker/Dockerfile >/dev/null; then
        return 0
    fi
    echo "IMAGE BUILD FAILED for PHP $1"
    return 1
}

# The self-signed certificate of the old server. It is its own authority
# (CA:TRUE), so the same file is what a person would give as "ca_file". It
# names the old and the new server's containers, which is how the tests reach
# them. Two days is plenty. The files are made readable by everyone because the
# database servers run as another user inside their containers.
make_certificate() {
    CERTS=$(mktemp -d "${TMPDIR:-/tmp}/${PREFIX}-certs.XXXXXX") || return 1
    cat > "${CERTS}/san.cnf" <<EOF
[req]
distinguished_name=dn
x509_extensions=v3
prompt=no
[dn]
CN=${OLD}
[v3]
subjectAltName=DNS:${OLD},DNS:${NEW}
basicConstraints=critical,CA:TRUE
keyUsage=digitalSignature,keyEncipherment,keyCertSign
EOF
    if ! openssl req -x509 -newkey rsa:2048 -nodes -keyout "${CERTS}/server-key.pem" \
        -out "${CERTS}/server-cert.pem" -days 2 -config "${CERTS}/san.cnf" >/dev/null 2>&1; then
        echo "could not make the test certificate (is openssl installed?)"
        return 1
    fi
    chmod 755 "${CERTS}"
    chmod 644 "${CERTS}/server-key.pem" "${CERTS}/server-cert.pem" "${CERTS}/san.cnf"
    return 0
}

READY_VERSIONS=""
for V in ${PHP_VERSIONS}; do
    if ensure_image "${V}"; then
        READY_VERSIONS="${READY_VERSIONS} ${V}"
    else
        OVERALL=1
    fi
done

cleanup
if ! make_certificate; then
    OVERALL=1
    PAIRS=""
fi

for PAIR in ${PAIRS}; do
    OLD_IMAGE=${PAIR%%,*}
    NEW_IMAGE=${PAIR#*,}
    TAG=$(printf '%s_to_%s' "${OLD_IMAGE}" "${NEW_IMAGE}" | tr ':' '-')
    echo "=== two servers: old ${OLD_IMAGE}, new ${NEW_IMAGE} ==="
    cleanup_servers() {
        docker rm -f -v "${OLD}" "${NEW}" "${PLAIN}" >/dev/null 2>&1
    }
    cleanup_servers
    docker network create "${NET}" >/dev/null 2>&1
    STARTED=1
    # The old server: self-signed certificate, and a clock zone that is not UTC.
    if ! start_server "${OLD}" "${OLD_IMAGE}" "${OLD_ROOT_PASSWORD}" \
        --ssl-ca=/certs/server-cert.pem --ssl-cert=/certs/server-cert.pem --ssl-key=/certs/server-key.pem \
        --default-time-zone=+05:00; then
        STARTED=0
    fi
    # The NEW server has the same certificate (it names both servers), so the
    # command-line route's encrypted connection to the new server can be tried.
    if ! start_server "${NEW}" "${NEW_IMAGE}" "" \
        --ssl-ca=/certs/server-cert.pem --ssl-cert=/certs/server-cert.pem --ssl-key=/certs/server-key.pem; then
        STARTED=0
    fi
    # An old server that offers no encryption at all. (MariaDB 11.4 makes a
    # certificate of its own unless told not to, so it is told not to.)
    PROBE_FLAGS="--skip-ssl"
    if ! start_server "${PLAIN}" "mariadb:11.4" "${OLD_ROOT_PASSWORD}" --skip-ssl; then
        STARTED=0
    fi
    PROBE_FLAGS=""
    if [ "${STARTED}" -eq 0 ]; then
        OVERALL=1
        cleanup_servers
        continue
    fi
    for V in ${READY_VERSIONS}; do
        echo "=== two-server tests (PHP ${V}, old ${OLD_IMAGE}, new ${NEW_IMAGE}) ==="
        LOG="${LOG_PREFIX}_${V}_${TAG}.txt"
        # shellcheck disable=SC2086
        docker run --rm ${EXTRA_ARGS} --network "${NET}" -v "${REPO}":/app:ro -v "${CERTS}":/certs:ro -w /app \
            -e G2ML_TS_OLD_HOST="${OLD}" -e G2ML_TS_OLD_PORT=3306 -e G2ML_TS_OLD_ROOT_PASS="${OLD_ROOT_PASSWORD}" \
            -e G2ML_TS_NEW_HOST="${NEW}" -e G2ML_TS_NEW_PORT=3306 \
            -e G2ML_TS_PLAIN_HOST="${PLAIN}" -e G2ML_TS_PLAIN_PORT=3306 -e G2ML_TS_PLAIN_ROOT_PASS="${OLD_ROOT_PASSWORD}" \
            -e G2ML_TS_CA_FILE=/certs/server-cert.pem \
            "g2ml-php:${V}-test" php tests/run_two_server.php > "${LOG}" 2>&1
        RUN_EXIT=$?
        # The tests wipe a wrong key on purpose, so the log holds one expected
        # line "openssl_decrypt failed (wrong key or tampered data)"; it is not
        # a problem and is left out of this list.
        grep -E "^(FAIL|ERROR|DEPRECATED|(PHP )?(Warning|Notice|Fatal error|Deprecated):)|SKIPPED" "${LOG}" | grep -v "openssl_decrypt failed" | head -40
        if ! grep -q "^Old server: " "${LOG}"; then
            echo "the two-server tests did not run (no 'Old server:' line)"
            RUN_EXIT=1
        fi
        grep -E "^(Old|New|Plain) server: " "${LOG}"
        tail -1 "${LOG}"
        echo "two-server exit=${RUN_EXIT} (PHP ${V}, old ${OLD_IMAGE}, new ${NEW_IMAGE}); log ${LOG}"
        if [ "${RUN_EXIT}" -ne 0 ]; then
            OVERALL=1
        fi
    done
    cleanup_servers
done

cleanup
trap - INT TERM HUP
echo "=== OVERALL exit=${OVERALL} ==="
exit "${OVERALL}"
