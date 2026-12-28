<?php
declare(strict_types=1);

namespace Mage\PriceRule;

use Mage\Support\Query;
use Magento\CatalogRule\Model\ResourceModel\Rule\Collection;
use Magento\CatalogRule\Model\Rule;
use Magento\CatalogRule\Model\Rule\Condition\Combine;
use Magento\CatalogRule\Model\Rule\Condition\Product as ProductCondition;
use Magento\CatalogRule\Model\RuleFactory;
use Magento\Customer\Model\ResourceModel\Group\CollectionFactory as GroupCollectionFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;

/**
 * A sale in the catalog: the price is lower before the product is in the cart. The rule is its name or its ID.
 *
 * Magento counts the new prices itself after the rule is saved (after the commit, if there is a transaction),
 * or by cron when the index is "Update by Schedule".
 */
class PriceRule
{
    public static function query(): Query
    {
        return new Query(\Mage::create(Collection::class));
    }

    public static function where(string|array $field, mixed ...$condition): Query
    {
        return self::query()->where($field, ...$condition);
    }

    public static function find(int|string $id): ?Rule
    {
        if (is_string($id)) {
            // this model of Magento loads only by the ID, whatever field it is asked for
            $id = (int)self::query()->where('name', $id)->orderByDesc('rule_id')->first()?->getId();
        }
        $rule = \Mage::get(RuleFactory::class)->create()->load($id);

        return $rule->getId() ? $rule : null;
    }

    public static function findOrFail(int|string $id): Rule
    {
        return self::find($id) ?? throw new NoSuchEntityException(__('There is no price rule %1', $id));
    }

    /**
     * PriceRule::create('Bags -20%', percent: 20, categories: [4], to: '2026-12-31')
     *
     * @param float|null $percent this many percent less
     * @param float|null $amount this much money less
     * @param float|null $price the new price
     * @param int[] $categories IDs; without them and without SKUs it is for all products
     * @param string[] $skus
     * @param int[]|null $groups IDs of the customer groups, null is all of them
     * @param array $rule other fields of the rule of Magento
     */
    public static function create(
        string $name,
        ?float $percent = null,
        ?float $amount = null,
        ?float $price = null,
        array $categories = [],
        array $skus = [],
        ?string $from = null,
        ?string $to = null,
        ?array $groups = null,
        array $rule = []
    ): Rule {
        $actions = array_filter(
            ['by_percent' => $percent, 'by_fixed' => $amount, 'to_fixed' => $price],
            static fn (?float $value) => $value !== null
        );
        if (count($actions) !== 1) {
            throw new \InvalidArgumentException('Give the rule a percent, an amount or a price');
        }
        $value = reset($actions);
        if ($value < 0 || $percent !== null && $percent > 100) {
            throw new \InvalidArgumentException('The discount of the rule is wrong');
        }
        if (self::find($name)) {
            throw new LocalizedException(__('The price rule "%1" is there already', $name));
        }
        $conditions = [];
        foreach (['category_ids' => $categories, 'sku' => $skus] as $attribute => $values) {
            if ($values) {
                $conditions[] = [
                    'type' => ProductCondition::class, 'attribute' => $attribute, 'operator' => '()',
                    'value' => implode(',', $values),
                ];
            }
        }
        $model = \Mage::get(RuleFactory::class)->create();
        $model->setData($rule + [
            'name' => $name,
            'is_active' => 1,
            'from_date' => $from,
            'to_date' => $to,
            'website_ids' => array_keys(\Mage::get(StoreManagerInterface::class)->getWebsites()),
            'customer_group_ids' => $groups ?? \Mage::get(GroupCollectionFactory::class)->create()->getAllIds(),
            'simple_action' => array_key_first($actions),
            'discount_amount' => $value,
            'stop_rules_processing' => 0,
            'sort_order' => 0,
        ]);
        $model->getConditions()->setConditions([])->loadArray([
            'type' => Combine::class, 'attribute' => null, 'operator' => null, 'value' => '1', 'aggregator' => 'all',
            'conditions' => $conditions,
        ]);
        $model->save();

        return self::findOrFail((int)$model->getId());
    }

    public static function enable(int|string $id): Rule
    {
        return self::switch($id, 1);
    }

    /**
     * The usual prices are back, the rule stays
     */
    public static function disable(int|string $id): Rule
    {
        return self::switch($id, 0);
    }

    public static function delete(int|string $id): void
    {
        self::findOrFail($id)->delete();
    }

    /**
     * Counts all prices again now, as the button "Apply Rules" does
     */
    public static function apply(): void
    {
        \Mage::reindex(['catalogrule_rule', 'catalog_product_price']);
    }

    private static function switch(int|string $id, int $isActive): Rule
    {
        $rule = self::findOrFail($id);
        $rule->setIsActive($isActive)->save();

        return $rule;
    }
}
