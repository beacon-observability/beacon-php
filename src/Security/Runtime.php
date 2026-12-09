<?php

declare(strict_types=1);

namespace Beacon\PHP\Security;

use OpenTelemetry\SDK\Resource\ResourceInfo;

/** Native hooks remain in beacon-php-instrumentation; these are Beacon-only observers. */
final class Runtime
{
    private static ?self $instance = null;
    private static int $agentWork = 0;
    private bool $busy = false;
    private bool $closed = false;
    private Events $events;
    private Collector $collector;
    private int $failedHooks = 0;
    private readonly bool $sbomEnabled;
    private float $nextInventory = 0;
    private int $refreshSeconds;
    private readonly int $pid;

    public static function boot(?ResourceInfo $resource = null): void
    {
        if (self::$instance !== null && self::$instance->pid !== getmypid()) {
            self::$instance->events->cancel();
            self::$instance = null;
        }
        if (self::$instance !== null || !Contract::enabled('BEACON_SECURITY_ENABLED')
            || Contract::enabled('OTEL_SDK_DISABLED') || PHP_SAPI === 'phpdbg'
            || !in_array(getenv('BEACON_SECURITY_RUNTIME_PROFILE') ?: 'request', ['request', 'cli'], true)) {
            return;
        }
        try {
            self::$instance = new self($resource);
        } catch (\Throwable) {
            // Instrumentation must never fail application startup or reveal application data.
        }
    }

    private function __construct(?ResourceInfo $resource)
    {
        $this->pid = getmypid();
        $this->sbomEnabled = Contract::enabled('BEACON_SECURITY_SBOM_ENABLED', true);
        $this->busy = true;
        $available = function_exists('OpenTelemetry\\Instrumentation\\hook');
        if ($available) {
            $this->installHooks();
        }
        $this->events = new Events($resource);
        $this->collector = new Collector($this->events);
        $refresh = getenv('BEACON_SECURITY_SBOM_REFRESH_SECONDS') ?: '300';
        $this->refreshSeconds = ctype_digit($refresh) && (int) $refresh > 0 ? min((int) $refresh, 2147483647) : 300;
        $this->refreshInventory();
        $this->busy = false;
        // Security owns its lifecycle and never initializes or flushes a Logs provider.
        register_shutdown_function([$this, 'shutdown']);
    }

    private function installHooks(): void
    {
        foreach (['query', 'exec', 'prepare'] as $method) {
            $this->hook('PDO', $method, 0, 'sql_injection', 'sql_template');
        }
        foreach (['query', 'real_query', 'multi_query', 'prepare'] as $method) {
            $this->hook('mysqli', $method, 0, 'sql_injection', 'sql_template');
            $this->hook(null, 'mysqli_' . $method, 1, 'sql_injection', 'sql_template');
        }
        foreach (['exec', 'system', 'passthru', 'shell_exec', 'popen'] as $function) {
            $this->hook(null, $function, 0, 'command_execution', 'shell_script');
        }
        $this->hook(null, 'proc_open', 0, 'command_execution', 'shell_script');
        foreach (['file_get_contents', 'fopen', 'readfile', 'file'] as $function) {
            $this->hook(null, $function, 0, 'path_traversal', 'file_path', 'read', 'source');
        }
        $this->hook(null, 'file_put_contents', 0, 'path_traversal', 'file_path', 'write', 'target');
        $this->hook(null, 'unlink', 0, 'path_traversal', 'file_path', 'delete', 'target');
        foreach (['copy', 'rename'] as $function) {
            $this->hook(null, $function, 0, 'path_traversal', 'file_path', $function, 'source');
            $this->hook(null, $function, 1, 'path_traversal', 'file_path', $function, 'target');
        }
        $this->hook(null, 'curl_exec', -1, 'ssrf', 'destination_address');
    }

    private function hook(?string $class, string $function, int $argument, string $rule, string $role, string $operation = '', string $pathRole = ''): void
    {
        $name = ($class === null ? '' : $class . '::') . $function;
        $ok = \OpenTelemetry\Instrumentation\hook($class, $function, function (mixed $object, array $params) use ($name, $function, $argument, $rule, $role, $operation, $pathRole): void {
            if ($this->pid !== getmypid()) { return; } // Inherited hooks cannot send parent events.
            if ($this->busy || $this->closed || $this->isAgentWork()) {
                return;
            }
            $this->busy = true;
            try {
                $this->refreshInventory();
                $value = $argument < 0
                    ? (isset($params[0]) && $params[0] instanceof \CurlHandle ? curl_getinfo($params[0], CURLINFO_EFFECTIVE_URL) : null)
                    : ($params[$argument] ?? null);
                $actualRole = $role;
                // proc_open's argv form bypasses the shell: observe only its executable.
                if ($function === 'proc_open' && is_array($value)) {
                    $value = $value[0] ?? null;
                    $actualRole = 'executable';
                }
                if (is_string($value) && in_array($function, ['file_get_contents', 'fopen', 'readfile', 'file'], true)
                    && preg_match('/\Ahttps?:\/\//i', $value)) {
                    $this->collector->observe($name, $value, 'ssrf', 'destination_address');
                } else {
                    $actualOperation = $operation;
                    $actualPathRole = $pathRole;
                    if ($function === 'fopen') {
                        $mode = $params[1] ?? '';
                        $actualOperation = is_string($mode) && strpbrk($mode, 'waxc+') !== false ? 'write' : 'read';
                        $actualPathRole = $actualOperation === 'read' ? 'source' : 'target';
                    }
                    $this->collector->observe($name, $value, $rule, $actualRole, $actualOperation, $actualPathRole);
                }
            } catch (\Throwable) {
                // Hook arguments, return values, exceptions and application execution are untouched.
            } finally {
                $this->busy = false;
            }
        });
        if (!$ok) {
            ++$this->failedHooks;
        }
    }

    private function isAgentWork(): bool
    {
        if (self::$agentWork > 0) { return true; }
        if (!defined('BEACON_STANDALONE_RUNTIME_ROOT')) { return false; }
        $root = str_replace('\\', '/', (string) constant('BEACON_STANDALONE_RUNTIME_ROOT')) . '/';
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 8) as $frame) {
            $file = $frame['file'] ?? '';
            if ($file === '' || str_starts_with($file, __DIR__ . DIRECTORY_SEPARATOR)) { continue; }
            return str_starts_with(str_replace('\\', '/', $file), $root);
        }
        return false;
    }

    public function shutdown(): void
    {
        if ($this->pid !== getmypid()) { $this->events->cancel(); return; }
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->busy = true;
        try { $this->refreshInventory(true); $this->events->shutdown(); }
        catch (\Throwable) { $this->events->cancel(); }
    }

    /** Keep direct Events API use from recursively observing owned network/file work. */
    public static function guard(callable $operation): mixed
    {
        ++self::$agentWork;
        try { return $operation(); } finally { --self::$agentWork; }
    }

    /** Explicit cooperative progress point for CLI loops and request completion adapters. */
    public static function progress(): void
    {
        $runtime = self::$instance;
        if ($runtime === null || $runtime->closed || $runtime->busy || $runtime->pid !== getmypid()) { return; }
        $runtime->busy = true;
        try { $runtime->refreshInventory(); $runtime->events->progress(); }
        catch (\Throwable) { /* Telemetry must not escape into application code. */ }
        finally { $runtime->busy = false; }
    }

    public static function diagnostics(): ?array { return self::$instance?->events->diagnostics(); }

    private function refreshInventory(bool $force = false): void
    {
        $now = hrtime(true) / 1000000000;
        if (!$this->sbomEnabled || (!$force && $now < $this->nextInventory)) { return; }
        try { Sbom::snapshot($this->events, $now); } catch (\Throwable) { /* Preserve the previous successful inventory. */ }
        $this->nextInventory = hrtime(true) / 1000000000 + $this->refreshSeconds;
    }
}
