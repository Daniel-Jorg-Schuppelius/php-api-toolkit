<?php
/*
 * Created on   : Mon Jul 20 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ClientLogRedactionTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests;

use APIToolkit\API\Authentication\ApiKeyAuthentication;
use APIToolkit\Contracts\Abstracts\API\ClientAbstract;
use APIToolkit\Contracts\Interfaces\API\RefreshableAuthenticationInterface;
use GuzzleHttp\{Client as HttpClient, HandlerStack};
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\{Request, Response, Utils};
use Psr\Log\{AbstractLogger, LoggerInterface};
use RuntimeException;
use Tests\Contracts\Test;

class ClientLogRedactionTest extends Test {
    private ?LoggerInterface $previousLogger = null;

    /** @var AbstractLogger&object{records: array<int, array{level: mixed, message: string, context: array<string, mixed>}>} */
    private AbstractLogger $spyLogger;

    private MockHandler $mockHandler;

    protected function setUp(): void {
        parent::setUp();

        $this->previousLogger = ClientAbstract::getLogger();

        $this->spyLogger = new class extends AbstractLogger {
            /** @var array<int, array{level: mixed, message: string, context: array<string, mixed>}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void {
                $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
            }
        };
    }

    protected function tearDown(): void {
        // Der Konstruktor-Logger landet via setLogger() auch in der Registry —
        // ohne Restore würde der Spy in nachfolgende Testklassen durchsickern.
        ClientAbstract::setLogger($this->previousLogger);

        parent::tearDown();
    }

    private function makeClient(): RedactionTestClient {
        $this->mockHandler = new MockHandler([new Response(200, [], '{}')]);
        $httpClient = new HttpClient(['handler' => HandlerStack::create($this->mockHandler)]);

        return new RedactionTestClient('https://api.example.com', $this->spyLogger, false, $httpClient);
    }

    /**
     * @return array<string, mixed>
     */
    private function sendingRequestContext(): array {
        foreach ($this->spyLogger->records as $record) {
            if (str_starts_with($record['message'], 'Sending ')) {
                return $record['context'];
            }
        }

        $this->fail('No "Sending ... request" debug record captured');
    }

    public function test_debug_log_redacts_authorization_header_and_sensitive_query(): void {
        $client = $this->makeClient();

        $client->get('/sessions', [
            'headers' => ['Authorization' => 'Bearer super-secret-token', 'X-Api-Key' => 'key-123', 'Accept' => 'application/json'],
            'query' => ['api_key' => 'query-secret', 'from' => 1438981225],
        ]);

        $context = $this->sendingRequestContext();

        $this->assertSame('[redacted]', $context['headers']['Authorization']);
        $this->assertSame('[redacted]', $context['headers']['X-Api-Key']);
        $this->assertSame('application/json', $context['headers']['Accept']);
        $this->assertSame('[redacted]', $context['query']['api_key']);
        $this->assertSame(1438981225, $context['query']['from']);

        $allRecords = json_encode($this->spyLogger->records);
        $this->assertStringNotContainsString('super-secret-token', (string) $allRecords);
        $this->assertStringNotContainsString('query-secret', (string) $allRecords);
    }

    public function test_debug_log_redacts_form_params_and_auth_option(): void {
        $client = $this->makeClient();

        $client->post('/token', [
            'form_params' => [
                'grant_type' => 'refresh_token',
                'client_secret' => 'oauth-secret',
                'refresh_token' => 'refresh-me',
            ],
            'auth' => ['user', 'guzzle-pass'],
        ]);

        $context = $this->sendingRequestContext();

        $this->assertSame('refresh_token', $context['form_params']['grant_type']);
        $this->assertSame('[redacted]', $context['form_params']['client_secret']);
        $this->assertSame('[redacted]', $context['form_params']['refresh_token']);
        $this->assertSame('[redacted]', $context['auth']);

        $allRecords = json_encode($this->spyLogger->records);
        $this->assertStringNotContainsString('oauth-secret', (string) $allRecords);
        $this->assertStringNotContainsString('refresh-me', (string) $allRecords);
        $this->assertStringNotContainsString('guzzle-pass', (string) $allRecords);
    }

    public function test_wire_request_keeps_real_credentials(): void {
        $client = $this->makeClient();

        $client->get('/sessions', [
            'headers' => ['Authorization' => 'Bearer super-secret-token'],
        ]);

        $lastRequest = $this->mockHandler->getLastRequest();
        $this->assertNotNull($lastRequest);
        $this->assertSame('Bearer super-secret-token', $lastRequest->getHeaderLine('Authorization'));
    }

    public function test_sanitize_is_case_insensitive_and_handles_string_query_and_nesting(): void {
        $client = $this->makeClient();

        $sanitized = $client->sanitizePublic([
            'headers' => ['AUTHORIZATION' => 'AD license:signature'],
            'query' => 'token=abc&page=2',
            'json' => ['nested' => ['Password' => 'pw', 'note' => 'keep']],
        ]);

        $this->assertSame('[redacted]', $sanitized['headers']['AUTHORIZATION']);
        $this->assertSame('[redacted]', $sanitized['query']['token']);
        $this->assertSame('2', $sanitized['query']['page']);
        $this->assertSame('[redacted]', $sanitized['json']['nested']['Password']);
        $this->assertSame('keep', $sanitized['json']['nested']['note']);
    }

    /**
     * @return array{level: mixed, message: string, context: array<string, mixed>}
     */
    private function sendingRecord(): array {
        foreach ($this->spyLogger->records as $record) {
            if (str_starts_with($record['message'], 'Sending ')) {
                return $record;
            }
        }

        $this->fail('No "Sending ... request" debug record captured');
    }

    public function test_custom_auth_header_name_is_redacted(): void {
        $client = $this->makeClient();
        // A non-standard key header (e.g. GitLab PRIVATE-TOKEN) is not on the
        // static SENSITIVE_HEADERS allowlist but must still be redacted.
        $client->setAuthentication(new ApiKeyAuthentication('super-secret-key', 'PRIVATE-TOKEN'));

        $client->get('/projects');

        $context = $this->sendingRequestContext();
        $this->assertSame('[redacted]', $context['headers']['PRIVATE-TOKEN']);
        $this->assertStringNotContainsString('super-secret-key', (string) json_encode($this->spyLogger->records));
    }

    public function test_raw_string_body_is_not_logged_verbatim(): void {
        $client = $this->makeClient();

        $client->post('/login', ['body' => 'username=u&password=hunter2']);

        $context = $this->sendingRequestContext();
        $this->assertStringStartsWith('[raw body,', (string) $context['body']);
        $this->assertStringNotContainsString('hunter2', (string) json_encode($this->spyLogger->records));
    }

    public function test_secret_in_request_uri_query_is_redacted_in_message(): void {
        $client = $this->makeClient();

        $client->get('/resource?access_token=SECRETVALUE&page=2');

        $record = $this->sendingRecord();
        $this->assertStringNotContainsString('SECRETVALUE', $record['message']);
        $this->assertStringContainsString('page=2', $record['message']);
    }

    public function test_multipart_secret_field_is_redacted(): void {
        $client = $this->makeClient();

        $client->post('/upload', ['multipart' => [
            ['name' => 'file', 'contents' => 'binary-data'],
            ['name' => 'api_token', 'contents' => 'multipart-secret'],
        ]]);

        $this->assertStringNotContainsString('multipart-secret', (string) json_encode($this->spyLogger->records));
    }

    /** The payload of an upload is personal data more often than not, and binary noise otherwise. */
    public function test_uploaded_file_is_described_instead_of_logged(): void {
        $this->makeClient()->post('/upload', ['multipart' => [
            ['name' => 'file', 'contents' => 'KUNDENAKTE', 'filename' => 'akte.pdf'],
            ['name' => 'scan', 'contents' => Utils::streamFor('PERSONALAKTE')],
            ['name' => 'kind', 'contents' => 'voucher'],
        ]]);

        $log = $this->writtenLog();
        $this->assertStringNotContainsString('KUNDENAKTE', $log);
        $this->assertStringNotContainsString('PERSONALAKTE', $log);
        $this->assertStringContainsString('[file, 10 bytes]', $log);
        $this->assertStringContainsString('voucher', $log);
    }

    private function writtenLog(): string {
        return (string) json_encode($this->spyLogger->records, JSON_UNESCAPED_SLASHES);
    }

    public function test_key_headers_from_defaults_and_unlisted_parameters_are_redacted(): void {
        $client = $this->makeClient();
        $client->setDefaultHeaders(['X-Shopify-Access-Token' => 'GEHEIM-1', 'dhl-api-key' => 'GEHEIM-2', 'X-Tenant' => 'GEHEIM-3']);
        $client->addSensitiveHeader('X-Tenant');
        $client->addSensitiveParam('pin');

        $client->post('/x?key=GEHEIM-4&pin=GEHEIM-5', ['json' => ['device_code' => 'GEHEIM-6', 'login' => ['s_pw' => 'GEHEIM-7', 'pin' => 'GEHEIM-8']]]);

        $this->assertStringNotContainsString('GEHEIM', $this->writtenLog());
    }

    public function test_idempotency_key_stays_readable(): void {
        $client = $this->makeClient();
        $client->post('/x', ['idempotency_key' => 'vorgang-17']);

        $this->assertStringContainsString('vorgang-17', $this->writtenLog());
    }

    public function test_object_body_is_named_but_not_written(): void {
        $client = $this->makeClient();
        $client->post('/x', ['json' => (object) ['password' => 'GEHEIM']]);

        $this->assertStringContainsString('stdClass', $this->writtenLog());
        $this->assertStringNotContainsString('GEHEIM', $this->writtenLog());
    }

    public function test_messages_after_a_401_and_transport_errors_carry_no_query_secret(): void {
        $url = '/x?api_key=GEHEIM&page=2';
        $request = new Request('GET', 'https://api.example.com' . $url);
        // Wortlaut wie in Guzzles CurlFactory: die Meldung nennt die volle URL.
        $timeout = new ConnectException('cURL error 28: Operation timed out for https://api.example.com' . $url, $request, new RuntimeException('https://api.example.com' . $url));
        $mock = new MockHandler([new Response(401), $timeout, $timeout, $timeout]);

        $client = new RedactionTestClient('https://api.example.com', $this->spyLogger, false, new HttpClient(['handler' => HandlerStack::create($mock)]));
        $client->setBaseRetryDelay(0);
        $client->setRequestInterval(0.0);
        $client->setAuthentication(new class implements RefreshableAuthenticationInterface {
            public function getAuthHeaders(): array {
                return ['Authorization' => 'Bearer x'];
            }

            public function getType(): string {
                return 'test';
            }

            public function isValid(): bool {
                return true;
            }

            public function refresh(): bool {
                return true;
            }
        });

        try {
            $client->get($url);
            $this->fail('Der Transportfehler wurde verschluckt.');
        } catch (ConnectException) {
            $log = $this->writtenLog();
        }

        $this->assertStringContainsString('Received 401', $log);
        $this->assertStringContainsString('Operation timed out', $log);
        $this->assertStringContainsString('page=2', $log);
        $this->assertStringNotContainsString('GEHEIM', $log);
    }

    public function test_the_trace_of_a_transport_error_carries_no_arguments(): void {
        $client = $this->makeClient();
        $client->setMaxRetries(1);
        $this->mockHandler->reset();
        $connect = static function (string $token): never {
            throw new ConnectException('Connection refused', new Request('GET', '/x'), new RuntimeException('Zusage an ' . strlen($token) . ' Zeichen'));
        };
        $this->mockHandler->append(static fn () => $connect('geheim-7f3a'));
        // Vorgaben von PHP ohne php.ini
        $settings = ['zend.exception_ignore_args' => '0', 'zend.exception_string_param_max_len' => '15'];
        $previous = array_map(ini_get(...), array_combine(array_keys($settings), array_keys($settings)));
        array_map(ini_set(...), array_keys($settings), $settings);

        try {
            $client->get('/x');
            $this->fail('Der Transportfehler muss ankommen.');
        } catch (ConnectException $e) {
            // Gegenprobe: PHP selbst nennt das Argument in der Spur.
            $this->assertStringContainsString('geheim-7f3a', $e->getTraceAsString());
        } finally {
            array_map(ini_set(...), array_keys($previous), $previous);
        }

        $this->assertStringContainsString('ClientLogRedactionTest.php', $this->writtenLog());
        $this->assertStringNotContainsString('geheim-7f3a', $this->writtenLog());
    }

    public function test_proxy_debug_log_strips_credentials(): void {
        $client = $this->makeClient();

        $client->setProxy('http://proxy-user:proxy-pass@proxy.local:8080');

        $messages = array_column($this->spyLogger->records, 'message');
        $this->assertContains('Proxy configured: http://proxy.local:8080', $messages);
        $this->assertStringNotContainsString('proxy-pass', (string) json_encode($this->spyLogger->records));

        $this->assertSame('http://proxy-user:proxy-pass@proxy.local:8080', $client->getProxy());
    }
}

class RedactionTestClient extends ClientAbstract {
    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function sanitizePublic(array $options): array {
        return $this->sanitizeOptionsForLog($options);
    }
}
