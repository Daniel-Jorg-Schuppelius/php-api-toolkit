<?php
/*
 * Created on   : Thu Jul 03 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ClientRequestAwareAuthTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

namespace Tests;

use APIToolkit\API\Authentication\HmacAuthentication;
use APIToolkit\Contracts\Abstracts\API\ClientAbstract;
use APIToolkit\Contracts\Interfaces\API\RequestAwareAuthenticationInterface;
use GuzzleHttp\{Client as HttpClient, HandlerStack};
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\{Response, Utils};
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Http\Message\ResponseInterface;
use Tests\Contracts\Test;

class ClientRequestAwareAuthTest extends Test {
    private HttpClient&MockObject $httpClientMock;
    private ResponseInterface&MockObject $responseMock;
    private ClientAbstract $client;

    protected function setUp(): void {
        parent::setUp();

        $this->httpClientMock = $this->createMock(HttpClient::class);
        $this->responseMock = $this->createMock(ResponseInterface::class);

        $this->client = new class('https://api.example.com', null, false, $this->httpClientMock) extends ClientAbstract {};
    }

    private function requestAwareAuth(): RequestAwareAuthStub {
        return new RequestAwareAuthStub;
    }

    public function test_request_aware_authentication_signs_method_and_uri(): void {
        $auth = $this->requestAwareAuth();
        $this->client->setAuthentication($auth);

        $this->responseMock->method('getStatusCode')->willReturn(200);
        $this->httpClientMock->expects($this->once())
            ->method('request')
            ->with('GET', '/sessions', $this->callback(function (array $options): bool {
                return ($options['headers']['Authorization'] ?? null) === 'Signed GET:/sessions:-';
            }))
            ->willReturn($this->responseMock);

        $this->client->get('/sessions');

        $lastRequest = $auth->lastRequest;
        $this->assertNotNull($lastRequest);
        $this->assertSame('GET', $lastRequest['method']);
        $this->assertSame('/sessions', $lastRequest['uri']);
        $this->assertNull($lastRequest['body']);
    }

    public function test_request_aware_authentication_receives_raw_body(): void {
        $auth = $this->requestAwareAuth();
        $this->client->setAuthentication($auth);

        $this->responseMock->method('getStatusCode')->willReturn(201);
        $this->httpClientMock->expects($this->once())
            ->method('request')
            ->willReturn($this->responseMock);

        $this->client->post('/items', ['body' => '{"raw":true}']);

        $lastRequest = $auth->lastRequest;
        $this->assertNotNull($lastRequest);
        $this->assertSame('{"raw":true}', $lastRequest['body']);
    }

    public function test_request_aware_authentication_receives_json_body_as_guzzle_encodes_it(): void {
        $auth = $this->requestAwareAuth();
        $this->client->setAuthentication($auth);

        $this->responseMock->method('getStatusCode')->willReturn(200);
        $this->httpClientMock->expects($this->once())
            ->method('request')
            ->willReturn($this->responseMock);

        $this->client->post('/items', ['json' => ['a' => 1, 'b' => 'x']]);

        $lastRequest = $auth->lastRequest;
        $this->assertNotNull($lastRequest);
        $this->assertSame(json_encode(['a' => 1, 'b' => 'x']), $lastRequest['body']);
    }

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function signedRequests(): array {
        return [
            'form' => ['/pay', ['form_params' => ['iban' => 'DE00', 'betrag' => '1 000,50']]],
            'json' => ['/pay', ['json' => ['iban' => 'DE00']]],
            'stream' => ['/pay', ['body' => Utils::streamFor('aus dem stream')]],
            'query option' => ['/pay', ['query' => ['name' => 'a b', 'ids' => [1, 2]]]],
            'query in the uri' => ['/pay?x=1', []],
            'option replaces uri query' => ['/pay?x=1', ['query' => 'y=2']],
        ];
    }

    /**
     * Paket-Vollscan 2026-12-25, api-15: signiert wird, was wirklich gesendet wird.
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('signedRequests')]
    public function test_signature_covers_the_request_as_sent(string $uri, array $options): void {
        foreach ([[], ['mandant' => '7']] as $defaultQuery) {
            $mock = new MockHandler([new Response(200)]);
            $client = new class('https://api.example.com', null, false, new HttpClient(['handler' => HandlerStack::create($mock)])) extends ClientAbstract {};
            $client->setAuthentication(new HmacAuthentication('kid', 'secret'));
            $client->setDefaultQueryParams($defaultQuery);
            $client->post($uri, $options);

            $sent = $mock->getLastRequest();
            $this->assertNotNull($sent);
            $canonical = implode("\n", ['POST', $sent->getUri()->getPath() . ($sent->getUri()->getQuery() === '' ? '' : '?' . $sent->getUri()->getQuery()), $sent->getHeaderLine('X-Timestamp'), hash('sha256', (string) $sent->getBody())]);

            $this->assertSame(hash_hmac('sha256', $canonical, 'secret'), $sent->getHeaderLine('X-Signature'));
        }
    }

    public function test_body_that_cannot_be_signed_is_refused(): void {
        $mock = new MockHandler([new Response(200), new Response(200)]);
        $client = new class('https://api.example.com', null, false, new HttpClient(['handler' => HandlerStack::create($mock)])) extends ClientAbstract {};
        $upload = ['multipart' => [['name' => 'file', 'contents' => 'x']]];

        // Eine Signatur ohne Anspruch auf den Body bleibt möglich.
        $client->setAuthentication($this->requestAwareAuth());
        $client->post('/upload', $upload);

        $client->setAuthentication(new HmacAuthentication('kid', 'secret'));
        $this->expectException(InvalidArgumentException::class);
        $client->post('/upload', $upload);
    }

    public function test_per_request_timeout_overrides_client_default(): void {
        $this->responseMock->method('getStatusCode')->willReturn(200);
        $this->httpClientMock->expects($this->once())
            ->method('request')
            ->with('GET', '/slow-report', $this->callback(function (array $options): bool {
                return $options['timeout'] === 60.0 && $options['connect_timeout'] === 10.0;
            }))
            ->willReturn($this->responseMock);

        $this->client->get('/slow-report', ['timeout' => 60.0]);
    }

    public function test_zero_request_interval_disables_throttling(): void {
        $this->client->setRequestInterval(0.0);
        $this->assertSame(0.0, $this->client->getRequestInterval());
    }

    public function test_request_interval_below_minimum_is_rejected(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->client->setRequestInterval(0.1);
    }

    public function test_zero_retry_delays_are_allowed_for_tests(): void {
        $this->client->setBaseRetryDelay(0);
        $this->client->setMaxRetryDelay(0);

        $this->assertSame(0, $this->client->getBaseRetryDelay());
        $this->assertSame(0, $this->client->getMaxRetryDelay());
    }

    public function test_negative_retry_delays_are_rejected(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->client->setBaseRetryDelay(-1);
    }

    public function test_negative_max_retry_delay_is_rejected(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->client->setMaxRetryDelay(-1);
    }

    public function test_zero_max_retry_delay_caps_retry_after_header(): void {
        $this->client->setBaseRetryDelay(0);
        $this->client->setMaxRetryDelay(0);

        $rateLimited = $this->createMock(ResponseInterface::class);
        $rateLimited->method('getStatusCode')->willReturn(429);
        // Tolerate the client's rate-limit header probes; only Retry-After is set.
        $rateLimited->method('hasHeader')->willReturnCallback(fn (string $name): bool => strtolower($name) === 'retry-after');
        $rateLimited->method('getHeaderLine')->willReturnCallback(fn (string $name): string => strtolower($name) === 'retry-after' ? '120' : '');

        $ok = $this->createMock(ResponseInterface::class);
        $ok->method('getStatusCode')->willReturn(200);

        $this->httpClientMock->expects($this->exactly(2))
            ->method('request')
            ->willReturnOnConsecutiveCalls($rateLimited, $ok);

        $start = microtime(true);
        $response = $this->client->get('/throttled');
        $elapsed = microtime(true) - $start;

        $this->assertSame(200, $response->getStatusCode());
        $this->assertLessThan(1.0, $elapsed, 'Retry with maxRetryDelay=0 must not sleep despite Retry-After: 120');
    }
}

class RequestAwareAuthStub implements RequestAwareAuthenticationInterface {
    /** @var array{method: string, uri: string, body: ?string}|null */
    public ?array $lastRequest = null;

    public function getAuthHeadersFor(string $method, string $uri, ?string $body = null): array {
        $this->lastRequest = ['method' => $method, 'uri' => $uri, 'body' => $body];

        return ['Authorization' => "Signed {$method}:{$uri}:" . ($body ?? '-')];
    }

    public function getAuthHeaders(): array {
        return ['Authorization' => 'Signed static'];
    }

    public function getType(): string {
        return 'RequestAwareSignature';
    }

    public function isValid(): bool {
        return true;
    }
}
