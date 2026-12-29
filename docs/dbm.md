# SQL comments for database monitoring

This development feature implements the [Beacon DBM contract](https://github.com/beacon-observability/beacon-spec/blob/96826568a93065c906321b1726124d141a2bcf5f/spec/trace-dbm-context-propagation.md)
in the standalone runtime. It is experimental. It does not install a database collector.

## Configure the worker

Set the variables in the PHP worker environment before startup, then restart the workers.
For PHP-FPM, pass the settings through the pool configuration if the environment is cleared.

```sh
export OTEL_SERVICE_NAME=orders
export OTEL_RESOURCE_ATTRIBUTES='deployment.environment.name=prod,service.version=1.2.0'
export BEACON_DBM_PROPAGATION_MODE=service
export BEACON_DBM_ALWAYS_APPEND_SQL_COMMENT=false
# Optional database alias mapping
export BEACON_SERVICE_MAPPING='postgresql=orders-db,mysql=inventory'
```

| Mode | PDO query and exec | PDO prepare |
| --- | --- | --- |
| `disabled` (default) | Original SQL, no DBM hooks | Original template |
| `service` | Static service and target metadata | Static metadata |
| `full` | Static metadata and the current database CLIENT span's traceparent when available | Static metadata only |

[Database component aliases](database-aliases.md) work independently of DBM.
When comments are enabled, they share the span mapping. For MariaDB through
PDO MySQL, use the `mysql` key even though the comment identifies the server as `mariadb`.

The standalone runtime reads the mode and placement settings only from environment variables.
PHP INI directives and CLI `-d` values have no effect. PHP converts unquoted `false`
and an empty INI value to the same string, so an INI override could silently change placement.
The runtime trims ASCII whitespace and compares values case-insensitively. Missing and
blank settings use their defaults without a warning. An invalid nonblank value produces
one startup warning without the value and selects the affected default. The placement
flag accepts only `true` or `false`, defaults to `false` and is ignored when disabled.
To roll back, set `BEACON_DBM_PROPAGATION_MODE=disabled` and restart the workers.

Comments normally precede the first SQL token. Set the placement flag to `true` for routers
that require the original leading keyword. Calls and PostgreSQL optimizer hints use append
placement automatically. Appending preserves a final semicolon and skips active trailing
line comments or ambiguous quote boundaries. PostgreSQL driver escapes and statements
already carrying DBM metadata at either boundary pass through unchanged.

**Visibility**. The SQL text, including comments, can appear in server and proxy logs, digest
tables, process views and PDOStatement::queryString. Use low-cardinality, non-sensitive names.
The only keys are `db.namespace`, `db.system.alias`, `db.system.name`, `deployment.environment.name`,
`server.address`, `service.name`, `service.version` and `traceparent`. Values use UTF-8 percent encoding.
Only simple host and database tokens from direct DSNs are copied. No credentials, SQL literals,
bind values or additional resource tags are added to comments. The runtime performs no
additional SQL queries. It identifies MariaDB using the mysqlnd handshake version.

## Tested paths

The live tests use CLI PHP 8.2.37, 8.3.35 and 8.4.29, Beacon native extension 1.5.0
(`97000861a7720142084fe44ce718af60afad1e94`) and official auto-pdo 0.6.0.

| Path | Verification and limits |
| --- | --- |
| PDO pgsql, PostgreSQL 16.15 | Direct query, exec and native prepared reuse checked via current_query() |
| PDO mysql with mysqlnd, MySQL 8.4.9 | Same paths checked via information_schema.processlist |
| PDO mysql with mysqlnd, MariaDB 11.4.14 | Same paths checked via information_schema.processlist |
| Oracle and SQL Server | Common rules only. Full mode suppresses traceparent for plan-cache safety. No driver integration |
| Other PDO engines, DSN aliases and URI connections | Unmodified by this integration |
| Application-managed Composer, mysqli, native pg_* functions and asynchronous clients | Outside this integration. No DBM hooks for these paths |

The isolated build contains no SQLCommenter package. The application Composer namespace
is separate. Avoid running another SQL rewriter or a second PDO instrumentation on the same
connection. The official instrumentation and Beacon Security inspect the original arguments
before DBM changes only the SQL argument. The optional linked execute and fetchAll span
attributes are restored from the original statement. Bound parameters and result handling
are unchanged.

Direct full-mode correlation uses the database span's actual flags, including unsampled
`00` and sampled `01`. An unsampled trace may be absent from trace storage. If the SDK or
PDO tracing is disabled, a valid parent alone cannot supply a database span ID. DBM still
adds static metadata when explicitly enabled. Prepared executions reuse their static
template across traces and provide service attribution only.

## Reproduce

Run `composer test` for the 65 pinned vectors and extra boundary checks. With PHP 8.4,
the pinned extension, pdo_pgsql, pdo_mysql and Docker available, run the standalone checks
from the repository root.

```sh
composer install --working-dir=beacon/build-tools
composer install --working-dir=beacon/runtime
php beacon/scripts/build-runtime.php
bash tests/dbm/live.sh
```

The script creates disposable databases on loopback, runs DBM and configuration scenarios per engine
and removes the containers and their temporary volumes. Tests compare server-observed SQL
with in-memory spans and check Security findings. They do not validate an external OTLP
receiver, a PHP-FPM deployment or database monitoring ingestion.
