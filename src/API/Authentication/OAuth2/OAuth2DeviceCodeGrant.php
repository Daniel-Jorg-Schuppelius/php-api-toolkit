<?php
/*
 * Created on   : Wed Jul 22 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : OAuth2DeviceCodeGrant.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace APIToolkit\API\Authentication\OAuth2;

use APIToolkit\Exceptions\BadRequestException;
use GuzzleHttp\Client as HttpClient;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Provider-neutral OAuth2 Device Authorization Grant (RFC 8628).
 *
 * The standard flow for headless/CLI tools and input-constrained devices:
 * request a device + user code, show the user a verification URL, then poll
 * the token endpoint until the user approves (or the request expires).
 *
 * Token endpoint mechanics (client authentication, error mapping, throttling,
 * retries) are shared via OAuth2GrantAbstract.
 */
class OAuth2DeviceCodeGrant extends OAuth2GrantAbstract {
    /** Overall limit for pollForToken() when the caller names none (the lifetime most providers give a device code). */
    public const DEFAULT_EXPIRES_IN = 900;

    protected string $deviceAuthorizationUrl;

    /**
     * @param string $clientId OAuth2 client id
     * @param string $clientSecret Client secret (may be empty for public device clients)
     * @param string $deviceAuthorizationUrl Full device authorization endpoint URL
     * @param string $tokenUrl Full token endpoint URL
     * @param LoggerInterface|null $logger PSR-3 logger instance
     * @param HttpClient|null $httpClient Optional pre-configured Guzzle client (e.g. MockHandler in tests)
     */
    public function __construct(
        string $clientId,
        #[\SensitiveParameter]
        string $clientSecret,
        string $deviceAuthorizationUrl,
        string $tokenUrl,
        ?LoggerInterface $logger = null,
        ?HttpClient $httpClient = null
    ) {
        if ($deviceAuthorizationUrl === '') {
            throw new InvalidArgumentException('Device authorization URL must not be empty');
        }

        parent::__construct($clientId, $clientSecret, $tokenUrl, $logger, $httpClient);

        // Device clients are frequently public (no secret).
        $this->allowEmptyClientSecret = true;
        $this->deviceAuthorizationUrl = $deviceAuthorizationUrl;
    }

    /**
     * Request a device + user code (RFC 8628 section 3.1/3.2).
     *
     * @param array<int, string> $scopes Requested scopes
     * @return array{device_code: string, user_code: string, verification_uri: string, verification_uri_complete?: string, expires_in: int, interval: int} Decoded device authorization response
     */
    public function requestDeviceCode(array $scopes = []): array {
        $params = ['client_id' => $this->clientId];
        if ($scopes !== []) {
            $params['scope'] = implode(' ', $scopes);
        }

        $response = $this->post($this->deviceAuthorizationUrl, [
            'form_params' => $params,
            'headers' => ['Accept' => 'application/json'],
        ]);

        $payload = json_decode((string) $response->getBody(), true);
        if (!is_array($payload) || !isset($payload['device_code'], $payload['user_code'])
            || !is_string($payload['device_code']) || !is_string($payload['user_code'])) {
            throw self::unexpectedPayload('Device authorization endpoint returned an unexpected payload', $response, $payload);
        }

        // Normalize the poll interval (RFC 8628 default is 5 seconds).
        $result = [
            'device_code' => $payload['device_code'],
            'user_code' => $payload['user_code'],
            'verification_uri' => isset($payload['verification_uri']) && is_string($payload['verification_uri']) ? $payload['verification_uri'] : '',
            'expires_in' => OAuth2Token::parseLifetime($payload['expires_in'] ?? null) ?? 0,
            'interval' => OAuth2Token::parseLifetime($payload['interval'] ?? null) ?? 5,
        ];
        if (isset($payload['verification_uri_complete']) && is_string($payload['verification_uri_complete'])) {
            $result['verification_uri_complete'] = $payload['verification_uri_complete'];
        }

        return $result;
    }

    /**
     * Exchange an approved device code for a token — a single token request.
     *
     * @throws BadRequestException while the authorization is still pending
     *                             (error=authorization_pending / slow_down)
     */
    public function exchangeDeviceCode(string $deviceCode): OAuth2Token {
        if ($deviceCode === '') {
            throw new InvalidArgumentException('Device code must not be empty');
        }

        return $this->requestToken([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:device_code',
            'device_code' => $deviceCode,
        ]);
    }

    /**
     * Poll the token endpoint until the user approves the device (or it times
     * out). Honours the server's authorization_pending / slow_down responses.
     * Never waits past the overall timeout, whatever interval the server asks
     * for.
     *
     * @param string $deviceCode Device code from requestDeviceCode()
     * @param int $interval Poll interval in seconds (RFC 8628 minimum is 5)
     * @param int|null $expiresIn Overall timeout in seconds, usually expires_in from requestDeviceCode() (null = DEFAULT_EXPIRES_IN)
     */
    public function pollForToken(string $deviceCode, int $interval = 5, ?int $expiresIn = null): OAuth2Token {
        $interval = max(1, $interval);
        $deadline = $this->now() + ($expiresIn ?? self::DEFAULT_EXPIRES_IN);

        while (true) {
            try {
                return $this->exchangeDeviceCode($deviceCode);
            } catch (BadRequestException $e) {
                $error = $e->getErrorCode();
                if ($error === 'slow_down') {
                    $interval += 5;
                } elseif ($error !== 'authorization_pending') {
                    // access_denied, expired_token, invalid_grant, …
                    throw $e;
                }
            }

            $remaining = $deadline - $this->now();
            if ($remaining <= 0) {
                throw new RuntimeException('Device authorization timed out before the user approved the request');
            }

            $this->wait(min($interval, $remaining));
        }
    }

    /** Current time for the polling deadline. Overridable together with wait(). */
    protected function now(): int {
        return time();
    }

    /**
     * Sleep between poll attempts. Overridable so tests can poll without delay.
     */
    protected function wait(int $seconds): void {
        if ($seconds > 0) {
            sleep($seconds);
        }
    }
}
