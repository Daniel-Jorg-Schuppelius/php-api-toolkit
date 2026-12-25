<?php
/*
 * Created on   : Wed Jul 29 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : LinkHeader.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace APIToolkit\API\Pagination;

use Psr\Http\Message\ResponseInterface;

/**
 * Parser für Link-Header nach RFC 8288 (vormals RFC 5988):
 * `<url1>; rel="next", <url2>; rel="last"`.
 *
 * Eine Implementierung für alle Nutzer — der {@see LinkHeaderPaginator} folgt
 * damit rel="next", SDKs reichen die übrigen Relationen an ihre Aufrufer
 * weiter.
 */
final class LinkHeader {
    /** Ein Parameter: ;name, ;name=wert oder ;name="wert" — im Wert in Anführungszeichen ist jedes Zeichen erlaubt. */
    private const PARAMETER = '\s*;\s*([^\s=;,"]+)\s*(?:=\s*(?:"((?:[^"\\\\]|\\\\.)*)"|([^\s;,"]*)))?';

    /**
     * Alle Relationen eines Link-Headers.
     *
     * Kommas und Semikolons innerhalb von `<…>` und von Anführungszeichen
     * trennen nicht, `rel` darf mehrere Relationen nennen, und nur sein erstes
     * Vorkommen je Eintrag zählt (RFC 8288 Abschnitt 3 und 3.3).
     *
     * @return array<string, string> rel => URL
     */
    public static function parse(string $linkHeader): array {
        $links = [];

        preg_match_all('~<([^>]*)>((?:' . self::PARAMETER . ')*)~', $linkHeader, $entries, PREG_SET_ORDER);
        foreach ($entries as $entry) {
            foreach (self::relations($entry[2]) as $relation) {
                $links[$relation] = trim($entry[1]);
            }
        }

        return $links;
    }

    /** @return list<string> */
    private static function relations(string $parameters): array {
        preg_match_all('~' . self::PARAMETER . '~', $parameters, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            if (strtolower($match[1]) === 'rel') {
                $value = strtolower(trim(($match[2] ?? '') . ($match[3] ?? '')));

                return $value === '' ? [] : (preg_split('/\s+/', $value) ?: []);
            }
        }

        return [];
    }

    /**
     * @return array<string, string> rel => URL
     */
    public static function fromResponse(ResponseInterface $response): array {
        return self::parse($response->getHeaderLine('Link'));
    }

    /** Ziel der Relation rel="next", oder null. */
    public static function next(string $linkHeader): ?string {
        return self::parse($linkHeader)['next'] ?? null;
    }
}
