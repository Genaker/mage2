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

    public function __construct(protected AbstractDb $collection)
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

        return $this->filter($field, $this->condition($operator, $value));
    }

    /**
     * At least one of the conditions is true, this is OR:
     * whereAny(['status' => 'pending'], ['grand_total', '>', 100])
     *
     * @param array ...$conditions every one is [field, value], [field, operator, value] or [field => value, ...]
     */
    public function whereAny(array ...$conditions): static
    {
        $any = [];
        foreach ($conditions as $condition) {
            if (array_is_list($condition)) {
                $condition = count($condition) === 2 ? [$condition[0], '=', $condition[1]] : $condition;
                $any[] = [$condition[0], $this->condition($condition[1], $condition[2])];
                continue;
            }
            foreach ($condition as $field => $value) {
                $any[] = [$field, $this->condition('=', $value)];
            }
        }
        if (array_filter($any, static fn ($one) => ($one[1]['nin'] ?? null) === [])) {
            return $this; // "not in an empty list" is always true
        }
        $any = array_values(array_filter($any, static fn ($one) => ($one[1]['in'] ?? null) !== []));
        if (count($any) < 2) {
            return $any ? $this->filter(...$any[0]) : $this->nothing();
        }
        if ($this->isEav()) {
            // left join: a product without a value of one attribute can still have the other one
            $this->collection->addAttributeToFilter(
                array_map(static fn ($one) => ['attribute' => $one[0]] + $one[1], $any),
                null,
                'left'
            );
        } else {
            $this->collection->addFieldToFilter(array_column($any, 0), array_column($any, 1));
        }

        return $this;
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
     * A day of the shop, or days from and to: whereDate('created_at', '2026-12-01', '2026-12-31')
     *
     * The database has the time in UTC, the day here is in the time zone of the shop.
     */
    public function whereDate(string $field, string|\DateTimeInterface $from, string|\DateTimeInterface|null $to = null): static
    {
        $zone = \Mage::now()->getTimezone();
        $day = static fn ($date) => ($date instanceof \DateTimeInterface
            ? \Illuminate\Support\Carbon::instance($date)->setTimezone($zone)
            : \Illuminate\Support\Carbon::parse($date, $zone))->startOfDay();

        return $this
            ->where($field, '>=', $day($from)->utc()->format('Y-m-d H:i:s'))
            ->where($field, '<', $day($to ?? $from)->addDay()->utc()->format('Y-m-d H:i:s'));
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

    public function unless(mixed $condition, callable $then, ?callable $else = null): static
    {
        return $this->when(!$condition, $then, $else);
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

    public function inRandomOrder(): static
    {
        $this->collection->getSelect()->orderRand();

        return $this;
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

    /**
     * The only result, an exception when there are none or several
     */
    public function sole(): mixed
    {
        $found = (clone $this)->limit(2)->get();
        if ($found->count() > 1) {
            throw new \LogicException('More than one is found');
        }

        return $found->first() ?? throw new NoSuchEntityException(__('Nothing is found'));
    }

    public function firstWhere(string|array $field, mixed ...$condition): mixed
    {
        return (clone $this)->where($field, ...$condition)->first();
    }

    /**
     * One field of the first result: Mage::products()->where('sku', 'cup')->value('name')
     */
    public function value(string $field): mixed
    {
        return (clone $this)->limit(1)->pluck($field)->first();
    }

    /**
     * $page = Mage::orders()->latest()->paginate(20, 3); $page->items, $page->total, $page->last
     *
     * @param int|null $page the parameter "p" of the request by default
     */
    public function paginate(int $perPage = 15, ?int $page = null): Page
    {
        if ($perPage < 1) {
            throw new \InvalidArgumentException('A page needs at least one item');
        }
        $page = max(1, $page ?? (int)\Mage::request('p', 1));

        return new Page((clone $this)->forPage($page, $perPage)->get(), $this->count(), $page, $perPage);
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

    /**
     * How many of every value: Mage::orders()->countBy('status') is ['pending' => 5, 'complete' => 12]
     */
    public function countBy(string $field): Collection
    {
        if ($this->isEav()) {
            return $this->pluck($field)->countBy();
        }
        $collection = clone $this->collection;
        $select = clone $collection->getSelect();
        $select->reset(Select::ORDER)->reset(Select::COLUMNS)
            ->columns(['value' => 'main_table.' . $field, 'number' => new \Zend_Db_Expr('COUNT(*)')])
            ->group('main_table.' . $field);

        return (new Collection($collection->getConnection()->fetchPairs($select)))->map(static fn ($number) => (int)$number);
    }

    public function doesntExist(): bool
    {
        return !$this->exists();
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
     * Every row, but only some of them are in the memory at a time. The order is by ID, unless there is a limit().
     */
    public function lazy(int $size = 500): LazyCollection
    {
        if ($this->limit !== null || $this->offset) {
            return LazyCollection::make(fn () => yield from $this->get()->all());
        }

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

    // ---------------------------------------------------------------- changes

    /**
     * Saves the values in everything that is found, with the events of Magento
     *
     * @return int how many
     */
    public function update(array $values): int
    {
        return $this->change(static fn ($item) => $item->addData($values)->save());
    }

    /**
     * Deletes everything that is found, with the events of Magento
     *
     * @return int how many
     */
    public function delete(): int
    {
        return Shop::secure(fn () => $this->change(static fn ($item) => $item->delete()));
    }

    public function dump(): static
    {
        \Mage::dump($this->toSql());

        return $this;
    }

    public function dd(): never
    {
        \Mage::dd($this->toSql());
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

    /**
     * Operator and value to a condition of Magento: ['gt' => 5]
     */
    private function condition(mixed $operator, mixed $value): array
    {
        $name = self::OPERATORS[strtolower((string)$operator)] ?? null;
        if ($name === null) {
            throw new \InvalidArgumentException(sprintf('Unknown operator "%s"', $operator));
        }
        if ($value === null) {
            return $name === 'neq' ? ['notnull' => true] : ['null' => true];
        }
        if (is_array($value) && in_array($name, ['eq', 'neq'], true)) {
            $name = $name === 'eq' ? 'in' : 'nin';
        }

        return [$name => $value];
    }

    private function nothing(): static
    {
        $this->collection->getSelect()->where('1 = 0');

        return $this;
    }

    private function change(callable $callback): int
    {
        $query = clone $this;
        // a model with only some of its fields must not be saved
        $query->isSelected = false;
        $number = 0;
        foreach ($query->lazy() as $item) {
            $callback($item);
            $number++;
        }

        return $number;
    }

    private function filter(string $field, array $condition): static
    {
        if (array_key_exists('in', $condition) && !$condition['in']) {
            // a list without values finds nothing; Magento would leave the condition out or make wrong SQL
            return $this->nothing();
        }
        if (array_key_exists('nin', $condition) && !$condition['nin']) {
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

    protected function isEav(): bool
    {
        return $this->collection instanceof EavCollection;
    }

    private function getIdField(): string
    {
        return $this->isEav() ? 'entity_id' : (string)$this->collection->getResource()->getIdFieldName();
    }
}
