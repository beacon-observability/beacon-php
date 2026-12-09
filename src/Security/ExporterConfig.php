<?php

declare(strict_types=1);

namespace Beacon\PHP\Security;

/** Security-owned settings. Errors deliberately never contain supplied values. */
final class ExporterConfig
{
    public string $mode = 'none';
    public array $endpoints = ['findings' => null, 'sbom' => null];
    public array $errors = [];
    public array $headers = [];
    public array $tls = [];
    public string $compression = 'gzip';
    public int $timeout = 10000;
    public int $attempts = 5;
    public int $elapsed = 30000;
    public int $initialBackoff = 200;
    public int $maxBackoff = 10000;
    public int $maxEvents = 1000;
    public int $maxBytes = 1048576;
    public int $flushInterval = 5000;
    public int $shutdown = 1000;
    public const QUEUE_EVENTS = 2048;
    public const QUEUE_BYTES = 8388608;
    public const SBOM_PARTS = 256;
    public const RESPONSE_BYTES = 1048576;

    public function __construct()
    {
        try {
            $this->mode = self::env('MODE', 'none');
            if (!in_array($this->mode, ['none', 'http', 'grpc'], true)) { throw new \InvalidArgumentException(); }
            if ($this->mode === 'none') { return; }
            if ($this->mode === 'grpc') { $this->errors[] = 'grpc_unavailable'; return; }
            $this->compression = self::env('COMPRESSION', 'gzip');
            if (!in_array($this->compression, ['none', 'gzip'], true)) { throw new \InvalidArgumentException(); }
            $this->timeout = self::integer('TIMEOUT_MS', 10000, 300000);
            $this->attempts = self::integer('RETRY_MAX_ATTEMPTS', 5, 100);
            $this->elapsed = self::integer('RETRY_MAX_ELAPSED_MS', 30000, 600000);
            $this->initialBackoff = self::integer('RETRY_INITIAL_BACKOFF_MS', 200, 600000);
            $this->maxBackoff = self::integer('RETRY_MAX_BACKOFF_MS', 10000, 600000);
            if ($this->maxBackoff < $this->initialBackoff) { throw new \InvalidArgumentException(); }
            $this->maxEvents = self::integer('BATCH_MAX_EVENTS', 1000, 1000);
            $this->maxBytes = self::integer('BATCH_MAX_BYTES', 1048576, 4194304);
            $this->flushInterval = self::integer('BATCH_FLUSH_INTERVAL_MS', 5000, 600000);
            $this->shutdown = self::integer('SHUTDOWN_TIMEOUT_MS', 1000, 30000);
            $this->headers = self::parseHeaders(self::env('HEADERS', ''));
            foreach (['CA_FILE' => 'cafile', 'CERT_FILE' => 'local_cert', 'KEY_FILE' => 'local_pk'] as $key => $option) {
                $path = self::env('TLS_' . $key, '');
                if ($path !== '') {
                    if (!is_file($path) || !is_readable($path)) { throw new \InvalidArgumentException(); }
                    $this->tls[$option] = $path;
                }
            }
            if (isset($this->tls['local_cert']) !== isset($this->tls['local_pk'])) { throw new \InvalidArgumentException(); }
        } catch (\Throwable) {
            $this->errors[] = 'invalid_exporter_configuration';
            return;
        }
        foreach (['findings' => '/v1/security/findings', 'sbom' => '/v1/security/sbom/snapshots'] as $signal => $path) {
            try {
                $enabled = getenv('BEACON_SECURITY_' . strtoupper($signal) . '_EXPORTER_ENABLED');
                if ($enabled !== false && !in_array(strtolower($enabled), ['true', 'false'], true)) { throw new \InvalidArgumentException(); }
                if ($enabled !== false && strtolower($enabled) === 'false') { continue; }
                $override = getenv('BEACON_SECURITY_' . strtoupper($signal) . '_EXPORTER_ENDPOINT');
                $base = self::env('ENDPOINT', '');
                if ($override !== false && $override !== '') { $url = $override; }
                elseif ($base !== '') {
                    self::url($base);
                    if (parse_url($base, PHP_URL_QUERY) !== null) { throw new \InvalidArgumentException(); }
                    $url = rtrim($base, '/') . $path;
                } else { continue; }
                self::url($url);
                $this->endpoints[$signal] = $url;
            } catch (\Throwable) { $this->errors[] = 'invalid_' . $signal . '_configuration'; }
        }
    }

    private static function env(string $suffix, string $default): string
    {
        $value = getenv('BEACON_SECURITY_EXPORTER_' . $suffix);
        return $value === false ? $default : $value;
    }

    private static function integer(string $suffix, int $default, int $max): int
    {
        $value = self::env($suffix, (string) $default);
        if (!ctype_digit($value) || strlen($value) > 9 || (int) $value < 1 || (int) $value > $max) { throw new \InvalidArgumentException(); }
        return (int) $value;
    }

    private static function url(string $url): void
    {
        $parts = parse_url($url);
        if ($parts === false || !in_array($parts['scheme'] ?? '', ['http', 'https'], true) || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']) || isset($parts['query'])
            || preg_match('/[\x00-\x20\x7f]/', $url)) { throw new \InvalidArgumentException(); }
    }

    public static function parseHeaders(string $value): array
    {
        $headers = [];
        if ($value === '') { return $headers; }
        foreach (explode(',', $value) as $pair) {
            if (preg_match('/[\x00-\x1f\x7f]/', $pair)) { throw new \InvalidArgumentException('Invalid Security header'); }
            $parts = explode('=', $pair, 2);
            if (count($parts) !== 2) { throw new \InvalidArgumentException('Invalid Security header'); }
            $name = strtolower(trim($parts[0]));
            $value = rawurldecode(trim($parts[1]));
            if (!preg_match('/\A[a-z0-9!#$%&\x27*+.^_`|~-]+\z/D', $name) || preg_match('/[\x00-\x1f\x7f]/', $value)
                || in_array($name, ['content-type', 'accept', 'content-encoding', 'content-length', 'host', 'user-agent', 'transfer-encoding', 'connection', 'expect', 'accept-encoding'], true)
                || isset($headers[$name])) { throw new \InvalidArgumentException('Invalid Security header'); }
            $headers[$name] = $value;
        }
        return $headers;
    }
}
