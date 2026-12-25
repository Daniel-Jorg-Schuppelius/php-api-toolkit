<?php
/*
 * Created on   : Fri Jul 03 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : OAuth2Token.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace APIToolkit\API\Authentication\OAuth2;

use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use Throwable;

/**
 * Immutable value object for an OAuth2 token set.
 *
 * Persistence is the responsibility of the consuming application (see
 * OAuth2TokenStoreInterface); toArray()/fromArray() provide a stable,
 * serializable representation for that purpose.
 */
class OAuth2Token {
    /** Upper bound for expires_in (ten years); beyond it the value is a mistake and may not even fit a date. */
    private const MAX_LIFETIME = 315_360_000;

    protected string $accessToken;
    protected ?string $refreshToken;
    protected ?DateTimeImmutable $expiresAt;
    protected ?string $scope;
    protected string $tokenType;
    /** @var array<string, mixed> Further token response fields (e.g. id_token for OIDC). */
    protected array $additional;

    /**
     * @param array<string, mixed> $additional Further token response fields, e.g. `id_token`
     */
    public function __construct(
        string $accessToken,
        ?string $refreshToken = null,
        ?DateTimeImmutable $expiresAt = null,
        ?string $scope = null,
        string $tokenType = 'Bearer',
        array $additional = []
    ) {
        if ($accessToken === '') {
            throw new InvalidArgumentException('Access token must not be empty');
        }
        $this->accessToken = $accessToken;
        $this->refreshToken = $refreshToken;
        $this->expiresAt = $expiresAt;
        $this->scope = $scope;
        $this->tokenType = $tokenType;
        $this->additional = $additional;
    }

    public function getAccessToken(): string {
        return $this->accessToken;
    }

    public function getRefreshToken(): ?string {
        return $this->refreshToken;
    }

    public function getExpiresAt(): ?DateTimeImmutable {
        return $this->expiresAt;
    }

    public function getScope(): ?string {
        return $this->scope;
    }

    public function getTokenType(): string {
        return $this->tokenType;
    }

    /**
     * Token response fields RFC 6749 does not name explicitly — e.g.
     * `id_token` (OpenID Connect) or provider-specific values.
     *
     * @return array<string, mixed>
     */
    public function getAdditional(): array {
        return $this->additional;
    }

    /**
     * The ID token of an OpenID Connect response (JWT, unverified — the
     * application checks signature, issuer, audience and nonce).
     */
    public function getIdToken(): ?string {
        $idToken = $this->additional['id_token'] ?? null;

        return is_string($idToken) && $idToken !== '' ? $idToken : null;
    }

    /**
     * Whether the access token is expired (or about to expire).
     *
     * Tokens without expiry information never expire.
     *
     * @param int $leewaySeconds Safety margin: treat tokens as expired this
     *                           many seconds before their actual expiry
     */
    public function isExpired(int $leewaySeconds = 60): bool {
        if ($this->expiresAt === null) {
            return false;
        }
        return $this->expiresAt->getTimestamp() - $leewaySeconds <= time();
    }

    /**
     * Clone with a different refresh token. Used to carry over an existing
     * refresh token when the provider omits it in a refresh response.
     */
    public function withRefreshToken(?string $refreshToken): self {
        $clone = clone $this;
        $clone->refreshToken = $refreshToken;
        return $clone;
    }

    /**
     * Create a token from a standard OAuth2 token endpoint response
     * (RFC 6749 section 5.1).
     *
     * @param array<string, mixed> $payload Decoded JSON response
     */
    public static function fromResponse(array $payload): self {
        $standard = ['access_token', 'refresh_token', 'expires_in', 'scope', 'token_type'];

        if (!isset($payload['access_token']) || !is_string($payload['access_token']) || $payload['access_token'] === '') {
            throw new InvalidArgumentException('Token response does not contain an access_token');
        }

        $lifetime = self::parseLifetime($payload['expires_in'] ?? null);
        $expiresAt = $lifetime === null ? null : (new DateTimeImmutable)->setTimestamp(time() + $lifetime);

        return new self(
            $payload['access_token'],
            isset($payload['refresh_token']) && is_string($payload['refresh_token']) ? $payload['refresh_token'] : null,
            $expiresAt,
            isset($payload['scope']) && is_string($payload['scope']) ? $payload['scope'] : null,
            isset($payload['token_type']) && is_string($payload['token_type']) && $payload['token_type'] !== '' ? $payload['token_type'] : 'Bearer',
            array_diff_key($payload, array_flip($standard))
        );
    }

    /**
     * Read a duration in seconds the way token endpoints send it: as integer,
     * float or numeric string. Negative values become 0, absurd ones are
     * capped; null when the value is no number.
     */
    public static function parseLifetime(mixed $seconds): ?int {
        if (!is_numeric($seconds)) {
            return null;
        }

        return (int) max(0, min((float) $seconds, self::MAX_LIFETIME));
    }

    /**
     * `additional` is only present when there are further fields, so
     * existing persisted representations stay unchanged.
     *
     * @return array{access_token: string, refresh_token: ?string, expires_at: ?string, scope: ?string, token_type: string, additional?: array<string, mixed>}
     */
    public function toArray(): array {
        $data = [
            'access_token' => $this->accessToken,
            'refresh_token' => $this->refreshToken,
            'expires_at' => $this->expiresAt?->format(DateTimeInterface::ATOM),
            'scope' => $this->scope,
            'token_type' => $this->tokenType,
        ];
        if ($this->additional !== []) {
            $data['additional'] = $this->additional;
        }

        return $data;
    }

    /**
     * Restore a token from a store. A damaged record is no token — the caller
     * then authenticates anew instead of failing on every request.
     */
    public static function tryFromArray(mixed $data): ?self {
        if (!is_array($data)) {
            return null;
        }

        try {
            return self::fromArray($data);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * An unreadable expiry date counts as expired: the access token gets
     * renewed, and a refresh token in the same record stays usable.
     *
     * @param array<string, mixed> $data Representation produced by toArray()
     * @throws InvalidArgumentException if the record holds no access token
     */
    public static function fromArray(array $data): self {
        if (!isset($data['access_token']) || !is_string($data['access_token']) || $data['access_token'] === '') {
            throw new InvalidArgumentException('Token data does not contain an access_token');
        }

        $expiresAt = null;
        if (isset($data['expires_at']) && is_string($data['expires_at']) && $data['expires_at'] !== '') {
            try {
                $expiresAt = new DateTimeImmutable($data['expires_at']);
            } catch (Throwable) {
                $expiresAt = (new DateTimeImmutable)->setTimestamp(0);
            }
        }

        return new self(
            $data['access_token'],
            isset($data['refresh_token']) && is_string($data['refresh_token']) ? $data['refresh_token'] : null,
            $expiresAt,
            isset($data['scope']) && is_string($data['scope']) ? $data['scope'] : null,
            isset($data['token_type']) && is_string($data['token_type']) && $data['token_type'] !== '' ? $data['token_type'] : 'Bearer',
            isset($data['additional']) && is_array($data['additional']) ? $data['additional'] : []
        );
    }
}
