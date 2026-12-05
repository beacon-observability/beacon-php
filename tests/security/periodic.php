<?php

declare(strict_types=1);

if (($argv[1] ?? '') === '--child') {
    require dirname(__DIR__, 2) . '/vendor/autoload.php';
    usleep(1100000);
    file_get_contents(__FILE__); // A real selected hook observes the elapsed refresh deadline.
    exit;
}
$directory = sys_get_temp_dir() . '/beacon-security-periodic-' . bin2hex(random_bytes(8));
mkdir($directory, 0700);
$path = $directory . '/evidence.jsonl';
$environment = array_merge(getenv(), [
    'BEACON_SECURITY_ENABLED' => 'true', 'BEACON_SECURITY_LOCAL_OUTPUT_ENABLED' => 'true',
    'BEACON_SECURITY_SBOM_REFRESH_SECONDS' => '1', 'BEACON_SECURITY_SBOM_RESEND_INTERVAL_SECONDS' => '1', 'BEACON_SECURITY_SBOM_ENABLED' => 'true',
    'BEACON_SECURITY_EVIDENCE_FILE' => $path, 'BEACON_SECURITY_OUTPUT' => $directory,
    'OTEL_PHP_AUTOLOAD_ENABLED' => 'false', 'OTEL_SDK_DISABLED' => 'false',
]);
unset($environment['COMPOSER_DEV_MODE']);
$command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --child';
$process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
try {
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    if (proc_close($process) !== 0 || $error !== '') { throw new RuntimeException('Periodic child failed: ' . $output . $error); }
    $records = array_map(static function (string $line): array {
        $record = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        if (($record['attributes']['language_version'] ?? null) !== PHP_VERSION) {
            throw new RuntimeException('Inventory evidence must include the PHP version');
        }
        return json_decode($record['body'], true, flags: JSON_THROW_ON_ERROR) + ['event_time' => $record['time_unix_nano']];
    }, file($path, FILE_IGNORE_NEW_LINES));
    if (count($records) !== 2) { throw new RuntimeException('Expected startup and due periodic inventory; unchanged shutdown must not republish early'); }
    foreach ($records as $index => $record) {
        if ($record['event_name'] !== 'beacon.security.sbom.inventory' || $record['instance_id'] !== $records[0]['instance_id']
            || $record['started_at'] !== $records[0]['started_at'] || ($index > 0 && $record['event_time'] <= $records[$index - 1]['event_time'])) {
            throw new RuntimeException('Inventory process identity or timing changed');
        }
    }
    if ($records[0]['dependencies'] !== $records[1]['dependencies']) { throw new RuntimeException('Expected a timed resend of the unchanged inventory'); }
} finally {
    foreach (glob($directory . '/php-*/*') as $file) { unlink($file); }
    foreach (glob($directory . '/php-*') as $dir) { rmdir($dir); }
    if (file_exists($path)) { unlink($path); }
    rmdir($directory);
}
echo "Cooperative inventory refresh, unchanged republication and process timing passed.\n";
