<?php

declare(strict_types=1);

use Beacon\PHP\Security\Events;
use Beacon\PHP\Security\ExporterConfig;
use Beacon\PHP\Security\SnapshotHash;
use Beacon\PHP\Security\Wire;
use Beacon\Security\V1 as Proto;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\API\Logs\LoggerInterface;
use OpenTelemetry\API\Logs\LoggerProviderInterface;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;

require __DIR__ . '/HttpFixture.php';

$logs = new class implements LoggerProviderInterface {
    public function getLogger(string $name, ?string $version = null, ?string $schemaUrl = null, iterable $attributes = []): LoggerInterface
    {
        throw new RuntimeException('Security touched application Logs provider');
    }
};
$exporter = new InMemoryExporter();
$resource = ResourceInfo::create(Attributes::create(['service.name' => 'custom-sdk-service', 'int' => 42, 'bool' => true,
    'array' => [1, 0, 2], 'process.command' => 'SECRET_CMD', 'process.owner' => 'SECRET_OWNER',
    'apiKey' => 'SECRET_API', 'links' => ['https://example.invalid/?token=SECRET_URL'], 'process.command_line' => 'SECRET_COMMAND', 'process.command_args' => ['SECRET_ARG']]));
$traces = TracerProvider::builder()->setResource($resource)->addSpanProcessor(new SimpleSpanProcessor($exporter))->build();
$scope = Configurator::create()->withLoggerProvider($logs)->withTracerProvider($traces)->activate();
putenv('OTEL_LOGS_EXPORTER=none');

peer(['sbom' => [['delay_headers' => 1.5]]], static function (ExporterConfig $config, string $path) use ($resource, $traces, $exporter): void {
    $config->timeout = 2000;
    $events = new Events($resource, $config);
    $events->inventory([['name' => 'a', 'version' => '']], [], 1);
    $span = $traces->getTracer('application')->spanBuilder('invocation')->startSpan();
    $payload = finding() + ['trace_id' => $span->getContext()->getTraceId(), 'span_id' => $span->getContext()->getSpanId(), 'trace_flags' => $span->getContext()->getTraceFlags()];
    $events->emit('beacon.security.finding', $payload);
    $started = microtime(true);
    do { $events->progress(true); usleep(1000); } while ($events->diagnostics()['findings']['accepted'] === 0 && microtime(true) - $started < 0.5);
    insist($events->diagnostics()['findings']['accepted'] === 1, 'Stalled SBOM must not delay findings');
    $events->cancel();
    $span->end();
    insist(count($exporter->getSpans()) === 1, 'Application Trace continues with Logs disabled');
    $records = capture($path);
    insist(count($records) === 2, 'Both dedicated routes reached');
    foreach ($records as $record) {
        insist(!str_contains(base64_decode($record['body']), 'SECRET_'), 'No command-line credentials in either signal');
        $request = str_contains($record['path'], '/sbom/') ? new Proto\PublishSbomRequest() : new Proto\ExportFindingsRequest();
        $request->mergeFromString(base64_decode($record['body']));
        Wire::validateRequest($request);
        insist($request->getContext()->getResource()->getAttributes()[0]->getValue()->getStringValue() === 'custom-sdk-service', 'Actual programmatic SDK Resource');
        if ($request instanceof Proto\ExportFindingsRequest) {
            insist($request->getFindings()[0]->getTrace()->getSpanId() === $span->getContext()->getSpanId(), 'Invocation span preserved');
        }
    }
    insist($resource->getAttributes()->get('process.command_line') === 'SECRET_COMMAND', 'Original SDK Resource unchanged');
});

foreach (['none', 'gzip'] as $compression) {
    peer(['findings' => [['gzip' => true]]], static function (ExporterConfig $config, string $path) use ($compression): void {
        $config->compression = $compression;
        $config->headers = ExporterConfig::parseHeaders('Authorization=Bearer%20token+literal%2B,x-extra=a%2Cb%3Dc');
        $events = new Events(['service.name' => 'http'], $config);
        $events->emit('beacon.security.finding', finding());
        $events->shutdown();
        $records = capture($path);
        insist(count($records) === 1 && $events->diagnostics()['findings']['accepted'] === 1, 'Real compressed request/response acceptance');
        $headers = array_change_key_case($records[0]['headers']);
        insist($headers['authorization'] === 'Bearer token+literal+' && $headers['x-extra'] === 'a,b=c', 'First equals and percent decoding without form decoding');
        insist(($headers['content-encoding'] ?? 'none') === $compression && str_starts_with($headers['user-agent'], 'beacon-php/'), 'HTTP controlled headers');
    });
}
foreach ([429, 503] as $status) {
    peer(['findings' => [['status' => $status, 'retry_after' => '0'], ['status' => $status, 'retry_after' => '0'], []]], static function (ExporterConfig $config, string $path): void {
        $config->attempts = 3;
        $events = new Events([], $config);
        $events->emit('beacon.security.finding', finding());
        $events->shutdown();
        $records = capture($path);
        insist(count($records) === 3 && $events->diagnostics()['findings']['attempted'] === 3 && $events->diagnostics()['findings']['accepted'] === 1, 'No hidden retry; actual request count: ' . count($records) . ' / ' . json_encode($events->diagnostics()));
        insist(count(array_unique(array_column($records, 'body'))) === 1, 'Retries preserve full content');
    });
}
$partial = new Proto\ExportFindingsResponse(['partial_success' => new Proto\PartialSuccess(['rejected_events' => 1,
    'rejected' => [new Proto\RejectedEvent(['event_id' => 'b', 'retryable' => true])]])]);
peer(['findings' => [['body' => base64_encode($partial->serializeToString())], []]], static function (ExporterConfig $config, string $path): void {
    $events = new Events([], $config);
    foreach (['a', 'b'] as $id) { $events->emit('beacon.security.finding', finding($id)); }
    $events->shutdown();
    $records = capture($path);
    insist(count($records) === 2 && $events->diagnostics()['findings']['accepted'] === 2, 'Partial acceptance and retry');
    $first = new Proto\ExportFindingsRequest(); $first->mergeFromString(base64_decode($records[0]['body']));
    $second = new Proto\ExportFindingsRequest(); $second->mergeFromString(base64_decode($records[1]['body']));
    insist(count($second->getFindings()) === 1 && $first->getFindings()[1]->serializeToJsonString() === $second->getFindings()[0]->serializeToJsonString(), 'Only explicit retryable ID with stable content');
});
peer(['findings' => [['body' => base64_encode($partial->serializeToString()), 'retry_after' => '10']]], static function (ExporterConfig $config, string $path): void {
    $events = new Events([], $config);
    foreach (['a', 'b'] as $id) { $events->emit('beacon.security.finding', finding($id)); }
    $events->shutdown();
    insist(count(capture($path)) === 1 && $events->diagnostics()['findings']['accepted'] === 1 && $events->diagnostics()['findings']['dropped'] === 1, 'HTTP200 PartialSuccess also honors HTTP Retry-After');
});
foreach ([['status' => 302, 'location' => 'http://127.0.0.1:1'], ['content_type' => 'text/plain'], ['body' => base64_encode("\xff")], ['repeat' => 1100000], ['repeat' => 1100000, 'gzip' => true]] as $case => $response) {
    peer(['findings' => [$response]], static function (ExporterConfig $config, string $path) use ($case): void {
        $config->attempts = 1;
        $events = new Events([], $config);
        $events->emit('beacon.security.finding', finding());
        $events->shutdown();
        insist(count(capture($path)) === 1 && $events->diagnostics()['findings']['accepted'] === 0 && $events->diagnostics()['findings']['dropped'] === 1, 'Malformed/bounded response and redirect rejection case ' . $case . ': ' . count(capture($path)) . ' / ' . json_encode($events->diagnostics()));
    });
}
foreach ([['delay_headers' => 0.5], ['body' => base64_encode(str_repeat('x', 20)), 'trickle' => 0.05]] as $case => $response) {
    peer(['findings' => [$response]], static function (ExporterConfig $config, string $path) use ($case): void {
        $config->attempts = 1;
        $config->timeout = 80;
        $events = new Events([], $config);
        $events->emit('beacon.security.finding', finding());
        $start = microtime(true);
        $events->shutdown();
        insist(microtime(true) - $start < 0.3 && count(capture($path)) === 1, 'One absolute headers/body deadline');
        insist($events->diagnostics()['findings']['dropped'] === 1, 'Deadline loss counted once');
    });
}
foreach ([[1, '0'], [3, '60']] as [$attempts, $hint]) {
    peer(['findings' => [['status' => 413, 'retry_after' => $hint]]], static function (ExporterConfig $config, string $path) use ($attempts): void {
        $config->attempts = $attempts;
        $config->elapsed = 600;
        $events = new Events([], $config);
        foreach (['a', 'b'] as $id) { $events->emit('beacon.security.finding', finding($id)); }
        $events->shutdown();
        insist(count(capture($path)) === 1 && $events->diagnostics()['findings']['dropped'] === 2, '413 respects attempt and delay budgets');
    });
}
peer(['findings' => [['status' => 413], [], []]], static function (ExporterConfig $config, string $path): void {
    $events = new Events([], $config);
    foreach (['a', 'b'] as $id) { $events->emit('beacon.security.finding', finding($id)); }
    $events->shutdown();
    insist(count(capture($path)) === 3 && $events->diagnostics()['findings']['accepted'] === 2, 'Explicit 413 splits; quota does not');
});
peer(['findings' => [['status' => 503, 'retry_after' => '10']]], static function (ExporterConfig $config, string $path): void {
    $events = new Events([], $config);
    $events->emit('beacon.security.finding', finding());
    $start = microtime(true); $events->shutdown();
    insist(microtime(true) - $start < 0.3 && count(capture($path)) === 1 && $events->diagnostics()['findings']['dropped'] === 1, 'Retry-After beyond elapsed budget never sleeps or sends late');
    $events->shutdown();
    insist($events->diagnostics()['findings']['dropped'] === 1, 'Idempotent close counts loss once');
});
$scope->detach();
$traces->shutdown();
echo "Real HTTP routes, stalled-SBOM isolation, Logs independence, Resource/Trace, gzip, retry/split, bounded replies and deadlines passed.\n";
