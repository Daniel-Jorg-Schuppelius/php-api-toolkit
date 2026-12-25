<?php
/*
 * Created on   : Wed Jul 22 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : OffsetPaginator.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace APIToolkit\API\Pagination;

use Closure;
use Generator;
use InvalidArgumentException;
use IteratorAggregate;
use RuntimeException;

/**
 * Transparently iterates offset/page-number paginated API results.
 *
 * The page fetcher is invoked with the current page number and returns that
 * page: an OffsetPage with the total or the last-page flag of the API, or a
 * plain array of items.
 *
 * With an OffsetPage the API decides where the result ends. A page shorter than
 * requested is then just a page — servers cap the page size or filter after
 * paging — and a result that stops before its own total is an error instead of
 * a silent gap. With a plain array the first page shorter than $pageSize ends
 * the iteration; use that only for APIs that honour the requested page size.
 *
 * Two identical pages in a row abort with a RuntimeException: the API ignores
 * the page parameter and would be read forever. When the optional $maxPages
 * limit ends the iteration early, isTruncated() says so.
 *
 * Example:
 *
 *   $paginator = new OffsetPaginator(function (int $page) use ($client): OffsetPage {
 *       $data = json_decode((string) $client->get("/items?page={$page}&per_page=100")->getBody(), true);
 *       return new OffsetPage($data['results'], total: $data['total']);
 *   }, pageSize: 100);
 *   foreach ($paginator as $item) { ... }
 *
 * @implements IteratorAggregate<int, mixed>
 */
class OffsetPaginator implements IteratorAggregate {
    protected Closure $pageFetcher;
    protected int $pageSize;
    protected int $startPage;
    protected ?int $maxPages;
    protected bool $truncated = false;

    /**
     * @param callable(int): (OffsetPage|array<int, mixed>) $pageFetcher Loads one page for the given page number
     * @param int $pageSize Expected items per full page; for plain arrays a shorter page ends iteration
     * @param int $startPage First page number (usually 1, some APIs use 0)
     * @param int|null $maxPages Optional hard limit on the number of fetched pages
     */
    public function __construct(callable $pageFetcher, int $pageSize = 100, int $startPage = 1, ?int $maxPages = null) {
        if ($pageSize < 1) {
            throw new InvalidArgumentException('Page size must be at least 1');
        }
        if ($maxPages !== null && $maxPages < 1) {
            throw new InvalidArgumentException('Max pages must be at least 1');
        }

        $this->pageFetcher = Closure::fromCallable($pageFetcher);
        $this->pageSize = $pageSize;
        $this->startPage = $startPage;
        $this->maxPages = $maxPages;
    }

    /**
     * @return Generator<int, mixed>
     */
    public function getIterator(): Generator {
        foreach ($this->pages() as $items) {
            foreach ($items as $item) {
                yield $item;
            }
        }
    }

    /**
     * Iterate page by page (each yield is one page's item array).
     *
     * @return Generator<int, array<int, mixed>>
     * @throws RuntimeException if the result ends before the total or the last page the API announces, or repeats a page
     */
    public function pages(): Generator {
        $this->truncated = false;
        $number = $this->startPage;
        $fetched = 0;
        $received = 0;
        $previous = null;

        while (true) {
            $page = ($this->pageFetcher)($number);
            if (!$page instanceof OffsetPage) {
                $page = new OffsetPage($page, last: count($page) < $this->pageSize);
            }

            $items = $page->getItems();
            $received += count($items);

            if ($items !== [] && $items == $previous) {
                throw new RuntimeException("Page {$number} repeats the page before — the API ignores the page parameter; aborting to avoid an endless loop.");
            }

            if ($items !== []) {
                yield $items;
            }

            if ($this->isComplete($page, $received)) {
                return;
            }

            $fetched++;
            $number++;
            $previous = $items;

            if ($this->maxPages !== null && $fetched >= $this->maxPages) {
                $this->truncated = true;

                return;
            }
        }
    }

    /** Whether the last iteration stopped at $maxPages with more pages possibly to come. */
    public function isTruncated(): bool {
        return $this->truncated;
    }

    private function isComplete(OffsetPage $page, int $received): bool {
        $total = $page->getTotal();
        if ($page->isLast() === true || ($total !== null && $received >= $total)) {
            return true;
        }
        if ($page->getItems() !== []) {
            return false;
        }
        if ($total !== null) {
            throw new RuntimeException("The paged result ended after {$received} of {$total} items — the API delivers smaller pages than requested or the result changed while reading.");
        }
        if ($page->isLast() === false) {
            throw new RuntimeException("The paged result ended after {$received} items although the API announced further pages.");
        }

        return true;
    }

    /**
     * @return array<int, mixed>
     */
    public function toArray(): array {
        return iterator_to_array($this, false);
    }
}
