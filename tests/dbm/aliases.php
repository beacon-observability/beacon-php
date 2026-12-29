<?php

declare(strict_types=1);

use Beacon\PHP\Trace\DatabaseAliases;
use Beacon\PHP\Trace\DatabaseAliasProcessor;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

function expectAlias(bool $ok, string $name): void
{
    if (!$ok) { throw new RuntimeException($name); }
}

// beacon-spec@60a7141df8b00731bedee493f7daf7fb2c29b5e1/test-vectors/trace-db-service-mapping.json
$vectors = json_decode(file_get_contents(__DIR__ . '/trace-db-service-mapping.json'), true, flags: JSON_THROW_ON_ERROR);
expectAlias(count($vectors['system_aliases']) === 17 && count($vectors['cases']) === 22, 'vector counts');
foreach ($vectors['system_aliases'] as $from => $to) {
    $input = "\v" . strtoupper($from) . "\f";
    expectAlias(DatabaseAliases::system($input) === $to
        && DatabaseAliases::parse("$input=Target")->resolve($to) === 'Target'
        && DatabaseAliases::parse("$to=Target")->resolve($input) === 'Target', $from);
}

$cases = $vectors['cases'];
$supported = ['pdo', 'mysqli', 'mongodb', 'doctrine', 'postgresql', 'laravel.query', 'laravel.redis'];
$excluded = ['pdo.extra', 'laravel', 'laravel.http.client', 'laravel.queue', 'laravel.redis.extra', 'doctrine.extra'];
foreach (array_merge($supported, $excluded) as $component) {
    $cases[] = [
        'name' => "Late system and explicit alias ($component)", 'config' => 'postgres=Orders DB',
        'supported' => true, 'component' => $component, 'span_kind' => 'CLIENT',
        'attributes' => ['db.system.name' => 'Postgres', 'db.system.alias' => 'manual'],
        'expected' => ['attributes' => in_array($component, $excluded, true) ? [] : ['db.system.alias' => 'Orders DB']],
    ];
}
foreach ($cases as $case) {
    $mapping = DatabaseAliases::parse($case['config'], static function () {});
    $exporter = new InMemoryExporter();
    $provider = new TracerProvider([new SimpleSpanProcessor($exporter), new DatabaseAliasProcessor($mapping)]);
    $scope = $case['supported'] ? 'io.opentelemetry.contrib.php.' . ($case['component'] ?? 'pdo') : 'custom.pdo';
    $span = $provider->getTracer($scope)->spanBuilder('query')
        ->setSpanKind(constant(SpanKind::class . '::KIND_' . $case['span_kind']))->startSpan();
    $span->setAttributes($case['attributes']);
    $original = $span->toSpanData()->getAttributes()->toArray();
    $span->end();
    $data = $exporter->getSpans()[0];
    expectAlias($data->getAttributes()->toArray() === array_replace($original, $case['expected']['attributes'])
        && $data->getContext() === $span->getContext(), $case['name']);
    $provider->shutdown();
}

$warnings = [];
$warn = static function (string $message) use (&$warnings): void { $warnings[] = $message; };
foreach ([null, " \t\r\n\v\f", ', ,'] as $empty) {
    expectAlias(DatabaseAliases::parse($empty, $warn)->isEmpty() && !$warnings, 'empty config');
}
$mapping = DatabaseAliases::parse("1bad=PRIVATE,bad=foo\x7f,postgres=x,POSTGRESQL=y,postgres=x,ok=0", $warn);
expectAlias(count($warnings) === 1 && $warnings[0] === 'Beacon: ignored invalid or conflicting database aliases'
    && $mapping->resolve('postgres') === null && $mapping->resolve('ok') === '0', 'redacted single warning');
echo "Passed 22 database alias vectors, 17 system aliases and SDK boundary checks.\n";
