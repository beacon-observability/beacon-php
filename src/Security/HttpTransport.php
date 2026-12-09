<?php

declare(strict_types=1);

namespace Beacon\PHP\Security;

use Beacon\PHP\Version;
use Symfony\Component\HttpClient\CurlHttpClient;
use Symfony\Contracts\HttpClient\ResponseInterface;

/** One Security-owned connection pool per signal; never RetryableHttpClient. */
final class HttpTransport
{
    private CurlHttpClient $client;
    private ?ResponseInterface $response = null;
    private string $body = '';
    private int $compressedBytes = 0;
    private mixed $inflater = null;
    private float $deadline = 0;
    private bool $invalidResponse = false;

    public function __construct(private readonly ExporterConfig $config, private readonly string $signal)
    {
        if (!self::available()) {
            throw new \RuntimeException('Security HTTP requires curl with asynchronous DNS');
        }
        $this->client = new CurlHttpClient([], 1, 0);
    }

    public function start(string $body, float $deadline): void
    {
        $this->deadline = $deadline;
        $remaining = $deadline - self::clock();
        if ($remaining <= 0) { throw new \RuntimeException('Expired Security attempt'); }
        $headers = $this->config->headers + ['content-type' => 'application/x-protobuf', 'accept' => 'application/x-protobuf',
            'accept-encoding' => 'gzip', 'user-agent' => 'beacon-php/' . Version::VERSION];
        if ($this->config->compression === 'gzip') { $body = gzencode($body); $headers['content-encoding'] = 'gzip'; }
        $this->body = '';
        $this->compressedBytes = 0;
        $this->inflater = null;
        $this->invalidResponse = false;
        $this->response = $this->client->request('POST', $this->config->endpoints[$this->signal], $this->config->tls + [
            'headers' => $headers, 'body' => $body, 'buffer' => false, 'max_redirects' => 0,
            // HTTP/1.1 also avoids HTTP/2 GOAWAY/REFUSED_STREAM replay below our attempt counter.
            'http_version' => '1.1', 'timeout' => $remaining, 'max_duration' => $remaining,
            'extra' => ['curl' => [CURLOPT_HTTP_CONTENT_DECODING => false, CURLOPT_FRESH_CONNECT => true, CURLOPT_FORBID_REUSE => true]],
            'on_progress' => function (int $downloaded, int $size, array $info) use ($deadline): void {
                if ($downloaded > ExporterConfig::RESPONSE_BYTES || strlen(implode('', $info['response_headers'] ?? [])) > 65536) {
                    $this->invalidResponse = true;
                    throw new \RuntimeException('Security response limit');
                }
                if (self::clock() >= $deadline) { throw new \RuntimeException('Expired Security attempt'); }
            },
        ]);
    }

    /** null means pending. All consumption uses zero-wait streaming. */
    public function poll(): ?array
    {
        if ($this->response === null) { return null; }
        if (self::clock() >= $this->deadline) { $this->cancel(); return ['status' => 0, 'headers' => [], 'body' => '']; }
        try {
            foreach ($this->client->stream($this->response, 0.0) as $chunk) {
                if ($chunk->isTimeout()) { break; }
                if ($chunk->isFirst()) {
                    $headers = $this->response->getHeaders(false);
                    $encoding = strtolower($headers['content-encoding'][0] ?? 'identity');
                    if (!in_array($encoding, ['identity', 'gzip'], true)) { throw new \UnexpectedValueException('Unsupported Security response encoding'); }
                    if ($encoding === 'gzip') { $this->inflater = inflate_init(ZLIB_ENCODING_GZIP); }
                }
                $data = $chunk->getContent();
                $this->compressedBytes += strlen($data);
                if ($this->compressedBytes > ExporterConfig::RESPONSE_BYTES) { throw new \UnexpectedValueException('Security response limit'); }
                // Feed small pieces: never allocate a whole decompression bomb before checking.
                for ($offset = 0; $offset < strlen($data); $offset += 256) {
                    $piece = substr($data, $offset, 256);
                    if ($this->inflater !== null) { $piece = @inflate_add($this->inflater, $piece, ZLIB_SYNC_FLUSH); }
                    if ($piece === false || strlen($this->body) + strlen($piece) > ExporterConfig::RESPONSE_BYTES) { throw new \UnexpectedValueException('Security response limit'); }
                    $this->body .= $piece;
                }
                if ($chunk->isLast()) {
                    if ($this->inflater !== null && inflate_get_status($this->inflater) !== ZLIB_STREAM_END) { throw new \UnexpectedValueException('Incomplete Security gzip'); }
                    $result = ['status' => $this->response->getStatusCode(), 'headers' => $this->response->getHeaders(false), 'body' => $this->body];
                    $this->response = null;
                    $this->body = '';
                    return $result;
                }
            }
        } catch (\Throwable $error) {
            $invalid = $this->invalidResponse || $error instanceof \UnexpectedValueException;
            $this->cancel();
            return ['status' => $invalid ? -1 : 0, 'headers' => [], 'body' => ''];
        }
        return null;
    }

    public function cancel(): void
    {
        $this->response?->cancel();
        $this->response = null;
        $this->body = '';
    }

    public static function clock(): float { return hrtime(true) / 1000000000; }

    public static function available(): bool
    {
        return PHP_INT_SIZE === 8 && extension_loaded('curl') && (curl_version()['features'] & CURL_VERSION_ASYNCHDNS) !== 0;
    }
}
