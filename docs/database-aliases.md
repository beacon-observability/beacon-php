# Database component aliases (experimental)

Set the environment variable before starting PHP. Restart long-running workers after changes.
For PHP-FPM, pass the variable through the pool configuration if it clears the environment.

```sh
export BEACON_SERVICE_MAPPING='postgres=Orders DB,mysql=inventory,mongodb=documents'
```

A matching database client span gets the string attribute `db.system.alias` before export.
For example, a PostgreSQL query can carry both `db.system.alias=Orders DB` and
`peer.service=billing-db`. Peer resolution is independent. Resource, span name, trace
context, endpoint and original database attributes remain unchanged.

## Matching rules

The [pinned contract](https://github.com/beacon-observability/beacon-spec/blob/60a7141df8b00731bedee493f7daf7fb2c29b5e1/spec/trace-db-service-mapping.md)
uses comma-separated entries with exactly one `=` each. The bootstrap trims ASCII whitespace
(U+0009–U+000D and U+0020), lowercases ASCII system keys and applies the
[17 system replacements](https://github.com/beacon-observability/beacon-spec/blob/60a7141df8b00731bedee493f7daf7fb2c29b5e1/test-vectors/trace-db-service-mapping.json)
once. The resulting key must match `[a-z][a-z0-9._-]*`. Aliases retain case and internal
spaces and must be nonempty and free of ASCII control characters. Empty entries are skipped.
Identical rules are equivalent. Conflicting aliases disable the normalized key, including
later duplicates. Malformed entries and conflicts produce one startup warning without
configuration values. Other rules still apply. Unset or blank configuration installs no hook.

Only CLIENT spans from the exact scopes below qualify. The first nonblank string in
`db.system.name`, then `db.system`, selects the lookup key using the same normalization.
An unmatched stable value prevents fallback. A match replaces any existing alias, even
one set after span creation. A miss leaves all attributes untouched.

## Tested bindings

| Official Composer package | Exact instrumentation scope | Paths exercised |
| --- | --- | --- |
| `open-telemetry/opentelemetry-auto-pdo` 0.6.0 | `io.opentelemetry.contrib.php.pdo` | Standalone and Composer. SQLite, PostgreSQL 16.15, MySQL 8.4 and MariaDB 11.4 |
| `open-telemetry/opentelemetry-auto-mysqli` 0.5.0 | `io.opentelemetry.contrib.php.mysqli` | Optional Composer package, MySQL 8.4 queries |
| `open-telemetry/opentelemetry-auto-mongodb` 0.5.0 | `io.opentelemetry.contrib.php.mongodb` | Optional Composer package, MongoDB 7.0.28 commands with ext-mongodb 2.6.0 and `mongodb/mongodb` 2.6.0 |
| `open-telemetry/opentelemetry-auto-postgresql` 0.4.1 | `io.opentelemetry.contrib.php.postgresql` | Manually installed Composer package with ext-pgsql, PostgreSQL 16.15 `pg_query` |
| `open-telemetry/opentelemetry-auto-doctrine` 0.5.1 | `io.opentelemetry.contrib.php.doctrine` | Doctrine DBAL 4.6.0 PostgreSQL connection spans |
| `open-telemetry/opentelemetry-auto-laravel` 1.10.0 | `io.opentelemetry.contrib.php.laravel.query` | Laravel 12.78.0 PostgreSQL queries and standalone SQLite |
| `open-telemetry/opentelemetry-auto-laravel` 1.10.0 | `io.opentelemetry.contrib.php.laravel.redis` | Laravel 12.78.0 Redis command events, Predis 3.9.0 and Redis 7.4 |

The allowlist checks scope names. These package versions describe test coverage, not a
runtime version filter. Standalone bundles PDO and Laravel. The PostgreSQL package
is outside installer discovery. Install it separately for native `pg_*` calls.
Doctrine 0.5.1 supplies the system on connect. Queries without a system remain
unchanged. Laravel watchers require the corresponding events, including Redis command
events. The general Laravel scope, HTTP, queues, cache, direct Predis and phpredis scopes
are excluded. Only the two exact watcher scopes qualify.

The Beacon extension (1.5.0, commit `97000861a7720142084fe44ce718af60afad1e94`) hooks
SDK TracerProvider construction. The processor joins the existing chain, preserving
sampling and exporter selection. SDK 1.15.0 (standalone), 1.16.1 (Composer lock) and
1.21.0 (client fixture) call writable `onEnding` before read-only `onEnd`. PDO, mysqli
and Laravel can supply attributes after start. MongoDB commands supply them at start.

Composer can start an SDK transaction before loading Beacon, including when
`OTEL_PHP_TRANSACTION_SPAN_ENABLED_CLI` or `OTEL_PHP_TRANSACTION_SPAN_ENABLED` is true.
When the SDK span class is already loaded, Beacon invokes the same processor immediately
before `Span::end` freezes the attributes. This keeps the active provider and root span
intact. This path runs before other processors' ending callbacks. Spans already ended
before bootstrap are outside coverage.

[DBM](dbm.md) can remain unset or disabled. When enabled, standalone PDO comments use
the same parsed mapping. PDO MySQL reports `mysql` for MariaDB connections, so use
`mysql=inventory` for both servers. This also changes how the DBM comment selects its
alias on MariaDB. Its server system remains `mariadb`. Aliases may appear in database
logs when comments are enabled. Avoid sensitive values.

## Regression checks

Run `composer test` for all 22 shared cases and SDK boundary checks. The PHP 8.4 CI
job builds the standalone runtime and runs the following from the repository root.

```sh
php tests/dbm/otlp.php
bash tests/dbm/live.sh
bash tests/dbm/clients.sh
```

The first test decodes default PDO and Laravel OTLP/HTTP exports on loopback. The second checks SQL on
real servers, including prepared statements and sampling. The third uses Composer
2.11.4, Docker, pdo_pgsql, pgsql, mysqli and ext-mongodb 2.6.0. It requires
`mongodb/mongodb:^2.4.2` and resolves dependencies with Composer security checks enabled.
It installs optional packages in a temporary directory and runs each client against two
loopback endpoints. A test processor supplies
a peer rule for one endpoint because PHP has no bundled peer resolver. In-memory exports
are compared with the mapping disabled and enabled, using deterministic IDs and a fixed
Resource. The client fixture connects the official Laravel watchers to real database and Redis events.
The project installer checks the console exporter with lazy startup, CLI and simulated
web transactions, plus always-off sampling.
