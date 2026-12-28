<?php
declare(strict_types=1);

namespace Mage\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;
use Magento\Eav\Model\Entity\Collection\AbstractCollection as EavCollection;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\NoSuchEntityException;

/**
 * A collection of Magento that is used like a query of Laravel.
 *
 * A method that is not here goes to the collection itself: Mage::products()->addCategoriesFilter(['eq' => 3])->get()
 */
class Query implements \IteratorAggregate, \Countable
{
    private const OPERATORS = [
        '=' => 'eq', '!=' => 'neq', '<>' => 'neq', '>' => 'gt', '>=' => 'gteq', '<' => 'lt', '<=' => 'lteq',
        'like' => 'like', 'not like' => 'nlike', 'in' => 'in', 'not in' => 'nin',
    ];

    private bool $isSelected = false;
    private ?int $limit = null;
    private int $offset = 0;

    public function __construct(private AbstractDb $collection)
    {
    }

    public function __clone()
    {
        $this->collection = clone $this->collection;
    }

    // ---------------------------------------------------------------- conditions

    /**
     * where('status', 'pending'), where('price', '>', 50), where(['status' => 'pending', 'store_id' => 1])
     */
    public function where(string|array $field, mixed $operator = null, mixed $value = null): static
    {
        if (is_array($field)) {
            foreach ($field as $name => $expected) {
                is_array($expected) && is_int($name) ? $this->where(...$expected) : $this->where($name, '=', $expected);
            }

            return $this;
        }
        if (func_num_args() === 2) {
            [$operator, $value] = ['=', $operator];
        }
        $name = self::OPERATORS[strtolower((string)$operator)] ?? null;
        if ($name === null) {
            throw new \InvalidArgumentException(sprintf('Unknown operator "%s"', $operator));
        }
        if ($value === null) {
            return $name === 'neq' ? $this->whereNotNull($field) : $this->whereNull($field);
        }
        if (is_array($value) && in_array($name, ['eq', 'neq'], true)) {
            $name = $name === 'eq' ? 'in' : 'nin';
        }

        return $this->filter($field, [$name => $value]);
    }

    public function whereNot(string $field, mixed $value): static
    {
        return $this->where($field, '!=', $value);
    }

    public function whereIn(string $field, iterable $values): static
    {
        return $this->filter($field, ['in' => is_array($values) ? $values : iterator_to_array($values, false)]);
    }

    public function whereNotIn(string $field, iterable $values): static
    {
        $values = is_array($values) ? $values : iterator_to_array($values, false);

        return $values ? $this->filter($field, ['nin' => $values]) : $this;
    }

    public function whereNull(string $field): static
    {
        return $this->filter($field, ['null' => true]);
    }

    public function whereNotNull(string $field): static
    {
        return $this->filter($field, ['notnull' => true]);
    }

    /**
     * Both ends are included
     */
    public function whereBetween(string $field, array $values): static
    {
        [$from, $to] = array_values($values);

        return $this->where($field, '>=', $from)->where($field, '<=', $to);
    }

    public function whereLike(string $field, string $value): static
    {
        return $this->filter($field, ['like' => $value]);
    }

    /**
     * when($onlyNew, fn ($query) => $query->latest())
     */
    public function when(mixed $condition, callable $then, ?callable $else = null): static
    {
        if ($condition) {
            $then($this, $condition);
        } elseif ($else) {
            $else($this, $condition);
        }

        return $this;
    }

    /**
     * Fields to load, all of them by default
     */
    public function select(string|array ...$fields): static
    {
        foreach (array_merge(...array_map(static fn ($field) => (array)$field, $fields)) as $field) {
            $this->isEav() ? $this->collection->addAttributeToSelect($field) : $this->collection->addFieldToSelect($field);
        }
        $this->isSelected = true;

        return $this;
    }

    // ---------------------------------------------------------------- order and size

    public function orderBy(string $field, string $direction = 'asc'): static
    {
        $this->collection->setOrder($field, strtolower($direction) === 'desc' ? 'DESC' : 'ASC');

        return $this;
    }

    public function orderByDesc(string $field): static
    {
        return $this->orderBy($field, 'desc');
    }

    public function latest(string $field = 'created_at'): static
    {
        return $this->orderBy($field, 'desc');
    }

    public function oldest(string $field = 'created_at'): static
    {
        return $this->orderBy($field);
    }

    public function limit(int $number): static
    {
        $this->limit = max(0, $number);

        return $this;
    }

    public function take(int $number): static
    {
        return $this->limit($number);
    }

    public function offset(int $number): static
    {
        $this->offset = max(0, $number);

        return $this;
    }

    public function skip(int $number): static
    {
        return $this->offset($number);
    }

    public function forPage(int $page, int $perPage = 15): static
    {
        return $this->offset((max(1, $page) - 1) * $perPage)->limit($perPage);
    }

    // ---------------------------------------------------------------- results

    /**
     * @return Collection of Magento's models
     */
    public function get(): Collection
    {
        if ($this->limit === 0) {
            return new Collection();
        }

        return new Collection(array_values($this->ready()->getItems()));
    }

    public function first(): mixed
    {
        return (clone $this)->limit(1)->get()->first();
    }

    public function firstOrFail(): mixed
    {
        return $this->first() ?? throw new NoSuchEntityException(__('Nothing is found'));
    }

    public function find(int|string $id): mixed
    {
        return (clone $this)->where($this->getIdField(), '=', $id)->first();
    }

    /**
     * Values of one field: pluck('name'), or by another one: pluck('name', 'sku')
     */
    public function pluck(string $field, ?string $key = null): Collection
    {
        $query = clone $this;
        $query->isSelected = false;
        $values = $query->select(array_filter([$field, $key]))->get();
        $result = [];
        foreach ($values as $item) {
            $key === null ? $result[] = $item->getData($field) : $result[$item->getData($key)] = $item->getData($field);
        }

        return new Collection($result);
    }

    public function ids(): Collection
    {
        return $this->pluck($this->getIdField());
    }

    /**
     * Number of rows, limit() does not change it
     */
    public function count(): int
    {
        return (int)(clone $this->collection)->getSize();
    }

    public function exists(): bool
    {
        return $this->count() > 0;
    }

    public function sum(string $field): float
    {
        return (float)$this->aggregate('SUM', $field);
    }

    public function avg(string $field): float
    {
        return (float)$this->aggregate('AVG', $field);
    }

    public function min(string $field): mixed
    {
        return $this->aggregate('MIN', $field);
    }

    public function max(string $field): mixed
    {
        return $this->aggregate('MAX', $field);
    }

    /**
     * Every row, but only some of them are in the memory at a time. The order is by ID.
     */
    public function lazy(int $size = 500): LazyCollection
    {
        return LazyCollection::make(function () use ($size) {
            $id = $this->getIdField();
            $last = null;
            do {
                $query = clone $this;
                if ($last !== null) {
                    $query->where($id, '>', $last);
                }
                $items = $query->reorder($id)->offset(0)->limit($size)->get();
                yield from $items->all();
                $last = $items->last()?->getData($id);
            } while ($items->count() === $size);
        });
    }

    /**
     * chunk(100, function ($products) { ... }); false from the function stops it
     */
    public function chunk(int $size, callable $callback): bool
    {
        foreach ($this->lazy($size)->chunk($size) as $page => $items) {
            if ($callback($items->collect()->values(), $page + 1) === false) {
                return false;
            }
        }

        return true;
    }

    public function each(callable $callback, int $size = 500): bool
    {
        foreach ($this->lazy($size) as $index => $item) {
            if ($callback($item, $index) === false) {
                return false;
            }
        }

        return true;
    }

    public function getIterator(): \Traversable
    {
        return $this->get()->getIterator();
    }

    public function toSql(): string
    {
        $query = clone $this;
        $collection = $query->prepare();

        return (string)$collection->getSelectSql();
    }

    /**
     * Magento's collection behind the query, not loaded yet
     */
    public function getCollection(): AbstractDb
    {
        return $this->prepare();
    }

    public function __call(string $method, array $arguments): mixed
    {
        if (!is_callable([$this->collection, $method])) {
            throw new \BadMethodCallException(sprintf('%s has no method %s()', get_class($this->collection), $method));
        }
        $result = $this->collection->$method(...$arguments);

        return $result === $this->collection ? $this : $result;
    }

    // ---------------------------------------------------------------- inside

    private function filter(string $field, array $condition): static
    {
        if (array_key_exists('in', $condition) && !$condition['in']) {
            // a list without values finds nothing; Magento would leave the condition out or make wrong SQL
            $this->collection->getSelect()->where('1 = 0');

            return $this;
        }
        $this->isEav()
            ? $this->collection->addAttributeToFilter($field, $condition)
            : $this->collection->addFieldToFilter($field, $condition);

        return $this;
    }

    /**
     * A copy, so the query can be used again after its result is loaded
     */
    private function ready(): AbstractDb
    {
        return (clone $this)->prepare();
    }

    private function prepare(): AbstractDb
    {
        if ($this->isEav() && !$this->isSelected) {
            $this->collection->addAttributeToSelect('*');
        }
        if ($this->limit !== null || $this->offset) {
            // not setCurPage(): after the last page it gives the last page again
            $this->collection->getSelect()->limit($this->limit ?? PHP_INT_MAX, $this->offset);
        }

        return $this->collection;
    }

    private function reorder(string $field): static
    {
        $this->collection->unshiftOrder($field, 'ASC');

        return $this;
    }

    private function aggregate(string $function, string $field): mixed
    {
        if ($this->isEav()) {
            $values = $this->pluck($field)->filter(static fn ($value) => $value !== null);

            return $values->{strtolower($function)}();
        }
        $collection = clone $this->collection;
        $select = clone $collection->getSelect();
        $connection = $collection->getConnection();
        $select->reset(Select::ORDER)->reset(Select::COLUMNS)
            ->columns([new \Zend_Db_Expr($function . '(' . $connection->quoteIdentifier('main_table.' . $field) . ')')]);

        return $connection->fetchOne($select);
    }

    private function isEav(): bool
    {
        return $this->collection instanceof EavCollection;
    }

    private function getIdField(): string
    {
        return $this->isEav() ? 'entity_id' : (string)$this->collection->getResource()->getIdFieldName();
    }
}
