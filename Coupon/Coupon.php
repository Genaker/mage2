<?php
declare(strict_types=1);

namespace Mage\Coupon;

use Mage\Support\Query;
use Magento\Customer\Model\ResourceModel\Group\CollectionFactory as GroupCollectionFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\SalesRule\Model\Coupon as CouponModel;
use Magento\SalesRule\Model\CouponFactory;
use Magento\SalesRule\Model\ResourceModel\Coupon\Collection;
use Magento\SalesRule\Model\Rule;
use Magento\SalesRule\Model\Rule\Condition\Address;
use Magento\SalesRule\Model\Rule\Condition\Combine;
use Magento\SalesRule\Model\RuleFactory;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Coupons with the price rules behind them
 */
class Coupon
{
    public static function query(): Query
    {
        return new Query(\Mage::create(Collection::class));
    }

    public static function where(string|array $field, mixed ...$condition): Query
    {
        return self::query()->where($field, ...$condition);
    }

    public static function find(string $code): ?CouponModel
    {
        $coupon = \Mage::get(CouponFactory::class)->create()->loadByCode($code);

        return $coupon->getId() ? $coupon : null;
    }

    public static function findOrFail(string $code): CouponModel
    {
        return self::find($code) ?? throw new NoSuchEntityException(__('There is no coupon "%1"', $code));
    }

    /**
     * Coupon::create('SALE10', percent: 10), Coupon::create('MINUS5', amount: 5, minimum: 50, to: '2027-01-31')
     *
     * @param float|null $percent discount in percent
     * @param float|null $amount or a discount of this sum for the whole cart
     * @param float|null $minimum the cart must have products for this sum
     * @param int $uses how many times the coupon works, 0 is without a limit
     * @param int $usesPerCustomer the same for one customer
     * @param bool $freeShipping delivery is free with the coupon
     * @param array $rule any other field of Magento's price rule
     */
    public static function create(
        string $code,
        ?float $percent = null,
        ?float $amount = null,
        ?float $minimum = null,
        ?string $from = null,
        ?string $to = null,
        int $uses = 0,
        int $usesPerCustomer = 0,
        bool $freeShipping = false,
        array $rule = []
    ): CouponModel {
        if (($percent === null) === ($amount === null) && !($freeShipping && $percent === null)) {
            throw new \InvalidArgumentException('Give the coupon a percent or an amount');
        }
        if ($percent !== null && ($percent <= 0 || $percent > 100) || $amount !== null && $amount <= 0) {
            throw new \InvalidArgumentException('The discount of the coupon is wrong');
        }
        if (self::find($code)) {
            throw new LocalizedException(__('The coupon "%1" is there already', $code));
        }
        $model = \Mage::get(RuleFactory::class)->create();
        $model->setData($rule + [
            'name' => $code,
            'is_active' => 1,
            'from_date' => $from,
            'to_date' => $to,
            'website_ids' => array_keys(\Mage::get(StoreManagerInterface::class)->getWebsites()),
            'customer_group_ids' => \Mage::get(GroupCollectionFactory::class)->create()->getAllIds(),
            'coupon_type' => Rule::COUPON_TYPE_SPECIFIC,
            'coupon_code' => $code,
            'simple_action' => $amount === null ? Rule::BY_PERCENT_ACTION : Rule::CART_FIXED_ACTION,
            'discount_amount' => $percent ?? $amount ?? 0,
            'uses_per_coupon' => $uses,
            'uses_per_customer' => $usesPerCustomer,
            // free for every product, so the usual delivery costs nothing; the other way of Magento (for the whole
            // delivery) only offers one more method, and only if it is switched on
            'simple_free_shipping' => $freeShipping ? 1 : 0,
            'stop_rules_processing' => 0,
        ]);
        if ($minimum !== null) {
            $model->getConditions()->setConditions([])->loadArray([
                'type' => Combine::class, 'attribute' => null, 'operator' => null, 'value' => '1', 'aggregator' => 'all',
                'conditions' => [[
                    'type' => Address::class, 'attribute' => 'base_subtotal', 'operator' => '>=', 'value' => $minimum,
                ]],
            ]);
        }
        $model->save();

        return self::findOrFail($code);
    }

    /**
     * With its price rule
     */
    public static function delete(string $code): void
    {
        \Mage::get(RuleFactory::class)->create()->load(self::findOrFail($code)->getRuleId())->delete();
    }
}
