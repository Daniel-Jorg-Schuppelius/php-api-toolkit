<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : TokenRefreshLockInterface.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

namespace APIToolkit\Contracts\Interfaces\API;

/**
 * Serializes the refresh of one stored OAuth2 token set.
 *
 * Providers with rotating refresh tokens invalidate the old one on first use.
 * Two processes refreshing at the same time would lock each other out for good
 * (invalid_grant until the user authorizes again). One lock instance belongs
 * to one connection; share it between processes through a file, a database row
 * or a cache lock.
 */
interface TokenRefreshLockInterface {
    /**
     * Run $refresh while no other process holds the lock of this connection.
     *
     * @template T
     * @param callable(): T $refresh
     * @return T
     */
    public function synchronize(callable $refresh): mixed;
}
