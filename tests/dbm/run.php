<?php

declare(strict_types=1);

use Beacon\PHP\Dbm\Config;
use Beacon\PHP\Dbm\Propagation;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

function checkDbm(mixed $actual, mixed $expected, string $name): void
{
    if ($actual !== $expected) { throw new RuntimeException($name . ': ' . var_export($actual, true)); }
}

// beacon-spec@96826568a93065c906321b1726124d141a2bcf5f/test-vectors/trace-dbm-context-propagation.json
$vectors = json_decode(file_get_contents(__DIR__ . '/vectors.json'), true, flags: JSON_THROW_ON_ERROR);
foreach (['config_cases' => 10, 'format_cases' => 4, 'sql_cases' => 51] as $key => $count) {
    checkDbm(count($vectors[$key]), $count, $key);
}
foreach ($vectors['config_cases'] as $case) {
    $warnings = [];
    $config = Config::parse($case['env'], $case['properties'], static function ($message) use (&$warnings) { $warnings[] = $message; });
    checkDbm([$config->mode, $config->append, count($warnings)],
        [$case['expected']['propagation_mode'], $case['expected']['always_append_sql_comment'], (int) $case['expected']['warn_once']], $case['name']);
}
foreach ($vectors['format_cases'] as $case) {
    checkDbm(Propagation::comment($case['attributes'], $case['traceparent'] ?? null), $case['expected_comment'], $case['name']);
}
foreach ($vectors['sql_cases'] as $case) {
    $context = $case['context'];
    $config = Config::parse(['BEACON_DBM_PROPAGATION_MODE' => $case['config']['propagation_mode'],
        'BEACON_DBM_ALWAYS_APPEND_SQL_COMMENT' => $case['config']['always_append_sql_comment'] ? 'true' : 'false']);
    $inject = static fn ($sql) => Propagation::inject($config, $sql, $context['attributes'], $context['supported'],
        $context['statement_type'] === 'prepared', $context['span_kind'], $context['traceparent'] ?? null);
    checkDbm($inject($case['sql']), $case['expected_sql'], $case['name']);
    checkDbm($inject($case['expected_sql']), $case['expected_sql'], 'Idempotency: ' . $case['name']);
}
echo "Passed 65 DBM vectors and repeated injection checks.\n";

$full = Config::parse(['BEACON_DBM_PROPAGATION_MODE' => 'full', 'BEACON_DBM_ALWAYS_APPEND_SQL_COMMENT' => 'true']);
$trace = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';
foreach (['oracle', 'mssql', 'unknown'] as $engine) {
    $attrs = ['db.system' => $engine, 'db.query.parameter.0' => 'PRIVATE', 'traceparent' => $trace];
    $result = Propagation::inject($full, 'SELECT ?', $attrs, true, false, 'CLIENT', $trace);
    checkDbm(str_contains($result, 'traceparent') || str_contains($result, 'PRIVATE'), false, 'static-only target');
}
foreach ([
    ['postgres', "SELECT 'unclosed"], ['postgres', 'SELECT /* unclosed'],
    ['postgres', 'SELECT $tag$unclosed'], ['postgres', 'SELECT "unterminated'],
    ['mssql', 'SELECT [a]]b] -- note;'], ['mariadb', "SELECT 1 # note\r"],
    ['mysql', 'SELECT "a\\b"'], ['oracle', "SELECT nq'{it''s --}' -- tail"],
] as [$engine, $sql]) {
    checkDbm(Propagation::inject($full, $sql, ['db.system' => $engine], true, false, 'CLIENT', $trace), $sql, 'unsafe append');
}
$fields = ['db.system.name' => 'postgresql'];
foreach ([null, '', str_replace('00f067aa0ba902b7', '0000000000000000', $trace), $trace . "\n"] as $invalid) {
    checkDbm(Propagation::inject($full, 'SELECT 1', $fields, true, false, 'CLIENT', $invalid),
        "SELECT 1 /*db.system.name='postgresql'*/", 'invalid traceparent');
}
$default = Config::parse(['BEACON_DBM_PROPAGATION_MODE' => 'service']);
checkDbm(Propagation::inject($default, "\t SELECT '\xff'", $fields, true, false, null, null),
    "\t /*db.system.name='postgresql'*/ SELECT '\xff'", 'binary literal and indentation');
checkDbm(Propagation::inject($full, null, $fields, true, false, 'CLIENT', $trace), null, 'null SQL');
