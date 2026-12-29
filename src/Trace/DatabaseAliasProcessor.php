<?php

declare(strict_types=1);

namespace Beacon\PHP\Trace;

use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\SDK\Trace\ExtendedSpanProcessorInterface;
use OpenTelemetry\SDK\Trace\ReadWriteSpanInterface;
use OpenTelemetry\SDK\Trace\Span;
use OpenTelemetry\SDK\Trace\SpanProcessor\NoopSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use function OpenTelemetry\Instrumentation\hook;

final class DatabaseAliasProcessor extends NoopSpanProcessor implements ExtendedSpanProcessorInterface
{
    private const SCOPES = [
        'io.opentelemetry.contrib.php.doctrine',
        'io.opentelemetry.contrib.php.laravel.query',
        'io.opentelemetry.contrib.php.laravel.redis',
        'io.opentelemetry.contrib.php.postgresql',
        'io.opentelemetry.contrib.php.pdo',
        'io.opentelemetry.contrib.php.mysqli',
        'io.opentelemetry.contrib.php.mongodb',
    ];

    public function __construct(private readonly DatabaseAliases $aliases) {}

    public static function register(DatabaseAliases $aliases): void
    {
        if ($aliases->isEmpty() || !extension_loaded('opentelemetry')) { return; }
        // Composer can start the SDK transaction before loading Beacon's files.
        // Its provider is already immutable. Run the same processor immediately
        // before Span::end freezes the attributes, without replacing the provider.
        if (class_exists(Span::class, false)) {
            $processor = new self($aliases);
            hook(Span::class, 'end', static function (Span $span) use ($processor): void {
                if ($span->isRecording()) { $processor->onEnding($span); }
            });
            return;
        }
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
