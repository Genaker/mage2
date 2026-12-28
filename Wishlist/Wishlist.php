<?php
declare(strict_types=1);

namespace Mage\Wishlist;

use Illuminate\Support\Collection;
use Mage\Customer\Customer;
use Mage\Product\Product;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Wishlist\Model\Item;
use Magento\Wishlist\Model\Wishlist as WishlistModel;
use Magento\Wishlist\Model\WishlistFactory;

/**
 * Wish list of a customer: Wishlist::of('anna@example.com')->add('24-MB01')
 */
class Wishlist
{
    private function __construct(private readonly int $customerId, private WishlistModel $wishlist)
    {
    }

    /**
     * @param int|string $customer ID or e-mail
     */
    public static function of(int|string $customer): self
    {
        $id = (int)Customer::findOrFail($customer)->getId();

        return new self($id, self::load($id));
    }

    public function add(int|string $product, float $qty = 1): self
    {
        $result = $this->wishlist->addNewItem(Product::findOrFail($product), ['qty' => $qty]);
        if (is_string($result)) {
            throw new LocalizedException(__($result));
        }
        $this->wishlist->save();
        $this->wishlist = self::load($this->customerId);

        return $this;
    }

    public function remove(int|string $product): self
    {
        $item = $this->item($product)
            ?? throw new NoSuchEntityException(__('The wish list has no product %1', $product));
        $item->delete();
        $this->wishlist = self::load($this->customerId);

        return $this;
    }

    public function has(int|string $product): bool
    {
        return $this->item($product) !== null;
    }

    /**
     * @return Collection<int, Item>
     */
    public function items(): Collection
    {
        return new Collection(array_values($this->wishlist->getItemCollection()->getItems()));
    }

    /**
     * Magento's own wish list
     */
    public function model(): WishlistModel
    {
        return $this->wishlist;
    }

    private function item(int|string $product): ?Item
    {
        $id = (int)(Product::find($product)?->getId() ?? 0);

        return $this->items()->first(static fn (Item $item) => (int)$item->getProductId() === $id);
    }

    private static function load(int $customerId): WishlistModel
    {
        return \Mage::get(WishlistFactory::class)->create()->loadByCustomerId($customerId, true);
    }
}
