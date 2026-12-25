<?php
/*
 * Created on   : Wed Jul 22 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : Psr18Transport.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace APIToolkit\API\Transport;

use InvalidArgumentException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\{RequestFactoryInterface, RequestInterface, ResponseInterface, StreamFactoryInterface, StreamInterface};

/**
 * Adapts the toolkit's Guzzle-style option array onto a PSR-18 client and
 * PSR-17 factories, so any PSR-18 transport can back the API client (swappable
 * transports, framework HTTP clients, easier mocking).
 *
 * Supported options: headers, query, json, form_params, body (string, stream or
 * resource) and basic auth, each with the meaning Guzzle gives it. Timeouts and
 * redirects are configured on the PSR-18 client; those options are ignored.
 *
 * Options PSR-18 cannot carry and whose loss changes what is sent, to whom or
 * how it is protected are refused — a multipart upload without its body or a
 * request around the configured proxy must not look like a success.
 */
class Psr18Transport {
    /** Guzzle options without an equivalent that must not be dropped silently. */
    private const UNSUPPORTED_OPTIONS = ['cert', 'cookies', 'curl', 'multipart', 'proxy', 'sink', 'ssl_key', 'stream'];

    private ClientInterface $client;
    private RequestFactoryInterface $requestFactory;
    private StreamFactoryInterface $streamFactory;
    private string $baseUri;

    public function __construct(
        ClientInterface $client,
        RequestFactoryInterface $requestFactory,
        StreamFactoryInterface $streamFactory,
        string $baseUri = ''
    ) {
        $this->client = $client;
        $this->requestFactory = $requestFactory;
        $this->streamFactory = $streamFactory;
        $this->baseUri = rtrim($baseUri, '/');
    }

    /**
     * @param array<string, mixed> $options
     * @throws InvalidArgumentException if an option cannot be honoured
     */
    public function request(string $method, string $uri, array $options = []): ResponseInterface {
        self::assertSupported($options);

        $request = $this->requestFactory->createRequest($method, $this->resolveUri($uri, $options));

        foreach (($options['headers'] ?? []) as $name => $value) {
            $request = $request->withHeader((string) $name, is_array($value) ? $value : (string) $value);
        }

        $request = $this->applyBody($this->applyBasicAuth($request, $options), $options);

        return $this->client->sendRequest($request);
    }

    /** @param array<string, mixed> $options */
    private static function assertSupported(array $options): void {
        foreach (self::UNSUPPORTED_OPTIONS as $option) {
            if (isset($options[$option]) && $options[$option] !== false && $options[$option] !== []) {
                throw new InvalidArgumentException("The PSR-18 transport cannot honour the option \"{$option}\" — use a Guzzle client for this request or configure the PSR-18 client itself.");
            }
        }

        if (($options['verify'] ?? true) !== true) {
            throw new InvalidArgumentException('TLS verification (setVerifySSL(), setCaBundle(), option "verify") has to be configured on the PSR-18 client itself.');
        }
    }

    /**
     * Like Guzzle, the "query" option replaces a query string already present in the URI.
     *
     * @param array<string, mixed> $options
     */
    private function resolveUri(string $uri, array $options): string {
        $absolute = preg_match('~^https?://~i', $uri) === 1 ? $uri : $this->baseUri . '/' . ltrim($uri, '/');

        $query = $options['query'] ?? null;
        if (is_array($query)) {
            $query = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        if (!is_string($query)) {
            return $absolute;
        }

        $absolute = explode('?', $absolute, 2)[0];

        return $query === '' ? $absolute : $absolute . '?' . $query;
    }

    /** @param array<string, mixed> $options */
    private function applyBasicAuth(RequestInterface $request, array $options): RequestInterface {
        $auth = $options['auth'] ?? null;
        if ($auth === null || $auth === false) {
            return $request;
        }
        if (!is_array($auth) || !isset($auth[0], $auth[1]) || strtolower((string) ($auth[2] ?? 'basic')) !== 'basic') {
            throw new InvalidArgumentException('The PSR-18 transport supports only basic auth in the option "auth".');
        }

        return $request->withHeader('Authorization', 'Basic ' . base64_encode("{$auth[0]}:{$auth[1]}"));
    }

    /**
     * @param array<string, mixed> $options
     */
    private function applyBody(RequestInterface $request, array $options): RequestInterface {
        if (array_key_exists('json', $options)) {
            $body = json_encode($options['json']);
            if ($body === false) {
                throw new InvalidArgumentException('Could not JSON-encode the request payload');
            }
            if (!$request->hasHeader('Content-Type')) {
                $request = $request->withHeader('Content-Type', 'application/json');
            }

            return $request->withBody($this->streamFactory->createStream($body));
        }

        if (isset($options['form_params']) && is_array($options['form_params'])) {
            if (!$request->hasHeader('Content-Type')) {
                $request = $request->withHeader('Content-Type', 'application/x-www-form-urlencoded');
            }

            return $request->withBody($this->streamFactory->createStream(http_build_query($options['form_params'])));
        }

        $body = $options['body'] ?? null;

        return match (true) {
            $body === null => $request,
            is_string($body) => $request->withBody($this->streamFactory->createStream($body)),
            $body instanceof StreamInterface => $request->withBody($body),
            is_resource($body) => $request->withBody($this->streamFactory->createStreamFromResource($body)),
            default => throw new InvalidArgumentException('The PSR-18 transport cannot send a body of type ' . get_debug_type($body) . '.'),
        };
    }
}
