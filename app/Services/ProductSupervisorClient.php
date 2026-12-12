<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class ProductSupervisorClient
{
    /**
     * A separately hosted domestic node can be configured as fallback so this
     * pipeline can continue when international routing is unavailable.
     */
    public function configured(): bool
    {
        return $this->endpoints() !== [];
    }

    public function primaryReadyForAi(): bool
    {
        try {
            $endpoint = $this->endpoints()[0] ?? null;
            if (! $endpoint) {
                return false;
            }

            $response = Http::acceptJson()
                ->withOptions($this->requestOptions($endpoint['url']))
                ->withToken($endpoint['token'])
                // Render's free instance may need roughly a minute to wake from sleep.
                ->connectTimeout(8)
                ->timeout(120)
                ->get($endpoint['url'].'/v1/ready');

            if (! $response->successful()) {
                return false;
            }

            $payload = $response->json();
            if (! is_array($payload) || data_get($payload, 'processing_mode') !== 'provider_assisted') {
                return false;
            }

            $broker = (array) data_get($payload, 'providers.product_ai_broker', []);

            // Image-only documents can complete with vision even when no text
            // provider is currently available. Audio still needs text analysis.
            return ($broker['ready_for_text'] ?? false) === true
                || ($broker['ready_for_vision'] ?? false) === true;
        } catch (Throwable) {
            return false;
        }
    }

    public function review(array $snapshot): array
    {
        $endpoints = $this->endpoints();
        if ($endpoints === []) {
            throw new RuntimeException('product_supervisor_not_configured');
        }

        foreach ($endpoints as $index => $endpoint) {
            try {
                $response = Http::acceptJson()
                    ->asJson()
                    ->withOptions($this->requestOptions($endpoint['url']))
                    ->withToken($endpoint['token'])
                    ->connectTimeout(8)
                    ->timeout((int) config('services.product_supervisor.timeout', 40))
                    ->post($endpoint['url'].'/v1/reviews/products', $snapshot);

                if ($this->shouldFailover($response) && isset($endpoints[$index + 1])) {
                    continue;
                }
                if (! $response->successful()) {
                    throw new RuntimeException('product_supervisor_request_failed');
                }

                $payload = $response->json();
                if (! is_array($payload)
                    || ! isset($payload['review_id'], $payload['product_id'], $payload['verdict'], $payload['score'], $payload['findings'])
                    || (string) $payload['product_id'] !== (string) ($snapshot['product_id'] ?? '')
                    || ! in_array($payload['verdict'], ['approved', 'needs_changes', 'blocked'], true)
                    || ! is_array($payload['findings'])) {
                    throw new RuntimeException('product_supervisor_invalid_response');
                }

                $payload['automated_publication'] = false;
                return $payload;
            } catch (ConnectionException $exception) {
                if (isset($endpoints[$index + 1])) {
                    continue;
                }
                throw new RuntimeException('product_supervisor_unavailable', 0, $exception);
            }
        }

        throw new RuntimeException('product_supervisor_unavailable');
    }

    public function reviewFile($stream, string $filename, array $metadata, $readerSourceStream = null, ?string $readerSourceFilename = null): array
    {
        if (! is_resource($stream)) {
            throw new RuntimeException('product_supervisor_file_stream_unavailable');
        }

        $endpoints = $this->endpoints();
        if ($endpoints === []) {
            throw new RuntimeException('product_supervisor_not_configured');
        }

        foreach ($endpoints as $index => $endpoint) {
            // A failed remote attempt may have consumed the streams. Rewind before
            // retrying on the fallback node; never upload a partial document.
            if ($index > 0) {
                if (! @rewind($stream)) {
                    throw new RuntimeException('product_supervisor_file_stream_not_rewindable');
                }
                if (is_resource($readerSourceStream) && ! @rewind($readerSourceStream)) {
                    throw new RuntimeException('product_supervisor_reader_source_stream_not_rewindable');
                }
            }

            try {
                $request = Http::acceptJson()
                    ->withOptions($this->requestOptions($endpoint['url']))
                    ->withToken($endpoint['token'])
                    // Fail over quickly when international routing is unavailable;
                    // the overall response timeout still allows long document analysis.
                    ->connectTimeout($index === 0 ? 8 : 12)
                    ->timeout(max(300, (int) config('services.product_supervisor.file_timeout', 540)))
                    ->attach('file', $stream, basename($filename));

                if (is_resource($readerSourceStream) && filled($readerSourceFilename)) {
                    $request->attach('reader_source_file', $readerSourceStream, basename((string) $readerSourceFilename));
                }

                $response = $request->post($endpoint['url'].'/v1/reviews/files', $metadata);

                if ($this->shouldFailover($response) && isset($endpoints[$index + 1])) {
                    continue;
                }
                if (! $response->successful()) {
                    throw new RuntimeException('product_supervisor_file_review_failed');
                }

                $payload = $response->json();
                if (! is_array($payload)
                    || ! isset($payload['review_id'], $payload['product_id'], $payload['inspection'], $payload['security_gate'])
                    || (string) $payload['product_id'] !== (string) ($metadata['product_id'] ?? '')
                    || ! is_array($payload['inspection'])
                    || ! in_array($payload['security_gate'], ['blocked', 'manual_scan_required', 'structural_checks_passed', 'upstream_scan_verified'], true)) {
                    throw new RuntimeException('product_supervisor_invalid_file_response');
                }

                $payload['publication_authorized'] = false;
                return $payload;
            } catch (ConnectionException $exception) {
                if (isset($endpoints[$index + 1])) {
                    continue;
                }
                throw new RuntimeException('product_supervisor_unavailable', 0, $exception);
            }
        }

        throw new RuntimeException('product_supervisor_unavailable');
    }

    private function requestOptions(string $url): array
    {
        $options = ['allow_redirects' => false];
        if ($this->isPrivateServiceUrl($url)) {
            // Uploaded product files and bearer tokens go directly to the trusted
            // private supervisor, never through an OS/environment proxy.
            $options['proxy'] = '';
        }

        return $options;
    }

    private function shouldFailover(Response $response): bool
    {
        return $response->serverError() || in_array($response->status(), [403, 408, 425, 429], true);
    }

    private function isPrivateServiceUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts)) return false;

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if (! in_array($scheme, ['http', 'https'], true) || $host === '') return false;

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $packed = @inet_pton($host);
            if ($packed === false) {
                return false;
            }

            // Only RFC1918 IPv4, loopback, IPv6 ULA and IPv6 loopback are private
            // service destinations. Link-local/reserved ranges (including cloud
            // metadata addresses such as 169.254.169.254) are deliberately rejected.
            if (strlen($packed) === 4) {
                $first = ord($packed[0]);
                $second = ord($packed[1]);

                return $first === 10
                    || ($first === 172 && $second >= 16 && $second <= 31)
                    || ($first === 192 && $second === 168)
                    || $first === 127;
            }

            return strtolower($host) === '::1'
                || (ord($packed[0]) & 0xfe) === 0xfc;
        }

        if ($host === 'localhost') return true;
        if (in_array($host, ['metadata', 'metadata.google.internal', 'metadata.azure.internal', 'instance-data'], true)) {
            return false;
        }
        if (! str_contains($host, '.')) return false;

        return preg_match('/\\.(?:internal|local|localhost|test|svc|cluster\\.local)$/D', $host) === 1;
    }

    /**
     * Return explicitly configured endpoints with independent bearer tokens.
     * Public endpoints require HTTPS; private endpoints may use HTTP on a trusted network.
     * The fallback is optional; no endpoint or secret is guessed.
     */
    private function endpoints(): array
    {
        $configured = [
            [
                'url' => config('services.product_supervisor.url'),
                'token' => config('services.product_supervisor.token'),
            ],
            [
                'url' => config('services.product_supervisor.fallback_url'),
                'token' => config('services.product_supervisor.fallback_token'),
            ],
        ];

        $endpoints = [];
        $seen = [];
        $localOnly = (bool) config('services.product_supervisor.local_only', false);
        foreach ($configured as $endpoint) {
            $url = rtrim(trim((string) ($endpoint['url'] ?? '')), '/');
            $token = trim((string) ($endpoint['token'] ?? ''));

            if ($url === '' || $token === '' || isset($seen[$url])) {
                continue;
            }
            $privateEndpoint = $this->isPrivateServiceUrl($url);
            $parts = parse_url($url);
            $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
            if (filter_var($host, FILTER_VALIDATE_IP)
                && ! $privateEndpoint
                && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                throw new RuntimeException('product_supervisor_unsafe_ip');
            }
            if ($localOnly && ! $privateEndpoint) {
                continue;
            }
            // HTTPS is mandatory for public endpoints. Plain HTTP is permitted only
            // for explicitly private/local service addresses on a trusted network.
            if (! str_starts_with($url, 'https://')
                && ! ($privateEndpoint && str_starts_with($url, 'http://'))) {
                throw new RuntimeException('product_supervisor_requires_https');
            }

            $seen[$url] = true;
            $endpoints[] = ['url' => $url, 'token' => $token];
        }

        return $endpoints;
    }
}
