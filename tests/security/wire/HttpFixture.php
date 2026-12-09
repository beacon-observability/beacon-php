<?php

declare(strict_types=1);

use Beacon\PHP\Security\ExporterConfig;

require getenv('BEACON_WIRE_AUTOLOAD') ?: dirname(__DIR__, 3) . '/vendor/autoload.php';

function insist(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
}

function finding(string $id = 'event-1', string $status = 'unknown'): array
{
    return ['occurrence_id' => $id, 'finding_id' => 'finding-' . str_repeat('a', 64), 'fingerprint_version' => 1,
        'observed_at' => '2026-10-02T00:00:00.123456789Z', 'rule' => 'command_execution',
        'sink' => [], 'attack_evidence' => ['status' => $status, 'reason' => ''], 'collection_complete' => false];
}

function capture(string $path): array
{
    return is_file($path) ? array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($path, FILE_IGNORE_NEW_LINES)) : [];
}

function peer(array $plan, callable $test): void
{
    $directory = sys_get_temp_dir() . '/beacon-wire-http-' . bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    $path = $directory . '/requests.jsonl';
    file_put_contents($directory . '/config.json', json_encode($plan + ['capture' => $path], JSON_THROW_ON_ERROR));
    $process = proc_open(['python3', __DIR__ . '/http-receiver.py', $directory . '/config.json'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $directory . '/stderr', 'w']], $pipes);
    try {
        $port = trim(fgets($pipes[1]));
        insist(ctype_digit($port), 'Receiver startup');
        $endpoint = (isset($plan['tls']) ? 'https' : 'http') . '://127.0.0.1:' . $port;
        $config = new ExporterConfig();
        $config->mode = 'http';
        $config->endpoints = ['findings' => $endpoint . '/v1/security/findings', 'sbom' => $endpoint . '/v1/security/sbom/snapshots'];
        $config->initialBackoff = $config->maxBackoff = 1;
        $config->timeout = 200;
        $config->elapsed = 1000;
        $test($config, $path, $endpoint);
    } finally {
        proc_terminate($process);
        fclose($pipes[0]); fclose($pipes[1]); proc_close($process);
        foreach (glob($directory . '/*') as $file) { unlink($file); }
        rmdir($directory);
    }
}
