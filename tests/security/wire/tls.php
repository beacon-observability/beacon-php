<?php

declare(strict_types=1);

use Beacon\PHP\Security\Events;
use Beacon\PHP\Security\ExporterConfig;

require __DIR__ . '/http.php';

$directory = sys_get_temp_dir() . '/beacon-wire-tls-' . bin2hex(random_bytes(8));
mkdir($directory, 0700);
function opensslCommand(array $arguments): void
{
    $process = proc_open(['openssl', ...$arguments], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fclose($pipes[0]); stream_get_contents($pipes[1]); stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
    insist(proc_close($process) === 0, 'TLS fixture generation');
}
try {
    opensslCommand(['req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '1', '-subj', '/CN=Beacon Test CA', '-keyout', $directory . '/ca.key', '-out', $directory . '/ca.crt']);
    foreach (['server' => 'serverAuth', 'client' => 'clientAuth'] as $name => $usage) {
        opensslCommand(['req', '-newkey', 'rsa:2048', '-nodes', '-subj', '/CN=localhost', '-keyout', $directory . '/' . $name . '.key', '-out', $directory . '/' . $name . '.csr']);
        file_put_contents($directory . '/extensions', "basicConstraints=CA:FALSE\nsubjectAltName=IP:127.0.0.1\nextendedKeyUsage=" . $usage . "\n");
        opensslCommand(['x509', '-req', '-in', $directory . '/' . $name . '.csr', '-CA', $directory . '/ca.crt', '-CAkey', $directory . '/ca.key', '-CAcreateserial', '-days', '1', '-extfile', $directory . '/extensions', '-out', $directory . '/' . $name . '.crt']);
    }
    foreach ([false, true] as $mtls) {
        $tls = ['cert' => $directory . '/server.crt', 'key' => $directory . '/server.key'];
        if ($mtls) { $tls['ca'] = $directory . '/ca.crt'; }
        peer(['tls' => $tls], static function (ExporterConfig $config, string $path) use ($directory, $mtls): void {
            $config->timeout = 500;
            $config->tls = ['cafile' => $directory . '/ca.crt'];
            if ($mtls) { $config->tls += ['local_cert' => $directory . '/client.crt', 'local_pk' => $directory . '/client.key']; }
            $events = new Events([], $config);
            $events->emit('beacon.security.finding', finding());
            $events->inventory([], [], 1);
            $events->shutdown();
            insist(count(capture($path)) === 2 && $events->diagnostics()['findings']['accepted'] === 1 && $events->diagnostics()['sbom']['accepted'] === 1, 'Real CA/TLS/mTLS both routes');
        });
    }
    peer(['tls' => ['cert' => $directory . '/server.crt', 'key' => $directory . '/server.key'], 'tls_delay' => 0.5], static function (ExporterConfig $config, string $path) use ($directory): void {
        $config->tls = ['cafile' => $directory . '/ca.crt']; $config->attempts = 1; $config->timeout = 80;
        $events = new Events([], $config); $events->emit('beacon.security.finding', finding());
        $start = microtime(true); $events->shutdown();
        insist(microtime(true) - $start < 0.3 && capture($path) === [] && $events->diagnostics()['findings']['dropped'] === 1, 'TLS handshake obeys the same absolute deadline');
    });
    foreach (['untrusted_peer', 'missing_client', 'wrong_client'] as $case) {
        $tls = ['cert' => $directory . '/server.crt', 'key' => $directory . '/server.key'];
        if ($case !== 'untrusted_peer') { $tls['ca'] = $directory . '/ca.crt'; }
        peer(['tls' => $tls], static function (ExporterConfig $config, string $path) use ($directory, $case): void {
            $config->attempts = 1;
            if ($case !== 'untrusted_peer') { $config->tls = ['cafile' => $directory . '/ca.crt']; }
            if ($case === 'wrong_client') { $config->tls += ['local_cert' => $directory . '/server.crt', 'local_pk' => $directory . '/server.key']; }
            $events = new Events([], $config);
            $events->emit('beacon.security.finding', finding());
            $events->shutdown();
            insist(capture($path) === [] && $events->diagnostics()['findings']['accepted'] === 0 && $events->diagnostics()['findings']['dropped'] === 1, 'Rejected peer/client credentials');
        });
    }
} finally {
    foreach (glob($directory . '/*') as $file) { unlink($file); }
    rmdir($directory);
}
echo "Real TLS, custom CA, mTLS and rejected peer/client credentials passed.\n";
