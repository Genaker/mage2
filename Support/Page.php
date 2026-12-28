<?php
declare(strict_types=1);

namespace Mage\Support;

use Illuminate\Support\Collection;

/**
 * One page of a list: foreach ($page as $item), $page->total, $page->last
 */
final class Page implements \IteratorAggregate, \Countable
{
    public readonly int $last;

    public function __construct(
        public readonly Collection $items,
        public readonly int $total,
        public readonly int $current,
        public readonly int $perPage
    ) {
        $this->last = max(1, (int)ceil($total / $perPage));
    }

    public function hasMore(): bool
    {
        return $this->current < $this->last;
    }

    public function getIterator(): \Traversable
    {
        return $this->items->getIterator();
    }

    /**
     * Items on this page
     */
    public function count(): int
    {
        return $this->items->count();
    }
}
