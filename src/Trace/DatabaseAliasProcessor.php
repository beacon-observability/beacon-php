<?php

declare(strict_types=1);

namespace Beacon\PHP\Trace;

use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\SDK\Trace\ExtendedSpanProcessorInterface;
use OpenTelemetry\SDK\Trace\ReadWriteSpanInterface;
use OpenTelemetry\SDK\Trace\SpanProcessor\NoopSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use function OpenTelemetry\Instrumentation\hook;

final class DatabaseAliasProcessor extends NoopSpanProcessor implements ExtendedSpanProcessorInterface
{
    private const SCOPES = [
        'io.opentelemetry.contrib.php.pdo',
        'io.opentelemetry.contrib.php.mysqli',
        'io.opentelemetry.contrib.php.mongodb',
    ];

    public function __construct(private readonly DatabaseAliases $aliases) {}

    public static function register(DatabaseAliases $aliases): void
    {
        if ($aliases->isEmpty() || !extension_loaded('opentelemetry')) { return; }
        // Both SDK autoconfiguration and explicit builders pass processors here.
        // Append before construction so the SDK still owns sampling and export.
        hook(TracerProvider::class, '__construct', static function (TracerProvider $provider, array $args) use ($aliases): array {
            $processors = $args[0] ?? [];
            if (!is_array($processors)) { $processors = [$processors]; }
            $processors[] = new self($aliases);
            return [0 => $processors];
        });
    }

    public function onEnding(ReadWriteSpanInterface $span): void
    {
        // PDO and mysqli can set the system after startSpan(). onEnd is read-only.
        if ($span->getKind() !== SpanKind::KIND_CLIENT
            || !in_array($span->getInstrumentationScope()->getName(), self::SCOPES, true)) { return; }

        $alias = $this->aliases->resolve($span->getAttribute('db.system.name'), $span->getAttribute('db.system'));
        if ($alias !== null) { $span->setAttribute('db.system.alias', $alias); }
    }
}
