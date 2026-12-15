<?php

declare(strict_types=1);

namespace Beacon\PHP\Security;

use Beacon\Security\V1 as Proto;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Resource\ResourceInfoFactory;

/** Independent Security delivery and opt-in retained local diagnostic formats. */
final class Events
{
    public const MAX_BYTES = 65536;
    private array $identity;
    private string $applicationId;
    private int $findingRecords = 0;
    private mixed $evidence = null;
    private ?string $directory = null;
    private readonly int $resendSeconds;
    private array $baselines = [];
    private array $retryPublication = [];
    private ExporterConfig $config;
    private Delivery $findings;
    private Delivery $sbom;
    public int $failures = 0;
    public int $dropped = 0;

    public function __construct(array|ResourceInfo|null $resource = null, ?ExporterConfig $config = null)
    {
        $resource ??= ResourceInfoFactory::defaultResource();
        if ($resource instanceof ResourceInfo) { $resource = $resource->getAttributes()->toArray(); }
        $this->applicationId = 'app-' . hash('sha256', (string) ($resource['service.namespace'] ?? '') . '|' . (string) ($resource['service.name'] ?? 'unknown_service:php'));
        $resend = getenv('BEACON_SECURITY_SBOM_RESEND_INTERVAL_SECONDS') ?: '1800';
        $this->resendSeconds = ctype_digit($resend) && (int) $resend > 0 ? min((int) $resend, 2147483647) : 1800;
        $this->identity = ['schema_version' => 2, 'instance_id' => Contract::processId()];
        $this->config = $config ?? new ExporterConfig();
        $context = Wire::context($resource);
        $this->findings = new Delivery($this->config, 'findings', $context);
        $this->sbom = new Delivery($this->config, 'sbom', $context);
        if (Contract::enabled('BEACON_SECURITY_LOCAL_OUTPUT_ENABLED')) { Runtime::guard(fn () => $this->openDiagnostics()); }
    }

    public function applicationId(): string { return $this->applicationId; }
    public function instanceId(): string { return $this->identity['instance_id']; }

    public function event(string $name, array $payload, string $source): array
    {
        return $this->identity + ['source' => $source, 'event_name' => $name,
            'observed_at' => $payload['observed_at'] ?? Contract::timestamp(microtime(true))] + $payload;
    }

    /** Retained local body only. Never used for online Security requests. */
    public function wire(array $event): string { return LogRecord::bind($event)['body']; }

    public function emit(string $name, array $payload = [], string $source = 'beacon_security', ?ContextInterface $context = null): bool
    {
        if (!in_array($name, ['beacon.security.finding', 'beacon.security.sbom.inventory'], true)) { return false; }
        $finding = $name === 'beacon.security.finding';
        if ($finding && ($payload['attack_evidence']['status'] ?? '') === 'no_evidence'
            && !Contract::enabled('BEACON_SECURITY_EXPORT_NO_EVIDENCE_ENABLED')) { return false; }
        $event = $this->event($name, $payload, $source);
        if ($finding && $this->findingRecords >= ExporterConfig::QUEUE_EVENTS) { ++$this->dropped; return false; }
        if ($finding) { ++$this->findingRecords; }
        $local = $this->diagnostic($event);
        if (!$finding || !$this->findings->enabled()) { return $local; }
        try {
            $message = Wire::finding($event);
            if (!$this->findings->fits($message)) {
                foreach (['sources', 'propagation', 'ranges', 'stack'] as $key) { unset($event[$key]); }
                $event['evidence_sampled'] = false;
                $event['evidence_sample_reason'] = 'record_byte_limit';
                $event['truncated'] = true;
                $event['truncation_reason'] = 'record_byte_limit';
                $message = Wire::finding($event);
            }
            return $this->findings->enqueue($message);
        } catch (\Throwable) { ++$this->failures; ++$this->dropped; return false; }
    }

    private function diagnostic(array $event): bool
    {
        return Runtime::guard(fn (): bool => $this->writeDiagnostic($event));
    }

    private function writeDiagnostic(array $event): bool
    {
        if (!is_resource($this->evidence)) { return false; }
        try {
            $bound = LogRecord::bind($event);
            if (strlen($bound['body']) > self::MAX_BYTES) { ++$this->failures; return false; }
            $diagnostic = Contract::json(['time_unix_nano' => $bound['time_unix_nano'], 'body' => $bound['body'], 'attributes' => $bound['attributes']]);
            if (@fwrite($this->evidence, $diagnostic . "\n") !== strlen($diagnostic) + 1) {
                fclose($this->evidence);
                $this->evidence = null;
                $this->snapshotFailed();
                return false;
            }
            return true;
        } catch (\Throwable) { ++$this->failures; return false; }
    }

    private function due(string $path, array $dependencies, float $time): bool
    {
        return !empty($this->retryPublication[$path]) || !isset($this->baselines[$path]) || $this->baselines[$path][0] !== $dependencies || $time >= $this->baselines[$path][1];
    }

    public function inventory(array $dependencies, array $timing, float $collectionTime): void
    {
        $base = $timing + ['observed_at' => Contract::timestamp(microtime(true))];
        // The retained local v2 schema requires process timing. Do not fabricate it
        // when unavailable; the dedicated protocol independently supports absence.
        if (is_resource($this->evidence) && isset($timing['started_at'], $timing['uptime_ms'])
            && $this->due('local', $dependencies, $collectionTime)) {
            try {
                $this->retryPublication['local'] = true;
                $parts = $this->localParts($dependencies, $base);
                $admitted = true;
                foreach ($parts as $part) { $admitted = $this->diagnostic($this->event('beacon.security.sbom.inventory', $part, 'beacon_security_sbom')) && $admitted; }
                if ($admitted) {
                    $this->baselines['local'] = [$dependencies, $collectionTime + $this->resendSeconds];
                    $this->retryPublication['local'] = false;
                }
            } catch (\Throwable) { ++$this->failures; }
        }
        if (!$this->sbom->enabled() || !$this->due('remote', $dependencies, $collectionTime)) { return; }
        try {
            $this->retryPublication['remote'] = true;
            $parts = $this->snapshots($dependencies, $timing);
            if ($this->sbom->enqueueCollection($parts)) {
                $this->baselines['remote'] = [$dependencies, $collectionTime + $this->resendSeconds];
                $this->retryPublication['remote'] = false;
            }
        } catch (\Throwable) { ++$this->failures; ++$this->dropped; }
    }

    /** Complete envelope sizing, frozen collection identity/time/hash before partitioning. */
    private function snapshots(array $dependencies, array $timing): array
    {
        $id = Contract::uuid();
        $base = ['collection_id' => $id, 'event_id' => 'sbom-' . $id . ':0', 'instance_id' => $this->instanceId(),
            'time_unix_nano' => Wire::now(), 'snapshot_hash' => SnapshotHash::digest($dependencies)];
        if (isset($timing['started_at'])) { $base['started_at_unix_nano'] = Wire::timestamp($timing['started_at']); }
        if (isset($timing['uptime_ms'])) { $base['uptime_ms'] = $timing['uptime_ms']; }
        $components = array_map(static fn (array $d): Proto\Component => new Proto\Component(SnapshotHash::component($d)), $dependencies);
        $whole = new Proto\SbomSnapshot($base + ['dependencies' => $components]);
        if ($this->sbom->fits($whole)) { Wire::validateSnapshot($whole); return [$whole]; }
        $metadata = array_replace($base, ['event_id' => 'sbom-' . $id . ':0000000000',
            'part_index' => 4294967295, 'part_count' => 4294967295]);
        $fixed = $this->sbom->size(new Proto\SbomSnapshot($metadata));
        // Reserve the enclosing message's maximum length-varint growth. Measure each
        // component once through the generated codec instead of reserializing prefixes.
        $partBytes = $fixed + 10;
        $groups = [[]];
        foreach ($components as $component) {
            $last = count($groups) - 1;
            $entryBytes = $this->sbom->size(new Proto\SbomSnapshot($metadata + ['dependencies' => [$component]])) - $fixed;
            if ($partBytes + $entryBytes > $this->config->maxBytes) {
                if ($groups[$last] === []) { throw new \OverflowException('Inventory entry exceeds envelope limit'); }
                $groups[] = [];
                if (count($groups) > ExporterConfig::SBOM_PARTS) { throw new \OverflowException('Inventory exceeds part limit'); }
                ++$last;
                $partBytes = $fixed + 10;
            }
            $groups[$last][] = $component;
            $partBytes += $entryBytes;
        }
        $parts = [];
        foreach ($groups as $index => $group) {
            $part = new Proto\SbomSnapshot(array_replace($base, ['event_id' => 'sbom-' . $id . ':' . $index,
                'dependencies' => $group, 'part_index' => $index, 'part_count' => count($groups)]));
            Wire::validateSnapshot($part);
            if (!$this->sbom->fits($part)) { throw new \OverflowException('Inventory exceeds envelope limit'); }
            $parts[] = $part;
        }
        return $parts;
    }

    private function localParts(array $dependencies, array $base): array
    {
        $fits = fn (array $payload): bool => strlen($this->wire($this->event('beacon.security.sbom.inventory', $payload, 'beacon_security_sbom'))) <= self::MAX_BYTES;
        if ($fits($base + ['dependencies' => $dependencies])) { return [$base + ['dependencies' => $dependencies]]; }
        $groups = [[]];
        foreach ($dependencies as $dependency) {
            $last = count($groups) - 1;
            if (!$fits($base + ['dependencies' => [...$groups[$last], $dependency], 'part_index' => PHP_INT_MAX, 'part_count' => PHP_INT_MAX])) {
                if ($groups[$last] === [] || count($groups) >= 256) { throw new \OverflowException('Local inventory limit'); }
                $groups[] = [];
                ++$last;
            }
            $groups[$last][] = $dependency;
        }
        $parts = [];
        foreach ($groups as $index => $group) {
            $part = $base + ['dependencies' => $group, 'part_index' => $index, 'part_count' => count($groups)];
            if (!$fits($part)) { throw new \OverflowException('Local inventory limit'); }
            $parts[] = $part;
        }
        return $parts;
    }

    /** Call outside sink hooks to advance both independent clients without waiting. */
    public function progress(bool $force = false, float $deadline = INF): void
    {
        Runtime::guard(function () use ($force, $deadline): void {
            $this->findings->progress($force, $deadline);
            $this->sbom->progress($force, $deadline);
        });
    }

    public function shutdown(): void
    {
        $deadline = HttpTransport::clock() + $this->config->shutdown / 1000;
        while (($this->findings->pending() || $this->sbom->pending()) && HttpTransport::clock() < $deadline) {
            $this->progress(true, $deadline);
            usleep(1000);
        }
        $this->findings->close();
        $this->sbom->close();
    }

    public function cancel(): void { $this->findings->close(); $this->sbom->close(); }

    public function diagnostics(): array
    {
        return ['profile' => Contract::OUTPUT_PROFILE, 'spec_commit' => Contract::WIRE_SPEC_COMMIT, 'capabilities' => ['http' => HttpTransport::available(), 'grpc' => false,
            'idle_timer' => false, 'cross_request_state' => false, 'long_running_worker' => false],
            'errors' => array_values(array_unique($this->config->errors)), 'findings' => $this->findings->stats, 'sbom' => $this->sbom->stats,
            'local_failures' => $this->failures, 'pre_admission_dropped' => $this->dropped];
    }

    public function cyclonedx(array $dependencies, array $reasons): void
    {
        Runtime::guard(fn () => $this->writeCyclonedx($dependencies, $reasons));
    }

    private function writeCyclonedx(array $dependencies, array $reasons): void
    {
        if ($this->directory === null) {
            return;
        }
        $document = ['bomFormat' => 'CycloneDX', 'specVersion' => '1.7', 'version' => 1,
            'metadata' => ['properties' => [
                ['name' => 'source', 'value' => 'beacon_security'],
                ['name' => 'beacon:security:completeness', 'value' => 'partial'],
                ['name' => 'beacon:security:reasons', 'value' => implode(',', $reasons)],
            ]],
            'components' => array_map(static fn (array $dependency): array => [
                'type' => 'library', 'name' => $dependency['name'], 'version' => $dependency['version'],
            ], $dependencies)];
        $path = $this->directory . '/application.cdx.json';
        $handle = @fopen($path, 'w');
        if ($handle === false) {
            $this->snapshotFailed();
            return;
        }
        @chmod($path, 0600);
        $body = Contract::json($document);
        $written = @fwrite($handle, $body);
        fclose($handle);
        if ($written !== strlen($body)) {
            $this->snapshotFailed();
        }
    }

    private function openDiagnostics(): void
    {
        $base = getenv('BEACON_SECURITY_OUTPUT') ?: sys_get_temp_dir() . '/beacon-security';
        // A private unique process directory avoids cross-worker overwrite and symlink reuse.
        $directory = $base . '/php-' . getmypid() . '-' . bin2hex(random_bytes(8));
        if (!@mkdir($directory, 0700, true)) {
            $this->snapshotFailed();
            return;
        }
        $this->directory = $directory;
        $path = getenv('BEACON_SECURITY_EVIDENCE_FILE') ?: $directory . '/evidence.jsonl';
        // An explicit file must be new: diagnostic output is never shared append storage.
        $this->evidence = @fopen($path, 'x');
        if ($this->evidence === false) {
            $this->snapshotFailed();
        } else {
            @chmod($path, 0600);
        }
    }

    private function snapshotFailed(): void
    {
        // Local diagnostic failures never create an extra online event family.
        ++$this->failures;
    }
}
