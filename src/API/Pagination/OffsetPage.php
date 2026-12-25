<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : OffsetPage.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace APIToolkit\API\Pagination;

/**
 * Immutable value object for one page of an offset or page-number paginated
 * API result, together with what the API says about the whole result.
 */
class OffsetPage {
    /** @var array<int, mixed> */
    protected array $items;
    protected ?int $total;
    protected ?bool $last;

    /**
     * @param array<int, mixed> $items Items of this page
     * @param int|null $total Number of items across all pages, null when the API does not say
     * @param bool|null $last Whether the API marks this page as the last one, null when it does not say
     */
    public function __construct(array $items, ?int $total = null, ?bool $last = null) {
        $this->items = array_values($items);
        $this->total = $total;
        $this->last = $last;
    }

    /**
     * @return array<int, mixed>
     */
    public function getItems(): array {
        return $this->items;
    }

    public function getTotal(): ?int {
        return $this->total;
    }

    public function isLast(): ?bool {
        return $this->last;
    }
}
