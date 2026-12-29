#!/usr/bin/env bash
# Run from a checkout with PHP 8.4, mysqli, pdo_pgsql, mongodb and Beacon hooks.
set -euo pipefail
tmp=$(mktemp -d)
id=
cleanup() {
    if [[ -n "$id" ]]; then docker rm -fv "$id" >/dev/null; fi
    rm -rf "$tmp"
}
trap cleanup EXIT
# Resolve optional client packages outside the tracked Composer manifests.
cp composer.json composer.lock "$tmp/"
ln -s "$PWD/src" "$tmp/src"
composer require --working-dir="$tmp" --no-interaction --no-progress --no-audit \
    open-telemetry/opentelemetry-auto-pdo:0.6.0 \
    open-telemetry/opentelemetry-auto-mysqli:0.5.0 \
    open-telemetry/opentelemetry-auto-mongodb:0.5.0
autoload="$tmp/vendor/autoload.php"
unset BEACON_SERVICE_MAPPING BEACON_DBM_PROPAGATION_MODE
export OTEL_PHP_AUTOLOAD_ENABLED=false BEACON_SECURITY_ENABLED=false

check_client() {
    local component=$1 port=$2 ready=$3 hit miss
    shift 3
    id=$(docker run -d -p "127.0.0.1::$port" -p "127.0.0.2::$port" "$@")
    hit=$(docker port "$id" "$port/tcp" | awk -F: '$1=="127.0.0.1"{print $2}')
    miss=$(docker port "$id" "$port/tcp" | awk -F: '$1=="127.0.0.2"{print $2}')
    [[ -n "$hit" && -n "$miss" ]]
    for attempt in {1..90}; do
        if docker exec "$id" sh -c "$ready" >/dev/null 2>&1; then break; fi
        if ((attempt == 90)); then echo "Database startup timeout" >&2; return 1; fi
        sleep 1
    done
    local args=(tests/dbm/clients.php "$autoload" "$component" "$hit" "$miss")
    php "${args[@]}" >"$tmp/base"
    export BEACON_SERVICE_MAPPING='postgres=Orders DB,mysql=Orders DB,mongodb=Orders DB'
    php "${args[@]}" >"$tmp/unset"
    BEACON_DBM_PROPAGATION_MODE=disabled php "${args[@]}" >"$tmp/disabled"
    unset BEACON_SERVICE_MAPPING
    diff -u "$tmp/base" "$tmp/unset"
    diff -u "$tmp/base" "$tmp/disabled"
    docker rm -fv "$id" >/dev/null
    id=
    echo "$component endpoint and alias checks passed"
}

check_client pdo 5432 'pg_isready -h 127.0.0.1 -U postgres' -e POSTGRES_PASSWORD=dbm-test postgres:16.15
check_client mysqli 3306 'mysqladmin ping -h 127.0.0.1 --silent' -e MYSQL_ROOT_PASSWORD=dbm-test -e 'MYSQL_ROOT_HOST=%' mysql:8.4
check_client mongodb 27017 'mongosh --quiet --eval "db.runCommand({ ping: 1 })"' mongo:7.0.28
