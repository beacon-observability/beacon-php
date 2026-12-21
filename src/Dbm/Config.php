<?php

declare(strict_types=1);

namespace Beacon\PHP\Dbm;

final readonly class Config
{
    public const SPACE = " \t\n\r\v\f";

    private function __construct(public string $mode, public bool $append) {}

    public static function parse(array $env, array $properties = [], ?callable $warn = null): self
    {
        $read = static function (string $property, string $key, string $default) use ($env, $properties): string {
            foreach ([$properties[$property] ?? '', $env[$key] ?? ''] as $value) {
                $value = trim((string) $value, self::SPACE);
                if ($value !== '') { return strtolower($value); }
            }
            return $default;
        };
        $mode = $read('beacon.dbm.propagation.mode', 'BEACON_DBM_PROPAGATION_MODE', 'disabled');
        $append = $read('beacon.dbm.always-append-sql-comment', 'BEACON_DBM_ALWAYS_APPEND_SQL_COMMENT', 'false');
        $invalidMode = !in_array($mode, ['disabled', 'service', 'full'], true);
        $invalidAppend = $mode !== 'disabled' && !$invalidMode && !in_array($append, ['true', 'false'], true);
        if ($invalidMode || $invalidAppend) {
            ($warn ?? 'error_log')('Beacon DBM: invalid configuration, using the affected setting default');
        }
        return new self($invalidMode ? 'disabled' : $mode, !$invalidMode && $mode !== 'disabled' && $append === 'true');
    }
}
