<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : Psr18TransportTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests;

use APIToolkit\API\Transport\Psr18Transport;
use GuzzleHttp\{Client as HttpClient, HandlerStack};
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\{HttpFactory, Response, Utils};
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Tests\Contracts\Test;

/** Paket-Vollscan 2026-12-25, api-16: was PSR-18 nicht tragen kann, geht nicht still verloren. */
class Psr18TransportTest extends Test {
    private MockHandler $mockHandler;

    private function makeTransport(): Psr18Transport {
        $this->mockHandler = new MockHandler([new Response(200)]);
        $factory = new HttpFactory;

        return new Psr18Transport(new HttpClient(['handler' => HandlerStack::create($this->mockHandler)]), $factory, $factory, 'https://api.example.com');
    }

    /** @param array<string, mixed> $options */
    private function sent(string $method, string $uri, array $options): RequestInterface {
        $this->makeTransport()->request($method, $uri, $options);
        $request = $this->mockHandler->getLastRequest();
        $this->assertNotNull($request);

        return $request;
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function unsupportedOptions(): array {
        return [
            'multipart' => [['multipart' => [['name' => 'file', 'contents' => 'x']]]],
            'sink' => [['sink' => '/tmp/x']],
            'stream' => [['stream' => true]],
            'proxy' => [['proxy' => 'http://proxy:8080']],
            'client certificate' => [['cert' => '/tmp/cert.pem']],
            'verification off' => [['verify' => false]],
            'own CA bundle' => [['verify' => '/tmp/ca.pem']],
            'digest auth' => [['auth' => ['u', 'p', 'digest']]],
            'callable body' => [['body' => static fn (): string => 'x']],
        ];
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('unsupportedOptions')]
    public function test_unsupported_option_is_refused_before_anything_is_sent(array $options): void {
        $transport = $this->makeTransport();

        try {
            $transport->request('POST', '/x', $options);
            $this->fail('Die Option wurde still verworfen.');
        } catch (InvalidArgumentException) {
            $this->assertNull($this->mockHandler->getLastRequest());
        }
    }

    public function test_defaults_of_the_client_pass(): void {
        $request = $this->sent('GET', '/x', ['verify' => true, 'timeout' => 30.0, 'connect_timeout' => 10.0, 'http_errors' => false, 'stream' => false]);

        $this->assertSame('https://api.example.com/x', (string) $request->getUri());
    }

    public function test_query_option_means_the_same_as_with_guzzle(): void {
        $this->assertSame('https://api.example.com/x?name=a%20b', (string) $this->sent('GET', '/x?old=1', ['query' => ['name' => 'a b']])->getUri());
        $this->assertSame('https://api.example.com/x?old=1', (string) $this->sent('GET', '/x?old=1', [])->getUri());
    }

    public function test_stream_and_resource_bodies_are_sent(): void {
        $this->assertSame('aus dem stream', (string) $this->sent('POST', '/x', ['body' => Utils::streamFor('aus dem stream')])->getBody());

        $file = fopen('php://temp', 'w+');
        $this->assertIsResource($file);
        fwrite($file, 'aus der datei');
        rewind($file);
        $this->assertSame('aus der datei', (string) $this->sent('POST', '/x', ['body' => $file])->getBody());
    }

    public function test_basic_auth_is_sent(): void {
        $this->assertSame('Basic ' . base64_encode('u:p'), $this->sent('GET', '/x', ['auth' => ['u', 'p']])->getHeaderLine('Authorization'));
    }
}
