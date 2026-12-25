<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : RedirectGuard.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace APIToolkit\API\Transport;

use APIToolkit\Exceptions\RedirectRefusedException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\{RequestInterface, ResponseInterface, UriInterface};

/**
 * Guzzle middleware that keeps credentials and payloads with the party they
 * were meant for when a server redirects.
 *
 * Guzzle drops only Authorization and Cookie on a cross-origin redirect. An
 * API key in a header of its own travels along, and with strict redirects so
 * does the body of a POST. The guard therefore checks every hop against the
 * origin of the first request:
 *
 *  - same origin (including the http → https upgrade of the same host):
 *    unchanged;
 *  - another origin, GET/HEAD: followed, but without a body and only with
 *    headers that describe the request — this keeps pre-signed download URLs
 *    on a CDN working;
 *  - another origin with any other method, and every step from https down to
 *    http: refused with a RedirectRefusedException.
 *
 * ClientAbstract installs it for every client the toolkit creates. An injected
 * Guzzle client keeps its own handler; build that one with
 * `new Client(['handler' => RedirectGuard::stack()])` to get the same policy.
 *
 * @phpstan-type Handler callable(RequestInterface, array<array-key, mixed>): PromiseInterface<ResponseInterface, mixed>
 */
final class RedirectGuard {
    private const ORIGIN_OPTION = 'api_toolkit_origin';

    /** Headers that describe the request and never authorize it. */
    private const FORWARDABLE_HEADERS = [
        'accept',
        'accept-charset',
        'accept-encoding',
        'accept-language',
        'cache-control',
        'host',
        'if-modified-since',
        'if-none-match',
        'if-range',
        'pragma',
        'range',
        'user-agent',
    ];

    /** Guzzle options that authenticate the connection instead of the request. */
    private const CREDENTIAL_OPTIONS = ['auth', 'cert', 'ssl_key'];

    /**
     * Default handler stack of Guzzle with the guard installed.
     *
     * @param Handler|null $handler
     * @return HandlerStack<Handler>
     */
    public static function stack(?callable $handler = null): HandlerStack {
        return self::register(HandlerStack::create($handler));
    }

    /**
     * Install the guard around the redirect middleware of an existing stack.
     *
     * @param HandlerStack<Handler> $stack
     * @return HandlerStack<Handler>
     */
    public static function register(HandlerStack $stack): HandlerStack {
        // Outside the redirect middleware the first request is still the one the caller sent, inside it every hop passes by.
        $stack->before('allow_redirects', self::rememberOrigin(...), 'api_toolkit_origin');
        $stack->after('allow_redirects', self::checkHop(...), 'api_toolkit_redirect_guard');

        return $stack;
    }

    /**
     * @param Handler $handler
     * @return Handler
     */
    private static function rememberOrigin(callable $handler): callable {
        return static function (RequestInterface $request, array $options) use ($handler): PromiseInterface {
            $options[self::ORIGIN_OPTION] = $request->getUri();

            return $handler($request, $options);
        };
    }

    /**
     * @param Handler $handler
     * @return Handler
     */
    private static function checkHop(callable $handler): callable {
        return static function (RequestInterface $request, array $options) use ($handler): PromiseInterface {
            $origin = $options[self::ORIGIN_OPTION] ?? null;
            unset($options[self::ORIGIN_OPTION]);

            if ($origin instanceof UriInterface && !Origin::isSameParty($origin, $request->getUri())) {
                $request = self::withoutCredentials($request, $origin);
                $options = array_diff_key($options, array_flip(self::CREDENTIAL_OPTIONS));
            }

            return $handler($request, $options);
        };
    }

    private static function withoutCredentials(RequestInterface $request, UriInterface $origin): RequestInterface {
        $target = $request->getUri();
        $hop = Origin::describe($origin) . ' to ' . Origin::describe($target);

        if (Origin::isDowngrade($origin, $target)) {
            throw new RedirectRefusedException("Redirect from {$hop} refused: the target is not encrypted.");
        }
        if (!in_array(strtoupper($request->getMethod()), ['GET', 'HEAD'], true)) {
            throw new RedirectRefusedException("Redirect from {$hop} refused: a {$request->getMethod()} request is not resent to another origin.");
        }

        foreach (array_keys($request->getHeaders()) as $name) {
            if (!in_array(strtolower((string) $name), self::FORWARDABLE_HEADERS, true)) {
                $request = $request->withoutHeader((string) $name);
            }
        }

        return $request->withBody(Utils::streamFor(''));
    }
}
