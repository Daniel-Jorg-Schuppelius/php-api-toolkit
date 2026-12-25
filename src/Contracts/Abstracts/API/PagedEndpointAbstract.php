<?php
/*
 * Created on   : Wed Jul 29 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PagedEndpointAbstract.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace APIToolkit\Contracts\Abstracts\API;

use APIToolkit\API\Pagination\{OffsetPage, OffsetPaginator};
use Generator;

/**
 * Basis für Endpoints mit seitenweiser Suche.
 *
 * searchAll() läuft die Seiten über den {@see OffsetPaginator} durch und gibt
 * die einzelnen Einträge aus; Aufrufer führen weder Seitenzähler noch
 * Abbruchbedingung selbst. Wie eine Seite adressiert wird, entscheidet das
 * SDK über {@see pageQueryParams()} — seitennummern-basierte APIs
 * (page/size) und offset-basierte (limit/offset) unterscheiden sich nur darin.
 *
 * Nennt die API eine Gesamtzahl oder markiert sie die letzte Seite, überschreibt
 * das SDK {@see loadPage()}. Nur dann fällt auf, wenn der Server kleinere Seiten
 * liefert als angefragt; ohne diese Angabe gilt die erste kurze Seite als letzte.
 */
abstract class PagedEndpointAbstract extends EndpointAbstract {
    /** Obergrenze der Einträge je Anfrage; von der API vorgegeben. */
    public const MAX_PAGE_SIZE = 250;

    public const DEFAULT_PAGE_SIZE = 100;

    /** Nummer der ersten Seite (0 bei nullbasierten APIs). */
    protected const FIRST_PAGE = 0;

    /**
     * Query-Parameter für eine Seite.
     *
     * @param int $page Nullbasierter Seitenindex
     * @return array<string, mixed>
     */
    abstract protected function pageQueryParams(int $page, int $pageSize): array;

    /**
     * Die Einträge einer Seiten-Antwort.
     *
     * @param array<string, mixed> $queryParams
     * @param array<string, mixed> $options
     * @return array<int, mixed>
     */
    abstract protected function pageItems(array $queryParams, array $options): array;

    /**
     * Eine Seite samt Gesamtzahl bzw. Ende-Kennzeichen der API.
     *
     * @param array<string, mixed> $queryParams Suchparameter einschließlich Seitenangaben
     * @param array<string, mixed> $options
     */
    protected function loadPage(array $queryParams, int $pageSize, array $options): OffsetPage {
        $items = $this->pageItems($queryParams, $options);

        return new OffsetPage($items, last: count($items) < $pageSize);
    }

    /**
     * Iteriert alle Treffer einer Suche über sämtliche Seiten hinweg. Endet
     * die Suche an $maxPages, obwohl weitere Seiten folgen, steht das als
     * Warnung im Log, und getReturn() liefert nach dem Durchlauf false statt true.
     *
     * @param array<string, mixed> $queryParams Suchparameter ohne Seitenangaben
     * @param array<string, mixed> $options
     * @param int|null $maxPages Obergrenze für die Zahl geladener Seiten
     * @return Generator<int, mixed, mixed, bool>
     */
    public function searchAll(array $queryParams = [], int $pageSize = self::DEFAULT_PAGE_SIZE, array $options = [], ?int $maxPages = null): Generator {
        $pageSize = max(1, min($pageSize, static::MAX_PAGE_SIZE));

        $paginator = new OffsetPaginator(
            fn (int $page): OffsetPage => $this->loadPage(
                array_merge($queryParams, $this->pageQueryParams($page, $pageSize)),
                $pageSize,
                $options
            ),
            $pageSize,
            static::FIRST_PAGE,
            $maxPages
        );

        yield from $paginator;

        if ($paginator->isTruncated()) {
            $this->logWarning('searchAll() of ' . static::class . " stopped after {$maxPages} pages — the result is incomplete.");
        }

        return !$paginator->isTruncated();
    }
}
