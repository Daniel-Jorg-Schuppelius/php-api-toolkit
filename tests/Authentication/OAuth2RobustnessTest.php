<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : OAuth2RobustnessTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Authentication;

use APIToolkit\API\Authentication\OAuth2\{FileRefreshLock, FileTokenStore, InMemoryTokenStore, OAuth2AuthorizationCodeGrant, OAuth2BearerAuthentication, OAuth2ClientCredentialsAuthentication, OAuth2ClientCredentialsGrant, OAuth2DeviceCodeGrant, OAuth2PasswordAuthentication, OAuth2PasswordGrant, OAuth2Token};
use APIToolkit\Contracts\Abstracts\API\ClientAbstract;
use APIToolkit\Contracts\Interfaces\API\{RefreshableAuthenticationInterface, TokenRefreshLockInterface};
use APIToolkit\Exceptions\{ApiException, UnauthorizedException};
use DateTimeImmutable;
use GuzzleHttp\{Client as HttpClient, HandlerStack};
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\{Request, Response};
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\{AbstractLogger, LoggerInterface};
use RuntimeException;
use Tests\Contracts\Test;

/** Paket-Vollscan 2026-12-25, api-07, api-10, api-11, api-13 und api-17. */
class OAuth2RobustnessTest extends Test {
    private const TOKEN_URL = 'https://provider.example.com/oauth/token';

    private ?LoggerInterface $previousLogger = null;

    /** @var array<int, string> */
    private array $tempFiles = [];

    protected function setUp(): void {
        parent::setUp();
        $this->previousLogger = ClientAbstract::getLogger();
    }

    protected function tearDown(): void {
        ClientAbstract::setLogger($this->previousLogger);
        array_map(static fn (string $file): bool => !is_file($file) || unlink($file), $this->tempFiles);
        parent::tearDown();
    }

    private function http(Response|\Throwable ...$answers): HttpClient {
        return new HttpClient(['handler' => HandlerStack::create(new MockHandler(array_values($answers)))]);
    }

    private function codeGrant(Response|\Throwable ...$answers): OAuth2AuthorizationCodeGrant {
        $grant = new OAuth2AuthorizationCodeGrant('client', 'secret', 'https://provider.example.com/authorize', self::TOKEN_URL, null, null, $this->http(...$answers));
        $grant->setRequestInterval(0.0);
        $grant->setMaxRetries(1);

        return $grant;
    }

    private function deviceGrant(Response ...$answers): RecordingDeviceGrant {
        $grant = new RecordingDeviceGrant('client', '', 'https://provider.example.com/device', self::TOKEN_URL, null, $this->http(...$answers));
        $grant->setRequestInterval(0.0);

        return $grant;
    }

    private static function expired(): OAuth2Token {
        return new OAuth2Token('alt', 'refresh-1', new DateTimeImmutable('-1 hour'));
    }

    private function tempFile(): string {
        $file = (string) tempnam(sys_get_temp_dir(), 'apitk');
        $this->tempFiles[] = $file;

        return $file;
    }

    public function test_unexpected_token_answer_is_logged_by_field_names_only(): void {
        $spy = new class extends AbstractLogger {
            public string $written = '';

            public function log($level, string|\Stringable $message, array $context = []): void {
                $this->written .= $message . json_encode($context);
            }
        };
        ClientAbstract::setLogger($spy);
        ApiException::setLogger($spy);

        try {
            $this->codeGrant(new Response(200, [], '{"accessToken":"AT_GEHEIM","refresh_token":"RT_GEHEIM"}'))->refreshToken('x');
            $this->fail('Eine Antwort ohne access_token wurde angenommen.');
        } catch (ApiException $e) {
            $this->assertStringContainsString('AT_GEHEIM', (string) $e->getContent());
        } finally {
            ApiException::setLogger($this->previousLogger);
        }

        $this->assertStringContainsString('accessToken, refresh_token', $spy->written);
        $this->assertStringNotContainsString('AT_GEHEIM', $spy->written);
        $this->assertStringNotContainsString('RT_GEHEIM', $spy->written);
    }

    /** @return array<string, array{Response|\Throwable}> */
    public static function unusableTokenAnswers(): array {
        return [
            'endpoint unreachable' => [new ConnectException('boom', new Request('POST', self::TOKEN_URL))],
            'token of the wrong type' => [new Response(200, [], '{"access_token":12345}')],
            'no json' => [new Response(200, [], '<html>')],
            'rejected' => [new Response(400, [], '{"error":"invalid_grant"}')],
        ];
    }

    #[DataProvider('unusableTokenAnswers')]
    public function test_refresh_reports_failure_instead_of_throwing(Response|\Throwable $answer): void {
        $http = $this->http($answer, $answer, $answer);
        $grants = [
            new OAuth2AuthorizationCodeGrant('client', 'secret', 'https://provider.example.com/authorize', self::TOKEN_URL, null, null, $http),
            new OAuth2ClientCredentialsGrant('client', 'secret', self::TOKEN_URL, null, $http),
            new OAuth2PasswordGrant('client', 'secret', self::TOKEN_URL, null, $http),
        ];
        foreach ($grants as $grant) {
            $grant->setRequestInterval(0.0);
            $grant->setMaxRetries(1);
        }

        $this->assertFalse((new OAuth2BearerAuthentication(new InMemoryTokenStore(self::expired()), $grants[0]))->refresh());
        $this->assertFalse((new OAuth2ClientCredentialsAuthentication($grants[1]))->refresh());
        $this->assertFalse((new OAuth2PasswordAuthentication($grants[2], 'user', 'pass'))->refresh());
    }

    public function test_client_reports_the_401_even_if_a_foreign_refresh_throws(): void {
        $client = new class('https://api.example.com', null, false, $this->http(new Response(401))) extends ClientAbstract {};
        $client->setRequestInterval(0.0);
        $client->setAuthentication(new class implements RefreshableAuthenticationInterface {
            public function getAuthHeaders(): array {
                return ['Authorization' => 'Bearer x'];
            }

            public function getType(): string {
                return 'eigene';
            }

            public function isValid(): bool {
                return true;
            }

            public function refresh(): bool {
                throw new RuntimeException('Sperre nicht erhalten');
            }
        });

        $this->expectException(UnauthorizedException::class);
        $client->get('/x');
    }

    public function test_damaged_expiry_date_leads_to_a_refresh_and_not_to_a_crash(): void {
        $file = $this->tempFile();
        file_put_contents($file, '{"access_token":"alt","refresh_token":"refresh-1","expires_at":"garbage-date"}');

        $auth = new OAuth2BearerAuthentication(new FileTokenStore($file), $this->codeGrant(new Response(200, [], '{"access_token":"neu","expires_in":3600}')));

        $this->assertSame(['Authorization' => 'Bearer neu'], $auth->getAuthHeaders());
    }

    /** @return array<string, array{string}> */
    public static function damagedStores(): array {
        return ['no access token' => ['{"refresh_token":"r"}'], 'list' => ['[1,2]'], 'scalar' => ['"x"'], 'cut off' => ['{"access_token":"a']];
    }

    #[DataProvider('damagedStores')]
    public function test_damaged_store_counts_as_no_token(string $content): void {
        $file = $this->tempFile();
        file_put_contents($file, $content);

        $this->assertNull((new FileTokenStore($file))->load());
    }

    /** @return array<string, array{mixed, int|null}> */
    public static function lifetimes(): array {
        return [
            'integer' => [3600, 3600],
            'numeric string' => ['3600', 3600],
            'negative' => [-5, 0],
            'absurd string' => ['1e30', 315_360_000],
            'absurd float' => [9.9e30, 315_360_000],
            'infinite' => ['1e999', 315_360_000],
            'text' => ['bald', null],
            'missing' => [null, null],
        ];
    }

    #[DataProvider('lifetimes')]
    public function test_lifetime_is_read_without_trusting_it(mixed $value, ?int $expected): void {
        $this->assertSame($expected, OAuth2Token::parseLifetime($value));
    }

    public function test_device_polling_ends_without_an_explicit_timeout(): void {
        $pending = new Response(400, [], '{"error":"authorization_pending"}');
        $grant = $this->deviceGrant(...array_fill(0, 10, $pending));

        // Der Server verlangt 400 s Abstand: 400 + 400 + Rest bis zur Vorgabefrist, dann ist Schluss.
        try {
            $grant->pollForToken('dev', 400);
            $this->fail('Die Abfrage lief ohne Frist weiter.');
        } catch (RuntimeException) {
            $this->assertSame([400, 400, 100], $grant->waits);
        }
    }

    public function test_state_helpers(): void {
        $state = OAuth2AuthorizationCodeGrant::generateState();

        $this->assertMatchesRegularExpression('/\A[A-Za-z0-9_-]{43}\z/', $state);
        $this->assertNotSame($state, OAuth2AuthorizationCodeGrant::generateState());
        $this->assertTrue(OAuth2AuthorizationCodeGrant::verifyState($state, $state));
        $this->assertFalse(OAuth2AuthorizationCodeGrant::verifyState($state, 'x'));
        $this->assertFalse(OAuth2AuthorizationCodeGrant::verifyState($state, null));
        $this->assertFalse(OAuth2AuthorizationCodeGrant::verifyState(null, null));
        $this->assertFalse(OAuth2AuthorizationCodeGrant::verifyState('', ''));
    }

    public function test_authorization_url_rejects_reserved_parameters_and_weak_verifiers(): void {
        $grant = $this->codeGrant();
        $attempts = [
            fn (): string => $grant->getAuthorizationUrl('st', [], ['state' => 'x']),
            fn (): string => $grant->getAuthorizationUrl('st', [], ['client_id' => 'other']),
            fn (): string => $grant->getAuthorizationUrl('st', [], [], 'short'),
            fn (): string => $grant->getAuthorizationUrl('st', [], [], str_repeat('ä', 43)),
        ];

        foreach ($attempts as $index => $attempt) {
            try {
                $attempt();
                $this->fail("Aufruf {$index} wurde angenommen.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $url = $grant->getAuthorizationUrl('st', ['a', 'b'], ['prompt' => 'consent'], OAuth2AuthorizationCodeGrant::generatePkceVerifier());
        $this->assertStringContainsString('prompt=consent', $url);
        $this->assertStringContainsString('scope=a+b', $url);
    }

    public function test_waiting_process_uses_the_token_of_the_other_one(): void {
        $store = new InMemoryTokenStore(self::expired());
        // Während dieser Prozess auf die Sperre wartet, erneuert ein anderer.
        $lock = new class($store) implements TokenRefreshLockInterface {
            public function __construct(private InMemoryTokenStore $store) {}

            public function synchronize(callable $refresh): mixed {
                $this->store->save(new OAuth2Token('vom anderen', 'refresh-2', new DateTimeImmutable('+1 hour')));

                return $refresh();
            }
        };

        // Kein Request in der Warteschlange: ein eigener Refresh würde scheitern.
        $auth = new OAuth2BearerAuthentication($store, $this->codeGrant(), refreshLock: $lock);
        $this->assertSame(['Authorization' => 'Bearer vom anderen'], $auth->getAuthHeaders());

        $store->save(self::expired());
        $this->assertTrue($auth->refresh());
        $this->assertSame('refresh-2', $store->load()?->getRefreshToken());
    }

    public function test_file_lock_excludes_and_releases(): void {
        $file = $this->tempFile();
        $lock = new FileRefreshLock($file);

        $inside = $lock->synchronize(function () use ($file): bool {
            $other = fopen($file, 'c');
            $this->assertIsResource($other);

            return flock($other, LOCK_EX | LOCK_NB);
        });
        $this->assertFalse($inside, 'Während des Refresh darf kein anderer die Sperre erhalten.');

        try {
            $lock->synchronize(static fn () => throw new RuntimeException('Fehler im Refresh'));
        } catch (RuntimeException) {
            // Erst nach dem Fehler zeigt sich, ob die Sperre wieder frei ist.
        }
        $this->assertSame('frei', $lock->synchronize(static fn (): string => 'frei'));
    }
}

/** Device grant with a clock of its own: waiting only moves the deadline. */
class RecordingDeviceGrant extends OAuth2DeviceCodeGrant {
    /** @var array<int, int> */
    public array $waits = [];

    protected function now(): int {
        return 1_800_000_000 + array_sum($this->waits);
    }

    protected function wait(int $seconds): void {
        $this->waits[] = $seconds;
    }
}
