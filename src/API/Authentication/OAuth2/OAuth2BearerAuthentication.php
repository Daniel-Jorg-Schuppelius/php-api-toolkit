<?php
/*
 * Created on   : Fri Jul 03 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : OAuth2BearerAuthentication.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace APIToolkit\API\Authentication\OAuth2;

use APIToolkit\Contracts\Interfaces\API\{OAuth2TokenStoreInterface, RefreshableAuthenticationInterface, TokenRefreshLockInterface};
use APIToolkit\Exceptions\UnauthorizedException;
use Throwable;

/**
 * Bearer authentication backed by a stored OAuth2 token set.
 *
 * Loads the current token from the injected store on every request and,
 * when it is expired and a grant plus refresh token are available,
 * refreshes it transparently and persists the result through the store.
 * Implements RefreshableAuthenticationInterface, so ClientAbstract can
 * force a refresh + single retry after a 401 (server-side invalidation).
 *
 * With a TokenRefreshLockInterface only one process at a time refreshes the
 * token; the others then use its result. Needed for providers that rotate the
 * refresh token when several workers share a connection.
 *
 * getAuthHeaders() throws UnauthorizedException when no usable token can
 * be obtained; isValid() reports whether an attempt makes sense at all.
 */
class OAuth2BearerAuthentication implements RefreshableAuthenticationInterface {
    protected OAuth2TokenStoreInterface $tokenStore;
    protected ?OAuth2AuthorizationCodeGrant $grant;
    protected int $expiryLeeway;
    /** @var array<string, string> */
    protected array $additionalHeaders;
    protected ?TokenRefreshLockInterface $refreshLock;

    /**
     * @param OAuth2TokenStoreInterface $tokenStore Application-side token persistence
     * @param OAuth2AuthorizationCodeGrant|null $grant Grant used for automatic refresh (optional)
     * @param int $expiryLeeway Seconds before actual expiry a token is treated as expired
     * @param array<string, string> $additionalHeaders Optional additional headers to include
     * @param TokenRefreshLockInterface|null $refreshLock Serializes the refresh across processes (optional)
     */
    public function __construct(
        OAuth2TokenStoreInterface $tokenStore,
        ?OAuth2AuthorizationCodeGrant $grant = null,
        int $expiryLeeway = 60,
        array $additionalHeaders = [],
        ?TokenRefreshLockInterface $refreshLock = null
    ) {
        $this->tokenStore = $tokenStore;
        $this->grant = $grant;
        $this->expiryLeeway = $expiryLeeway;
        $this->additionalHeaders = $additionalHeaders;
        $this->refreshLock = $refreshLock;
    }

    public function getAuthHeaders(): array {
        $token = $this->freshToken();

        return array_merge(
            ['Authorization' => $token->getTokenType() . ' ' . $token->getAccessToken()],
            $this->additionalHeaders
        );
    }

    public function getType(): string {
        return 'OAuth2';
    }

    public function isValid(): bool {
        $token = $this->tokenStore->load();

        if ($token === null) {
            return false;
        }

        if (!$token->isExpired($this->expiryLeeway)) {
            return true;
        }

        return $this->grant !== null && $token->getRefreshToken() !== null;
    }

    /**
     * Force-refresh the stored token (RefreshableAuthenticationInterface).
     *
     * Returns false when no grant/refresh token is available or the token
     * endpoint cannot be used — rejected, unreachable, unusable answer — so
     * the original error (typically a 401) can propagate unmasked. Only a
     * store that fails to save throws: a rotated refresh token would
     * otherwise be lost without a trace.
     */
    public function refresh(): bool {
        $before = $this->tokenStore->load()?->getAccessToken();

        return $this->synchronized(function () use ($before): bool {
            $token = $this->tokenStore->load();
            if ($this->refreshLock !== null && $token !== null && $token->getAccessToken() !== $before) {
                // Another process refreshed while this one waited for the lock.
                return true;
            }

            $refreshToken = $token?->getRefreshToken();
            if ($this->grant === null || $refreshToken === null) {
                return false;
            }

            try {
                $refreshed = $this->grant->refreshToken($refreshToken);
            } catch (Throwable) {
                // The grant has logged it; the caller continues with the error that led here.
                return false;
            }

            $this->saveRefreshed($refreshed, $refreshToken);

            return true;
        });
    }

    /**
     * Return a usable (non-expired) token, refreshing it if necessary.
     *
     * @throws UnauthorizedException When no token is stored or the stored
     *                               token is expired and cannot be refreshed
     */
    protected function freshToken(): OAuth2Token {
        $token = $this->tokenStore->load();
        if ($token !== null && !$token->isExpired($this->expiryLeeway)) {
            return $token;
        }

        return $this->synchronized(function (): OAuth2Token {
            $token = $this->tokenStore->load();

            if ($token === null) {
                throw new UnauthorizedException('No OAuth2 token available', 401);
            }

            if (!$token->isExpired($this->expiryLeeway)) {
                return $token;
            }

            $refreshToken = $token->getRefreshToken();

            if ($this->grant === null || $refreshToken === null) {
                throw new UnauthorizedException('OAuth2 token is expired and cannot be refreshed', 401);
            }

            return $this->saveRefreshed($this->grant->refreshToken($refreshToken), $refreshToken);
        });
    }

    /** Providers may omit the refresh token in the response; the previous one then stays valid. */
    private function saveRefreshed(OAuth2Token $refreshed, string $previousRefreshToken): OAuth2Token {
        if ($refreshed->getRefreshToken() === null) {
            $refreshed = $refreshed->withRefreshToken($previousRefreshToken);
        }

        $this->tokenStore->save($refreshed);

        return $refreshed;
    }

    /**
     * @template T
     * @param callable(): T $refresh
     * @return T
     */
    private function synchronized(callable $refresh): mixed {
        return $this->refreshLock === null ? $refresh() : $this->refreshLock->synchronize($refresh);
    }
}
