<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PagedEndpointTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Pagination;

use APIToolkit\API\Pagination\OffsetPage;
use APIToolkit\Contracts\Abstracts\API\PagedEndpointAbstract;
use APIToolkit\Contracts\Interfaces\NamedEntityInterface;
use APIToolkit\Entities\ID;
use APIToolkit\Testing\MockApiClient;
use RuntimeException;
use Tests\Contracts\Test;

/** Paket-Vollscan 2026-12-25, api-08: searchAll() endet nicht still vor dem Ergebnis. */
class PagedEndpointTest extends Test {
    public function test_without_a_total_the_short_page_ends_the_search(): void {
        $endpoint = new PlainPagedEndpoint(new MockApiClient);

        $this->assertSame(range(0, 6), iterator_to_array($endpoint->searchAll(pageSize: 3), false));
        $this->assertSame([0, 1, 2], $endpoint->requestedPages);
    }

    public function test_the_return_value_tells_whether_every_page_was_read(): void {
        $complete = (new PlainPagedEndpoint(new MockApiClient))->searchAll(pageSize: 3);
        iterator_to_array($complete, false);
        $this->assertTrue($complete->getReturn());

        $capped = (new PlainPagedEndpoint(new MockApiClient))->searchAll(pageSize: 3, maxPages: 2);
        $this->assertCount(6, iterator_to_array($capped, false));
        $this->assertFalse($capped->getReturn());
    }

    public function test_with_a_total_a_server_side_page_limit_is_noticed(): void {
        $endpoint = new TotalPagedEndpoint(new MockApiClient);

        // Blättert das SDK nach Seiten, liefert der Server alle sieben Einträge in Zweierschritten …
        $this->assertSame(range(0, 6), iterator_to_array($endpoint->searchAll(pageSize: 3), false));

        // … blättert es nach Offset, fehlen Einträge — dann ist es ein Fehler und kein kurzes Ergebnis.
        $endpoint->byOffset = true;
        $this->expectException(RuntimeException::class);
        iterator_to_array($endpoint->searchAll(pageSize: 3), false);
    }
}

class PlainPagedEndpoint extends PagedEndpointAbstract {
    protected string $endpoint = 'items';

    /** @var array<int, int> */
    public array $requestedPages = [];

    protected function pageQueryParams(int $page, int $pageSize): array {
        return ['page' => $page, 'size' => $pageSize];
    }

    protected function pageItems(array $queryParams, array $options): array {
        $this->requestedPages[] = $queryParams['page'];

        return array_slice(range(0, 6), $queryParams['page'] * $queryParams['size'], $queryParams['size']);
    }

    public function get(?ID $id = null): ?NamedEntityInterface {
        return null;
    }
}

class TotalPagedEndpoint extends PlainPagedEndpoint {
    public bool $byOffset = false;

    protected function loadPage(array $queryParams, int $pageSize, array $options): OffsetPage {
        $serverLimit = 2;
        $offset = $queryParams['page'] * ($this->byOffset ? $pageSize : $serverLimit);

        return new OffsetPage(array_slice(range(0, 6), $offset, $serverLimit), total: 7);
    }
}
