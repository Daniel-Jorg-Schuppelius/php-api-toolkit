<?php
/*
 * Created on   : Sun Oct 06 2024
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : EndpointAbstract.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace APIToolkit\Contracts\Abstracts\API;

use APIToolkit\Contracts\Interfaces\API\{ApiClientInterface, EndpointInterface};
use APIToolkit\Contracts\Interfaces\NamedEntityInterface;
use APIToolkit\Exceptions\ApiException;
use ERRORToolkit\Traits\ErrorLog;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Stringable;

abstract class EndpointAbstract implements EndpointInterface {
    use ErrorLog;

    protected ApiClientInterface $client;

    protected string $endpoint = '';
    protected string $endpointPrefix = '';
    protected string $endpointSuffix = '';

    /**
     * Encodes the query of getContents() the OpenAPI way (style form, explode true)
     * instead of with http_build_query(): see withQuery().
     */
    protected bool $openApiQuery = false;

    public function __construct(ApiClientInterface $client, ?LoggerInterface $logger = null) {
        $this->client = $client;
        $this->initializeLogger($logger);
    }

    /**
     * @param array<string, mixed> $queryParams
     * @param array<string, mixed> $options
     * @param int|array<int, int> $statusCode
     */
    protected function getContents(array $queryParams = [], array $options = [], ?string $urlPath = null, int|array $statusCode = 200): string {
        if (is_null($urlPath)) {
            $urlPath = $this->getEndpointUrl();
        }

        if ($this->openApiQuery) {
            $uri = static::withQuery($urlPath, $queryParams);
        } else {
            $queryString = http_build_query($queryParams);
            $uri = $urlPath . (empty($queryString) ? "" : "?{$queryString}");
        }

        return $this->handleResponse($this->client->get($uri, $options), $statusCode);
    }

    /**
     * Appends query parameters following OpenAPI style form, explode true: a list
     * repeats its key (include=a&include=b), booleans are written as true/false and
     * null is dropped. http_build_query() would send include[0]=a and force=1, which
     * such APIs reject or misread. Also usable for write paths and custom requests.
     *
     * @param array<string, mixed> $queryParams
     */
    protected static function withQuery(string $urlPath, array $queryParams): string {
        $pairs = [];
        foreach ($queryParams as $name => $value) {
            foreach (is_array($value) && array_is_list($value) ? $value : [$value] as $item) {
                $pair = http_build_query([$name => is_bool($item) ? ($item ? 'true' : 'false') : $item]);
                if ($pair !== '') {
                    $pairs[] = $pair;
                }
            }
        }

        return $pairs === [] ? $urlPath : $urlPath . (str_contains($urlPath, '?') ? '&' : '?') . implode('&', $pairs);
    }

    /**
     * @param array<int|string, mixed> $data
     * @param array<string, mixed> $options
     * @param int|array<int, int> $statusCode
     */
    protected function postContents(array $data = [], array $options = [], ?string $urlPath = null, int|array $statusCode = 201): string {
        if (is_null($urlPath)) {
            $urlPath = $this->getEndpointUrl();
        }
        $options['json'] = $data;
        $response = $this->client->post($urlPath, $options);

        return $this->handleResponse($response, $statusCode);
    }

    /**
     * @param array<int|string, mixed> $data
     * @param array<string, mixed> $options
     * @param int|array<int, int> $statusCode
     */
    protected function putContents(array $data = [], array $options = [], ?string $urlPath = null, int|array $statusCode = 200): string {
        if (is_null($urlPath)) {
            $urlPath = $this->getEndpointUrl();
        }
        $options['json'] = $data;
        $response = $this->client->put($urlPath, $options);

        return $this->handleResponse($response, $statusCode);
    }

    /**
     * @param array<int|string, mixed> $data
     * @param array<string, mixed> $options
     * @param int|array<int, int> $statusCode
     */
    protected function patchContents(array $data = [], array $options = [], ?string $urlPath = null, int|array $statusCode = 200): string {
        if (is_null($urlPath)) {
            $urlPath = $this->getEndpointUrl();
        }
        $options['json'] = $data;
        $response = $this->client->patch($urlPath, $options);

        return $this->handleResponse($response, $statusCode);
    }

    /**
     * @param array<string, mixed> $options
     * @param int|array<int, int> $statusCode
     */
    protected function deleteContents(array $options = [], ?string $urlPath = null, int|array $statusCode = 204): string {
        if (is_null($urlPath)) {
            $urlPath = $this->getEndpointUrl();
        }
        $response = $this->client->delete($urlPath, $options);

        return $this->handleResponse($response, $statusCode);
    }

    /**
     * GET the endpoint and decode the JSON body into an array (for ad-hoc
     * mapping or paginators).
     *
     * @param array<string, mixed> $queryParams
     * @param array<string, mixed> $options
     * @param int|array<int, int> $statusCode
     * @return array<int|string, mixed>
     */
    protected function getArray(array $queryParams = [], array $options = [], ?string $urlPath = null, int|array $statusCode = 200): array {
        $decoded = json_decode($this->getContents($queryParams, $options, $urlPath, $statusCode), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * GET the endpoint and hydrate the JSON response into an entity/collection
     * via its static fromJson(), removing per-SDK json_decode + mapping.
     *
     * @template T of NamedEntityInterface
     * @param class-string<T> $entityClass
     * @param array<string, mixed> $queryParams
     * @param array<string, mixed> $options
     * @param int|array<int, int> $statusCode
     * @return T
     */
    protected function getEntity(string $entityClass, array $queryParams = [], array $options = [], ?string $urlPath = null, int|array $statusCode = 200): NamedEntityInterface {
        /** @var T $entity */
        $entity = $entityClass::fromJson($this->getContents($queryParams, $options, $urlPath, $statusCode));

        return $entity;
    }

    /**
     * POST $data and hydrate the response into an entity/collection.
     *
     * @template T of NamedEntityInterface
     * @param class-string<T> $entityClass
     * @param array<int|string, mixed> $data
     * @param array<string, mixed> $options
     * @param int|array<int, int> $statusCode
     * @return T
     */
    protected function postEntity(string $entityClass, array $data = [], array $options = [], ?string $urlPath = null, int|array $statusCode = 201): NamedEntityInterface {
        /** @var T $entity */
        $entity = $entityClass::fromJson($this->postContents($data, $options, $urlPath, $statusCode));

        return $entity;
    }

    /**
     * PUT $data and hydrate the response into an entity/collection.
     *
     * @template T of NamedEntityInterface
     * @param class-string<T> $entityClass
     * @param array<int|string, mixed> $data
     * @param array<string, mixed> $options
     * @param int|array<int, int> $statusCode
     * @return T
     */
    protected function putEntity(string $entityClass, array $data = [], array $options = [], ?string $urlPath = null, int|array $statusCode = 200): NamedEntityInterface {
        /** @var T $entity */
        $entity = $entityClass::fromJson($this->putContents($data, $options, $urlPath, $statusCode));

        return $entity;
    }

    /**
     * PATCH $data and hydrate the response into an entity/collection.
     *
     * @template T of NamedEntityInterface
     * @param class-string<T> $entityClass
     * @param array<int|string, mixed> $data
     * @param array<string, mixed> $options
     * @param int|array<int, int> $statusCode
     * @return T
     */
    protected function patchEntity(string $entityClass, array $data = [], array $options = [], ?string $urlPath = null, int|array $statusCode = 200): NamedEntityInterface {
        /** @var T $entity */
        $entity = $entityClass::fromJson($this->patchContents($data, $options, $urlPath, $statusCode));

        return $entity;
    }

    /**
     * POST multipart/form-data (simple fields + file parts) — for document and
     * attachment uploads that cannot use the JSON helpers.
     *
     * @param array<string, scalar> $fields Simple form fields (name => value)
     * @param array<int, array<string, mixed>> $files Guzzle multipart parts (name/contents[/filename/headers])
     * @param array<string, mixed> $options
     * @param int|array<int, int> $statusCode
     */
    protected function postMultipart(array $fields = [], array $files = [], array $options = [], ?string $urlPath = null, int|array $statusCode = 201): string {
        if (is_null($urlPath)) {
            $urlPath = $this->getEndpointUrl();
        }

        $multipart = [];
        foreach ($fields as $name => $value) {
            $multipart[] = ['name' => (string) $name, 'contents' => (string) $value];
        }
        foreach ($files as $part) {
            $multipart[] = $part;
        }

        $options['multipart'] = $multipart;
        $response = $this->client->post($urlPath, $options);

        return $this->handleResponse($response, $statusCode);
    }

    /**
     * Validate the response status and return the body.
     *
     * @param int|array<int, int> $expectedStatusCodes One or more acceptable status codes
     *                                                 (APIs may answer e.g. 200 or 201)
     * @return string Response body; the literal "success" for 204 (kept for BC)
     */
    protected function handleResponse(ResponseInterface $response, int|array $expectedStatusCodes): string {
        $statusCode = $response->getStatusCode();

        if (!in_array($statusCode, (array) $expectedStatusCodes, true)) {
            throw new ApiException('Unexpected response status code', $statusCode, $response, null);
        }

        if ($statusCode === 204) {
            return "success";
        }

        return $response->getBody()->getContents();
    }

    /**
     * Encodes one value (ID, number, key) for use as a single URL path segment.
     *
     * Every value that ends up in a path goes through here: an ID such as
     * "5/../../users" or "5?force=1" would otherwise address another resource.
     * Slash, question mark and hash are percent-encoded; an empty value and the dot
     * segments "." and ".." are rejected, because encoding does not neutralise them
     * ("/invoices/" + "" is the list, not the invoice).
     *
     * @throws InvalidArgumentException if the value cannot be a path segment
     */
    protected static function pathSegment(string|int|Stringable $value): string {
        $segment = trim((string) $value);

        if ($segment === '' || $segment === '.' || $segment === '..') {
            self::logErrorAndThrow(
                InvalidArgumentException::class,
                'Value is not usable as a URL path segment (Class: ' . static::class . ')'
            );
        }

        return rawurlencode($segment);
    }

    protected function getEndpointUrl(): string {
        $endpointPrefix = rtrim($this->endpointPrefix, '/');
        $endpoint = trim($this->endpoint, '/');
        $endpointSuffix = ltrim($this->endpointSuffix, '/');

        if (empty($endpoint)) {
            self::logErrorAndThrow(
                InvalidArgumentException::class,
                "The endpoint must be set (Class: " . static::class . ")"
            );
        }

        // Nicht-leere Segmente in Reihenfolge zusammensetzen. Zuvor wurde ein
        // gesetzter Suffix verworfen, wenn kein Prefix gesetzt war.
        $segments = array_filter(
            [$endpointPrefix, $endpoint, $endpointSuffix],
            static fn (string $segment): bool => $segment !== ''
        );

        return implode('/', $segments);
    }
}
