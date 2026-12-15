<?php

declare(strict_types=1);

namespace Beacon\PHP\Security;

use Beacon\PHP\Version;
use Beacon\Security\V1 as Proto;
use Google\Protobuf\Internal\Message;

/** Projection from retained local events; no Logs or SIEM binding participates. */
final class Wire
{
    public static function now(): int
    {
        self::runtime();
        [$fraction, $seconds] = explode(' ', microtime());
        return (int) $seconds * 1000000000 + (int) substr(str_pad(substr($fraction, 2), 9, '0'), 0, 9);
    }

    public static function timestamp(string $value): int
    {
        self::runtime();
        if (!preg_match('/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.(\d{1,9}))?(Z|[+-]\d{2}:\d{2})$/D', $value, $match)) {
            throw new \InvalidArgumentException('Invalid Security time');
        }
        $date = new \DateTimeImmutable($match[1] . $match[3]);
        $errors = \DateTimeImmutable::getLastErrors();
        $seconds = $date->getTimestamp();
        $fraction = (int) str_pad($match[2], 9, '0');
        if (($errors !== false && ($errors['warning_count'] || $errors['error_count'])) || $seconds < 0
            || $seconds > 9223372036 || ($seconds === 9223372036 && $fraction > 854775807)) {
            throw new \InvalidArgumentException('Security time out of range');
        }
        return $seconds * 1000000000 + $fraction;
    }

    private static function runtime(): void
    {
        if (PHP_INT_SIZE !== 8) { throw new \RuntimeException('Security protobuf requires 64-bit PHP'); }
    }

    public static function context(array $resource): Proto\ExportContext
    {
        return new Proto\ExportContext([
            'producer' => new Proto\ProducerInfo(['language' => 'php', 'language_version' => PHP_VERSION,
                'implementation' => 'beacon-php', 'implementation_version' => Version::VERSION]),
            'resource' => new Proto\Resource(['attributes' => self::attributes($resource)]),
            'scope' => new Proto\InstrumentationScope(['name' => 'io.beacon.security', 'version' => Version::VERSION]),
        ]);
    }

    private static function attributes(array $attributes): array
    {
        $result = [];
        foreach ($attributes as $key => $value) {
            if (preg_match('/^process\.(command|command_line|command_args|owner)$|api[._-]?key|token|secret|password|authorization|credential/i', (string) $key)) {
                continue;
            }
            $result[] = new Proto\KeyValue(['key' => (string) $key, 'value' => self::value($value)]);
        }
        return $result;
    }

    private static function value(mixed $value): Proto\AttributeValue
    {
        $result = new Proto\AttributeValue();
        if (is_string($value)) {
            $result->setStringValue(preg_match('~://\S*[?@]~', $value) ? '[REDACTED]' : $value);
        }
        elseif (is_bool($value)) { $result->setBoolValue($value); }
        elseif (is_int($value)) { $result->setIntValue($value); }
        elseif (is_float($value) && is_finite($value)) { $result->setDoubleValue($value); }
        elseif (is_array($value)) {
            if (array_is_list($value)) { $result->setArrayValue(new Proto\ArrayValue(['values' => array_map(self::value(...), $value)])); }
            else { $result->setKvlistValue(new Proto\KeyValueList(['values' => self::attributes($value)])); }
        } elseif ($value !== null) { throw new \InvalidArgumentException('Unsupported Resource value'); }
        return $result;
    }

    public static function finding(array $event): Proto\Finding
    {
        $attack = array_key_exists('attack_evidence', $event) ? $event['attack_evidence'] : ['status' => 'unknown', 'reason' => 'analysis_unavailable'];
        if (!is_array($attack) || !is_string($attack['status'] ?? null)
            || !in_array($attack['status'], ['unknown', 'no_evidence', 'suspected'], true)
            || (array_key_exists('reason', $attack) && !is_string($attack['reason']))) {
            throw new \InvalidArgumentException('Invalid attack evidence');
        }
        $finding = new Proto\Finding(['event_id' => $event['occurrence_id'],
            'time_unix_nano' => self::timestamp($event['observed_at']), 'instance_id' => $event['instance_id'],
            'finding_id' => $event['finding_id'], 'fingerprint_version' => $event['fingerprint_version'],
            'rule' => $event['rule'], 'precision' => $event['precision'] ?? '',
            'attack_evidence' => new Proto\AttackEvidence($attack),
            'sink' => new Proto\SinkContext($event['sink'] ?? []),
            'coverage' => new Proto\Coverage(array_intersect_key($event, array_flip([
                'evidence_sampled', 'evidence_sample_reason', 'collection_complete', 'coverage_gaps', 'truncated', 'truncation_reason',
            ]))),
        ]);
        if (isset($event['request'])) { $finding->setRequest(new Proto\RequestContext(array_filter($event['request'], static fn (mixed $v): bool => $v !== null))); }
        if (isset($event['component'])) {
            $component = $event['component'];
            if (isset($component['hash'])) { $component['identity_hash'] = $component['hash']; unset($component['hash']); }
            $finding->setComponent(new Proto\Component(SnapshotHash::component($component)));
        }
        if (isset($event['trace_id'])) {
            $finding->setTrace(new Proto\TraceContext(array_intersect_key($event, array_flip(['trace_id', 'span_id', 'trace_flags']))));
        }
        $evidence = [];
        foreach (['sources' => Proto\Source::class, 'propagation' => Proto\Propagation::class, 'ranges' => Proto\EvidenceRange::class] as $key => $class) {
            $evidence[$key] = array_map(static fn (array $v): Message => new $class(array_filter($v, static fn (mixed $v): bool => $v !== null)), $event[$key] ?? []);
        }
        $evidence['stack'] = $event['stack'] ?? [];
        $finding->setEvidence(new Proto\Evidence($evidence));
        self::validateFinding($finding);
        return $finding;
    }

    public static function validateFinding(Proto\Finding $finding): void
    {
        if ($finding->getEventId() === '' || $finding->getTimeUnixNano() <= 0 || $finding->getInstanceId() === ''
            || $finding->getFindingId() === '' || $finding->getFingerprintVersion() !== 1 || $finding->getRule() === ''
            || !$finding->hasAttackEvidence() || !$finding->hasSink() || !$finding->hasCoverage()
            || !in_array($finding->getAttackEvidence()->getStatus(), ['unknown', 'no_evidence', 'suspected'], true)
            || !preg_match('/\A[a-zA-Z0-9_.:-]{0,128}\z/D', $finding->getAttackEvidence()->getReason())) {
            throw new \InvalidArgumentException('Invalid Security finding');
        }
        if ($finding->hasTrace()) {
            $trace = $finding->getTrace();
            if (!preg_match('/\A[0-9a-f]{32}\z/D', $trace->getTraceId()) || $trace->getTraceId() === str_repeat('0', 32)
                || !preg_match('/\A[0-9a-f]{16}\z/D', $trace->getSpanId()) || $trace->getSpanId() === str_repeat('0', 16)
                || $trace->getTraceFlags() > 255) { throw new \InvalidArgumentException('Invalid invocation context'); }
        }
        if ($finding->hasComponent()) { SnapshotHash::component($finding->getComponent()); }
        if ($finding->hasEvidence()) {
            foreach ($finding->getEvidence()->getRanges() as $range) {
                if (!in_array($range->getUnit(), ['byte', 'unicode_code_point', 'utf16_code_unit'], true)
                    || $range->getStart() < 0 || ($range->hasEnd() && $range->getEnd() < $range->getStart())) {
                    throw new \InvalidArgumentException('Invalid evidence range');
                }
            }
        }
    }

    public static function validateSnapshot(Proto\SbomSnapshot $snapshot): void
    {
        if ($snapshot->getEventId() === '' || $snapshot->getCollectionId() === '' || $snapshot->getInstanceId() === ''
            || $snapshot->getTimeUnixNano() <= 0 || !preg_match('/\A[0-9a-f]{64}\z/D', $snapshot->getSnapshotHash())
            || $snapshot->hasPartIndex() !== $snapshot->hasPartCount()
            || ($snapshot->hasPartCount() && ($snapshot->getPartCount() < 2 || $snapshot->getPartIndex() >= $snapshot->getPartCount()))
            || ($snapshot->hasStartedAtUnixNano() && $snapshot->getStartedAtUnixNano() <= 0)
            || ($snapshot->hasUptimeMs() && $snapshot->getUptimeMs() < 0)) {
            throw new \InvalidArgumentException('Invalid Security snapshot');
        }
        $hash = SnapshotHash::digest($snapshot->getDependencies());
        if (!$snapshot->hasPartCount() && $hash !== $snapshot->getSnapshotHash()) { throw new \InvalidArgumentException('Invalid inventory hash'); }
    }

    public static function validateRequest(Proto\ExportFindingsRequest|Proto\PublishSbomRequest $request): void
    {
        if (!$request->hasContext() || !$request->getContext()->hasResource()) { throw new \InvalidArgumentException('Missing Resource'); }
        if ($request instanceof Proto\ExportFindingsRequest) {
            if (count($request->getFindings()) === 0) { throw new \InvalidArgumentException('Empty finding batch'); }
            $instance = null;
            $ids = [];
            foreach ($request->getFindings() as $finding) {
                self::validateFinding($finding);
                $instance ??= $finding->getInstanceId();
                if ($instance !== $finding->getInstanceId() || isset($ids[$finding->getEventId()])) { throw new \InvalidArgumentException('Mixed or duplicate finding batch'); }
                $ids[$finding->getEventId()] = true;
            }
        } else {
            if (!$request->hasSnapshot()) { throw new \InvalidArgumentException('Missing snapshot'); }
            self::validateSnapshot($request->getSnapshot());
        }
    }

    /** @return array{retry: list<string>, failed: list<string>, accepted: list<string>, delay: int} */
    public static function partial(Proto\ExportFindingsResponse|Proto\PublishSbomResponse $response, array $ids): array
    {
        $retry = $failed = $seen = [];
        $delay = 0;
        if ($response->hasPartialSuccess()) {
            $partial = $response->getPartialSuccess();
            if ($partial->getRejectedEvents() !== count($partial->getRejected()) || $partial->getRetryAfterMs() < 0) { throw new \UnexpectedValueException('Invalid PartialSuccess'); }
            $delay = (int) min($partial->getRetryAfterMs(), PHP_INT_MAX);
            foreach ($partial->getRejected() as $rejected) {
                $id = $rejected->getEventId();
                if (!in_array($id, $ids, true) || isset($seen[$id])) { throw new \UnexpectedValueException('Invalid rejection membership'); }
                $seen[$id] = true;
                if ($rejected->getRetryable()) { $retry[] = $id; } else { $failed[] = $id; }
            }
        }
        return ['retry' => $retry, 'failed' => $failed, 'accepted' => array_values(array_diff($ids, array_keys($seen))), 'delay' => $delay];
    }
}
