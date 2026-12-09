"""Require actual OTLP Trace receipt and isolation from dedicated Security export."""
import re
import sys
from pathlib import Path


text = Path(sys.argv[1]).read_text()
for scope in ['io.beacon.php.http', 'io.opentelemetry.contrib.php.pdo',
              'io.opentelemetry.contrib.php.guzzle', 'io.opentelemetry.contrib.php.symfony',
              'io.opentelemetry.contrib.php.laravel.http.kernel']:
    assert f'InstrumentationScope {scope}' in text, f'Missing Collector scope: {scope}'
for scope in ['io.beacon.php.http', 'io.opentelemetry.contrib.php.symfony',
              'io.opentelemetry.contrib.php.laravel.http.kernel']:
    pattern = re.escape('InstrumentationScope ' + scope) + r'[^\n]*\nSpan #\d+\n\s+Trace ID\s+: 12345678901234567890123456789012\n\s+Parent ID\s+: 1234567890123456'
    assert re.search(pattern, text), f'Incoming parent not preserved for {scope}'
for service in ['beacon-standalone-fpm-validation', 'beacon-standalone-apache-validation']:
    assert service in text, f'Missing server receipt: {service}'
assert 'beacon.security.finding' not in text and 'beacon.security.sbom.inventory' not in text, 'Security must never use generic OTLP Logs'
print('Collector confirmed standalone HTTP/framework/client spans and W3C parent; no Security LogRecords.')
