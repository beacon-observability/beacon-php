# Beacon PHP Security

Security is experimental and opt-in. Online findings and runtime SBOM use
`beacon-security-proto-v1` / `beacon.security.v1`, generated from merged
[beacon-spec `32f53856...`](https://github.com/beacon-observability/beacon-spec/tree/32f53856e702a7fa215f8f8a0bbca2c246a93c4f).
Fingerprint v1 is unchanged. The retained local schema is version 2; it is not
the protobuf package version. `resources/security-contract.json` keeps separate
legacy/local and wire provenance. Native hooks stay in `beacon-php-instrumentation`.

## Enablement and configuration

```bash
BEACON_SECURITY_ENABLED=true
BEACON_SECURITY_EXPORTER_MODE=http
BEACON_SECURITY_EXPORTER_ENDPOINT=https://security-receiver.example
# Optional; configure through your deployment's secret management.
BEACON_SECURITY_EXPORTER_HEADERS=Authorization=Bearer%20TOKEN
OTEL_LOGS_EXPORTER=none
```

The receiver must implement the dedicated Security protocol; a generic OTLP
Collector does not provide it. Security never reads, emits through, flushes or
closes a Logs provider. Trace, ordinary Logs and metrics retain their own SDK
configuration and lifecycle. There is no automatic legacy dual-write.

| Environment binding | Default | Meaning |
| --- | --- | --- |
| `BEACON_SECURITY_ENABLED` | `false` | Enable Security; `OTEL_SDK_DISABLED=true` prevents startup. |
| `BEACON_SECURITY_SBOM_ENABLED` | `true` | Enable bounded loaded-dependency collection. |
| `BEACON_SECURITY_SBOM_REFRESH_SECONDS` | `300` | Positive post-collection delay; invalid values use the default. |
| `BEACON_SECURITY_SBOM_RESEND_INTERVAL_SECONDS` | `1800` | Unchanged-list resend delay after successful local admission. |
| `BEACON_SECURITY_EXPORT_NO_EVIDENCE_ENABLED` | `false` | Include `no_evidence`; filtering precedes admission and loss accounting. |
| `BEACON_SECURITY_LOCAL_OUTPUT_ENABLED` | `false` | Enable private local JSONL and CycloneDX 1.7. |
| `BEACON_SECURITY_OUTPUT` | temp + `/beacon-security` | Diagnostic directory; per-process child directories use mode 0700. |
| `BEACON_SECURITY_EVIDENCE_FILE` | new private `evidence.jsonl` | Explicit file must not already exist; files use mode 0600. |
| `BEACON_SECURITY_BOOTSTRAP` | automatic | Set `manual` before Composer autoload for programmatic Resource integration. |
| `BEACON_SECURITY_RUNTIME_PROFILE` | `request` | `request` or `cli`; other values disable startup. Multi-request workers are unsupported. |

For the following bindings, the prefix is `BEACON_SECURITY_EXPORTER_`.

| Suffix | Default | Meaning |
| --- | --- | --- |
| `MODE` | `none` | `none`, `http`; `grpc` fails closed as unavailable. |
| `ENDPOINT` | unset | HTTP base; append `/v1/security/findings` and `/v1/security/sbom/snapshots`. |
| `HEADERS` | unset | Comma-separated name/value pairs, split at first `=` before percent decoding values; literal `+` stays `+`. |
| `COMPRESSION` | `gzip` | `gzip` or `none`. |
| `TIMEOUT_MS` | `10000` | One absolute attempt deadline across DNS/connect/TLS/send/headers/body. |
| `TLS_CA_FILE` | system CA | Custom CA file; peer and host verification remain enabled. |
| `TLS_CERT_FILE`, `TLS_KEY_FILE` | unset | Paired client certificate and private key. |
| `RETRY_MAX_ATTEMPTS` | `5` | Total attempts for an event, including size splits. |
| `RETRY_MAX_ELAPSED_MS` | `30000` | Total bounded delivery budget, including waits. |
| `RETRY_INITIAL_BACKOFF_MS`, `RETRY_MAX_BACKOFF_MS` | `200`, `10000` | Exponential backoff with jitter. |
| `BATCH_MAX_EVENTS` | `1000` | Findings per batch, at most 1000. |
| `BATCH_MAX_BYTES` | `1048576` | Complete uncompressed envelope limit, including Resource; maximum tuning value 4 MiB. Applies to both signals. |
| `BATCH_FLUSH_INTERVAL_MS` | `5000` | Cooperative finding flush delay. Idle processes cannot guarantee this wall-clock interval. |
| `SHUTDOWN_TIMEOUT_MS` | `1000` | PHP-specific final-flush budget, at most 30000 ms. |

`BEACON_SECURITY_FINDINGS_EXPORTER_ENABLED` and
`BEACON_SECURITY_SBOM_EXPORTER_ENABLED` default to `true`. Their corresponding
`..._ENDPOINT` overrides are full URLs. Missing endpoints disable the affected
remote signal. Malformed configuration fails closed with credential-free error
codes; local output remains usable. No `OTEL_EXPORTER_OTLP_LOGS_*` fallback exists.
Canonical exporter enablement accepts `true`/`false`; older collection/local
boolean gates also accept `1`, `yes`, `on` case-insensitively. Legacy `SECURITY_*`
settings are ignored. Numeric exporter settings must be positive and bounded.

Headers cannot override transport-controlled media types, encoding, length,
host or user agent. CR/LF and other control characters are rejected, including
after decoding. Endpoint credentials, fragments and query strings are rejected;
configure credentials as headers or mTLS. Configuration errors never include
supplied values. Protect Resource attributes that you explicitly configure.
`process.command_args` and `process.command_line` are omitted from both signals
without changing the SDK Resource.

## Actual SDK Resource integration

Automatic configuration uses `ResourceInfoFactory::defaultResource()` and normal
`OTEL_SERVICE_NAME` / `OTEL_RESOURCE_ATTRIBUTES`. Applications constructing a
provider with a custom Resource must opt into explicit bootstrap:

```php
// Set BEACON_SECURITY_BOOTSTRAP=manual in the process environment before autoload.
require 'vendor/autoload.php';
$resource = ResourceInfo::create(Attributes::create(['service.name' => 'orders', 'shard' => 7]));
$provider = TracerProvider::builder()->setResource($resource)->build();
// Register the provider with the application as usual, then share the same Resource.
\Beacon\PHP\Security\Runtime::boot($resource);
```

The names above refer to the SDK ResourceInfo, Attributes and TracerProvider
classes. No private provider state is inspected. Standalone uses its isolated
SDK's default Resource from the same OTel settings. Its programmatic integration
uses the `BeaconStandalone`-prefixed SDK and Security classes; do not pass an
application SDK object to that isolated type. Typed scalars/arrays and invocation
trace/span/flags are retained. Unknown additive protobuf fields remain compatible.

## Delivery and lifecycle boundaries

Sink hooks enqueue findings and perform bounded collection checks; they never
wait for HTTP. `Runtime::progress()` is an explicit nonblocking cooperative
progress point for CLI loops. Request completion/shutdown drains both signals
fairly until one shared caller deadline, then cancels and counts remaining loss.
Each signal owns its queue, in-flight request, curl client/pool and retry budget.
A stalled SBOM cannot block finding progress. No signal handlers, application
loop takeover or background child processes are installed.

HTTP uses Symfony's existing CurlHttpClient engine and requires `ext-curl` with
asynchronous DNS. It never wraps RetryableHttpClient. Redirects and HTTP/2 are
disabled; fresh HTTP/1.1 connections avoid underlying stale-connection replay.
Response headers, compressed bodies and decompressed bodies are bounded.
Malformed protobuf (including truncated tags) and invalid PartialSuccess are
loss, never acceptance. Only explicitly retryable rejected IDs are retried with
unchanged content; 429/503 use bounded Retry-After/backoff. 413 splits finding
batches; a single oversized item or rejected SBOM part is dropped explicitly.
An already identified SBOM part is not rewritten under the same event ID.

Finding capacity is 2048 events / 8 MiB with 256 slots reserved for suspected
observations. SBOM capacity is 256 parts / 8 MiB, admitted atomically per round.
Both have independent limits. Collector/request observation budgets remain
bounded. Diagnostics distinguish admitted events, initiated attempts, accepted
events, nonretryable rejections, retried events and dropped events. Rejections
also contribute to drops; filtered observations do not. Admission and HTTP 200
are distinct from per-event acceptance and searchable backend storage.

A nonblocking curl resolver is required rather than exposing uncancellable
synchronous DNS through the supported transport. OS scheduling, libc/curl and
filesystem calls can still delay execution; no hard real-time guarantee is
claimed. Cancellation stops new progress/attempts and aborts owned requests.
The final-flush loop never waits for an application provider or client.

Initial collection is synchronous; refresh checks run at selected hooks and
explicit progress points, and a final collection runs at shutdown. Collection
is serial with the default 300-second post-collection delay. First, changed,
due unchanged and previously failed-admission rounds publish with fresh
collection IDs, frozen time/process timing, stable part IDs and a mandatory
full-list canonical SHA-256, even for an empty inventory. All parts use the same
hash; single-part snapshots omit both part fields. Failed scans never become
empty replacements. Unknown process timing is omitted on the wire; the retained local v2 inventory
record is skipped when timing is unavailable, since that schema requires it.
Local CycloneDX writes
independently of remote configuration, sizing, queues and delivery failures;
local write failures do not block remote admission.

Conventional CLI and FPM request state resets are covered. FPM userland baselines
are request-local even when Linux process identity stays stable in a worker.
There is no idle-process timer or cross-request resend persistence. Long-running
multi-request workers (RoadRunner, Swoole, Octane, queue workers) require a
request-reset adapter and are unsupported; set a non-supported runtime profile
to keep Security disabled there. After fork call `Runtime::boot()` in the child;
inherited hooks cannot send parent events and child state gets fresh queues and
identity. These limits are **not full periodic-publication lifecycle conformance**.
Follow-up capabilities remain tracked under issue #32: scheduler/native companion,
worker reset integration and optional gRPC (deadline/TLS/compression/isolation
must pass before advertisement). HTTP installation needs no gRPC extension or
library. No Windows or full-platform support is claimed.

## Migration and rollback

Provision a protocol-capable receiver and explicitly configure its Security
endpoint/credentials before upgrading from Agent 1.3.2's legacy Security Logs
path. Stop downstream parsers expecting Security JSON in OTLP Logs. Ordinary
Logs settings remain independent. Local diagnostic JSONL keeps its compact v2
`body`, `time_unix_nano`, `attributes`, and `language_version`; CycloneDX remains
version 1.7 with private permissions. Retained LogRecord/SIEM helpers are for
explicit local compatibility use only and never participate in network export.
Their old schema pin is retained separately from the new wire pin.

To disable remote output set exporter mode `none` or remove the endpoint. To roll
back, restore the Agent 1.3.2 installer/runtime and its matching legacy Security
Logs receiver/parser together; remove the dedicated exporter settings. Do not
assume a transport acknowledgement means stored backend data or exploit evidence.

## Findings and coverage

The input model inspects current string leaves of `$_GET`, `$_POST`, and `$_COOKIE` at sink
invocation. A nonempty value appearing as a substring in a selected sink argument creates a
conservative candidate observation. Nested structural keys identify input fields; oversized or
non-identifier keys are suppressed. Input bytes are only examined in memory and are never retained
in event payloads. There is no VM taint engine, transformation propagation, sanitizer model, exploit
verification or blocking. Coincidental equal values can create false positives; transformed values
can create false negatives. Findings declare these gaps explicitly, use `attack_evidence.status=unknown` with an explicit reason. An invocation is not a completion or exploit verdict.

| Rule emitted | Selected sinks | Interpretation |
| --- | --- | --- |
| `sql_injection` | `PDO::query`, `exec`, `prepare`; mysqli `query`, `real_query`, `multi_query`, `prepare` and procedural equivalents | Input appears in a SQL template; bound parameter values are not SQL-template evidence. |
| `command_execution` | `exec`, `system`, `passthru`, `shell_exec`, `popen`, `proc_open` | Shell script or argv executable invocation. With no matching source this remains an unknown invocation observation. |
| `path_traversal` | `file_get_contents`, `fopen`, `readfile`, `file`, `file_put_contents`, `unlink`, `copy`, `rename` | Input appears in a selected file path. No path traversal or filesystem outcome is confirmed. |
| `ssrf` | `curl_exec` configured effective URL; HTTP(S) URLs passed to the selected read functions | Input appears in the destination. Redirect hops, DNS/IP resolution and network outcome are not modeled. |

Only installed extensions expose their sinks. mysqli observers are registered but have no local
live database integration evidence yet. There are no separate `command_injection` or
`http_request_input` event producers, header/raw JSON/framework body collectors, Guzzle/framework
hooks, stream write/network wrapper modeling, argv argument tracking, `include`/`require`/`eval`
opcode observers, or interprocedural propagation. `fopen` write/append/create/read-write modes use
`operation=write`; read-only modes use `read`. `copy` and `rename` observe source and target.

Ranges use byte offsets and `exact=false`; only the first matching occurrence per input leaf is
reported. Empty propagation and evidence arrays are omitted. Application file/line locations and argument-free stack entries
supply context; stream filenames are suppressed. Routes, request timing, server-span attribution
and sink-to-package attribution remain unresolved instead of being invented. Active trace context
is included when present. No request values, SQL, shell scripts, destination URLs, cookies, exception
messages, or function arguments are serialized. Normal structural field names, application paths
and explicitly configured OTel identity remain visible, as required for diagnosis.


## Verification

`composer test` includes the shared request/hash/PartialSuccess vectors, ten
receiver state scenarios and real HTTP/TLS/lifecycle tests. Tests require the
pinned Beacon native extension, curl, mbstring, pdo_sqlite, Python 3, openssl and
test-only bcmath. No protoc runs at application startup. Regenerate/verify with
protoc 3.21.12:

```bash
python3 beacon/scripts/security-proto.py --check --spec-dir /path/to/beacon-spec
composer validate --strict --no-check-version
composer test
php beacon/scripts/check-project.php
BEACON_TEST_FPM=/path/to/php-fpm php tests/security/wire/fpm.php
php tests/security/wire/standalone.php  # after building the isolated runtime
```

CI verifies source pin/generated drift and tests PHP 8.2/8.3/8.4. Generic Collector
checks cover Trace and reject Security LogRecords; the dedicated reference
receiver tests cover Security receipt separately. The receiver state adapter is
test-only and provides no production receiver storage. See the credential-free
[validation record](../beacon/validation/security-proto-v1.md) for exact completed
levels, measurements and external backend/scheduler capability gates.
