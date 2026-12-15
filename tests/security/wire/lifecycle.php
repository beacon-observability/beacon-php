<?php

declare(strict_types=1);

use Beacon\PHP\Security\Contract;
use Beacon\PHP\Security\Events;
use Beacon\PHP\Security\ExporterConfig;
use Beacon\PHP\Security\Runtime;
use Beacon\Security\V1 as Proto;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Resource\ResourceInfo;

if (($argv[1] ?? '') === '--child') {
    require dirname(__DIR__, 3) . '/vendor/autoload.php';
    Runtime::boot(ResourceInfo::create(Attributes::create(['service.name' => 'manual-sdk-resource'])));
    exec('true');
    if (($argv[2] ?? '') === 'exception') { throw new RuntimeException('lifecycle fixture exception'); }
    if (($argv[2] ?? '') === 'fatal') { trigger_error('lifecycle fixture fatal', E_USER_ERROR); }
    exit;
}
require __DIR__ . '/HttpFixture.php';
foreach (['normal', 'exception', 'fatal', 'disabled_sdk', 'disabled_security', 'unsupported_worker'] as $mode) {
    peer([], static function (ExporterConfig $config, string $path, string $endpoint) use ($mode): void {
        $environment = array_merge(getenv(), ['BEACON_SECURITY_ENABLED' => 'true', 'BEACON_SECURITY_BOOTSTRAP' => 'manual',
            'BEACON_SECURITY_EXPORTER_MODE' => 'http', 'BEACON_SECURITY_EXPORTER_ENDPOINT' => $endpoint,
            'OTEL_LOGS_EXPORTER' => 'none', 'OTEL_TRACES_EXPORTER' => 'none', 'OTEL_SDK_DISABLED' => 'false']);
        unset($environment['COMPOSER_DEV_MODE']);
        if ($mode === 'disabled_sdk') { $environment['OTEL_SDK_DISABLED'] = 'true'; }
        if ($mode === 'disabled_security') { $environment['BEACON_SECURITY_ENABLED'] = 'false'; }
        if ($mode === 'unsupported_worker') { $environment['BEACON_SECURITY_RUNTIME_PROFILE'] = 'long-running-worker'; }
        $process = proc_open([PHP_BINARY, __FILE__, '--child', $mode], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
        fclose($pipes[0]); $out = stream_get_contents($pipes[1]); $error = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]); $exit = proc_close($process);
        $failure = in_array($mode, ['exception', 'fatal'], true);
        insist($failure ? $exit !== 0 : $exit === 0 && $error === '', 'Application completion/exception preserved: ' . $mode . $out . $error);
        $records = capture($path);
        $disabled = in_array($mode, ['disabled_sdk', 'disabled_security', 'unsupported_worker'], true);
        insist(count($records) === ($disabled ? 0 : 2), 'Startup/request completion/shutdown gates: ' . $mode);
        foreach ($records as $record) {
            $message = str_contains($record['path'], '/sbom/') ? new Proto\PublishSbomRequest() : new Proto\ExportFindingsRequest();
            $message->mergeFromString(base64_decode($record['body']));
            insist($message->getContext()->getResource()->getAttributes()[0]->getValue()->getStringValue() === 'manual-sdk-resource', 'Manual bootstrap actual Resource');
        }
    });
}
peer(['findings' => [['delay_headers' => 2]], 'sbom' => [['delay_headers' => 2]]], static function (ExporterConfig $config, string $path): void {
    $config->shutdown = 50; $config->timeout = 10000;
    $events = new Events([], $config);
    $events->inventory([], [], 1); $events->emit('beacon.security.finding', finding());
    $started = microtime(true); $events->shutdown();
    insist(microtime(true) - $started < 0.3, 'Bounded final flush while both signals stall');
    $state = $events->diagnostics();
    insist($state['findings']['dropped'] === 1 && $state['sbom']['dropped'] === 1, 'Queued/in-flight abandonment counted once per signal');
    $before = count(capture($path)); usleep(100000); $events->progress(true);
    insist(count(capture($path)) === $before, 'Cancelled work cannot send late');
});
peer(['findings' => [['disconnect' => true]]], static function (ExporterConfig $config, string $path): void {
    $config->attempts = 3;
    $events = new Events([], $config); $events->emit('beacon.security.finding', finding()); $events->shutdown();
    insist(count(capture($path)) === 3 && $events->diagnostics()['findings']['attempted'] === 3, 'Connection failure has no hidden client replay');
});
if (function_exists('pcntl_fork')) {
    peer([], static function (ExporterConfig $config, string $path): void {
        $events = new Events([], $config);
        $events->emit('beacon.security.finding', finding('parent'));
        $parentInstance = Contract::processId();
        $pid = pcntl_fork();
        if ($pid === 0) {
            $events->cancel();
            if ($parentInstance === Contract::processId()) { exit(2); }
            $child = new Events([], $config);
            $child->emit('beacon.security.finding', finding('child')); $child->shutdown();
            exit(0);
        }
        pcntl_waitpid($pid, $status);
        insist(pcntl_wexitstatus($status) === 0, 'Fresh PID/process identity after fork');
        $events->shutdown();
        $ids = $instances = [];
        foreach (capture($path) as $record) {
            $message = new Proto\ExportFindingsRequest(); $message->mergeFromString(base64_decode($record['body']));
            $ids[] = $message->getFindings()[0]->getEventId(); $instances[] = $message->getFindings()[0]->getInstanceId();
        }
        sort($ids);
        insist($ids === ['child', 'parent'] && count(array_unique($instances)) === 2, 'No inherited event replay or process identity reuse');
    });
}
peer([], static function (ExporterConfig $config, string $path): void {
    $config->elapsed = 30000; $config->shutdown = 3000;
    $events = new Events([], $config);
    for ($index = 0; $index < ExporterConfig::SBOM_PARTS; ++$index) { $events->inventory([['name' => (string) $index]], [], $index); }
    $events->inventory([['name' => 'failed-admission']], [], 257);
    insist($events->diagnostics()['sbom']['dropped'] === 1, 'Full SBOM queue rejects bounded admission');
    $deadline = microtime(true) + 5;
    while ($events->diagnostics()['sbom']['accepted'] < 256 && microtime(true) < $deadline) { $events->progress(true); usleep(1000); }
    insist($events->diagnostics()['sbom']['accepted'] === 256, 'SBOM queue drained');
    // A was accepted, B failed, then the inventory returned to A before resend was due.
    $events->inventory([['name' => '255']], [], 258);
    $events->inventory([['name' => '255']], [], 259);
    $events->shutdown();
    insist(count(capture($path)) === 257 && $events->diagnostics()['sbom']['accepted'] === 257, 'Failed admission does not advance publication baseline');
});
echo "CLI normal/exception/fatal shutdown, disable/worker gates, cancellation, fork reset and failed-admission retry passed.\n";
