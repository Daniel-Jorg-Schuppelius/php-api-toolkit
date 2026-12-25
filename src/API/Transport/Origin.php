<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : Origin.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace APIToolkit\API\Transport;

use Psr\Http\Message\UriInterface;

/**
 * Decides whether a target is still the party the credentials belong to.
 *
 * Same scheme, host and port — plus one exception: the upgrade from http to
 * https on the default ports of the same host, the redirect practically every
 * server sends for an http:// base URL. The way back is a downgrade and never
 * counts as the same party.
 */
final class Origin {
    public static function isSameParty(UriInterface $from, UriInterface $to): bool {
        if (strcasecmp($from->getHost(), $to->getHost()) !== 0) {
            return false;
        }

        if (strcasecmp($from->getScheme(), $to->getScheme()) === 0) {
            return self::port($from) === self::port($to);
        }

        return self::isScheme($from, 'http') && self::isScheme($to, 'https')
            && self::port($from) === 80 && self::port($to) === 443;
    }

    public static function isDowngrade(UriInterface $from, UriInterface $to): bool {
        return self::isScheme($from, 'https') && !self::isScheme($to, 'https');
    }

    /** Scheme, host and port for messages — never the path or query, which may carry secrets. */
    public static function describe(UriInterface $uri): string {
        $port = $uri->getPort();

        return $uri->getScheme() . '://' . $uri->getHost() . ($port === null ? '' : ':' . $port);
    }

    private static function isScheme(UriInterface $uri, string $scheme): bool {
        return strcasecmp($uri->getScheme(), $scheme) === 0;
    }

    private static function port(UriInterface $uri): ?int {
        return $uri->getPort() ?? match (strtolower($uri->getScheme())) {
            'https' => 443,
            'http' => 80,
            default => null,
        };
    }
}
