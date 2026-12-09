# Security HTTP/protobuf validation record

Date: 2026-12-09 (Asia/Shanghai). Validation run: `php-security-wire-20261209-32`.
Source baseline: `af3dc6b0f7c205948d6538a255152d8d105e69f2` (Agent 1.3.2).
Candidate: the `codex/security-proto-v1` PR; this record is versioned with its source.
No release certification or backend acceptance is implied.

## Versions and environment

- Ubuntu host; isolated Debian Bookworm PHP 8.2.36 CLI container, Linux x86_64,
  pure-PHP google/protobuf 5.36.2 and Symfony HTTP Client 7.4.19.
- Native hook extension: Beacon 1.1.0 / upstream extension 1.5.0,
  source `97000861a7720142084fe44ce718af60afad1e94`.
- Root SDK 1.16.1; standalone SDK 1.15.0 and Symfony HTTP Client 7.4.22,
  as locked in the two Composer profiles. Dependency versions were not upgraded.
- Compiler: protoc 3.21.12; four sources pinned to merged beacon-spec
  `32f53856e702a7fa215f8f8a0bbca2c246a93c4f`; 30 generated PHP/metadata files.
  Source/generated hashes live in `resources/security-contract.json`.
- Also built and tested application native ext-protobuf 3.21.12 with root
  bindings and the simultaneously loaded scoped standalone pure-PHP codec.
- Real distro PHP 8.2 FPM, matching curl/mbstring/ctype modules, pinned Beacon
  hooks; actual FastCGI requests to a one-worker pool, not a mocked SAPI.
- Reference peer: repository Python 3 standard-library threaded HTTP/TLS capture
  server, plus test-only PHP semantic state adapter. Ephemeral local test CA and
  server/client certificates; no deployment credentials or captured inputs.

## Passed local levels

| Level | Evidence |
| --- | --- |
| Existing behavior | `composer test`: component, fingerprint v1, privacy/filtering, SIEM/local LogRecord compatibility, real native hooks, configuration gates, HTTP input/request isolation and cooperative refresh. |
| Codec | All 33 shared requests compare decoded known fields/types/oneofs/presence, PHP encode/decode and semantic validity. Unknown additive wire data survives. |
| Hash | PHP's own strict algorithm passes all 11 valid and 5 invalid shared inputs, plus invalid UTF-8; empty lists, duplicate retention, optional empty hashes, supplementary Unicode and line separators are covered. |
| Partial success | All 5 shared vectors plus real-receiver retryable subset/content checks, malformed counts/membership/duplicates and HTTP200 Retry-After budget handling. |
| Semantic receiver | All 10 shared scenarios, fresh state per scenario, inventory compared after every step. Includes incomplete/conflicting/out-of-order/duplicate/older rounds, hash errors and genuine empty replacement. This is not production receiver storage. |
| HTTP | Real captures of both dedicated routes with Logs disabled and a throwing Logs provider test double. Programmatic typed SDK Resource, command-line omission and invocation Trace continuity verified. |
| Security/limits | gzip/none requests and gzip replies, auth/header decoding, invalid/reserved/control headers, invalid/missing endpoints, per-signal controls, no redirect, no hidden 429/503/connection replay, explicit 413 splitting. |
| Time/cancellation | Slow TLS handshake, delayed headers and trickling bodies obey one absolute attempt deadline; oversized compressed/decompressed replies fail closed. Shutdown cancellation prevents later sends and counts each abandoned event once. Async DNS is required by capability gate. |
| Isolation | Stalled real SBOM requests leave findings timely in CLI, FPM and scoped standalone. Each has independent clients, queues and budgets. |
| Inventory | Complete-envelope partition sizing, frozen full-list hash/collection/time, missing timing, first/change/due/empty rounds and failed-admission retry without advancing the successful baseline. |
| Local output | Remote planning failure still writes fresh private CycloneDX; local write failure still admits and sends remote SBOM. Legacy local JSONL and private file permissions remain covered. |
| CLI lifecycle | Normal, exception and fatal shutdown; SDK/Security/worker gates; final caller bound; PID/fork identity reset with no inherited replay. |
| FPM lifecycle | Two actual requests in one worker reset userland state, retain process identity, and complete within the final budget with SBOM stalled. |
| Packaging | Build scoped runtime; Composer project install; cold standalone install, upgrade, tamper/checksum rejection, rollback and uninstall. Generated classes coexist with application protobuf/Symfony dependencies, including native protobuf. |
| Review | Independent standards and spec reviews completed before commit. Fixed shallow protobuf copies, quadratic batching/deadline overrun, PartialSuccess HTTP Retry-After and native protobuf descriptor API compatibility; regression tests cover each. |
| Static checks | Composer strict validation, project metadata/provenance checks, source/vector/generated drift verification against the pin, PHP syntax checks and clean diff whitespace. |

A separate isolated Symfony 6.4 install also passed the real HTTP/TLS suite locally.

Standards review: 0 documented-standard violations; 2 correctness findings, both
fixed (worst: quadratic batch planning exceeded the caller deadline). Spec review:
3 correctness findings, all fixed (worst: native protobuf descriptor incompatibility);
one overlapped the standards review. No open finding remains within the declared
capability gates.

CI extends the package/cold-standalone matrix to PHP 8.2/8.3/8.4, exercises pure
and native protobuf, actual FPM, and runs real HTTP/TLS on Symfony 6.4 separately.
CI status is reported by the PR checks; this local record does not preempt it.

## Size and cost comparison

Nine fresh PHP 8.2 processes per mode, median wall-clock milliseconds from
`tests/security/benchmark.php`; 32 active native PDO query hooks before the
collector's finding budget. Peak allocator memory in MiB. Same container and
locked dependencies, no deployment receiver; HTTP mode queues against loopback
with a 1 ms final-flush setting. These are microbenchmarks, not production SLOs.

| Mode | Autoload/startup ms | 32-query ms | Peak MiB |
| --- | ---: | ---: | ---: |
| baseline_disabled | 3.050 | 0.077 | 2 |
| current_disabled | 3.003 | 0.077 | 2 |
| baseline_enabled | 6.541 | 0.661 | 4 |
| current_enabled_none | 14.749 | 1.045 | 6 |
| current_enabled_http | 19.975 | 3.164 | 6 |

Baseline Composer archive: 33,905 bytes; candidate: 89,673 bytes.
Baseline scoped runtime tar.gz: 948,986 bytes; candidate: 985,223 bytes.
Generated bindings add no second HTTP/native stack. Enabled Security has a
measurable codec/admission startup and hook cost; disabled cost remains close to
baseline. No claim of a zero-overhead or production-performance certification.

## Capability and external gates

- HTTP/protobuf codec/transport acceptance is distinct from full publication
  lifecycle conformance. There is no idle-process timer, cross-FPM-request resend
  persistence or long-running multi-request worker reset adapter. Synchronous
  initial collection and cooperative progress remain explicit limits. These
  scheduler/native-companion and worker capabilities remain tracked by issue #32.
- gRPC is unavailable and fails closed without loading its optional dependencies.
  A future adapter needs its own real status/metadata, gzip, deadline, TLS/mTLS,
  missing-extension and stalled-SBOM isolation evidence before advertisement.
- No protocol-capable DataKit deployment/target workspace access was provided.
  Backend build/version, exact event/collection/instance queries, full inventory
  visibility and retained invocation Trace correlation were **not run**. These
  remain external acceptance blockers under issue #32; HTTP200 and per-event
  acceptance are not searchable backend data.
- OS scheduling/filesystem timing is not hard real-time. Supported HTTP requires
  curl asynchronous DNS; a synchronous resolver is rejected, not advertised as
  cancellable. Native hooks/official component instrumentation were not changed.
- No Windows, multi-request worker, full-platform, new taint-analysis coverage,
  vulnerability verdict or release-ready claim is made.

Migration and rollback instructions are in `docs/security.md`. Keep issue #32
open for the stated lifecycle/receiver/backend levels; do not weaken producer
validation to match a receiver gap.
