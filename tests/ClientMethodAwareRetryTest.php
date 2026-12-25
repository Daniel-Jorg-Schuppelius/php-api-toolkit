<?php
/*
 * Created on   : Mon Aug 24 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ClientMethodAwareRetryTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests;

use APIToolkit\Contracts\Abstracts\API\ClientAbstract;
use APIToolkit\Exceptions\ServiceUnavailableException;
use GuzzleHttp\{Client as HttpClient, HandlerStack};
use GuzzleHttp\Exception\{ConnectException, NetworkTimeoutException, TransferException};
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\{Request, Response};
use InvalidArgumentException;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Tests\Contracts\Test;

/**
 * Öffentliches request() für beliebige HTTP-/WebDAV-Methoden (Befund C4) und
 * methodenbewusster Retry (Befund B2): Idempotente Verben retryen wie bisher,
 * nicht-idempotente (POST, LOCK, …) nach einem gesendeten Request nur noch
 * per Opt-in, Idempotency-Key oder bei nachweislichem Pre-Send-Fehlschlag.
 */
class ClientMethodAwareRetryTest extends Test {
    private MockHandler $mockHandler;

    /**
     * Der zuletzt gesendete Request. MockHandler::getLastRequest() ist
     * nullable; nach einem abgesetzten Aufruf ist er es nie.
     */
    private function lastRequest(): RequestInterface {
        $request = $this->mockHandler->getLastRequest();
        $this->assertNotNull($request);

        return $request;
    }

    /**
     * @param array<int, \Psr\Http\Message\ResponseInterface|\Throwable|callable> $queue
     */
    private function makeClient(array $queue): ClientAbstract {
        $this->mockHandler = new MockHandler($queue);
        $httpClient = new HttpClient(['handler' => HandlerStack::create($this->mockHandler)]);

        $client = new class('https://dav.example.com', null, false, $httpClient) extends ClientAbstract {};
        $client->setRequestInterval(0.0);
        $client->setBaseRetryDelay(0);

        return $client;
    }

    // ---- C4: beliebige Methoden über request() -------------------------

    public function test_propfind_goes_through_and_retries_on_503_with_retry_after(): void {
        $client = $this->makeClient([
            new Response(503, ['Retry-After' => '0']),
            new Response(207, ['Content-Type' => 'application/xml'], '<multistatus/>'),
        ]);

        $response = $client->request('PROPFIND', '/calendars/user/', ['headers' => ['Depth' => '1']]);

        $this->assertSame(207, $response->getStatusCode());
        $this->assertSame(0, $this->mockHandler->count(), 'PROPFIND muss nach dem 503 wiederholt worden sein.');

        $sent = $this->lastRequest();
        $this->assertSame('PROPFIND', $sent->getMethod());
        $this->assertSame('1', $sent->getHeaderLine('Depth'));
    }

    public function test_method_is_normalized_to_uppercase(): void {
        $client = $this->makeClient([new Response(207, [], '<multistatus/>')]);

        $client->request('propfind', '/dav/');

        $this->assertSame('PROPFIND', $this->lastRequest()->getMethod());
    }

    public function test_empty_method_is_rejected(): void {
        $client = $this->makeClient([]);

        $this->expectException(InvalidArgumentException::class);
        $client->request('  ', '/dav/');
    }

    public function test_mkcol_is_idempotent_and_retried(): void {
        // MKCOL ist laut RFC 4918 idempotent — Retry wie bei GET.
        $client = $this->makeClient([
            new Response(503, ['Retry-After' => '0']),
            new Response(201, [], ''),
        ]);

        $response = $client->request('MKCOL', '/dav/new-folder/');

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame(0, $this->mockHandler->count());
    }

    public function test_a_rejected_certificate_is_not_retried(): void {
        $request = new Request('GET', '/x');
        $client = $this->makeClient([
            new ConnectException('cURL error 60: SSL certificate problem: self-signed certificate (see https://curl.se)', $request),
            new Response(200, [], ''),
        ]);

        try {
            $client->get('/x');
            $this->fail('Ein abgelehntes Zertifikat muss als Ausnahme ankommen.');
        } catch (ConnectException) {
            $this->assertSame(1, $this->mockHandler->count(), 'Der zweite Versuch darf nicht stattfinden.');
        }

        // Gegenprobe: Ein abgelehnter Verbindungsaufbau wird weiter wiederholt.
        $client = $this->makeClient([
            new ConnectException('cURL error 7: Failed to connect', $request),
            new Response(200, [], ''),
        ]);
        $this->assertSame(200, $client->get('/x')->getStatusCode());
    }

    public function test_lock_is_not_idempotent_and_not_retried(): void {
        // LOCK fehlt bewusst in IDEMPOTENT_METHODS (RFC 4918: nicht idempotent).
        $client = $this->makeClient([
            new Response(503, ['Retry-After' => '0']),
            new Response(200, [], ''),
        ]);

        try {
            $client->request('LOCK', '/dav/file.txt');
            $this->fail('LOCK hätte den 503 durchreichen müssen.');
        } catch (ServiceUnavailableException $e) {
            $this->assertSame(503, $e->getCode());
        }

        $this->assertSame(1, $this->mockHandler->count(), 'Die zweite Antwort darf nie abgeholt worden sein.');
    }

    // ---- B2: POST wird nach gesendetem Request nicht mehr blind retryt --

    public function test_post_is_not_retried_after_sent_5xx_response(): void {
        $client = $this->makeClient([
            new Response(503, ['Retry-After' => '0']),
            new Response(200, [], '{}'),
        ]);

        try {
            $client->post('/time_entries', ['json' => ['description' => 'work']]);
            $this->fail('POST hätte den 503 durchreichen müssen.');
        } catch (ServiceUnavailableException $e) {
            $this->assertSame(503, $e->getCode());
        }

        // Beweis über die Queue: der zweite (grüne) Response blieb liegen.
        $this->assertSame(1, $this->mockHandler->count(), 'POST darf nach einem gesendeten 5xx nicht wiederholt werden.');
    }

    /**
     * Ein Transportfehlschlag, bei dem NICHT feststeht, ob der Request den
     * Server erreicht hat (Timeout nach dem Verbindungsaufbau).
     *
     * Guzzle 8 hat dafür eine eigene Klasse; in Guzzle 7 ist es dieselbe
     * ConnectException wie beim Verbindungsaufbau, dort nur ohne das
     * errno im Handler-Kontext von der Mehrdeutigkeit zu unterscheiden.
     */
    private function ambiguousTransportFailure(): TransferException {
        $request = new Request('POST', '/time_entries');
        $message = 'cURL error 28: operation timed out';

        /** @var class-string<TransferException> $class */
        $class = class_exists(NetworkTimeoutException::class) ? NetworkTimeoutException::class : ConnectException::class;

        return new $class($message, $request);
    }

    public function test_post_is_not_retried_on_ambiguous_connect_failure(): void {
        $client = $this->makeClient([
            $this->ambiguousTransportFailure(),
            new Response(200, [], '{}'),
        ]);

        try {
            $client->post('/time_entries', ['json' => []]);
            $this->fail('POST hätte den Transportfehler durchreichen müssen.');
        } catch (NetworkExceptionInterface $e) {
            $this->assertStringContainsString('timed out', $e->getMessage());
        }

        $this->assertSame(1, $this->mockHandler->count());
    }

    /**
     * Ein Transportfehlschlag, der nachweislich VOR dem Senden lag: der
     * Request hat den Server nie erreicht.
     *
     * Guzzle 8 belegt das über die Klasse ConnectException selbst, Guzzle 7
     * über errno 7 (COULDNT_CONNECT) im Handler-Kontext — einem vierten
     * Konstruktorparameter, den Guzzle 8 nicht mehr kennt.
     */
    private function preSendConnectFailure(): ConnectException {
        $args = ['cURL error 7: connection refused', new Request('POST', '/time_entries')];

        if (method_exists(ConnectException::class, 'getHandlerContext')) {
            $args[] = null;
            $args[] = ['errno' => 7];
        }

        return new ConnectException(...$args);
    }

    public function test_post_is_retried_on_provable_pre_send_connect_failure(): void {
        $client = $this->makeClient([
            $this->preSendConnectFailure(),
            new Response(201, [], '{}'),
        ]);

        $response = $client->post('/time_entries', ['json' => []]);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame(0, $this->mockHandler->count());
    }

    // ---- B2: Opt-in-Wege für POST-Retries ------------------------------

    public function test_post_with_per_request_opt_in_is_retried(): void {
        $client = $this->makeClient([
            new Response(503, ['Retry-After' => '0']),
            new Response(201, [], '{}'),
        ]);

        $response = $client->post('/time_entries', ['json' => [], 'retry_non_idempotent' => true]);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame(0, $this->mockHandler->count());
        // Die toolkit-interne Option darf Guzzle nie erreichen.
        $this->assertSame([], $this->lastRequest()->getHeader('retry_non_idempotent'));
    }

    public function test_post_with_client_wide_opt_in_is_retried(): void {
        $client = $this->makeClient([
            new Response(503, ['Retry-After' => '0']),
            new Response(201, [], '{}'),
        ]);
        $client->setRetryNonIdempotent(true);

        $this->assertTrue($client->isRetryNonIdempotentEnabled());

        $response = $client->post('/time_entries', ['json' => []]);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame(0, $this->mockHandler->count());
    }

    public function test_post_with_idempotency_key_is_retried(): void {
        // Ein Idempotency-Key macht den Request serverseitig deduplizierbar —
        // der Retry ist dann auch für POST wieder erlaubt.
        $client = $this->makeClient([
            new Response(503, ['Retry-After' => '0']),
            new Response(201, [], '{}'),
        ]);

        $response = $client->post('/charges', ['json' => [], 'idempotency_key' => 'key-42']);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame(0, $this->mockHandler->count());
        $this->assertSame('key-42', $this->lastRequest()->getHeaderLine('Idempotency-Key'));
    }

    // ---- B2: idempotente Verben unverändert ----------------------------

    public function test_get_retry_is_unchanged(): void {
        $client = $this->makeClient([
            new Response(503, ['Retry-After' => '0']),
            new Response(200, [], 'ok'),
        ]);

        $response = $client->get('/resource');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('ok', (string) $response->getBody());
        $this->assertSame(0, $this->mockHandler->count());
    }

    public function test_get_retry_on_ambiguous_connect_failure_is_unchanged(): void {
        $client = $this->makeClient([
            new ConnectException('down', new Request('GET', '/r')),
            new Response(200, [], 'ok'),
        ]);

        $response = $client->get('/r');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(0, $this->mockHandler->count());
    }

    // ---- Einstufung je Aufruf: Option "idempotent" ----------------------

    public function test_put_marked_as_not_idempotent_is_not_retried(): void {
        // Ein anlegendes PUT: Der erste Versuch kann schon gewirkt haben.
        $client = $this->makeClient([
            new Response(503, ['Retry-After' => '0']),
            new Response(200, [], '{}'),
        ]);

        try {
            $client->put('/documents/1', ['json' => [], 'idempotent' => false]);
            $this->fail('Das PUT hätte den 503 durchreichen müssen.');
        } catch (ServiceUnavailableException $e) {
            $this->assertSame(503, $e->getCode());
        }

        $this->assertSame(1, $this->mockHandler->count());
    }

    public function test_put_marked_as_not_idempotent_is_retried_with_idempotency_key(): void {
        $client = $this->makeClient([
            new Response(503, ['Retry-After' => '0']),
            new Response(200, [], '{}'),
        ]);

        $response = $client->put('/documents/1', ['json' => [], 'idempotent' => false, 'idempotency_key' => 'k-1']);

        $this->assertSame(200, $response->getStatusCode());
    }

    public function test_reading_post_marked_as_idempotent_is_retried(): void {
        $client = $this->makeClient([
            new Response(503, ['Retry-After' => '0']),
            new Response(200, [], '{}'),
        ]);

        $this->assertSame(200, $client->post('/search', ['json' => [], 'idempotent' => true])->getStatusCode());
    }

    public function test_idempotent_option_never_reaches_the_http_client(): void {
        $client = $this->makeClient([new Response(200, [], '{}')]);

        $client->put('/documents/1', ['idempotent' => false]);

        $this->assertArrayNotHasKey('idempotent', $this->mockHandler->getLastOptions());
    }
}
