#!/usr/bin/env bash
# Run against disposable databases, with ports assigned only on loopback.
set -euo pipefail

containers=()
cleanup() {
    for id in "${containers[@]}"; do docker rm -fv "$id" >/dev/null; done
}
trap cleanup EXIT

database() {
    local key=$1 port=$2 id
    shift 2
    id=$(docker run -d --publish "127.0.0.1::$port" "$@")
    containers+=("$id")
    export "TEST_${key}_PORT=$(docker port "$id" "$port/tcp" | cut -d: -f2)"
}
database POSTGRESQL 5432 -e POSTGRES_PASSWORD=dbm-test postgres:16.15
database MYSQL 3306 -e MYSQL_ROOT_PASSWORD=dbm-test -e 'MYSQL_ROOT_HOST=%' mysql:8.4
database MARIADB 3306 -e MARIADB_ROOT_PASSWORD=dbm-test -e 'MARIADB_ROOT_HOST=%' mariadb:11.4
export TEST_POSTGRESQL_PASSWORD=dbm-test TEST_MYSQL_PASSWORD=dbm-test TEST_MARIADB_PASSWORD=dbm-test
for i in {1..90}; do
    if php -r '
        try {
            foreach (["POSTGRESQL", "MYSQL", "MARIADB"] as $key) {
                $pg = $key === "POSTGRESQL";
                $dsn = ($pg ? "pgsql" : "mysql") . ":host=127.0.0.1;port=" . getenv("TEST_" . $key . "_PORT");
                new PDO($dsn, $pg ? "postgres" : "root", "dbm-test");
            }
        } catch (PDOException) { exit(1); }
    '; then
        php "$(dirname "$0")/live.php"
        exit 0
    fi
    sleep 1
done
echo "Database startup timeout" >&2
exit 1
