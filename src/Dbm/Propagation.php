<?php

declare(strict_types=1);

namespace Beacon\PHP\Dbm;

final class Propagation
{
    public const KEYS = ['db.namespace', 'db.system.alias', 'db.system.name', 'deployment.environment.name',
        'server.address', 'service.name', 'service.version', 'traceparent'];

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
        $name = strtolower(trim($name, Config::SPACE));
        return self::ALIASES[$name] ?? $name;
    }

    private static function field(array $attributes, string $key, string $legacy): string
    {
        foreach ([$key, $legacy] as $name) {
            $value = $attributes[$name] ?? null;
            if (is_string($value) && trim($value, Config::SPACE) !== '') { return $value; }
        }
        return '';
    }

    public static function comment(array $attributes, ?string $traceparent = null): string
    {
        $attributes['db.system.name'] = self::system(self::field($attributes, 'db.system.name', 'db.system'));
        $attributes['db.namespace'] = self::field($attributes, 'db.namespace', 'db.name');
        $attributes['deployment.environment.name'] = self::field($attributes, 'deployment.environment.name', 'deployment.environment');
        $attributes['traceparent'] = null;
        if (in_array($attributes['db.system.name'], ['mysql', 'mariadb', 'postgresql'], true)
            && preg_match('/^00-(?!0{32})[a-f0-9]{32}-(?!0{16})[a-f0-9]{16}-[a-f0-9]{2}$/D', $traceparent ?? '')) {
            $attributes['traceparent'] = $traceparent;
        }
        $pairs = [];
        foreach (self::KEYS as $key) {
            $value = $attributes[$key] ?? null;
            if (is_string($value) && trim($value, Config::SPACE) !== '' && preg_match('//u', $value)) {
                $pairs[] = $key . "='" . rawurlencode($value) . "'";
            }
        }
        return $pairs ? '/*' . implode(',', $pairs) . '*/' : '';
    }

    public static function inject(Config $config, ?string $sql, array $attributes, bool $supported,
        bool $prepared, ?string $spanKind, ?string $traceparent): ?string
    {
        if (!$supported || $config->mode === 'disabled' || ($spanKind !== null && $spanKind !== 'CLIENT')
            || $sql === null || trim($sql, Config::SPACE . ';') === '') { return $sql; }
        $system = self::system(self::field($attributes, 'db.system.name', 'db.system'));
        $body = ltrim($sql, Config::SPACE);
        if ($system === '' || ($system === 'postgresql' && $body[0] === '{')) { return $sql; }
        $append = $config->append || preg_match('/^CALL[\x09-\x0d (]/i', $body)
            || ($system === 'postgresql' && str_contains($sql, '/*+'))
            || ($body[0] === '{' && in_array($system, ['mysql', 'mariadb', 'microsoft.sql_server'], true))
            || ($prepared && $system === 'microsoft.sql_server');
        $offset = Boundary::position($sql, $system, $append);
        if ($offset === null) { return $sql; }
        $comment = self::comment($attributes, $config->mode === 'full' && !$prepared && $spanKind === 'CLIENT' ? $traceparent : null);
        if ($comment === '') { return $sql; }
        $space = $offset > 0 && !str_contains(Config::SPACE, $sql[$offset - 1]) ? ' ' : '';
        return substr($sql, 0, $offset) . $space . $comment . ($append ? '' : ' ') . substr($sql, $offset);
    }
}
