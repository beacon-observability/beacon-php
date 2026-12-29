<?php

declare(strict_types=1);

// Deliberately independent of Composer's global ClassLoader and PSR class identities.
return (static function (bool $tracing): ?\BeaconStandalone\Beacon\PHP\Dbm\PdoRuntime {
    $root = __DIR__;
    $map = require $root . '/classmap.php';
    spl_autoload_register(static function (string $class) use ($root, $map): void {
        if (isset($map[$class])) { require $root . '/' . $map[$class]; }
    }, true, false);
    $aliases = \BeaconStandalone\Beacon\PHP\Trace\DatabaseAliases::parse((string) getenv('BEACON_SERVICE_MAPPING'));
    if ($tracing) { \BeaconStandalone\Beacon\PHP\Trace\DatabaseAliasProcessor::register($aliases); }
    $dbm = \BeaconStandalone\Beacon\PHP\Dbm\PdoRuntime::beforeInstrumentation($tracing, $aliases);
    if (!$tracing) { return $dbm; }
    foreach (require $root . '/autoload-files.php' as $file) { require_once $root . '/' . $file; }
    return $dbm;
})($beaconTracing ?? true);
