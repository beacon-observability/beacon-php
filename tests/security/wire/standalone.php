<?php

declare(strict_types=1);

use Beacon\PHP\Security\ExporterConfig;
use Beacon\PHP\Security\Wire;
use Beacon\Security\V1 as Proto;

if (($argv[1] ?? '') === '--child') {
    $root = dirname(__DIR__, 3);
    // Application protobuf and Symfony dependencies load first; the Agent owns isolated copies.
    putenv('BEACON_SECURITY_BOOTSTRAP=manual');
    require $root . '/vendor/autoload.php';
    $application = new Proto\Finding(['event_id' => 'application-owned']);
    require $root . '/dist/beacon-php-runtime-' . Beacon\PHP\Version::VERSION . '/bootstrap.php';
    $_GET = ['q' => 'PRIVATE_STANDALONE_WIRE'];
    (new PDO('sqlite::memory:'))->query("SELECT 'PRIVATE_STANDALONE_WIRE'");
    if ($application->getEventId() !== 'application-owned') { throw new RuntimeException('Application protobuf changed'); }
    exit;
}
require __DIR__ . '/HttpFixture.php';
peer(['sbom' => [['delay_headers' => 2]]], static function (ExporterConfig $config, string $path, string $endpoint): void {
    $environment = array_merge(getenv(), ['BEACON_SECURITY_ENABLED' => 'true', 'BEACON_SECURITY_EXPORTER_MODE' => 'http',
        'BEACON_SECURITY_EXPORTER_ENDPOINT' => $endpoint, 'BEACON_SECURITY_EXPORTER_TIMEOUT_MS' => '10000',
        'BEACON_SECURITY_EXPORTER_SHUTDOWN_TIMEOUT_MS' => '500', 'OTEL_SERVICE_NAME' => 'standalone-wire-service',
        'OTEL_LOGS_EXPORTER' => 'none', 'OTEL_TRACES_EXPORTER' => 'none', 'OTEL_METRICS_EXPORTER' => 'none']);
    unset($environment['COMPOSER_DEV_MODE']);
    $process = proc_open([PHP_BINARY, __FILE__, '--child'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
    fclose($pipes[0]); $out = stream_get_contents($pipes[1]); $error = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
    insist(proc_close($process) === 0 && $error === '', 'Scoped HTTP/generated metadata startup: ' . $out . $error);
    $records = capture($path);
    insist(count($records) === 2, 'Standalone HTTP both routes with stalled SBOM');
    foreach ($records as $record) {
        $message = str_contains($record['path'], '/sbom/') ? new Proto\PublishSbomRequest() : new Proto\ExportFindingsRequest();
        $message->mergeFromString(base64_decode($record['body'])); Wire::validateRequest($message);
        insist(!str_contains(base64_decode($record['body']), 'PRIVATE_STANDALONE_WIRE'), 'Standalone privacy');
        $service = null;
        foreach ($message->getContext()->getResource()->getAttributes() as $attribute) {
            if ($attribute->getKey() === 'service.name') { $service = $attribute->getValue()->getStringValue(); }
        }
        insist($service === 'standalone-wire-service', 'Standalone SDK service identity');
    }
});
echo "Scoped standalone HTTP, generated descriptor/application dependency isolation and stalled-SBOM findings passed.\n";
