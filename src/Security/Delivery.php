<?php

declare(strict_types=1);

namespace Beacon\PHP\Security;

use Beacon\Security\V1 as Proto;
use Google\Protobuf\Internal\Message;

/** Bounded cooperative delivery for one signal. Items are frozen at admission. */
final class Delivery
{
    private array $buffer = [];
    private array $jobs = [];
    private ?array $active = null;
    private int $count = 0;
    private int $bytes = 0;
    private ?HttpTransport $transport = null;
    private readonly int $pid;
    private bool $closed = false;
    private readonly Proto\ExportContext $context;
    private readonly int $contextBytes;
    public array $stats = ['admitted' => 0, 'attempted' => 0, 'accepted' => 0, 'rejected' => 0, 'retried' => 0, 'dropped' => 0];

    public function __construct(private readonly ExporterConfig $config, private readonly string $signal, Proto\ExportContext $context)
    {
        $this->pid = getmypid();
        $this->context = new Proto\ExportContext();
        $this->context->mergeFromString($context->serializeToString());
        $envelope = $this->signal === 'findings' ? new Proto\ExportFindingsRequest(['context' => $this->context]) : new Proto\PublishSbomRequest(['context' => $this->context]);
        $this->contextBytes = strlen($envelope->serializeToString());
    }

    public function enabled(): bool
    {
        return !$this->closed && $this->pid === getmypid() && $this->config->mode === 'http' && $this->config->endpoints[$this->signal] !== null;
    }

    public function request(array $items): Proto\ExportFindingsRequest|Proto\PublishSbomRequest
    {
        return $this->signal === 'findings'
            ? new Proto\ExportFindingsRequest(['context' => $this->context, 'findings' => array_column($items, 'message')])
            : new Proto\PublishSbomRequest(['context' => $this->context, 'snapshot' => $items[0]['message']]);
    }

    public function fits(Message $message): bool
    {
        return $this->size($message) <= $this->config->maxBytes;
    }

    public function size(Message $message): int { return strlen($this->request([['message' => $message]])->serializeToString()); }

    public function enqueue(Message $message): bool
    {
        if (!$this->enabled()) { return false; }
        $serialized = $message->serializeToString();
        $bytes = strlen($serialized);
        $priority = $message instanceof Proto\Finding && $message->getAttackEvidence()->getStatus() === 'suspected';
        $capacity = $this->signal === 'sbom' ? ExporterConfig::SBOM_PARTS : ExporterConfig::QUEUE_EVENTS - ($priority ? 0 : 256);
        $envelopeBytes = $this->size($message);
        if ($envelopeBytes > $this->config->maxBytes || $this->count >= $capacity || $this->bytes + $bytes > ExporterConfig::QUEUE_BYTES) {
            ++$this->stats['dropped'];
            return false;
        }
        // Message::clone is shallow in the pure-PHP codec: freeze nested fields too.
        $frozen = new ($message::class)();
        $frozen->mergeFromString($serialized);
        $this->buffer[] = ['message' => $frozen, 'bytes' => $bytes, 'envelope_bytes' => $envelopeBytes - $this->contextBytes, 'at' => HttpTransport::clock()];
        ++$this->count;
        $this->bytes += $bytes;
        ++$this->stats['admitted'];
        return true;
    }

    /** Admit an inventory atomically; failed admission never leaves a half collection. */
    public function enqueueCollection(array $snapshots): bool
    {
        if (!$this->enabled()) { return false; }
        $bytes = 0;
        foreach ($snapshots as $snapshot) { $bytes += strlen($snapshot->serializeToString()); }
        if ($this->count + count($snapshots) > ExporterConfig::SBOM_PARTS || $this->bytes + $bytes > ExporterConfig::QUEUE_BYTES) {
            $this->stats['dropped'] += count($snapshots);
            return false;
        }
        foreach ($snapshots as $snapshot) {
            if (!$this->fits($snapshot)) { $this->stats['dropped'] += count($snapshots); return false; }
        }
        foreach ($snapshots as $snapshot) { $this->enqueue($snapshot); }
        return true;
    }

    private function batch(bool $force, float $deadline): void
    {
        if ($this->buffer === []) { return; }
        if ($this->signal === 'findings' && !$force && count($this->buffer) < $this->config->maxEvents
            && HttpTransport::clock() < $this->buffer[0]['at'] + $this->config->flushInterval / 1000) { return; }
        $items = [];
        $ids = [];
        $bytes = $this->contextBytes;
        foreach ($this->buffer as $next) {
            if (HttpTransport::clock() >= $deadline || count($items) >= ($this->signal === 'sbom' ? 1 : $this->config->maxEvents)) { break; }
            $id = $next['message']->getEventId();
            if ($items !== [] && (isset($ids[$id]) || $bytes + $next['envelope_bytes'] > $this->config->maxBytes)) { break; }
            $items[] = $next;
            $bytes += $next['envelope_bytes'];
            $ids[$id] = true;
        }
        if ($items === []) { return; }
        $this->buffer = array_slice($this->buffer, count($items));
        $this->jobs[] = ['items' => $items, 'attempts' => 0, 'expires' => $items[0]['at'] + $this->config->elapsed / 1000, 'ready' => 0, 'flight' => false];
    }

    public function progress(bool $force = false, float $callerDeadline = INF): void
    {
        if (!$this->enabled()) { return; }
        $now = HttpTransport::clock();
        if ($now >= $callerDeadline) { return; }
        $this->batch($force, $callerDeadline);
        $now = HttpTransport::clock();
        if ($now >= $callerDeadline) { return; }
        if ($this->active === null && $this->jobs !== []) { $this->active = array_shift($this->jobs); }
        if ($this->active === null) { return; }
        if ($now >= $this->active['expires']) { $this->finish($this->active['items'], 'dropped'); $this->transport?->cancel(); $this->active = null; return; }
        if ($this->active['flight']) {
            $response = $this->transport->poll();
            if ($response !== null) { $this->complete($response); }
            return;
        }
        if ($now < $this->active['ready']) { return; }
        try {
            $this->transport ??= new HttpTransport($this->config, $this->signal);
        } catch (\Throwable) {
            $this->config->errors[] = $this->signal . '_http_unavailable';
            $this->finish($this->active['items'], 'dropped');
            $this->active = null;
            $this->close();
            return;
        }
        $body = $this->request($this->active['items'])->serializeToString();
        $now = HttpTransport::clock();
        if ($now >= min($callerDeadline, $this->active['expires'])) { return; }
        try {
            $this->transport->start($body, min(
                $callerDeadline, $this->active['expires'], $now + $this->config->timeout / 1000,
            ));
            ++$this->active['attempts'];
            ++$this->stats['attempted'];
            $this->active['flight'] = true;
        } catch (\Throwable) {
            ++$this->active['attempts']; ++$this->stats['attempted'];
            $this->retry(0);
        }
    }

    private function complete(array $response): void
    {
        $status = $response['status'];
        $hint = trim($response['headers']['retry-after'][0] ?? '');
        $delay = ctype_digit($hint) ? min((float) $hint * 1000, $this->config->elapsed)
            : ($hint === '' ? 0 : max(0, (strtotime($hint) - time()) * 1000));
        $httpDelay = (int) min($delay, $this->config->elapsed);
        if ($status === 0 || $status === 429 || $status === 503) {
            $this->retry($httpDelay);
            return;
        }
        if ($status === 413 && count($this->active['items']) > 1) {
            $job = $this->active;
            if ($job['attempts'] >= $this->config->attempts) { $this->finish($job['items'], 'dropped'); $this->active = null; return; }
            $this->stats['retried'] += count($job['items']);
            foreach (array_chunk($job['items'], (int) ceil(count($job['items']) / 2)) as $items) {
                $split = $job;
                $split['items'] = $items;
                $split['flight'] = false;
                array_unshift($this->jobs, $split);
            }
            $this->active = null;
            return;
        }
        if ($status !== 200) { $this->finish($this->active['items'], 'rejected'); $this->active = null; return; }
        try {
            if (strtolower(trim(explode(';', $response['headers']['content-type'][0] ?? '')[0])) !== 'application/x-protobuf') {
                throw new \UnexpectedValueException();
            }
            $message = $this->signal === 'findings' ? new Proto\ExportFindingsResponse() : new Proto\PublishSbomResponse();
            Protobuf::decode($message, $response['body']);
            $partial = Wire::partial($message, array_map(static fn (array $item): string => $item['message']->getEventId(), $this->active['items']));
            $retry = [];
            foreach ($this->active['items'] as $item) {
                $id = $item['message']->getEventId();
                if (in_array($id, $partial['retry'], true)) { $retry[] = $item; }
                else { $this->finish([$item], in_array($id, $partial['failed'], true) ? 'rejected' : 'accepted'); }
            }
            $this->active['items'] = $retry;
            if ($retry === []) { $this->active = null; }
            else { $this->retry(max($partial['delay'], $httpDelay)); }
        } catch (\Throwable) {
            $this->finish($this->active['items'], 'dropped');
            $this->active = null;
        }
    }

    private function retry(int $hint): void
    {
        $backoff = min($this->config->maxBackoff, $this->config->initialBackoff * 2 ** min(30, $this->active['attempts'] - 1));
        $wait = max($hint, random_int((int) ceil($backoff / 2), (int) $backoff));
        $ready = HttpTransport::clock() + $wait / 1000;
        if ($this->active['attempts'] >= $this->config->attempts || $ready >= $this->active['expires']) {
            $this->finish($this->active['items'], 'dropped');
            $this->active = null;
            return;
        }
        $this->stats['retried'] += count($this->active['items']);
        $this->active['ready'] = $ready;
        $this->active['flight'] = false;
    }

    private function finish(array $items, string $state): void
    {
        $this->stats[$state] += count($items);
        if ($state === 'rejected') { $this->stats['dropped'] += count($items); }
        $this->count -= count($items);
        foreach ($items as $item) { $this->bytes -= $item['bytes']; }
    }

    public function pending(): bool { return $this->count > 0; }

    public function close(): void
    {
        if ($this->closed) { return; }
        $this->closed = true;
        $this->transport?->cancel();
        $this->stats['dropped'] += $this->count;
        $this->buffer = $this->jobs = [];
        $this->active = null;
        $this->count = $this->bytes = 0;
    }

    public function __destruct() { $this->close(); }
}
