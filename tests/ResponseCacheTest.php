<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ResponseCacheTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests;

use APIToolkit\API\Authentication\BearerAuthentication;
use APIToolkit\API\Cache\Psr16ResponseCache;
use APIToolkit\API\Pagination\LinkHeader;
use APIToolkit\Contracts\Abstracts\API\ClientAbstract;
use GuzzleHttp\{Client as HttpClient, HandlerStack};
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\SimpleCache\CacheInterface;
use Tests\Contracts\Test;

/** Paket-Vollscan 2026-12-25, api-01: ein Cache-Eintrag gehört zu genau einem Request. */
class ResponseCacheTest extends Test {
    private CacheInterface $cache;

    protected function setUp(): void {
        parent::setUp();
        $this->cache = new class implements CacheInterface {
            /** @var array<string, mixed> */
            public array $data = [];

            public function get(string $key, mixed $default = null): mixed {
                return $this->data[$key] ?? $default;
            }

            public function set(string $key, mixed $value, \DateInterval|int|null $ttl = null): bool {
                $this->data[$key] = $value;

                return true;
            }

            public function delete(string $key): bool {
                unset($this->data[$key]);

                return true;
            }

            public function clear(): bool {
                $this->data = [];

                return true;
            }

            public function getMultiple(iterable $keys, mixed $default = null): iterable {
                return [];
            }

            /** @param iterable<string, mixed> $values */
            public function setMultiple(iterable $values, \DateInterval|int|null $ttl = null): bool {
                return true;
            }

            public function deleteMultiple(iterable $keys): bool {
                return true;
            }

            public function has(string $key): bool {
                return isset($this->data[$key]);
            }
        };
    }

    /** Client on the shared cache; every queued response can be fetched exactly once. */
    private function makeClient(string $baseUrl, ?string $token, int $ttl, Response ...$responses): ClientAbstract {
        $httpClient = new HttpClient(['base_uri' => $baseUrl, 'handler' => HandlerStack::create(new MockHandler(array_values($responses)))]);
        $client = new class($baseUrl, null, false, $httpClient) extends ClientAbstract {};
        $client->setRequestInterval(0.0);
        if ($token !== null) {
            $client->setAuthentication(new BearerAuthentication($token));
        }
        (new Psr16ResponseCache($this->cache, $ttl))->register($client);

        return $client;
    }

    public function test_query_option_is_part_of_the_entry(): void {
        $client = $this->makeClient('https://api.example.com', null, 300, new Response(200, [], 'seite 1'), new Response(200, [], 'seite 2'));

        $this->assertSame('seite 1', (string) $client->get('/items', ['query' => ['page' => 1]])->getBody());
        $this->assertSame('seite 2', (string) $client->get('/items', ['query' => ['page' => 2]])->getBody());
        $this->assertSame('seite 1', (string) $client->get('/items', ['query' => ['page' => 1]])->getBody());
    }

    public function test_default_query_params_do_not_hide_the_uri_query(): void {
        $client = $this->makeClient('https://api.example.com', null, 300, new Response(200, [], 'id 1'), new Response(200, [], 'id 2'));
        $client->setDefaultQueryParams(['lang' => 'de']);

        $this->assertSame('id 1', (string) $client->get('/items?id=1')->getBody());
        $this->assertSame('id 2', (string) $client->get('/items?id=2')->getBody());
    }

    public function test_tenants_on_one_cache_never_see_each_other(): void {
        $a = $this->makeClient('https://api.example.com', 'TOKEN-A', 300, new Response(200, [], 'mandant a'));
        $b = $this->makeClient('https://api.example.com', 'TOKEN-B', 300, new Response(200, [], 'mandant b'));
        $otherHost = $this->makeClient('https://api.example.org', 'TOKEN-A', 300, new Response(200, [], 'anderer host'));

        $this->assertSame('mandant a', (string) $a->get('/me')->getBody());
        $this->assertSame('mandant b', (string) $b->get('/me')->getBody());
        $this->assertSame('anderer host', (string) $otherHost->get('/me')->getBody());
        $this->assertSame('mandant a', (string) $a->get('/me')->getBody());
    }

    public function test_accept_header_is_part_of_the_entry(): void {
        $client = $this->makeClient('https://api.example.com', null, 300, new Response(200, [], '{}'), new Response(200, [], '%PDF'));

        $this->assertSame('{}', (string) $client->get('/doc', ['headers' => ['Accept' => 'application/json']])->getBody());
        $this->assertSame('%PDF', (string) $client->get('/doc', ['headers' => ['Accept' => 'application/pdf']])->getBody());
    }

    /** @return array<string, array{array<string, string>}> */
    public static function uncacheableResponses(): array {
        return [
            'no-store' => [['Cache-Control' => 'max-age=60, no-store']],
            'private without credentials' => [['Cache-Control' => 'private']],
            'vary on everything' => [['Vary' => '*']],
        ];
    }

    /** @param array<string, string> $headers */
    #[DataProvider('uncacheableResponses')]
    public function test_responses_the_server_forbids_to_store_are_fetched_again(array $headers): void {
        $client = $this->makeClient('https://api.example.com', null, 300, new Response(200, $headers, 'erster'), new Response(200, $headers, 'zweiter'));

        $this->assertSame('erster', (string) $client->get('/x')->getBody());
        $this->assertSame('zweiter', (string) $client->get('/x')->getBody());
    }

    public function test_private_response_is_stored_for_the_account_that_received_it(): void {
        $client = $this->makeClient('https://api.example.com', 'TOKEN-A', 300, new Response(200, ['Cache-Control' => 'private, max-age=60'], 'mein konto'));

        $client->get('/me');
        $this->assertSame('mein konto', (string) $client->get('/me')->getBody());
    }

    public function test_no_cache_response_is_revalidated_every_time(): void {
        $client = $this->makeClient('https://api.example.com', null, 300, new Response(200, ['Cache-Control' => 'no-cache', 'ETag' => '"1"'], 'alt'), new Response(200, [], 'neu'));

        $client->get('/x');
        $this->assertSame('neu', (string) $client->get('/x')->getBody());
    }

    public function test_cached_response_keeps_its_headers_but_no_budget_and_no_cookie(): void {
        $client = $this->makeClient('https://api.example.com', null, 300, new Response(200, [
            'Link' => '<https://api.example.com/x?page=2>; rel="next"',
            'Set-Cookie' => 'sid=1',
            'X-RateLimit-Remaining' => '3',
        ], '[]'));

        $client->get('/x');
        $cached = $client->get('/x');

        $this->assertSame('HIT', $cached->getHeaderLine('X-Cache'));
        $this->assertSame('https://api.example.com/x?page=2', LinkHeader::fromResponse($cached)['next'] ?? null);
        $this->assertFalse($cached->hasHeader('Set-Cookie'));
        $this->assertFalse($cached->hasHeader('X-RateLimit-Remaining'));
    }

    public function test_binary_body_survives_the_cache(): void {
        $binary = "\xff\xfe" . random_bytes(32);
        $client = $this->makeClient('https://api.example.com', null, 300, new Response(200, [], $binary));

        $bodies = array_map(static fn (int $call): string => (string) $client->get('/doc.pdf')->getBody(), [1, 2]);

        $this->assertSame([$binary, $binary], $bodies);
    }

    public function test_streamed_download_bypasses_the_cache(): void {
        $client = $this->makeClient('https://api.example.com', null, 300, new Response(200, [], 'a'), new Response(200, [], 'b'));

        $client->get('/big', ['stream' => true]);
        $this->assertSame('b', (string) $client->get('/big', ['stream' => true])->getBody());
    }

    public function test_damaged_entry_counts_as_no_entry(): void {
        $client = $this->makeClient('https://api.example.com', null, 300, new Response(200, [], 'a'), new Response(200, [], 'b'));

        $client->get('/x');
        foreach (array_keys(get_object_vars($this->cache)['data']) as $key) {
            $this->cache->set((string) $key, '{"body":1}');
        }

        $this->assertSame('b', (string) $client->get('/x')->getBody());
    }
}
