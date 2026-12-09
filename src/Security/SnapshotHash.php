<?php

declare(strict_types=1);

namespace Beacon\PHP\Security;

use Beacon\Security\V1\Component;

/** Strict UTF-8 inventory identity, independent of fingerprint v1 and local JSON. */
final class SnapshotHash
{
    public static function component(array|Component $dependency): array
    {
        if ($dependency instanceof Component) {
            $value = ['name' => $dependency->getName(), 'version' => $dependency->getVersion()];
            if ($dependency->hasIdentityHash()) { $value['identity_hash'] = $dependency->getIdentityHash(); }
            if ($dependency->hasArtifactSha256()) { $value['artifact_sha256'] = $dependency->getArtifactSha256(); }
        } else {
            $value = ['name' => $dependency['name'] ?? null, 'version' => array_key_exists('version', $dependency) ? $dependency['version'] : ''];
            foreach (['identity_hash', 'artifact_sha256'] as $key) {
                if (array_key_exists($key, $dependency)) { $value[$key] = $dependency[$key]; }
            }
        }
        foreach ($value as $field) {
            if (!is_string($field) || !preg_match('//u', $field)) { throw new \InvalidArgumentException('Invalid inventory string'); }
        }
        if ($value['name'] === '') { throw new \InvalidArgumentException('Missing dependency name'); }
        ksort($value, SORT_STRING);
        return $value;
    }

    public static function canonical(iterable $dependencies): string
    {
        $encoded = [];
        foreach ($dependencies as $dependency) {
            $encoded[] = json_encode(self::component($dependency), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS);
        }
        sort($encoded, SORT_STRING);
        return '[' . implode(',', $encoded) . ']';
    }

    public static function digest(iterable $dependencies): string
    {
        return hash('sha256', self::canonical($dependencies));
    }
}
