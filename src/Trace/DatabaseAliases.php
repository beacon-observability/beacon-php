<?php

declare(strict_types=1);

namespace Beacon\PHP\Trace;

final readonly class DatabaseAliases
{
    public const SPACE = " \t\n\r\v\f";

    private const ALIASES = [
        'adabas' => 'softwareag.adabas', 'cosmosdb' => 'azure.cosmosdb', 'db2' => 'ibm.db2',
        'dynamodb' => 'aws.dynamodb', 'firebird' => 'firebirdsql', 'h2' => 'h2database',
        'hanadb' => 'sap.hana', 'informix' => 'ibm.informix', 'ingres' => 'actian.ingres',
        'intersystems_cache' => 'intersystems.cache', 'maxdb' => 'sap.maxdb', 'mssql' => 'microsoft.sql_server',
        'netezza' => 'ibm.netezza', 'oracle' => 'oracle.db', 'postgres' => 'postgresql',
        'redshift' => 'aws.redshift', 'spanner' => 'gcp.spanner',
    ];

    public static function system(string $name): string
    {
        $name = strtolower(trim($name, self::SPACE));
        return self::ALIASES[$name] ?? $name;
    }

    /** @param array<string, string> $rules */
    private function __construct(private array $rules) {}

    public static function parse(?string $mapping, ?callable $warn = null): self
    {
        $rules = [];
        $invalid = false;
        foreach (explode(',', (string) $mapping) as $item) {
            if (trim($item, self::SPACE) === '') { continue; }
            [$key, $alias] = array_pad(explode('=', $item, 2), 2, '');
            $key = self::system($key);
            $alias = trim($alias, self::SPACE);
            if (!preg_match('/^[a-z][a-z0-9._-]*$/D', $key) || $alias === '' || preg_match('/[=\x00-\x1f\x7f]/', $alias)) {
                $invalid = true;
                continue;
            }
            // Keep a tombstone so later entries cannot restore a conflicting key.
            if (array_key_exists($key, $rules) && $rules[$key] !== $alias) {
                $invalid = true;
                $alias = null;
            }
            $rules[$key] = $alias;
        }
        if ($invalid) { ($warn ?? 'error_log')('Beacon: ignored invalid or conflicting database aliases'); }
        return new self(array_filter($rules, 'is_string'));
    }

    public function isEmpty(): bool
    {
        return !$this->rules;
    }

    public function resolve(mixed $stable, mixed $legacy = null): ?string
    {
        foreach ([$stable, $legacy] as $value) {
            if (!is_string($value)) { continue; }
            $system = self::system($value);
            if ($system !== '') { return $this->rules[$system] ?? null; }
        }
        return null;
    }
}
