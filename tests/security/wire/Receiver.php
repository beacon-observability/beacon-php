<?php

declare(strict_types=1);

use Beacon\PHP\Security\SnapshotHash;
use Beacon\PHP\Security\Wire;
use Beacon\Security\V1 as Proto;

/** Test-only semantic state adapter. This is not production receiver storage. */
final class SecurityReceiver
{
    public array $findings = [];
    public ?array $inventory = null;
    private array $collections = [];
    private int $latest = 0;

    public function receive(Proto\ExportFindingsRequest|Proto\PublishSbomRequest $request): array
    {
        $rejected = [];
        if ($request instanceof Proto\ExportFindingsRequest) {
            foreach ($request->getFindings() as $finding) {
                $id = $finding->getEventId();
                try {
                    Wire::validateFinding($finding);
                    $content = $finding->serializeToJsonString();
                    if (isset($this->findings[$id]) && $this->findings[$id] !== $content) { throw new InvalidArgumentException(); }
                    $this->findings[$id] = $content;
                } catch (InvalidArgumentException) { $rejected[] = $id; }
            }
        } else {
            $snapshot = $request->getSnapshot();
            $id = $snapshot->getEventId();
            try {
                Wire::validateSnapshot($snapshot);
                $key = $snapshot->getInstanceId() . '|' . $snapshot->getCollectionId();
                $index = $snapshot->hasPartIndex() ? $snapshot->getPartIndex() : 0;
                $count = $snapshot->hasPartCount() ? $snapshot->getPartCount() : 1;
                $metadata = clone $snapshot;
                $metadata->setEventId('')->setDependencies([])->clearPartIndex();
                $identity = $metadata->serializeToJsonString();
                $old = $this->collections[$key] ?? ['metadata' => $identity, 'parts' => []];
                if ($old['metadata'] !== $identity || (isset($old['parts'][$index]) && $old['parts'][$index]->serializeToJsonString() !== $snapshot->serializeToJsonString())) { throw new InvalidArgumentException(); }
                $old['parts'][$index] = clone $snapshot;
                ksort($old['parts']);
                $this->collections[$key] = $old;
                if (count($old['parts']) === $count) {
                    $dependencies = $ids = [];
                    foreach ($old['parts'] as $part) {
                        array_push($dependencies, ...iterator_to_array($part->getDependencies()));
                        $ids[] = $part->getEventId();
                    }
                    if (SnapshotHash::digest($dependencies) !== $snapshot->getSnapshotHash()) { throw new InvalidArgumentException(); }
                    if ($snapshot->getTimeUnixNano() >= $this->latest) {
                        $this->latest = (int) $snapshot->getTimeUnixNano();
                        $this->inventory = ['instance_id' => $snapshot->getInstanceId(), 'collection_id' => $snapshot->getCollectionId(),
                            'dependencies' => $dependencies, 'snapshot_hash' => $snapshot->getSnapshotHash(), 'event_ids' => $ids];
                    }
                }
            } catch (InvalidArgumentException) { $rejected[] = $id; }
        }
        return $rejected;
    }
}
