<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ClientTrustedTargetTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests;

use APIToolkit\API\Authentication\BearerAuthentication;
use APIToolkit\Contracts\Abstracts\API\ClientAbstract;
use GuzzleHttp\{Client as HttpClient, HandlerStack};
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Tests\Contracts\Test;

/** Paket-Vollscan 2026-12-25, api-06: Zugangsdaten bleiben bei der Origin der Basis-URL. */
class ClientTrustedTargetTest extends Test {
    private MockHandler $mockHandler;

    private function makeClient(string $baseUrl = 'https://api.example.com/v1'): ClientAbstract {
        $this->mockHandler = new MockHandler([new Response(200, [], '{}')]);
        $client = new class($baseUrl, null, false, new HttpClient(['handler' => HandlerStack::create($this->mockHandler)])) extends ClientAbstract {};
        $client->setRequestInterval(0.0);
        $client->setAuthentication(new BearerAuthentication('TOK'));
        $client->setDefaultHeaders(['X-Api-Key' => 'K1', 'Accept' => 'application/json']);
        $client->setDefaultQueryParams(['api_key' => 'K2', 'lang' => 'de']);

        return $client;
    }

    private function sentBy(ClientAbstract $client, string $uri): RequestInterface {
        $client->get($uri);
        $request = $this->mockHandler->getLastRequest();
        $this->assertNotNull($request);

        return $request;
    }

    /** @return array<string, array{string}> */
    public static function ownTargets(): array {
        return [
            'relative path' => ['/items?page=2'],
            'relative without slash' => ['items'],
            'absolute' => ['https://api.example.com/v1/items?page=2'],
            'host in capitals and default port' => ['https://API.example.com:443/v1/items'],
        ];
    }

    #[DataProvider('ownTargets')]
    public function test_own_origin_receives_the_credentials(string $uri): void {
        $sent = $this->sentBy($this->makeClient(), $uri);

        $this->assertSame('Bearer TOK', $sent->getHeaderLine('Authorization'));
        $this->assertSame('K1', $sent->getHeaderLine('X-Api-Key'));
        $this->assertStringContainsString('api_key=K2', $sent->getUri()->getQuery());
    }

    /** @return array<string, array{string}> */
    public static function foreignTargets(): array {
        return [
            'other host' => ['https://evil.example.net/next?page=2'],
            'protocol-relative' => ['//evil.example.net/next'],
            'subdomain' => ['https://files.api.example.com/next'],
            'other port' => ['https://api.example.com:8443/next'],
            'plain http' => ['http://api.example.com/next'],
            'host as userinfo' => ['https://api.example.com@evil.example.net/next'],
        ];
    }

    #[DataProvider('foreignTargets')]
    public function test_foreign_origin_gets_no_credentials(string $uri): void {
        $sent = $this->sentBy($this->makeClient(), $uri);

        $this->assertStringNotContainsString('TOK', $sent->getHeaderLine('Authorization'));
        $this->assertSame('', $sent->getHeaderLine('X-Api-Key'));
        $this->assertStringNotContainsString('K2', (string) $sent->getUri());
        // What is no secret stays.
        $this->assertSame('application/json', $sent->getHeaderLine('Accept'));
        $this->assertStringContainsString('lang=de', $sent->getUri()->getQuery());
    }

    public function test_trusted_origin_is_an_explicit_decision(): void {
        $client = $this->makeClient();
        $client->addTrustedOrigin('https://files.example.com/any/path');

        $this->assertSame('Bearer TOK', $this->sentBy($client, 'https://files.example.com/download/1')->getHeaderLine('Authorization'));
    }

    public function test_trusted_origin_needs_scheme_and_host(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->makeClient()->addTrustedOrigin('files.example.com');
    }

    public function test_explicit_headers_of_the_caller_are_untouched(): void {
        $client = $this->makeClient();
        $client->get('https://files.example.com/x', ['headers' => ['Authorization' => 'Bearer OWN']]);

        $this->assertSame('Bearer OWN', $this->mockHandler->getLastRequest()?->getHeaderLine('Authorization'));
    }
}
