<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : RedirectGuardTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests;

use APIToolkit\API\Authentication\ApiKeyAuthentication;
use APIToolkit\API\Transport\RedirectGuard;
use APIToolkit\Contracts\Abstracts\API\ClientAbstract;
use APIToolkit\Exceptions\RedirectRefusedException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\{RequestInterface, ResponseInterface};
use Tests\Contracts\Test;

/** Paket-Vollscan 2026-12-25, api-03: Weiterleitungen nehmen weder Schlüssel noch Nutzdaten mit. */
class RedirectGuardTest extends Test {
    /** @var array<int, RequestInterface> */
    private array $sent = [];

    /** Client with the configuration the toolkit builds itself, only the network is replaced. */
    private function makeClient(string $baseUrl, Response ...$responses): ClientAbstract {
        $this->sent = [];
        $queue = array_map(fn (Response $response): \Closure => function (RequestInterface $request) use ($response): ResponseInterface {
            $this->sent[] = $request;

            return $response;
        }, $responses);

        $client = new class($baseUrl, new MockHandler(array_values($queue))) extends ClientAbstract {
            public function __construct(string $baseUrl, private MockHandler $network) {
                parent::__construct($baseUrl);
            }

            protected function buildClientConfig(): array {
                $config = parent::buildClientConfig();
                if ($config['handler'] instanceof HandlerStack) {
                    $config['handler']->setHandler($this->network);
                }

                return $config;
            }
        };
        $client->setRequestInterval(0.0);
        $client->setAuthentication(new ApiKeyAuthentication('GEHEIM', 'PRIVATE-TOKEN'));
        $client->setDefaultHeaders(['X-Tenant' => 'mandant-7', 'Accept' => 'application/json']);

        return $client;
    }

    public function test_same_origin_redirect_keeps_the_credentials(): void {
        $client = $this->makeClient('https://api.example.com', new Response(302, ['Location' => '/v2/x']), new Response(200, [], 'ok'));

        $this->assertSame('ok', (string) $client->get('/v1/x')->getBody());
        $this->assertSame('GEHEIM', $this->sent[1]->getHeaderLine('PRIVATE-TOKEN'));
        $this->assertSame('mandant-7', $this->sent[1]->getHeaderLine('X-Tenant'));
    }

    public function test_https_upgrade_of_the_same_host_keeps_method_body_and_credentials(): void {
        $client = $this->makeClient('http://api.example.com', new Response(301, ['Location' => 'https://api.example.com/x']), new Response(200));

        $client->post('/x', ['json' => ['iban' => 'DE00']]);

        $this->assertSame('POST', $this->sent[1]->getMethod());
        $this->assertSame('{"iban":"DE00"}', (string) $this->sent[1]->getBody());
        $this->assertSame('GEHEIM', $this->sent[1]->getHeaderLine('PRIVATE-TOKEN'));
    }

    public function test_download_from_another_origin_works_without_any_credential(): void {
        $client = $this->makeClient('https://api.example.com', new Response(302, ['Location' => 'https://cdn.example.net/file?sig=1']), new Response(200, [], 'datei'));

        $this->assertSame('datei', (string) $client->get('/files/1', ['headers' => ['Range' => 'bytes=0-9']])->getBody());

        $foreign = $this->sent[1];
        $this->assertSame('cdn.example.net', $foreign->getUri()->getHost());
        $this->assertSame('', $foreign->getHeaderLine('PRIVATE-TOKEN'));
        $this->assertSame('', $foreign->getHeaderLine('X-Tenant'));
        $this->assertSame('bytes=0-9', $foreign->getHeaderLine('Range'));
        $this->assertSame('application/json', $foreign->getHeaderLine('Accept'));
    }

    public function test_post_is_not_resent_to_another_origin(): void {
        $client = $this->makeClient('https://api.example.com', new Response(307, ['Location' => 'https://evil.example.net/steal?t=1']), new Response(200));

        try {
            $client->post('/payments', ['json' => ['iban' => 'DE00']]);
            $this->fail('Die Weiterleitung wurde befolgt.');
        } catch (RedirectRefusedException $e) {
            $this->assertStringContainsString('https://evil.example.net', $e->getMessage());
            $this->assertStringNotContainsString('steal', $e->getMessage());
        }

        $this->assertCount(1, $this->sent);
    }

    public function test_downgrade_to_http_is_refused_even_on_the_same_host(): void {
        $client = $this->makeClient('https://api.example.com', new Response(302, ['Location' => 'http://api.example.com/x']), new Response(200));

        $this->expectException(RedirectRefusedException::class);
        $client->get('/x');
    }

    public function test_another_port_is_another_origin(): void {
        $client = $this->makeClient('https://api.example.com', new Response(302, ['Location' => 'https://api.example.com:8443/x']), new Response(200));

        $client->get('/x');

        $this->assertSame('', $this->sent[1]->getHeaderLine('PRIVATE-TOKEN'));
    }

    public function test_stack_brings_the_policy_to_an_injected_client(): void {
        $stack = RedirectGuard::stack(new MockHandler([new Response(302, ['Location' => 'https://evil.example.net/']), new Response(200)]));
        $client = new \GuzzleHttp\Client(['handler' => $stack, 'allow_redirects' => ['strict' => true]]);

        $this->expectException(RedirectRefusedException::class);
        $client->post('https://api.example.com/', ['body' => 'x']);
    }
}
