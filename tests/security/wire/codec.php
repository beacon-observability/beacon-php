<?php

declare(strict_types=1);

use Beacon\PHP\Security\SnapshotHash;
use Beacon\PHP\Security\Wire;
use Beacon\Security\V1 as Proto;

require getenv('BEACON_WIRE_AUTOLOAD') ?: dirname(__DIR__, 3) . '/vendor/autoload.php';

function verify(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
}

function request(string $name): Proto\ExportFindingsRequest|Proto\PublishSbomRequest
{
    $message = str_starts_with($name, 'finding-') ? new Proto\ExportFindingsRequest() : new Proto\PublishSbomRequest();
    $message->mergeFromString(file_get_contents(__DIR__ . '/spec/' . $name . '/request.bin'));
    return $message;
}

$manifest = json_decode(file_get_contents(__DIR__ . '/spec/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
foreach ($manifest['vectors'] as $vector) {
    $message = request($vector['name']);
    $class = $message::class;
    $expected = new $class();
    $expected->mergeFromJsonString(file_get_contents(__DIR__ . '/spec/' . $vector['name'] . '/request.json'), true);
    verify($message->serializeToJsonString() === $expected->serializeToJsonString(), $vector['name'] . ': known fields/types/oneofs/presence');
    $roundtrip = new $class();
    $roundtrip->mergeFromString($message->serializeToString());
    verify($roundtrip->serializeToJsonString() === $message->serializeToJsonString(), $vector['name'] . ': PHP encode/decode');
    if (isset($vector['unknown_field_suffix_hex'])) {
        verify(str_contains($roundtrip->serializeToString(), hex2bin($vector['unknown_field_suffix_hex'])), 'Unknown additive field retained');
    }
    $valid = true;
    try { Wire::validateRequest($message); } catch (InvalidArgumentException) { $valid = false; }
    verify($valid === $vector['valid'], $vector['name'] . ': semantic validation');
}
$hashJson = file_get_contents(__DIR__ . '/spec/snapshot-hash-v1.json');
// Preserve valid pairs; PHP cannot represent an unpaired surrogate as a Unicode string.
$hashJson = preg_replace('/\\\\ud800(?!\\\\u[dD][c-fC-F][0-9a-fA-F]{2})/', '__INVALID_HIGH__', $hashJson);
$hashJson = str_replace('\\udfff', '__INVALID_LOW__', $hashJson);
$hashes = json_decode($hashJson, true, flags: JSON_THROW_ON_ERROR);
foreach ($hashes['vectors'] as $vector) {
    verify(SnapshotHash::canonical($vector['dependencies']) === $vector['canonical_json'], $vector['name'] . ': canonical bytes');
    verify(SnapshotHash::digest($vector['dependencies']) === $vector['sha256'], $vector['name'] . ': SHA-256');
}
foreach ($hashes['invalid_inputs'] as $vector) {
    $dependencies = $vector['dependencies'];
    if ($vector['name'] === 'unpaired-high-surrogate') { $dependencies[0]['name'] = "\xed\xa0\x80"; }
    if ($vector['name'] === 'unpaired-low-surrogate') { $dependencies[0]['name'] = "\xed\xbf\xbf"; }
    $rejected = false;
    try { SnapshotHash::digest($dependencies); } catch (InvalidArgumentException) { $rejected = true; }
    verify($rejected, $vector['name'] . ': invalid hash input');
}
try { SnapshotHash::digest([['name' => "\xff"]]); throw new RuntimeException('Invalid UTF-8 accepted'); } catch (InvalidArgumentException) {}
$partials = json_decode(file_get_contents(__DIR__ . '/spec/partial-success-v1.json'), true, flags: JSON_THROW_ON_ERROR);
foreach ($partials['vectors'] as $vector) {
    $response = new Proto\ExportFindingsResponse();
    $response->mergeFromJsonString(json_encode((object) $vector['response'], JSON_THROW_ON_ERROR));
    $valid = true;
    try { $result = Wire::partial($response, $vector['request_event_ids']); } catch (UnexpectedValueException) { $valid = false; }
    verify($valid === $vector['valid'], $vector['name'] . ': PartialSuccess validity');
    if ($valid) {
        verify($result['retry'] === $vector['retry_event_ids'] && $result['failed'] === $vector['failed_event_ids'], $vector['name'] . ': rejection policy');
    }
}
$event = ['occurrence_id' => 'ev', 'observed_at' => '2026-10-02T00:00:00.123456789Z', 'instance_id' => 'process',
    'finding_id' => 'finding-1', 'fingerprint_version' => 1, 'rule' => 'sql_injection'];
$finding = Wire::finding($event);
verify((string) $finding->getTimeUnixNano() === '1790899200123456789', 'Exact nanoseconds without float conversion');
verify($finding->hasSink() && $finding->hasCoverage() && $finding->hasAttackEvidence(), 'Required empty messages retained');
verify($finding->getAttackEvidence()->getReason() === 'analysis_unavailable', 'Unavailable analysis defaults');
foreach ([null, [], ['status' => ''], ['status' => 'invalid'], ['status' => 'unknown', 'reason' => null]] as $attack) {
    try { Wire::finding($event + ['attack_evidence' => $attack]); throw new RuntimeException('Explicit malformed analysis accepted'); } catch (InvalidArgumentException) {}
}
$event['attack_evidence'] = ['status' => 'unknown', 'reason' => 'approximate_flow_without_policy'];
verify(Wire::finding($event)->getAttackEvidence()->getReason() === 'approximate_flow_without_policy', 'Existing unknown reason preserved');
$event['attack_evidence']['reason'] = '';
verify(Wire::finding($event)->getAttackEvidence()->getReason() === '', 'Explicit empty reason retained');
$resource = ['service.name' => 'programmatic', 'count' => 42, 'flag' => true, 'ratio' => 1.5, 'array' => [0, null, false, ''],
    'process.command_line' => 'SECRET', 'process.command_args' => ['SECRET']];
$context = Wire::context($resource);
verify(!str_contains($context->serializeToString(), 'SECRET') && $resource['process.command_line'] === 'SECRET', 'Sanitized copy of SDK Resource');
$attributes = iterator_to_array($context->getResource()->getAttributes());
verify($attributes[1]->getValue()->getValue() === 'int_value' && $attributes[1]->getValue()->getIntValue() === 42, 'Integer Resource type');
verify($attributes[2]->getValue()->getValue() === 'bool_value' && $attributes[3]->getValue()->getValue() === 'double_value', 'Boolean/double Resource types');
$values = $attributes[4]->getValue()->getArrayValue()->getValues();
verify(count($values) === 4 && $values[1]->getValue() === '' && $values[2]->getValue() === 'bool_value', 'Empty array slot and optional zero positions');
echo "33 request, 11 valid/5 invalid hash, 5 PartialSuccess vectors and mapper/privacy tests passed.\n";
