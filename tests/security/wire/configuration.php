<?php

declare(strict_types=1);

use Beacon\PHP\Security\Events;
use Beacon\PHP\Security\Contract;
use Beacon\PHP\Security\ExporterConfig;
use Beacon\PHP\Security\Delivery;
use Beacon\PHP\Security\SnapshotHash;
use Beacon\PHP\Security\Wire;
use Beacon\Security\V1 as Proto;

require __DIR__ . '/HttpFixture.php';

$config = new ExporterConfig();
insist($config->mode === 'none' && $config->compression === 'gzip' && $config->attempts === 5 && $config->elapsed === 30000
    && $config->timeout === 10000 && $config->maxEvents === 1000 && $config->maxBytes === 1048576 && $config->flushInterval === 5000, 'Canonical defaults');
putenv('OTEL_EXPORTER_OTLP_LOGS_ENDPOINT=http://127.0.0.1:1');
putenv('BEACON_SECURITY_EXPORTER_MODE=http');
insist((new ExporterConfig())->endpoints === ['findings' => null, 'sbom' => null], 'No Logs endpoint fallback');
putenv('BEACON_SECURITY_EXPORTER_ENDPOINT=https://example.com/base/');
$config = new ExporterConfig();
insist($config->endpoints['findings'] === 'https://example.com/base/v1/security/findings' && $config->endpoints['sbom'] === 'https://example.com/base/v1/security/sbom/snapshots', 'Base endpoint suffixes');
putenv('BEACON_SECURITY_FINDINGS_EXPORTER_ENDPOINT=https://receiver.example/custom');
putenv('BEACON_SECURITY_SBOM_EXPORTER_ENABLED=false');
$config = new ExporterConfig();
insist($config->endpoints['findings'] === 'https://receiver.example/custom' && $config->endpoints['sbom'] === null, 'Signal full override and enable gate');
putenv('BEACON_SECURITY_FINDINGS_EXPORTER_ENDPOINT=https://SECRET@invalid.example');
$config = new ExporterConfig();
insist($config->endpoints['findings'] === null && !str_contains(json_encode($config->errors), 'SECRET'), 'Malformed signal fails closed without credentials');
putenv('BEACON_SECURITY_FINDINGS_EXPORTER_ENDPOINT');
putenv('BEACON_SECURITY_SBOM_EXPORTER_ENABLED');
foreach (['HEADERS' => 'content-type=bad', 'COMPRESSION' => 'bad', 'TIMEOUT_MS' => '0', 'RETRY_MAX_ATTEMPTS' => 'bad', 'TLS_KEY_FILE' => 'SECRET_MISSING'] as $key => $value) {
    putenv('BEACON_SECURITY_EXPORTER_' . $key . '=' . $value);
    $config = new ExporterConfig();
    insist($config->endpoints === ['findings' => null, 'sbom' => null] && $config->errors === ['invalid_exporter_configuration'], 'Invalid global config fails closed');
    putenv('BEACON_SECURITY_EXPORTER_' . $key);
}
foreach (['user-agent=x', 'Content-Length=3', 'X-A=a%0D%0Ab', 'broken', "\rAuthorization=x", "x=\tvalue", 'a=x,A=y'] as $header) {
    try { ExporterConfig::parseHeaders($header); throw new RuntimeException('Invalid header accepted'); } catch (InvalidArgumentException) {}
}
putenv('BEACON_SECURITY_EXPORTER_MODE=grpc');
$config = new ExporterConfig();
insist($config->errors === ['grpc_unavailable'] && $config->endpoints === ['findings' => null, 'sbom' => null], 'Unavailable gRPC is lazy and fails closed without extension');
foreach (['BEACON_SECURITY_EXPORTER_MODE', 'BEACON_SECURITY_EXPORTER_ENDPOINT', 'OTEL_EXPORTER_OTLP_LOGS_ENDPOINT'] as $key) { putenv($key); }

// Queues retain cloned messages; reserved capacity prefers suspected findings.
$config = new ExporterConfig(); $config->mode = 'http'; $config->endpoints['findings'] = 'http://127.0.0.1:1';
$delivery = new Delivery($config, 'findings', Wire::context([]));
for ($index = 0; $index < ExporterConfig::QUEUE_EVENTS - 256; ++$index) {
    $message = Wire::finding(finding('ev-' . $index) + ['instance_id' => 'process']);
    insist($delivery->enqueue($message), 'Ordinary queue capacity');
}
insist(!$delivery->enqueue($message), 'Reserved capacity excludes ordinary records');
$message->getAttackEvidence()->setStatus('suspected');
for ($index = 0; $index < 256; ++$index) { $message->setEventId('priority-' . $index); insist($delivery->enqueue($message), 'Priority reserve'); }
insist(!$delivery->enqueue($message), 'Priority also bounded');
$delivery->close(); $delivery->close();
insist($delivery->stats['dropped'] === ExporterConfig::QUEUE_EVENTS + 2, 'Queue shutdown losses counted once');

foreach ([0, 1, 8, 9] as $headroom) {
    peer([], static function (ExporterConfig $config, string $path) use ($headroom): void {
        $resource = ['service.name' => 'sbom-size-boundary'];
        $dependencies = [['name' => 'package', 'version' => '1']];
        $collectionId = '00000000-0000-4000-8000-000000000000';
        $expected = new Proto\PublishSbomRequest(['context' => Wire::context($resource), 'snapshot' => new Proto\SbomSnapshot([
            'event_id' => 'sbom-' . $collectionId . ':0', 'collection_id' => $collectionId,
            'instance_id' => Contract::processId(), 'time_unix_nano' => Wire::now(),
            'dependencies' => [new Proto\Component($dependencies[0])], 'snapshot_hash' => SnapshotHash::digest($dependencies),
        ])]);
        $expectedBytes = strlen($expected->serializeToString());
        $config->maxBytes = $expectedBytes + $headroom;
        $events = new Events($resource, $config);
        $events->inventory($dependencies, [], 1);
        insist($events->diagnostics()['sbom']['admitted'] === 1, 'Final single-part ID must fit with headroom=' . $headroom);
        $events->shutdown();
        $records = capture($path);
        insist(count($records) === 1 && $events->diagnostics()['sbom']['accepted'] === 1, 'Boundary snapshot delivered once');
        $body = base64_decode($records[0]['body']);
        insist(strlen($body) === $expectedBytes && strlen($body) <= $config->maxBytes, 'Final single-part envelope uses its actual ID size');
        $request = new Proto\PublishSbomRequest(); $request->mergeFromString($body); Wire::validateRequest($request);
        $snapshot = $request->getSnapshot();
        insist($snapshot->getEventId() === 'sbom-' . $snapshot->getCollectionId() . ':0', 'Unpadded single-part ID');
        insist(!$snapshot->hasPartIndex() && !$snapshot->hasPartCount(), 'Boundary snapshot stays single-part');
    });
}

peer([], static function (ExporterConfig $config, string $path): void {
    $config->maxBytes = 800;
    $events = new Events(['service.name' => str_repeat('x', 100)], $config);
    $dependencies = array_map(static fn (int $i): array => ['name' => 'package-' . $i . str_repeat('a', 100), 'version' => '1'], range(0, 9));
    $events->inventory($dependencies, [], 1);
    $events->inventory($dependencies, [], 301);
    $events->shutdown();
    $records = capture($path);
    insist(count($records) > 1, 'Multipart wire collection');
    $assembled = []; $hashes = $ids = $times = [];
    foreach ($records as $index => $record) {
        $bytes = base64_decode($record['body']);
        insist(strlen($bytes) <= 800, 'Complete envelope budget includes Resource and metadata');
        $request = new Proto\PublishSbomRequest(); $request->mergeFromString($bytes); Wire::validateRequest($request);
        $snapshot = $request->getSnapshot();
        insist($snapshot->hasPartIndex() && $snapshot->getPartIndex() === $index && $snapshot->getPartCount() === count($records), 'Paired zero-based multipart fields');
        insist(!$snapshot->hasStartedAtUnixNano() && !$snapshot->hasUptimeMs(), 'Unavailable process timing omitted');
        array_push($assembled, ...iterator_to_array($snapshot->getDependencies()));
        $hashes[] = $snapshot->getSnapshotHash(); $ids[] = $snapshot->getCollectionId(); $times[] = $snapshot->getTimeUnixNano();
    }
    insist(count(array_unique($ids)) === 1 && count(array_unique($times)) === 1 && array_unique($hashes) === [\Beacon\PHP\Security\SnapshotHash::digest($dependencies)], 'Frozen full-list hash, collection and time');
    insist(\Beacon\PHP\Security\SnapshotHash::digest($assembled) === $hashes[0], 'Exactly complete multipart inventory');
});

$directory = sys_get_temp_dir() . '/beacon-wire-local-' . bin2hex(random_bytes(8));
putenv('BEACON_SECURITY_LOCAL_OUTPUT_ENABLED=true'); putenv('BEACON_SECURITY_OUTPUT=' . $directory);
peer([], static function (ExporterConfig $config, string $path) use ($directory): void {
    $config->maxBytes = 1; // Remote planning cannot possibly fit the request context.
    $events = new Events([], $config);
    \Beacon\PHP\Security\Sbom::snapshot($events, 1);
    insist(count(glob($directory . '/php-*/application.cdx.json')) === 1, 'Remote planning failure leaves fresh local CycloneDX');
    $events->shutdown();
    insist(capture($path) === [], 'Oversized remote item explicitly dropped');
});
putenv('BEACON_SECURITY_OUTPUT=' . __FILE__ . '/invalid');
peer([], static function (ExporterConfig $config, string $path): void {
    $events = new Events([], $config);
    \Beacon\PHP\Security\Sbom::snapshot($events, 1);
    $events->shutdown();
    insist(count(capture($path)) === 1 && $events->diagnostics()['sbom']['accepted'] === 1, 'Local write failure leaves remote delivery independent');
});
foreach (['BEACON_SECURITY_LOCAL_OUTPUT_ENABLED', 'BEACON_SECURITY_OUTPUT'] as $key) { putenv($key); }
foreach (glob($directory . '/php-*/*') as $file) { unlink($file); }
foreach (glob($directory . '/php-*') as $dir) { rmdir($dir); }
rmdir($directory);
echo "Configuration, independent local output, bounded priority queues, full-envelope multipart and missing timing tests passed.\n";

peer(['findings' => [['status' => 503, 'retry_after' => '0'], []]], static function (ExporterConfig $config, string $path): void {
    $context = Wire::context(['service.name' => 'frozen']);
    $delivery = new Delivery($config, 'findings', $context);
    $message = Wire::finding(finding('immutable') + ['instance_id' => 'process']);
    $before = $message->serializeToJsonString();
    insist($delivery->enqueue($message), 'Mutable source admitted');
    $message->getAttackEvidence()->setStatus('suspected');
    $message->getSink()->setFunction('mutated');
    $context->getResource()->getAttributes()[0]->getValue()->setStringValue('mutated');
    $deadline = microtime(true) + 1;
    while ($delivery->pending() && microtime(true) < $deadline) { $delivery->progress(true); usleep(1000); }
    $delivery->close();
    insist($delivery->stats['accepted'] === 1, 'Frozen event retried');
    foreach (capture($path) as $record) {
        $request = new Proto\ExportFindingsRequest(); $request->mergeFromString(base64_decode($record['body']));
        insist($request->getFindings()[0]->serializeToJsonString() === $before, 'Nested content frozen across admission/retry');
        insist($request->getContext()->getResource()->getAttributes()[0]->getValue()->getStringValue() === 'frozen', 'Request context frozen independently');
    }
});
echo "Nested protobuf mutations cannot alter queued events or retry context.\n";

$config = new ExporterConfig(); $config->mode = 'http'; $config->endpoints['findings'] = 'http://127.0.0.1:1';
$delivery = new Delivery($config, 'findings', Wire::context([]));
for ($index = 0; $index < 1000; ++$index) {
    $event = finding('batch-' . $index) + ['instance_id' => 'process'];
    $event['sink'] = ['location' => str_repeat('x', 900)];
    insist($delivery->enqueue(Wire::finding($event)), 'Large real-world batch admitted');
}
$start = hrtime(true) / 1000000000;
$delivery->progress(true, $start + 0.001);
insist(hrtime(true) / 1000000000 - $start < 0.25, 'Linear batch planning respects caller bound without quadratic serialization');
insist($delivery->stats['attempted'] === 0, 'Expired planning cannot start a late network attempt');
$delivery->close();
echo "Large finding batch planning is linear and cannot send beyond caller deadline.\n";
