<?php
/*
 * Created on   : Wed Jul 22 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : Psr16ResponseCache.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace APIToolkit\API\Cache;

use APIToolkit\API\{LogRedactor, RateLimit};
use APIToolkit\Contracts\Abstracts\API\ClientAbstract;
use GuzzleHttp\Psr7\{Response, Uri, UriResolver, Utils};
use Psr\Http\Message\ResponseInterface;
use Psr\SimpleCache\CacheInterface;

/**
 * Transparent GET response cache with conditional requests, backed by any
 * PSR-16 cache. Registers itself on a client's middleware hooks:
 *
 *   (new Psr16ResponseCache($cache))->register($client);
 *
 * Behaviour per GET:
 *  - a still-fresh cached entry (within $ttl) is served without a network call;
 *  - a stale entry with an ETag/Last-Modified triggers a conditional request
 *    (If-None-Match / If-Modified-Since); a 304 is served from cache and its
 *    freshness renewed, a 200 refreshes the stored body and validators.
 *
 * Only GET is cached, and only 200 responses are stored.
 *
 * An entry belongs to exactly one request: the key covers the absolute URL
 * with its final query and every request header, credentials included. Two
 * tenants, accounts or base URLs sharing one PSR-16 cache therefore never see
 * each other's responses, and any Vary header is satisfied by construction.
 * The price: a renewed access token or a signature with a timestamp starts new
 * entries. Responses marked no-store — and private ones to a request without
 * visible credentials — are not stored.
 */
class Psr16ResponseCache {
    /** Request headers set by the cache itself; they must not change the key. */
    private const CONDITIONAL_HEADERS = ['if-none-match', 'if-modified-since'];

    /** Options that make a GET unsuitable for caching: the response goes elsewhere or depends on more than URL and headers. */
    private const UNCACHEABLE_OPTIONS = ['body', 'cookies', 'form_params', 'json', 'multipart', 'sink', 'stream'];

    /** Response headers that describe one transfer (RFC 9111 section 3.1) or must not be replayed. */
    private const TRANSIENT_HEADERS = ['connection', 'content-encoding', 'content-length', 'keep-alive', 'proxy-authenticate', 'proxy-connection', 'retry-after', 'set-cookie', 'te', 'trailer', 'transfer-encoding', 'upgrade'];

    private CacheInterface $cache;
    private int $ttl;
    private string $prefix;
    private LogRedactor $credentials;

    /**
     * @param int $ttl Freshness window in seconds for serving without revalidation
     */
    public function __construct(CacheInterface $cache, int $ttl = 60, string $prefix = 'httpcache_') {
        $this->cache = $cache;
        $this->ttl = max(0, $ttl);
        $this->prefix = $prefix;
        $this->credentials = new LogRedactor;
    }

    public function register(ClientAbstract $client): void {
        $client->onRequest(fn (string $method, string $uri, array $options): array|ResponseInterface => $this->onRequest($method, self::absoluteUri($client, $uri), $options));
        $client->onResponse(fn (ResponseInterface $response, string $method, string $uri, array $options): ResponseInterface => $this->onResponse($response, $method, self::absoluteUri($client, $uri), $options));
    }

    /**
     * @param string $uri Absolute URI; register() resolves it against the base URL of the client
     * @param array<string, mixed> $options
     * @return array<string, mixed>|ResponseInterface
     */
    public function onRequest(string $method, string $uri, array $options): array|ResponseInterface {
        if (!$this->isCacheable($method, $options)) {
            return $options;
        }

        $entry = $this->load($this->key($uri, $options));
        if ($entry === null) {
            return $options;
        }

        if ((time() - $entry['stored_at']) < $this->ttl) {
            // Still fresh: serve from cache without a network round-trip.
            return $this->toResponse($entry);
        }

        // Stale but revalidatable: attach conditional-request headers.
        $etag = $entry['headers']['ETag'][0] ?? '';
        $lastModified = $entry['headers']['Last-Modified'][0] ?? '';
        $headers = $options['headers'] ?? [];
        if ($etag !== '') {
            $headers['If-None-Match'] = $etag;
        }
        if ($lastModified !== '') {
            $headers['If-Modified-Since'] = $lastModified;
        }
        $options['headers'] = $headers;

        return $options;
    }

    /**
     * @param string $uri Absolute URI; register() resolves it against the base URL of the client
     * @param array<string, mixed> $options Options the request was sent with; without them the cache cannot tell requests apart and stores nothing
     */
    public function onResponse(ResponseInterface $response, string $method, string $uri, ?array $options = null): ResponseInterface {
        if ($options === null || !$this->isCacheable($method, $options)) {
            return $response;
        }

        $key = $this->key($uri, $options);

        if ($response->getStatusCode() === 304) {
            $entry = $this->load($key);
            if ($entry !== null) {
                $entry['stored_at'] = time();
                $this->store($key, $entry); // renew freshness

                return $this->toResponse($entry);
            }

            return $response;
        }

        if ($response->getStatusCode() !== 200 || $response->hasHeader('X-Cache')) {
            return $response;
        }

        $directives = self::cacheDirectives($response);
        if (!$this->mayStore($directives, $response, $options)) {
            $this->cache->delete($key);

            return $response;
        }

        $body = (string) $response->getBody();
        $this->store($key, [
            'body' => $body,
            'headers' => self::storableHeaders($response),
            // no-cache allows storing, but every use has to be revalidated.
            'stored_at' => isset($directives['no-cache']) ? 0 : time(),
        ]);

        return $response->withBody(Utils::streamFor($body));
    }

    private static function absoluteUri(ClientAbstract $client, string $uri): string {
        return (string) UriResolver::resolve(new Uri($client->getBaseUrl()), new Uri($uri));
    }

    /** @param array<string, mixed> $options */
    private function isCacheable(string $method, array $options): bool {
        if (strtoupper($method) !== 'GET') {
            return false;
        }

        foreach (self::UNCACHEABLE_OPTIONS as $option) {
            if (isset($options[$option]) && $options[$option] !== false) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, true> $directives
     * @param array<string, mixed> $options
     */
    private function mayStore(array $directives, ResponseInterface $response, array $options): bool {
        if (isset($directives['no-store']) || trim($response->getHeaderLine('Vary')) === '*') {
            return false;
        }

        // "private" allows a cache of this one user — which an entry is as long as the user is part of its key.
        return !isset($directives['private']) || $this->carriesCredentials($options);
    }

    /** @param array<string, mixed> $options */
    private function carriesCredentials(array $options): bool {
        if (!empty($options['auth'])) {
            return true;
        }

        foreach (array_keys($options['headers'] ?? []) as $name) {
            if ($this->credentials->isSensitiveHeader((string) $name)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, true> Lowercase directive names of the Cache-Control header */
    private static function cacheDirectives(ResponseInterface $response): array {
        $directives = [];
        foreach (explode(',', strtolower($response->getHeaderLine('Cache-Control'))) as $directive) {
            $directives[trim(explode('=', $directive, 2)[0])] = true;
        }

        return $directives;
    }

    /** @return array<string, array<int, string>> */
    private static function storableHeaders(ResponseInterface $response): array {
        $dropped = array_fill_keys([...self::TRANSIENT_HEADERS, ...array_merge(...array_values(RateLimit::HEADERS))], true);
        $headers = [];
        foreach (array_keys($response->getHeaders()) as $name) {
            $name = (string) $name;
            if (!isset($dropped[strtolower($name)])) {
                $headers[match (strtolower($name)) {
                    'etag' => 'ETag',
                    'last-modified' => 'Last-Modified',
                    default => $name,
                }] = array_values($response->getHeader($name));
            }
        }

        return $headers;
    }

    /** @param array<string, mixed> $options */
    private function key(string $uri, array $options): string {
        $query = $options['query'] ?? null;
        if (is_array($query)) {
            $query = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        $headers = [];
        foreach ($options['headers'] ?? [] as $name => $value) {
            $name = strtolower((string) $name);
            if (!in_array($name, self::CONDITIONAL_HEADERS, true)) {
                $headers[$name] = is_array($value) ? array_values($value) : [(string) $value];
            }
        }
        ksort($headers);

        return $this->prefix . hash('sha256', serialize([$uri, $query, $headers, $options['auth'] ?? null]));
    }

    /**
     * @return array{body: string, headers: array<string, array<int, string>>, stored_at: int}|null
     */
    private function load(string $key): ?array {
        $raw = $this->cache->get($key);
        if (!is_string($raw) || $raw === '') {
            return null;
        }

        $data = json_decode($raw, true);
        if (!is_array($data) || !is_string($data['body'] ?? null) || !is_array($data['headers'] ?? null) || !is_int($data['stored_at'] ?? null)) {
            return null;
        }

        $body = base64_decode($data['body'], true);

        return $body === false ? null : ['body' => $body, 'headers' => $data['headers'], 'stored_at' => $data['stored_at']];
    }

    /**
     * @param array{body: string, headers: array<string, array<int, string>>, stored_at: int} $entry
     */
    private function store(string $key, array $entry): void {
        // The body may be binary (a PDF), which JSON cannot carry as is.
        $entry['body'] = base64_encode($entry['body']);
        $json = json_encode($entry);
        if ($json === false) {
            return;
        }

        // Keep the entry around a bit past its freshness so revalidation stays
        // possible (validators outlive the fresh window).
        $this->cache->set($key, $json, $this->ttl > 0 ? $this->ttl * 10 : null);
    }

    /**
     * @param array{body: string, headers: array<string, array<int, string>>, stored_at: int} $entry
     */
    private function toResponse(array $entry): ResponseInterface {
        return new Response(200, ['X-Cache' => 'HIT'] + $entry['headers'], $entry['body']);
    }
}
