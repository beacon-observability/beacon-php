<?php

declare(strict_types=1);

namespace Beacon\PHP\Dbm;

use Beacon\PHP\Trace\DatabaseAliases;
use Fiber;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\SDK\Resource\Detectors\Composite;
use OpenTelemetry\SDK\Resource\Detectors\Environment;
use OpenTelemetry\SDK\Resource\Detectors\Service;
use OpenTelemetry\SDK\Trace\NonRecordingSpan;
use OpenTelemetry\SDK\Trace\ReadableSpanInterface;
use PDO;
use PDOStatement;
use WeakMap;
use function OpenTelemetry\Instrumentation\hook;

/** Only for the isolated runtime, where we control registration around auto-pdo. */
final class PdoRuntime
{
    private const METHODS = ['query', 'exec', 'prepare'];
    private WeakMap $connections;
    private WeakMap $statements;
    private WeakMap $calls;
    private array $resource;

    private function __construct(private readonly Config $config, private readonly bool $tracing, private readonly DatabaseAliases $aliases)
    {
        $this->connections = new WeakMap();
        $this->statements = new WeakMap();
        $this->calls = new WeakMap();
    }

    public static function beforeInstrumentation(bool $tracing, DatabaseAliases $aliases): ?self
    {
        $config = Config::parse([
            'BEACON_DBM_PROPAGATION_MODE' => getenv('BEACON_DBM_PROPAGATION_MODE'),
            'BEACON_DBM_ALWAYS_APPEND_SQL_COMMENT' => getenv('BEACON_DBM_ALWAYS_APPEND_SQL_COMMENT'),
        ]);
        if ($config->mode === 'disabled' || !extension_loaded('opentelemetry') || !extension_loaded('pdo')) { return null; }
        $runtime = new self($config, $tracing, $aliases);
        foreach (self::METHODS as $method) {
            hook(PDO::class, $method, $runtime->capture(...), $runtime->finish(...));
        }
        return $runtime;
    }

    public function afterInstrumentation(): void
    {
        $resource = (new Composite([new Environment(), new Service()]))->getResource()->getAttributes()->toArray();
        $this->resource = array_intersect_key($resource, array_flip([
            'service.name', 'service.version', 'deployment.environment.name', 'deployment.environment',
        ]));
        hook(PDO::class, '__construct', post: function (PDO $pdo, array $args, mixed $result, ?\Throwable $error): void {
            if (!$error) { $this->connect($pdo, $args[0] ?? null); }
        });
        if (method_exists(PDO::class, 'connect')) {
            hook(PDO::class, 'connect', post: function (mixed $object, array $args, mixed $result): void {
                if ($result instanceof PDO) { $this->connect($result, $args[0] ?? null); }
            });
        }
        foreach (self::METHODS as $method) {
            hook(PDO::class, $method, $this->rewrite(...));
        }
        foreach (['execute', 'fetchAll'] as $method) {
            hook(PDOStatement::class, $method, $this->linked(...));
        }
    }

    private function connect(PDO $pdo, mixed $dsn): void
    {
        // Never parse arbitrary DSNs or credentials as telemetry. Only plain host/dbname tokens qualify.
        if (!is_string($dsn) || !preg_match('/^(pgsql|mysql):/', $dsn, $match)) { return; }
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== $match[1]) { return; }
        $system = $match[1] === 'pgsql' ? 'postgresql' : 'mysql';
        // auto-pdo reports mysql for both servers. Keep the alias keyed by the emitted driver.
        $alias = $this->aliases->resolve($system);
        // mysqlnd exposes the server handshake version locally.
        if ($system === 'mysql' && stripos((string) $pdo->getAttribute(PDO::ATTR_SERVER_VERSION), 'mariadb') !== false) {
            $system = 'mariadb';
        }
        $fields = ['db.system.name' => $system, 'db.system.alias' => $alias];
        foreach (explode(';', substr($dsn, strlen($match[0]))) as $part) {
            if (preg_match('/^(host|dbname)=([a-zA-Z0-9_.:-]+)$/D', $part, $value)) {
                $fields[$value[1] === 'host' ? 'server.address' : 'db.namespace'] = $value[2];
            }
        }
        $this->connections[$pdo] = $fields + $this->resource;
    }

    private function capture(PDO $pdo, array $args): void
    {
        $key = Fiber::getCurrent() ?? $this;
        $this->calls[$key] ??= [];
        $this->calls[$key][] = [$args[0] ?? null, $this->tracing ? Span::getCurrent()->getContext()->getSpanId() : null];
    }

    private function finish(PDO $pdo, array $args, mixed $result): void
    {
        $key = Fiber::getCurrent() ?? $this;
        [$original] = array_pop($this->calls[$key]);
        if ($result instanceof PDOStatement && is_string($original) && $result->queryString !== $original && isset($this->connections[$pdo])) {
            $this->statements[$result] = $original;
        }
    }

    private function rewrite(PDO $pdo, array $args, string $class, string $method): array
    {
        $fields = $this->connections[$pdo] ?? null;
        if (!$fields) { return []; }
        $stack = $this->calls[Fiber::getCurrent() ?? $this];
        [$sql, $parentId] = $stack[array_key_last($stack)];
        if (!is_string($sql) || $sql !== ($args[0] ?? null)) { return []; }
        $traceparent = null;
        if ($this->tracing) {
            $span = Span::getCurrent();
            $context = $span->getContext();
            // auto-pdo creates CLIENT spans between capture and rewrite. Dropped spans
            // have no readable kind. A no-op or suppressed span can reuse the parent ID.
            if ($context->isValid() && $context->getSpanId() !== $parentId && !$context->isRemote()) {
                if ($span instanceof ReadableSpanInterface) {
                    if (!$this->isPdoSpan($span, 'PDO::' . $method)) { return []; }
                } elseif (!$span instanceof NonRecordingSpan) {
                    return [];
                }
                $traceparent = sprintf('00-%s-%s-%02x', $context->getTraceId(), $context->getSpanId(), $context->getTraceFlags());
            }
        }
        $wire = Propagation::inject($this->config, $sql, $fields, true, $method === 'prepare',
            $traceparent === null ? null : 'CLIENT', $traceparent);
        return $wire === $sql ? [] : [0 => $wire];
    }

    private function isPdoSpan(ReadableSpanInterface $span, string $name): bool
    {
        return $span->getKind() === SpanKind::KIND_CLIENT && $span->getName() === $name
            && $span->getInstrumentationScope()->getName() === 'io.opentelemetry.contrib.php.pdo';
    }

    private function linked(PDOStatement $statement, array $args, string $class, string $method): void
    {
        if (!$this->tracing || !isset($this->statements[$statement])) { return; }
        $span = Span::getCurrent();
        if (!$span instanceof ReadableSpanInterface || !$this->isPdoSpan($span, 'PDOStatement::' . $method)) { return; }
        $original = $this->statements[$statement];
        // The optional linked-statement attribute comes from the annotated queryString.
        if ($span->getAttribute('db.query.text') !== null) {
            $span->setAttribute('db.query.text', mb_convert_encoding($original, 'UTF-8'));
        }
    }
}
