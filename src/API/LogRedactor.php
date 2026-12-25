<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : LogRedactor.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace APIToolkit\API;

/**
 * Removes credentials from headers, parameters, URLs and free text before
 * they reach a log sink.
 *
 * Names are matched by pattern, not only by list: every provider invents its
 * own key header (`dhl-api-key`, `X-Shopify-Access-Token`, `App-Token`) and a
 * list is always one provider behind. A header redacted once too often costs
 * a little debug comfort, a missing one writes a working key into the log.
 */
final class LogRedactor {
    public const PLACEHOLDER = '[redacted]';

    /** "token" but not "tokens": x-ratelimit-remaining-tokens is a budget, no secret. */
    private const HEADER_PATTERN = '/token(?!s)|key|secret|auth|signature|cookie|passw|session|credential/i';

    /** Matched against the snake_case form of the name, so accessToken and access-token count as well. */
    private const PARAM_PATTERN = '/(?:^|_)(?:token|secret|password|passwd|passphrase|passwort|pwd|pass|pw|signature|sig|assertion|credentials?|apikey|(?:api|app|access|account|auth|encryption|license|master|private|secret|shared|signing|subscription)_key)$/';

    /** @var array<string, true> */
    private array $headers;

    /** @var array<string, true> */
    private array $params;

    /** @var array<string, true> */
    private array $plainHeaders;

    /**
     * @param array<int, string> $headers Header names that are redacted in any case
     * @param array<int, string> $params Parameter names that are redacted in any case
     * @param array<int, string> $plainHeaders Header names that match the pattern but carry no secret (e.g. Idempotency-Key)
     */
    public function __construct(array $headers = [], array $params = [], array $plainHeaders = []) {
        $this->headers = self::nameSet($headers);
        $this->params = self::nameSet($params);
        $this->plainHeaders = self::nameSet($plainHeaders);
    }

    public function isSensitiveHeader(string $name): bool {
        $name = strtolower($name);
        if (isset($this->headers[$name])) {
            return true;
        }

        return !isset($this->plainHeaders[$name]) && preg_match(self::HEADER_PATTERN, $name) === 1;
    }

    public function isSensitiveParam(string $name): bool {
        if (isset($this->params[strtolower($name)])) {
            return true;
        }

        $snakeCase = preg_replace('/(?<=[a-z0-9])(?=[A-Z])|[\-.\s]+/', '_', $name) ?? $name;

        return preg_match(self::PARAM_PATTERN, strtolower($snakeCase)) === 1;
    }

    /**
     * @param array<array-key, mixed> $headers
     * @return array<array-key, mixed>
     */
    public function headers(array $headers): array {
        foreach (array_keys($headers) as $name) {
            if ($this->isSensitiveHeader((string) $name)) {
                $headers[$name] = self::PLACEHOLDER;
            }
        }

        return $headers;
    }

    /**
     * @param array<array-key, mixed> $params
     * @return array<array-key, mixed>
     */
    public function params(array $params): array {
        foreach ($params as $name => $value) {
            if (is_string($name) && $this->isSensitiveParam($name)) {
                $params[$name] = self::PLACEHOLDER;
            } elseif (is_array($value)) {
                $params[$name] = $this->params($value);
            }
        }

        return $params;
    }

    /**
     * Redact every URL and query string inside a text: userinfo
     * (user:pass@host) goes, the values of sensitive parameters are replaced.
     * Everything else — order, repeated keys, encoding — stays as it was.
     *
     * Transport exceptions quote the full request URL, so their message needs
     * this as much as the URL itself.
     */
    public function text(string $text): string {
        $text = preg_replace('~(?<![a-z0-9+.\-])([a-z][a-z0-9+.\-]*://)[^/?#\s"\'<>]*@~i', '$1', $text) ?? $text;

        return preg_replace_callback(
            '~([?&;#])([^=&;?#\s"\'<>]+)=([^&;#\s"\'<>]*)~',
            fn (array $match): string => $this->isSensitiveQueryName($match[2]) && $match[3] !== ''
                ? $match[1] . $match[2] . '=' . rawurlencode(self::PLACEHOLDER)
                : $match[0],
            $text
        ) ?? $text;
    }

    /** Redact a single URL or request target; also accepts one without scheme (user:pass@proxy:8080). */
    public function uri(string $uri): string {
        return $this->text(preg_replace('~^[^/?#@\s]*:[^/?#@\s]*@~', '', $uri) ?? $uri);
    }

    /** "auth%5Btoken%5D" is sensitive because of its last segment, "secret[a]" because of its first. */
    private function isSensitiveQueryName(string $encodedName): bool {
        foreach (explode('[', str_replace(']', '', rawurldecode($encodedName))) as $segment) {
            if ($segment !== '' && $this->isSensitiveParam($segment)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, string> $names
     * @return array<string, true>
     */
    private static function nameSet(array $names): array {
        return array_fill_keys(array_map(strtolower(...), $names), true);
    }
}
