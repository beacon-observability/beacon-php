<?php

declare(strict_types=1);
use Beacon\PHP\Security\SnapshotHash;

require __DIR__ . '/codec.php';
require __DIR__ . '/Receiver.php';

$scenarios = json_decode(file_get_contents(__DIR__ . '/spec/receiver-scenarios.json'), true, flags: JSON_THROW_ON_ERROR);
foreach ($scenarios['scenarios'] as $scenario) {
    $receiver = new SecurityReceiver();
    foreach ($scenario['steps'] as $index => $step) {
        $rejected = $receiver->receive(request($step['request']));
        $label = $scenario['name'] . ':' . $index;
        verify($rejected === $step['expect']['rejected_event_ids'], $label . ': rejections');
        verify(array_keys($receiver->findings) === $step['expect']['finding_event_ids'], $label . ': finding state');
        $expected = $step['expect']['inventory'];
        if ($expected === null) { verify($receiver->inventory === null, $label . ': absent baseline'); continue; }
        $actual = $receiver->inventory;
        $dependencies = $actual['dependencies'];
        unset($actual['dependencies'], $expected['dependencies']);
        verify($actual == $expected, $label . ': inventory identity/hash/parts');
        verify(SnapshotHash::canonical($dependencies) === SnapshotHash::canonical($step['expect']['inventory']['dependencies']), $label . ': complete inventory after step');
    }
}
echo "10 receiver state scenarios passed with fresh semantic receiver state.\n";
