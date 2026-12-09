<?php

declare(strict_types=1);

use Beacon\PHP\Security\Collector;
use Beacon\PHP\Security\Contract;
use Beacon\PHP\Security\Events;
use Beacon\PHP\Security\Sbom;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

// PHP rejects unpaired JSON surrogates. Apply the contract's U+FFFD replacement
// to isolated escapes before decoding, preserving paired surrogate escapes.
$json = file_get_contents(__DIR__ . '/spec/fingerprint-v1.json');
$json = preg_replace_callback('/\\\\u[dD][89aAbB][0-9a-fA-F]{2}\\\\u[dD][c-fC-F][0-9a-fA-F]{2}|\\\\u[dD][89a-fA-F][0-9a-fA-F]{2}/',
    static fn (array $m): string => strlen($m[0]) === 12 ? $m[0] : '\\ufffd', $json);
$vectors = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
foreach ($vectors['vectors'] as $vector) {
    check(Contract::fingerprint($vector['input']) === $vector['expected'], $vector['name']);
}
$input = $vectors['vectors'][0]['input'];
$input['source_signatures'] = ["type|\u{E000}", "type|\u{10000}"];
$a = Contract::fingerprint($input);
$input['source_signatures'] = array_reverse($input['source_signatures']);
check($a === Contract::fingerprint($input), 'UTF-16 ordering must be independent of input order');
$manifest = json_decode(file_get_contents(dirname(__DIR__, 2) . '/resources/security-contract.json'), true, flags: JSON_THROW_ON_ERROR);
check($manifest['commit'] === Contract::SPEC_COMMIT && $manifest['schema_version'] === Contract::SCHEMA_VERSION
    && $manifest['fingerprint_version'] === Contract::FINGERPRINT_VERSION, 'Artifact provenance must match implemented contract');
check(!Contract::enabled('BEACON_SECURITY_ENABLED'), 'Test suite expects Security disabled by default');
putenv('SECURITY_ENABLED=true');
check(!Contract::enabled('BEACON_SECURITY_ENABLED'), 'Legacy settings must not enable Security');
putenv('SECURITY_ENABLED');

$directory = sys_get_temp_dir() . '/beacon-security-contract-' . bin2hex(random_bytes(8));
putenv('BEACON_SECURITY_LOCAL_OUTPUT_ENABLED=true');
putenv('BEACON_SECURITY_OUTPUT=' . $directory);
$events = new Events(['service.name' => 'orders', 'service.namespace' => 'shop', 'tenant.id' => 'tenant-a']);
check($events->applicationId() === 'app-' . hash('sha256', 'shop|orders'), 'OTel fingerprint scope');
$read = static function () use ($directory): array {
    $path = glob($directory . '/php-*/evidence.jsonl')[0];
    return array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($path, FILE_IGNORE_NEW_LINES));
};
$collector = new Collector($events);
$_GET = ['query' => 'PRIVATE_REQUEST_VALUE'];
$_POST = $_COOKIE = [];
for ($i = 0; $i < 2; ++$i) { $collector->observe('PDO::query', 'select PRIVATE_REQUEST_VALUE', 'sql_injection', 'sql_template'); }
$collector->observe('PDO::query', 'select 1', 'sql_injection', 'sql_template');
$collector->observe('exec', 'true', 'command_execution', 'shell_script');
Sbom::snapshot($events, hrtime(true) / 1000000000);
$records = $read();
check(count($records) === 3, 'Deduplication, command observation and inventory');
$events->inventory([['name' => 'unknown-process-timing']], [], 1);
check(count($read()) === 3, 'Retained local schema never fabricates or emits missing required process timing');
$event = json_decode($records[0]['body'], true, flags: JSON_THROW_ON_ERROR);
$event['occurrence_id'] = $records[0]['attributes']['event_id'];
check($event['sources'][0]['value_length'] === 21 && $event['ranges'][0]['start'] === 7, 'Source metadata and byte ranges');
check($event['attack_evidence']['status'] === 'unknown' && !$event['collection_complete'], 'No exploit or completeness claim');
check($event['precision'] === 'conservative' && $event['schema_version'] === 2, 'Retained local schema and precision');
check(!str_contains(implode('', array_column($records, 'body')), 'PRIVATE_REQUEST_VALUE'), 'Never emit raw values');
$event['attack_evidence']['status'] = 'no_evidence';
for ($i = 0; $i < 300; ++$i) { $events->emit('beacon.security.finding', $event); }
check(count($read()) === 3 && $events->dropped === 0, 'Filtering consumes no admission budget');
$event['attack_evidence']['status'] = 'unknown';
$events->emit('beacon.security.finding', $event);
check(count($read()) === 4, 'Unknown eligible');
putenv('BEACON_SECURITY_EXPORT_NO_EVIDENCE_ENABLED=true');
$event['attack_evidence']['status'] = 'no_evidence';
$events->emit('beacon.security.finding', $event);
check(count($read()) === 5, 'Opt-in no-evidence export');
putenv('BEACON_SECURITY_EXPORT_NO_EVIDENCE_ENABLED');
$events->emit('beacon.security.health');
check(count($read()) === 5, 'No legacy health events');
$dependencies = array_map(static fn (int $i): array => ['name' => $i . str_repeat('"汉😀', 100), 'version' => '1'], range(0, 99));
$collectionTime = ceil(hrtime(true) / 1000000000);
$events->inventory($dependencies, Contract::processTiming(), $collectionTime);
$parts = array_slice($read(), 5);
check(count($parts) > 1, 'Retained local multipart inventory');
$assembled = [];
foreach ($parts as $record) {
    check(strlen($record['body']) <= 65536, 'Local byte budget');
    array_push($assembled, ...json_decode($record['body'], true)['dependencies']);
}
check($assembled === $dependencies, 'Each dependency appears once');
$before = count($read());
$events->inventory([['name' => str_repeat('x', 100000), 'version' => '1']], [], $collectionTime + 300);
check(count($read()) === $before, 'Oversized local inventory emits no partial list');
$events->inventory($dependencies, Contract::processTiming(), $collectionTime + 300);
check(count($read()) === $before, 'Failed collection preserves baseline');
$events->inventory([], Contract::processTiming(), $collectionTime + 600);
check(count($read()) === $before + 1, 'Genuine empty replacement');
$events->inventory([], Contract::processTiming(), $collectionTime + 2399);
check(count($read()) === $before + 1, 'Unchanged collection before resend deadline');
$events->inventory([], Contract::processTiming(), $collectionTime + 2400);
check(count($read()) === $before + 2, 'Unchanged collection at resend deadline');
$event['observed_at'] = '2026-10-02T00:00:00.123456789Z';
$event['occurrence_id'] = 'retry-stable-id';
$event['attack_evidence']['status'] = 'unknown';
$events->emit('beacon.security.finding', $event);
$events->emit('beacon.security.finding', $event);
$recent = array_slice($read(), -2);
check($recent[0] === $recent[1] && $recent[0]['time_unix_nano'] === '1790899200123456789', 'Exact local timestamp and identity');
if (($path = getenv('BEACON_TEST_EVENTS')) !== false) {
    file_put_contents($path, implode("\n", array_column($read(), 'body')) . "\n");
}
check((fileperms(glob($directory . '/php-*/application.cdx.json')[0]) & 0777) === 0600, 'Private CycloneDX permissions');
putenv('BEACON_SECURITY_OUTPUT=' . __FILE__ . '/invalid');
$local = new Events(['service.name' => 'orders']);
check($local->failures === 1, 'Local failure does not create remote diagnostics');
putenv('BEACON_SECURITY_LOCAL_OUTPUT_ENABLED');
putenv('BEACON_SECURITY_OUTPUT');
foreach (glob($directory . '/php-*/*') as $file) { unlink($file); }
foreach (glob($directory . '/php-*') as $dir) { rmdir($dir); }
rmdir($directory);
echo "Security fingerprint, privacy, filtering, local compatibility and publication tests passed.\n";
