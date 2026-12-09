<?php

declare(strict_types=1);

putenv('BEACON_SECURITY_ENABLED=true');
putenv('BEACON_SECURITY_BOOTSTRAP=manual');
putenv('BEACON_SECURITY_EXPORTER_MODE=http');
putenv('BEACON_SECURITY_EXPORTER_ENDPOINT=' . $_SERVER['BEACON_WIRE_ENDPOINT']);
putenv('BEACON_SECURITY_EXPORTER_SHUTDOWN_TIMEOUT_MS=500');
putenv('OTEL_LOGS_EXPORTER=none');
putenv('OTEL_TRACES_EXPORTER=none');
require dirname(__DIR__, 3) . '/vendor/autoload.php';
\Beacon\PHP\Security\Runtime::boot(\OpenTelemetry\SDK\Resource\ResourceInfo::create(
    \OpenTelemetry\SDK\Common\Attribute\Attributes::create(['service.name' => 'fpm-wire-service']),
));
exec('true');
echo 'SERVER_OK';
