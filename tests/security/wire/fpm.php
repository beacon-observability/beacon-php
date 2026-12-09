<?php

declare(strict_types=1);

use Beacon\PHP\Security\ExporterConfig;
use Beacon\Security\V1 as Proto;

require __DIR__ . '/HttpFixture.php';
$fpm = getenv('BEACON_TEST_FPM');
insist(is_string($fpm) && is_executable($fpm), 'Set BEACON_TEST_FPM to test FPM; do not silently skip advertised SAPI');
$directory = sys_get_temp_dir() . '/beacon-wire-fpm-' . bin2hex(random_bytes(8));
mkdir($directory, 0700);
$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
$address = stream_socket_get_name($socket, false); fclose($socket);
file_put_contents($directory . '/fpm.conf', "[global]\nerror_log=" . $directory . "/error.log\n[wire]\nlisten=" . $address . "\npm=static\npm.max_children=1\nclear_env=no\ncatch_workers_output=yes\nuser=www-data\ngroup=www-data\n");
$command = [$fpm, '-F', '-R', '-y', $directory . '/fpm.conf'];
if (($native = getenv('BEACON_TEST_FPM_NATIVE_EXTENSION')) !== false) { array_push($command, '-d', 'extension=' . $native); }
// Official CLI image test runs use distro FPM with the CLI build's identical PHP 8.2 ABI.
if (($extensions = getenv('BEACON_TEST_FPM_EXTENSION_DIR')) !== false) {
    array_push($command, '-n');
    array_push($command, '-d', 'extension=' . $extensions . '/opentelemetry.so');
    foreach (['curl', 'mbstring', 'ctype'] as $extension) { array_push($command, '-d', 'extension=/usr/lib/php/20220829/' . $extension . '.so'); }
}
$process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $directory . '/stdout', 'w'], 2 => ['file', $directory . '/stderr', 'w']], $pipes);
try {
    for ($index = 0; $index < 100; ++$index) {
        $connection = @stream_socket_client('tcp://' . $address, $errno, $error, 0.01);
        if ($connection !== false) { fclose($connection); break; }
        insist(proc_get_status($process)['running'], 'FPM startup: ' . file_get_contents($directory . '/stderr'));
        usleep(10000);
    }
    peer(['sbom' => [['delay_headers' => 2]]], static function (ExporterConfig $config, string $path) use ($address): void {
        $endpoint = preg_replace('#/v1/security/findings$#', '', $config->endpoints['findings']);
        foreach ([1, 2] as $requestNumber) {
            $started = microtime(true);
            $client = proc_open(['python3', dirname(__DIR__, 2) . '/standalone/fcgi.py', explode(':', $address)[1], __DIR__ . '/fpm-fixture.php', 'BEACON_WIRE_ENDPOINT=' . $endpoint],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            fclose($pipes[0]); $out = stream_get_contents($pipes[1]); $error = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
            insist(proc_close($client) === 0 && $error === '', 'FPM application response preserved: ' . $out . $error);
            insist(microtime(true) - $started < 1.5, 'FPM request completion bounded with stalled SBOM');
            $records = capture($path);
            insist(count($records) === 2 * $requestNumber, 'Fresh request hooks/initial snapshot and independent finding delivery: ' . count($records) . ' / ' . $requestNumber);
            $latest = array_slice($records, -2);
            $finding = array_values(array_filter($latest, static fn (array $r): bool => !str_contains($r['path'], '/sbom/')))[0];
            $message = new Proto\ExportFindingsRequest(); $message->mergeFromString(base64_decode($finding['body']));
            insist($message->getContext()->getResource()->getAttributes()[0]->getValue()->getStringValue() === 'fpm-wire-service', 'FPM actual SDK Resource');
        }
    });
} finally {
    proc_terminate($process); proc_close($process);
    foreach (glob($directory . '/*') as $file) { unlink($file); }
    rmdir($directory);
}
echo "Conventional FPM request reset/completion, actual Resource and stalled-SBOM findings passed.\n";
