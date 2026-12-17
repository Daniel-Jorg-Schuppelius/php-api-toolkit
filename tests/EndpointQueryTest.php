<?php
/*
 * Created on   : Thu Dec 17 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : EndpointQueryTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests;

use APIToolkit\Contracts\Abstracts\API\EndpointAbstract;
use APIToolkit\Contracts\Interfaces\API\ApiClientInterface;
use APIToolkit\Contracts\Interfaces\NamedEntityInterface;
use APIToolkit\Entities\ID;
use GuzzleHttp\Psr7\Response;
use Tests\Contracts\Test;

class EndpointQueryTest extends Test {
    private const QUERY = ['include' => ['a', 'b'], 'force' => true, 'draft' => false, 'skip' => null, 'filter' => ['name' => 'x']];

    /** @var list<string> */
    private array $uris = [];

    private function recordingClient(): ApiClientInterface {
        $client = $this->createMock(ApiClientInterface::class);
        $client->method('get')->willReturnCallback(function (string $uri): Response {
            $this->uris[] = $uri;

            return new Response(200, [], '{}');
        });

        return $client;
    }

    public function test_default_encoding_stays_http_build_query(): void {
        $client = $this->recordingClient();

        (new QueryEndpointStub($client))->fetch(self::QUERY);

        $this->assertSame('items?' . http_build_query(self::QUERY), $this->uris[0]);
    }

    public function test_openapi_encoding_repeats_lists_and_spells_booleans(): void {
        $client = $this->recordingClient();

        (new OpenApiQueryEndpointStub($client))->fetch(self::QUERY);

        $this->assertSame('items?include=a&include=b&force=true&draft=false&filter%5Bname%5D=x', $this->uris[0]);
    }

    public function test_openapi_encoding_without_parameters_keeps_the_path(): void {
        $client = $this->recordingClient();

        (new OpenApiQueryEndpointStub($client))->fetch([]);
        (new OpenApiQueryEndpointStub($client))->fetch(['skip' => null]);

        $this->assertSame(['items', 'items'], $this->uris);
    }

    public function test_with_query_extends_an_existing_query(): void {
        $this->assertSame('items?page=2&tag=a&tag=b', OpenApiQueryEndpointStub::url('items?page=2', ['tag' => ['a', 'b']]));
        $this->assertSame('items', OpenApiQueryEndpointStub::url('items', []));
    }
}

class QueryEndpointStub extends EndpointAbstract {
    protected string $endpoint = 'items';

    public function get(?ID $id = null): NamedEntityInterface {
        throw new \LogicException('not used');
    }

    /**
     * @param array<string, mixed> $query
     */
    public function fetch(array $query): string {
        return $this->getContents($query);
    }

    /**
     * @param array<string, mixed> $query
     */
    public static function url(string $path, array $query): string {
        return self::withQuery($path, $query);
    }
}

class OpenApiQueryEndpointStub extends QueryEndpointStub {
    protected bool $openApiQuery = true;
}
