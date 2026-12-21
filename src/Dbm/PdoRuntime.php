<?php

declare(strict_types=1);

namespace Beacon\PHP\Dbm;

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
    private array $aliases = [];

    private function __construct(private readonly Config $config, private readonly bool $tracing)
    {
        $this->connections = new WeakMap();
        $this->statements = new WeakMap();
        $this->calls = new WeakMap();
    }

    public static function beforeInstrumentation(bool $tracing): ?self
    {
        $config = Config::parse([
            'BEACON_DBM_PROPAGATION_MODE' => getenv('BEACON_DBM_PROPAGATION_MODE'),
            'BEACON_DBM_ALWAYS_APPEND_SQL_COMMENT' => getenv('BEACON_DBM_ALWAYS_APPEND_SQL_COMMENT'),
        ], [
            'beacon.dbm.propagation.mode' => get_cfg_var('beacon.dbm.propagation.mode'),
            'beacon.dbm.always-append-sql-comment' => get_cfg_var('beacon.dbm.always-append-sql-comment'),
        ]);
        if ($config->mode === 'disabled' || !extension_loaded('opentelemetry') || !extension_loaded('pdo')) { return null; }
        $runtime = new self($config, $tracing);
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
        $this->loadAliases((string) getenv('BEACON_SERVICE_MAPPING'));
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

    private function loadAliases(string $mapping): void
    {
        $invalid = false;
        foreach (explode(',', $mapping) as $item) {
            if (trim($item, Config::SPACE) === '') { continue; }
            [$system, $alias] = array_pad(explode('=', $item, 2), 2, '');
            $system = Propagation::system($system);
            $alias = trim($alias, Config::SPACE);
            if (!preg_match('/^[a-z][a-z0-9._-]*$/D', $system) || $alias === '' || preg_match('/[=\x00-\x1f\x7f]/', $alias)) {
                $invalid = true;
                continue;
            }
            if (array_key_exists($system, $this->aliases) && $this->aliases[$system] !== $alias) {
                $invalid = true;
                $alias = null;
            }
            $this->aliases[$system] = $alias;
        }
        if ($invalid) { error_log('Beacon DBM: ignored invalid or conflicting database aliases'); }
    }

    private function connect(PDO $pdo, mixed $dsn): void
    {
        // Never parse arbitrary DSNs or credentials as telemetry. Only plain host/dbname tokens qualify.
        if (!is_string($dsn) || !preg_match('/^(pgsql|mysql):/', $dsn, $match)) { return; }
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== $match[1]) { return; }
        $system = $match[1] === 'pgsql' ? 'postgresql' : 'mysql';
        // mysqlnd exposes the server handshake version locally.
        if ($system === 'mysql' && stripos((string) $pdo->getAttribute(PDO::ATTR_SERVER_VERSION), 'mariadb') !== false) {
            $system = 'mariadb';
        }
        $fields = ['db.system.name' => $system, 'db.system.alias' => $this->aliases[$system] ?? null];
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
            $this->statements[$result] = [$original, $this->connections[$pdo]['db.system.alias']];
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
                    if (isset($fields['db.system.alias'])) { $span->setAttribute('db.system.alias', $fields['db.system.alias']); }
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
        [$original, $alias] = $this->statements[$statement];
        if ($alias !== null) { $span->setAttribute('db.system.alias', $alias); }
        // The optional linked-statement attribute comes from the annotated queryString.
        if ($span->getAttribute('db.query.text') !== null) {
            $span->setAttribute('db.query.text', mb_convert_encoding($original, 'UTF-8'));
        }
    }
}
