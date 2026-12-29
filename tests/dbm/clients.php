<?php

declare(strict_types=1);

use Doctrine\DBAL\DriverManager;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\PostgresConnection;
use Illuminate\Events\Dispatcher;
use Illuminate\Redis\Connections\PredisConnection;
use Illuminate\Redis\Events\CommandExecuted;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\Context;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\Contrib\Instrumentation\Laravel\Watchers\QueryWatcher;
use OpenTelemetry\Contrib\Instrumentation\Laravel\Watchers\RedisCommand\RedisCommandWatcher;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Trace\ExtendedSpanProcessorInterface;
use OpenTelemetry\SDK\Trace\IdGeneratorInterface;
use OpenTelemetry\SDK\Trace\ReadWriteSpanInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\NoopSpanProcessor;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;

function verifyClient(bool $ok, string $message): void
{
    if (!$ok) { throw new RuntimeException($message); }
}

[, $autoload, $component, $hit, $miss] = $argv;
require $autoload;
[$system, $name] = match ($component) {
    'postgresql' => ['postgresql', 'pg_query'],
    'doctrine' => ['postgresql', 'Doctrine\DBAL\Driver::connect'],
    'laravel.query' => ['postgresql', 'sql SELECT'],
    'laravel.redis' => ['redis', 'INCR'],
    'pdo' => ['postgresql', 'PDO::query'],
    'mysqli' => ['mysql', 'mysqli::query'],
    'mongodb' => ['mongodb', 'MongoDB ping'],
};

// The PHP distribution has no built-in endpoint resolver. Supply an independent
// endpoint rule and record the SDK snapshot immediately before alias processing.
$peer = new class extends NoopSpanProcessor implements ExtendedSpanProcessorInterface {
    public array $before = [];

    public function onEnding(ReadWriteSpanInterface $span): void
    {
        if ($span->getAttribute('server.address') === '127.0.0.1') {
            $span->setAttribute('peer.service', 'billing-db');
        }
        $this->before[$span->getContext()->getSpanId()] = $span->toSpanData();
    }
};
$ids = new class implements IdGeneratorInterface {
    private int $next = 1;
    public function generateTraceId(): string { return str_repeat('a', 32); }
    public function generateSpanId(): string { return sprintf('%016x', $this->next++); }
};
$exporter = new InMemoryExporter();
$resource = ResourceInfo::create(Attributes::create(['service.name' => 'client-test']));
$provider = new TracerProvider([$peer, new SimpleSpanProcessor($exporter)], resource: $resource, idGenerator: $ids);
$scope = Configurator::create()->withTracerProvider($provider)->activate();
$parent = $provider->getTracer('test')->spanBuilder('parent')->startSpan();
$active = $parent->activate();
// Wire the official watchers to actual Laravel client events, independently
// of the application's service providers and optional SPI discovery.
$events = new Dispatcher();
$context = new Context($provider);
$events->listen(QueryExecuted::class, [new QueryWatcher($context), 'recordQuery']);
$events->listen(CommandExecuted::class, [new RedisCommandWatcher($context), 'recordRedisCommand']);
foreach (['127.0.0.1' => (int) $hit, '127.0.0.2' => (int) $miss] as $host => $port) {
    if ($component === 'laravel.query') {
        $client = new PostgresConnection(new PDO("pgsql:host=$host;port=$port;dbname=postgres", 'postgres', 'dbm-test'),
            'postgres', '', ['driver' => 'pgsql', 'host' => $host, 'port' => $port]);
        $client->setEventDispatcher($events);
    } elseif ($component === 'laravel.redis') {
        $client = new PredisConnection(new Predis\Client(['host' => $host, 'port' => $port, 'database' => 0]));
        $client->setEventDispatcher($events);
    }
    $result = match ($component) {
        'postgresql' => pg_fetch_result(pg_query(pg_connect("host=$host port=$port dbname=postgres user=postgres password=dbm-test"), 'SELECT 1'), 0, 0),
        'doctrine' => DriverManager::getConnection(['driver' => 'pdo_pgsql', 'host' => $host, 'port' => $port,
            'dbname' => 'postgres', 'user' => 'postgres', 'password' => 'dbm-test'])->fetchOne('SELECT 1'),
        'laravel.query' => $client->selectOne('SELECT 1 AS value')->value,
        'laravel.redis' => $client->incr(bin2hex(random_bytes(8))),
        'pdo' => (new PDO("pgsql:host=$host;port=$port;dbname=postgres", 'postgres', 'dbm-test'))->query('SELECT 1')->fetchColumn(),
        'mysqli' => (new mysqli($host, 'root', 'dbm-test', 'mysql', $port))->query('SELECT 1')->fetch_row()[0],
        'mongodb' => (new MongoDB\Client("mongodb://$host:$port/?directConnection=true"))->selectDatabase('test')
            ->command(['ping' => 1])->toArray()[0]->ok,
    };
    verifyClient((int) $result === 1, 'client result');
}
$active->detach();
$parent->end();
$scope->detach();
$rows = [];
$unmappedQueries = 0;
foreach ($exporter->getSpans() as $span) {
    if ($component === 'doctrine' && $span->getInstrumentationScope()->getName() === 'io.opentelemetry.contrib.php.doctrine'
        && $span->getAttributes()->get('db.query.text') === 'SELECT 1') {
        verifyClient($span->getAttributes()->get('db.system.name') === null
            && $span->getAttributes()->get('db.system.alias') === null, 'Doctrine query without a system');
        ++$unmappedQueries;
    }
    if ($span->getName() !== $name) { continue; }
    $before = $peer->before[$span->getSpanId()];
    $attributes = $span->getAttributes()->toArray();
    $expected = $before->getAttributes()->toArray();
    if (getenv('BEACON_SERVICE_MAPPING') !== false) { $expected['db.system.alias'] = 'Orders DB'; }
    verifyClient($span->getInstrumentationScope()->getName() === 'io.opentelemetry.contrib.php.' . $component
        && $span->getKind() === SpanKind::KIND_CLIENT && $attributes === $expected
        && $span->getName() === $before->getName() && $span->getResource() === $resource
        && $span->getContext() === $before->getContext() && $span->getParentContext() === $parent->getContext(),
        "$component export changed");
    $first = !$rows;
    verifyClient($attributes['db.system.name'] === $system
        && $attributes['server.address'] === ($first ? '127.0.0.1' : '127.0.0.2')
        && ($component === 'laravel.redis' || (int) $attributes['server.port'] === (int) ($first ? $hit : $miss))
        && ($attributes['peer.service'] ?? null) === ($first ? 'billing-db' : null), "$component endpoint");
    // MongoDB command IDs and session data vary by process. Compare those to
    // the live snapshot above, and stable identity fields across both runs.
    $rows[] = [$span->getName(), $resource->getAttributes()->toArray(), $span->getTraceId(), $span->getSpanId(),
        $span->getParentSpanId(), $span->getContext()->getTraceFlags(), (string) $span->getContext()->getTraceState(),
        array_intersect_key($attributes, array_flip(['db.system.name', 'db.system', 'db.namespace',
            'server.address', 'server.port', 'peer.service', 'network.peer.address', 'network.peer.port']))];
}
if ($component === 'doctrine') { verifyClient($unmappedQueries === 2, 'expected two Doctrine queries'); }
verifyClient(count($rows) === 2, "$component expected two exported calls");
echo json_encode($rows, JSON_THROW_ON_ERROR), "\n";
