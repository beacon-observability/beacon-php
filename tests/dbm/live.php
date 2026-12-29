<?php

declare(strict_types=1);

use BeaconStandalone\OpenTelemetry\API\Instrumentation\Configurator;
use BeaconStandalone\OpenTelemetry\API\Trace\Span;
use BeaconStandalone\OpenTelemetry\API\Trace\SpanKind;
use BeaconStandalone\OpenTelemetry\SDK\Trace\Sampler\AlwaysOffSampler;
use BeaconStandalone\OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use BeaconStandalone\OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use BeaconStandalone\OpenTelemetry\SDK\Trace\TracerProvider;

function verify(bool $ok, string $message): void
{
    if (!$ok) { throw new RuntimeException($message); }
}

$scenario = $argv[1] ?? '';
if ($scenario === '') {
    $directory = sys_get_temp_dir() . '/dbm-' . bin2hex(random_bytes(8));
    verify(mkdir($directory, 0700), 'temporary Security evidence directory');
    putenv('BEACON_SECURITY_OUTPUT=' . $directory);
    putenv('BEACON_SECURITY_EVIDENCE_FILE=' . $directory . '/events.jsonl');
    foreach (['disabled', 'service', 'full', 'unsampled', 'no-sdk', 'no-pdo', 'append'] as $name) {
        $process = proc_open([PHP_BINARY, __FILE__, $name], [STDIN, STDOUT, STDERR], $pipes);
        verify(proc_close($process) === 0, $name);
    }
    $events = file_get_contents($directory . '/events.jsonl');
    verify(str_contains($events, 'PDO::query') && !str_contains($events, 'PRIVATE_INPUT_7bc1')
        && !str_contains($events, 'PDO::prepare'), 'security template detection and parameter privacy');
    foreach (glob($directory . '/php-*/*') as $file) { unlink($file); }
    foreach (glob($directory . '/php-*') as $path) { rmdir($path); }
    unlink($directory . '/events.jsonl');
    rmdir($directory);
    putenv('BEACON_SECURITY_OUTPUT');
    putenv('BEACON_SECURITY_EVIDENCE_FILE');
    // Each child boots the built runtime with real Zend INI parsing. Only environment
    // variables configure standalone DBM, even if a similarly named directive exists.
    $cases = [
        // Environment mode, environment placement, INI mode, INI placement, expected scenario, warnings.
        'unset' => [null, null, 'full', 'true', 'disabled', 0],
        'blank' => [" \t ", '', '"full"', '"true"', 'disabled', 0],
        'bare-true' => ['service', 'false', 'disabled', 'true', 'service', 0],
        'bare-false' => ['full', 'true', 'off', 'false', 'append', 0],
        'quoted-true' => ['service', null, '"full"', '"true"', 'service', 0],
        'quoted-false' => [" FULL\t", " TRUE ", '"disabled"', '"false"', 'append', 0],
        'blank-placement' => ['service', " \t ", '', '1', 'service', 0],
        'invalid-mode' => ['PRIVATE_INVALID', 'true', 'full', 'false', 'disabled', 1],
        'invalid-placement' => ['service', 'yes', 'full', 'true', 'service', 1],
        'numeric-placement' => ['service', '1', 'full', 'on', 'service', 1],
    ];
    foreach ($cases as $name => [$mode, $append, $iniMode, $iniAppend, $expected, $warnings]) {
        $env = getenv();
        unset($env['BEACON_DBM_PROPAGATION_MODE'], $env['BEACON_DBM_ALWAYS_APPEND_SQL_COMMENT']);
        if ($mode !== null) { $env['BEACON_DBM_PROPAGATION_MODE'] = $mode; }
        if ($append !== null) { $env['BEACON_DBM_ALWAYS_APPEND_SQL_COMMENT'] = $append; }
        $process = proc_open([PHP_BINARY, '-d', 'error_log=',
            '-d', "beacon.dbm.propagation.mode=$iniMode", '-d', "beacon.dbm.always-append-sql-comment=$iniAppend",
            __FILE__, $expected, $name], [STDIN, STDOUT, ['pipe', 'w']], $pipes, null, $env);
        $messages = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        verify(proc_close($process) === 0, $name . ' ' . $messages);
        verify(substr_count($messages, 'Beacon DBM: invalid configuration') === $warnings
            && !str_contains($messages, 'PRIVATE_INVALID'), "$name startup warning");
    }
    echo "DBM live checks and Security assertions passed.\n";
    exit;
}
$mode = in_array($scenario, ['disabled', 'service'], true) ? $scenario : 'full';
$tracing = !in_array($scenario, ['no-sdk', 'no-pdo'], true);
$dynamic = $mode === 'full' && $tracing;
if (!isset($argv[2])) {
    putenv('BEACON_DBM_PROPAGATION_MODE=' . $mode);
    putenv('BEACON_DBM_ALWAYS_APPEND_SQL_COMMENT=' . ($scenario === 'append' ? 'true' : 'false'));
}
putenv('BEACON_SERVICE_MAPPING=postgres=pg-store,mysql=my-store,mariadb=maria-store');
putenv('OTEL_PHP_DISABLED_INSTRUMENTATIONS=' . ($scenario === 'no-pdo' ? 'pdo' : ''));
putenv('OTEL_PHP_INSTRUMENTATION_PDO_DISTRIBUTE_STATEMENT_TO_LINKED_SPANS=true');
putenv('OTEL_SDK_DISABLED=' . ($scenario === 'no-sdk' ? 'true' : 'false'));
putenv('BEACON_SECURITY_ENABLED=' . ($scenario === 'full' ? 'true' : 'false'));
putenv('BEACON_SECURITY_SBOM_ENABLED=false');
putenv('BEACON_SECURITY_LOCAL_OUTPUT_ENABLED=true');
putenv('OTEL_TRACES_EXPORTER=none');
putenv('OTEL_LOGS_EXPORTER=none');
putenv('OTEL_SERVICE_NAME=dbm test');
putenv('OTEL_RESOURCE_ATTRIBUTES=deployment.environment.name=ci,service.version=1,secret=PRIVATE');
$root = dirname(__DIR__, 2);
$version = parse_ini_file($root . '/beacon/version.properties')['version'];
require $root . '/dist/beacon-php-runtime-' . $version . '/bootstrap.php';
verify(BEACON_STANDALONE_STATUS === ($scenario === 'no-sdk' ? 'disabled' : 'ready'), 'bootstrap');
$exporter = new InMemoryExporter();
$provider = new TracerProvider(new SimpleSpanProcessor($exporter), $scenario === 'unsampled' ? new AlwaysOffSampler() : null);
$scope = Configurator::create()->withTracerProvider($provider)->activate();
$tracer = $provider->getTracer('dbm.test');
$observed = [];
if ($tracing) {
    foreach (['query', 'exec'] as $method) {
        OpenTelemetry\Instrumentation\hook(PDO::class, $method, static function () use (&$observed): void {
            $observed[] = Span::getCurrent()->getContext();
        });
    }
}

foreach (['postgresql' => 'pg-store', 'mysql' => 'my-store', 'mariadb' => 'my-store'] as $system => $alias) {
    $pg = $system === 'postgresql';
    $prefix = 'TEST_' . strtoupper($system);
    $host = getenv($prefix . '_HOST') ?: '127.0.0.1';
    $port = getenv($prefix . '_PORT') ?: ($pg ? '5432' : '3306');
    $db = $pg ? 'postgres' : 'mysql';
    $dsn = ($pg ? 'pgsql' : 'mysql') . ":host=$host;port=$port;dbname=$db";
    $pdo = new PDO($dsn, getenv($prefix . '_USER') ?: ($pg ? 'postgres' : 'root'), getenv($prefix . '_PASSWORD') ?: '',
        [PDO::ATTR_PERSISTENT => true, PDO::ATTR_EMULATE_PREPARES => false]);
    $sql = $pg ? 'SELECT current_query()' : 'SELECT INFO FROM information_schema.processlist WHERE ID=connection_id()';
    $check = static function (string $wire, string $original, bool $prepared = false, ?object $execution = null) use ($system, $mode, $alias, $dynamic, $scenario, &$observed): void {
        if ($mode === 'disabled') {
            if (!$prepared) { verify($wire === $original, 'disabled changed SQL'); }
            verify(!str_contains($wire, '/*'), 'unexpected comment');
            return;
        }
        verify(substr_count($wire, '/*') === 1 && str_contains($wire, "db.system.name='$system'") &&
            str_contains($wire, "db.system.alias='$alias'") && str_contains($wire, "service.name='dbm%20test'") &&
            str_contains($wire, "deployment.environment.name='ci'") && str_contains($wire, "service.version='1'") &&
            !str_contains($wire, 'PRIVATE'), "$system metadata");
        if ($dynamic && !$prepared) {
            $ctx = $execution ?? end($observed);
            $flags = $scenario === 'unsampled' ? '00' : '01';
            verify($ctx->isValid() && str_contains($wire, "traceparent='00-{$ctx->getTraceId()}-{$ctx->getSpanId()}-$flags'"), 'wrong execution context');
        } else { verify(!str_contains($wire, 'traceparent'), 'context leaked'); }
        if (!$prepared) {
            verify($scenario === 'append' ? str_starts_with($wire, $original . ' /*') : str_ends_with($wire, '*/ ' . $original), 'placement');
        }
    };
    $wire = $pdo->query($sql)->fetchColumn();
    $check($wire, $sql);
    if ($tracing && $scenario !== 'unsampled') {
        $spans = $exporter->getSpans();
        $span = end($spans);
        verify($span->getKind() === SpanKind::KIND_CLIENT && $span->getName() === 'PDO::query'
            && $span->getSpanId() === end($observed)->getSpanId() && $span->getAttributes()->get('db.query.text') === $sql, 'root CLIENT SQL');
        verify($span->getAttributes()->get('db.system.alias') === $alias, 'exported query alias');
    }
    $pdo->exec('CREATE TEMPORARY TABLE dbm_probe (wire TEXT)');
    $insert = 'INSERT INTO dbm_probe ' . $sql;
    $pdo->exec($insert);
    $insertContext = end($observed);
    $wire = $pdo->query('SELECT wire FROM dbm_probe')->fetchColumn();
    $check($wire, $insert, execution: $insertContext ?: null);
    $template = $sql . ($pg ? ' WHERE' : ' AND') . ' CAST(? AS INTEGER) = 7';
    if (!$pg) { $template = str_replace('INTEGER', 'SIGNED', $template); }
    $first = count($exporter->getSpans());
    $statement = $pdo->prepare($template);
    $ids = [];
    for ($i = 0; $i < 2; ++$i) {
        $request = $tracer->spanBuilder('request')->startSpan();
        $active = $request->activate();
        $ids[] = $request->getContext()->getTraceId();
        $direct = $pdo->query($sql)->fetchColumn();
        $check($direct, $sql);
        if ($dynamic) {
            verify(end($observed)->getTraceId() === $ids[$i] && end($observed)->getSpanId() !== $request->getContext()->getSpanId(), 'parent reused');
        }
        $statement->execute([7]);
        $rows = $statement->fetchAll(PDO::FETCH_COLUMN);
        verify(count($rows) === 1, 'bound value');
        $check($rows[0], $template, true);
        $active->detach();
        $request->end();
    }
    verify($ids[0] !== $ids[1], 'distinct traces');
    if ($scenario === 'full') {
        $linked = [];
        foreach (array_slice($exporter->getSpans(), $first) as $span) {
            if (!in_array($span->getName(), ['PDO::prepare', 'PDOStatement::execute', 'PDOStatement::fetchAll'], true)) { continue; }
            verify($span->getAttributes()->get('db.query.text') === $template, 'original prepared SQL ' . $span->getName());
            verify($span->getAttributes()->get('db.system.alias') === $alias, 'span alias');
            $linked[] = $span->getName();
        }
        verify(count($linked) === 5, 'expected one prepare and two execute/fetchAll pairs');
        $_GET = ['q' => 'PRIVATE_INPUT_7bc1'];
        $bound = $pdo->prepare('SELECT ?');
        $bound->execute(['PRIVATE_INPUT_7bc1']);
        verify($bound->fetchColumn() === 'PRIVATE_INPUT_7bc1', 'bound parameter changed');
        verify($pdo->query("SELECT 'PRIVATE_INPUT_7bc1'")->fetchColumn() === 'PRIVATE_INPUT_7bc1', 'literal changed');
        $_GET = [];
    }
    $pdo->exec('DROP TABLE dbm_probe');
    echo ($argv[2] ?? $scenario) . " $system " . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . " passed\n";
}
foreach ($exporter->getSpans() as $span) {
    $text = $span->getAttributes()->get('db.query.text');
    verify(!str_contains((string) $text, '/*'), 'annotated span ' . $span->getName());
}
$scope->detach();
