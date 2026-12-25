<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : OffsetPaginatorTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Pagination;

use APIToolkit\API\Pagination\{CursorPage, CursorPaginator, LinkHeaderPaginator, OffsetPage, OffsetPaginator};
use GuzzleHttp\Psr7\Response;
use RuntimeException;
use Tests\Contracts\Test;

/** Paket-Vollscan 2026-12-25, api-06 und api-08: keine stillen Lücken, keine endlosen Schleifen. */
class OffsetPaginatorTest extends Test {
    /** @return array<int, int> */
    private function records(int $count): array {
        return $count === 0 ? [] : range(1, $count);
    }

    public function test_server_side_page_limit_leaves_no_gap_when_the_total_is_known(): void {
        $all = $this->records(350);
        // 250 je Seite angefragt, der Server gibt höchstens 100 heraus.
        $paginator = new OffsetPaginator(fn (int $page): OffsetPage => new OffsetPage(array_slice($all, ($page - 1) * 100, 100), total: 350), pageSize: 250);

        $this->assertSame($all, $paginator->toArray());
        $this->assertFalse($paginator->isTruncated());
    }

    public function test_last_flag_decides_instead_of_the_page_length(): void {
        $pages = [1 => new OffsetPage([1, 2], last: false), 2 => new OffsetPage([3], last: false), 3 => new OffsetPage([4, 5], last: true)];

        $this->assertSame([1, 2, 3, 4, 5], (new OffsetPaginator(fn (int $page): OffsetPage => $pages[$page], pageSize: 5))->toArray());
    }

    public function test_result_that_ends_before_its_total_is_an_error(): void {
        // limit/offset gegen ein kleineres Serverlimit: Einträge 101–250 kommen nie.
        $all = $this->records(350);
        $paginator = new OffsetPaginator(fn (int $page): OffsetPage => new OffsetPage(array_slice($all, $page * 250, 100), total: 350), pageSize: 250, startPage: 0);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('200 of 350');
        $paginator->toArray();
    }

    public function test_empty_result_with_total_zero_is_complete(): void {
        $this->assertSame([], (new OffsetPaginator(fn (int $page): OffsetPage => new OffsetPage([], total: 0)))->toArray());
    }

    public function test_ignored_page_parameter_does_not_loop_forever(): void {
        $calls = 0;
        $paginator = new OffsetPaginator(function (int $page) use (&$calls): array {
            $calls++;

            return [['id' => 1], ['id' => 2]];
        }, pageSize: 2);

        try {
            $paginator->toArray();
            $this->fail('Endlose Schleife nicht erkannt.');
        } catch (RuntimeException) {
            $this->assertSame(2, $calls);
        }
    }

    public function test_empty_page_before_the_announced_end_is_no_complete_result(): void {
        $pages = [1 => new OffsetPage([1, 2], last: false), 2 => new OffsetPage([], last: false)];

        $this->expectException(RuntimeException::class);
        (new OffsetPaginator(fn (int $page): OffsetPage => $pages[$page]))->toArray();
    }

    public function test_max_pages_reports_the_missing_rest(): void {
        $paginator = new OffsetPaginator(fn (int $page): OffsetPage => new OffsetPage([$page], total: 5), pageSize: 1, maxPages: 2);

        $this->assertSame([1, 2], $paginator->toArray());
        $this->assertTrue($paginator->isTruncated());

        $exact = new OffsetPaginator(fn (int $page): OffsetPage => new OffsetPage([$page], total: 2), pageSize: 1, maxPages: 2);
        $exact->toArray();
        $this->assertFalse($exact->isTruncated());
    }

    public function test_cursor_and_link_paginators_report_the_missing_rest(): void {
        $cursor = new CursorPaginator(fn (?string $cursor): CursorPage => new CursorPage([1], $cursor === null ? 'a' : 'b'), maxPages: 1);
        $cursor->toArray();
        $this->assertTrue($cursor->isTruncated());

        $link = new LinkHeaderPaginator(
            fn (?string $url): Response => new Response(200, $url === null ? ['Link' => '</x?page=2>; rel="next"'] : [], '[1]'),
            fn ($response): array => (array) json_decode((string) $response->getBody(), true)
        );
        $this->assertSame([1, 1], $link->toArray());
        $this->assertFalse($link->isTruncated());
    }

    public function test_repeated_next_link_aborts(): void {
        $calls = 0;
        $paginator = new LinkHeaderPaginator(
            function (?string $url) use (&$calls): Response {
                $calls++;

                return new Response(200, ['Link' => '<https://api.example.com/x?page=2>; rel="next"'], '[1]');
            },
            fn ($response): array => (array) json_decode((string) $response->getBody(), true)
        );

        try {
            $paginator->toArray();
            $this->fail('Endlose Schleife nicht erkannt.');
        } catch (RuntimeException) {
            $this->assertSame(2, $calls);
        }
    }
}
