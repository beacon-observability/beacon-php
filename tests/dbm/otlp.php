<?php

declare(strict_types=1);

use Opentelemetry\Proto\Collector\Trace\V1\ExportTraceServiceRequest;

$root = dirname(__DIR__, 2);
if (isset($argv[1])) {
    $version = parse_ini_file($root . '/beacon/version.properties')['version'];
    require $root . '/dist/beacon-php-runtime-' . $version . '/bootstrap.php';
    putenv('BEACON_SERVICE_MAPPING=sqlite=changed');
    $pdo = new PDO('sqlite::memory:');
    $pdo->query('SELECT 1')->fetchColumn();
    require $root . '/beacon/runtime/vendor/autoload.php';
    $app = new Illuminate\Foundation\Application($root);
    $db = new Illuminate\Database\SQLiteConnection($pdo, ':memory:', '', ['driver' => 'sqlite']);
    $db->setEventDispatcher($app->make('events'));
    $db->select('SELECT 1');
    exit;
}
require $root . '/vendor/autoload.php';

function checkReceipt(bool $ok, string $message): void
{
    if (!$ok) { throw new RuntimeException($message); }
}

$listener = stream_socket_server('tcp://127.0.0.1:0');
$endpoint = 'http://' . stream_socket_get_name($listener, false);
foreach ([
    [null, null, null],
    [" \t\v\f", 'disabled', null],
    ['sqlite=Local DB', null, 'Local DB'],
    ['sqlite=Local DB', 'disabled', 'Local DB'],
    ['sqlite=Local DB,PRIVATE,mysql=one,MYSQL=two', 'full', 'Local DB'],
] as [$rules, $mode, $expected]) {
    // Exercise the default batch processor and OTLP exporter, with no SDK overrides.
    $env = ['OTEL_EXPORTER_OTLP_ENDPOINT' => $endpoint, 'OTEL_LOGS_EXPORTER' => 'none',
        'OTEL_SERVICE_NAME' => 'alias-probe', 'OTEL_EXPORTER_OTLP_TIMEOUT' => '2000'];
    if (getenv('PHP_INI_SCAN_DIR') !== false) { $env['PHP_INI_SCAN_DIR'] = getenv('PHP_INI_SCAN_DIR'); }
    if ($rules !== null) { $env['BEACON_SERVICE_MAPPING'] = $rules; }
    if ($mode !== null) { $env['BEACON_DBM_PROPAGATION_MODE'] = $mode; }
    $child = proc_open([PHP_BINARY, '-d', 'error_log=', __FILE__, 'emit'], [STDIN, STDOUT, ['pipe', 'w']], $pipes, null, $env);
    $connection = @stream_socket_accept($listener, 8);
    if ($connection) {
        stream_set_timeout($connection, 3);
        $headers = '';
        while (($line = fgets($connection)) !== false && $line !== "\r\n") { $headers .= $line; }
        checkReceipt(str_starts_with($headers, 'POST /v1/traces ')
            && preg_match('/Content-Length: (\d+)/i', $headers, $matches), 'OTLP headers');
        $payload = stream_get_contents($connection, (int) $matches[1]);
        fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Type: application/x-protobuf\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
        fclose($connection);
    }
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    checkReceipt(proc_close($child) === 0 && $connection !== false, 'missing OTLP request ' . $errors);
    checkReceipt(substr_count($errors, 'ignored invalid or conflicting database aliases') === (int) ($mode === 'full')
        && !str_contains($errors, 'PRIVATE') && !str_contains($errors, 'mysql='), 'startup warnings ' . $errors);
    $request = new ExportTraceServiceRequest();
    $request->mergeFromString($payload);
    $pending = ['PDO::query' => 'io.opentelemetry.contrib.php.pdo',
        'sql SELECT' => 'io.opentelemetry.contrib.php.laravel.query'];
    foreach ($request->getResourceSpans() as $resource) {
        foreach ($resource->getScopeSpans() as $scope) {
            foreach ($scope->getSpans() as $span) {
                if (($pending[$span->getName()] ?? null) !== $scope->getScope()->getName()) { continue; }
                $attributes = [];
                foreach ($span->getAttributes() as $attr) { $attributes[$attr->getKey()] = $attr->getValue()->getStringValue(); }
                checkReceipt($attributes['db.system.name'] === 'sqlite'
                    && ($attributes['db.system.alias'] ?? null) === $expected, 'wire attributes');
                unset($pending[$span->getName()]);
            }
        }
    }
    checkReceipt(!$pending, 'missing query spans ' . implode(', ', $pending));
}
fclose($listener);
echo "Standalone default OTLP alias checks passed.\n";
