<?php
/*
 * Created on   : Wed Jul 22 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : LinkHeaderPaginator.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace APIToolkit\API\Pagination;

use Closure;
use Generator;
use InvalidArgumentException;
use IteratorAggregate;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * Transparently iterates API results paginated via RFC 8288 Link headers
 * (e.g. GitHub-style `Link: <…?page=2>; rel="next", <…?page=9>; rel="last"`).
 *
 * The page fetcher is invoked with the next URL to load (null for the first
 * page) and returns the PSR-7 response; an items extractor pulls the item list
 * out of that response. Iteration follows the `rel="next"` link until it is
 * absent. A link that was already followed aborts with a RuntimeException —
 * guard against endless pagination loops. When the optional $maxPages limit
 * ends the iteration early, isTruncated() says so.
 *
 * The next URL comes from the server. ClientAbstract sends its credentials only
 * to the origin of the base URL (and trusted origins); a fetcher built on
 * another client has to check the target itself.
 *
 * Example:
 *
 *   $paginator = new LinkHeaderPaginator(
 *       fn (?string $url) => $client->get($url ?? '/repos/acme/app/issues?per_page=100'),
 *       fn ($response) => json_decode((string) $response->getBody(), true) ?: []
 *   );
 *   foreach ($paginator as $issue) { ... }
 *
 * @implements IteratorAggregate<int, mixed>
 */
class LinkHeaderPaginator implements IteratorAggregate {
    protected Closure $pageFetcher;
    protected Closure $itemsExtractor;
    protected ?int $maxPages;
    protected bool $truncated = false;

    /**
     * @param callable(?string): ResponseInterface $pageFetcher Loads the given URL (null = first page)
     * @param callable(ResponseInterface): array<int, mixed> $itemsExtractor Extracts the item list from a response
     * @param int|null $maxPages Optional hard limit on the number of fetched pages
     */
    public function __construct(callable $pageFetcher, callable $itemsExtractor, ?int $maxPages = null) {
        if ($maxPages !== null && $maxPages < 1) {
            throw new InvalidArgumentException('Max pages must be at least 1');
        }

        $this->pageFetcher = Closure::fromCallable($pageFetcher);
        $this->itemsExtractor = Closure::fromCallable($itemsExtractor);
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
     * @return Generator<int, array<int, mixed>>
     */
    public function pages(): Generator {
        $this->truncated = false;
        $url = null;
        $fetched = 0;
        $visited = [];

        do {
            $response = ($this->pageFetcher)($url);
            yield array_values(($this->itemsExtractor)($response));

            $fetched++;
            if ($url !== null) {
                $visited[$url] = true;
            }

            $url = self::parseNextLink($response->getHeaderLine('Link'));
            if ($url !== null && isset($visited[$url])) {
                throw new RuntimeException('Pagination link repeated — aborting to avoid an endless loop.');
            }
        } while ($url !== null && ($this->maxPages === null || $fetched < $this->maxPages));

        $this->truncated = $url !== null;
    }

    /** Whether the last iteration stopped at $maxPages although the API has more pages. */
    public function isTruncated(): bool {
        return $this->truncated;
    }

    /**
     * @return array<int, mixed>
     */
    public function toArray(): array {
        return iterator_to_array($this, false);
    }

    /**
     * Extract the rel="next" target from an RFC 8288 Link header, or null.
     */
    public static function parseNextLink(string $linkHeader): ?string {
        return LinkHeader::next($linkHeader);
    }
}
