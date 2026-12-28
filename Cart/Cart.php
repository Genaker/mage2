<?php
declare(strict_types=1);

namespace Mage\Cart;

use Illuminate\Support\Collection;
use Magento\Catalog\Model\Product as ProductModel;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\GroupInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\PaymentMethodManagementInterface;
use Magento\Quote\Model\MaskedQuoteIdToQuoteIdInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use Magento\Quote\Model\QuoteFactory;
use Magento\Quote\Model\QuoteManagement;
use Magento\Sales\Model\Order;
use Mage\Product\Product;
use Mage\Support\Shop;

/**
 * A cart, from the first product to the order:
 *
 * Cart::create()->add('cup', 2)->email('anna@example.com')->address([...])
 *     ->shipping('flatrate_flatrate')->payment('checkmo')->order();
 */
class Cart
{
    private function __construct(private readonly Quote $quote, private readonly bool $isOfVisitor = false)
    {
    }

    /**
     * Cart of the visitor
     */
    public static function current(): self
    {
        return new self(\Mage::get(CheckoutSession::class)->getQuote(), true);
    }

    /**
     * A new cart that belongs to nobody, for scripts and tests
     */
    public static function create(int|string|null $store = null): self
    {
        $quote = \Mage::get(QuoteFactory::class)->create();
        $store = \Mage::store($store);
        if (!$store->getId()) {
            $store = \Mage::get(\Magento\Store\Model\StoreManagerInterface::class)->getDefaultStoreView();
        }

        return new self($quote->setStore($store)->setIsActive(true));
    }

    /**
     * @param int|string $id ID (integer) or masked ID (string)
     */
    public static function find(int|string $id): self
    {
        $id = is_string($id) ? self::getQuoteIdFromMaskedHash($id) : $id;
        $quote = \Mage::get(QuoteFactory::class)->create()->loadByIdWithoutStore($id);
        if (!$quote->getId()) {
            throw new NoSuchEntityException(__('There is no cart with the ID %1', $id));
        }

        return new self($quote);
    }

    // ---------------------------------------------------------------- products

    /**
     * add('cup', 2), or add('t-shirt', 1, ['color' => 'Red', 'size' => 'M']) for a product with options
     */
    public function add(int|string|ProductModel $product, float $qty = 1, array $options = []): self
    {
        if (!$product instanceof ProductModel) {
            $product = Product::findOrFail($product);
        }
        // the same product can be in the cart twice with other options, so it is never the shared object
        $product = clone $product;
        $request = ['qty' => $qty] + $options;
        if ($options && !isset($options['super_attribute']) && $product->getTypeId() === Configurable::TYPE_CODE) {
            $request = ['qty' => $qty, 'super_attribute' => $this->readOptions($product, $options)];
        }
        $result = $this->quote->addProduct($product, new DataObject($request));
        if (is_string($result)) {
            throw new LocalizedException(__($result));
        }

        return $this->changed();
    }

    /**
     * Changes the quantity, 0 removes the product
     */
    public function update(string $sku, float $qty): self
    {
        if ($qty <= 0) {
            return $this->remove($sku);
        }
        $this->item($sku)->setQty($qty);

        return $this->changed();
    }

    public function remove(string $sku): self
    {
        $this->quote->deleteItem($this->item($sku));

        return $this->changed();
    }

    public function clear(): self
    {
        $this->quote->removeAllItems();

        return $this->changed();
    }

    /**
     * @return Collection<int, Item> what a customer sees in the cart, without the parts of a configurable product
     */
    public function items(): Collection
    {
        return new Collection(array_values($this->quote->getAllVisibleItems()));
    }

    public function has(string $sku): bool
    {
        return $this->items()->contains(static fn (Item $item) => $item->getSku() === $sku);
    }

    /**
     * Number of pieces
     */
    public function count(): float
    {
        return (float)$this->items()->sum(static fn (Item $item) => (float)$item->getQty());
    }

    public function isEmpty(): bool
    {
        return $this->items()->isEmpty();
    }

    public function subtotal(): float
    {
        return (float)$this->quote->getSubtotal();
    }

    public function total(): float
    {
        return (float)$this->quote->getGrandTotal();
    }

    /**
     * How much the coupon and the price rules take off
     */
    public function discount(): float
    {
        return round((float)$this->quote->getSubtotal() - (float)$this->quote->getSubtotalWithDiscount(), 4);
    }

    public function tax(): float
    {
        return (float)$this->totalsAddress()->getTaxAmount();
    }

    public function shippingPrice(): float
    {
        return (float)$this->totalsAddress()->getShippingAmount();
    }

    /**
     * null removes the coupon
     */
    public function coupon(?string $code): self
    {
        $this->quote->setCouponCode((string)$code);
        $this->changed();
        if ($code !== null && strcasecmp((string)$this->quote->getCouponCode(), $code) !== 0) {
            throw new LocalizedException(__('The coupon "%1" is not valid for this cart', $code));
        }

        return $this;
    }

    // ---------------------------------------------------------------- checkout

    /**
     * The order will belong to this customer
     */
    public function customer(int|string $id): self
    {
        $customer = \Mage\Customer\Customer::findOrFail($id, (int)$this->quote->getStore()->getWebsiteId());
        $this->quote->assignCustomer(\Mage::get(CustomerRepositoryInterface::class)->getById($customer->getId()));

        return $this;
    }

    /**
     * E-mail of a guest
     */
    public function email(string $email): self
    {
        $this->quote->setCustomerEmail($email);
        $this->quote->getBillingAddress()->setEmail($email);
        $this->quote->getShippingAddress()->setEmail($email);

        return $this;
    }

    /**
     * Address for the delivery and the bill:
     * ['firstname', 'lastname', 'street', 'city', 'region' => 'TX', 'postcode', 'country_id' => 'US', 'telephone']
     */
    public function address(array $address): self
    {
        return $this->shippingAddress($address)->billingAddress($address);
    }

    public function shippingAddress(array $address): self
    {
        $this->quote->getShippingAddress()->addData($this->readAddress($address))->setCollectShippingRates(true);

        return $this;
    }

    public function billingAddress(array $address): self
    {
        $this->quote->getBillingAddress()->addData($this->readAddress($address));

        return $this;
    }

    /**
     * @return Collection code => price, for the address of the cart
     */
    public function shippingMethods(): Collection
    {
        $address = $this->quote->getShippingAddress()->setCollectShippingRates(true);
        $this->collectTotals();

        return (new Collection($address->getAllShippingRates()))
            ->reject(static fn ($rate) => (bool)$rate->getErrorMessage())
            ->mapWithKeys(static fn ($rate) => [$rate->getCode() => (float)$rate->getPrice()]);
    }

    /**
     * shipping('flatrate_flatrate')
     */
    public function shipping(string $method): self
    {
        if (!$this->shippingMethods()->has($method)) {
            throw new LocalizedException(__(
                'There is no delivery "%1" for this address. Possible: %2',
                $method,
                $this->shippingMethods()->keys()->implode(', ') ?: '-'
            ));
        }
        $this->quote->getShippingAddress()->setShippingMethod($method);

        // a coupon can make only the chosen delivery free
        return $this->changed();
    }

    /**
     * @return Collection code => name, for this cart
     */
    public function paymentMethods(): Collection
    {
        $this->collectTotals();

        return (new Collection(\Mage::get(PaymentMethodManagementInterface::class)->getList((int)$this->save()->id())))
            ->mapWithKeys(static fn ($method) => [$method->getCode() => (string)$method->getTitle()]);
    }

    /**
     * payment('checkmo'), with the data of the method if it needs some
     */
    public function payment(string $method, array $data = []): self
    {
        $this->collectTotals();
        $this->quote->getPayment()->importData(['method' => $method] + $data);

        return $this;
    }

    /**
     * Makes an order from the cart
     */
    public function order(): Order
    {
        if (!$this->quote->getCustomerId()) {
            $this->quote->setCustomerIsGuest(true)
                ->setCheckoutMethod('guest')
                ->setCustomerGroupId(GroupInterface::NOT_LOGGED_IN_ID)
                ->setCustomerFirstname($this->quote->getBillingAddress()->getFirstname())
                ->setCustomerLastname($this->quote->getBillingAddress()->getLastname());
        }
        $this->save();
        $order = \Mage::get(QuoteManagement::class)->submit($this->quote);
        if (!$order) {
            throw new LocalizedException(__('The cart is empty'));
        }
        if ($this->isOfVisitor) {
            // for the page "Thank you", and the next cart is a new one
            $session = \Mage::get(CheckoutSession::class);
            $session->clearQuote();
            $session->setLastQuoteId($this->quote->getId())
                ->setLastSuccessQuoteId($this->quote->getId())
                ->setLastOrderId($order->getId())
                ->setLastRealOrderId($order->getIncrementId())
                ->setLastOrderStatus($order->getStatus());
        }

        return $order;
    }

    public function save(): self
    {
        $isNew = !$this->quote->getId();
        $this->collectTotals();
        // not the repository: it mixes the products of the saved cart with the ones that are added now
        $this->quote->save();
        if ($isNew && $this->isOfVisitor) {
            \Mage::get(CheckoutSession::class)->setQuoteId($this->quote->getId());
        }

        return $this;
    }

    public function delete(): void
    {
        $this->quote->delete();
        if ($this->isOfVisitor) {
            \Mage::get(CheckoutSession::class)->clearQuote();
        }
    }

    public function id(): ?int
    {
        return $this->quote->getId() ? (int)$this->quote->getId() : null;
    }

    /**
     * Magento's own cart
     */
    public function quote(): Quote
    {
        return $this->quote;
    }

    // ---------------------------------------------------------------- names of version 2

    public static function getById(int|string $id): Quote
    {
        return \Mage::get(CartRepositoryInterface::class)->get(is_string($id) ? self::getQuoteIdFromMaskedHash($id) : $id);
    }

    public static function getQuoteIdFromMaskedHash(string $mask): int
    {
        try {
            return (int)\Mage::get(MaskedQuoteIdToQuoteIdInterface::class)->execute($mask);
        } catch (NoSuchEntityException $e) {
            throw new NoSuchEntityException(__('There is no cart with the ID %1', $mask), $e);
        }
    }

    public static function getCart(int|string|null $id = null): Quote
    {
        return $id === null ? self::current()->quote() : self::getById($id);
    }

    public static function getItems(): array
    {
        return self::current()->items()->all();
    }

    public static function addProducts(int|string|array|ProductModel $products, float $qty = 1): Quote
    {
        $cart = self::current();
        foreach (is_array($products) ? $products : [$products] as $product) {
            $cart->add($product, $qty);
        }

        return $cart->quote();
    }

    /**
     * @return int ID of the order
     */
    public static function placeOrder(int $cartId): int
    {
        return (int)\Mage::get(QuoteManagement::class)->placeOrder($cartId);
    }

    // ---------------------------------------------------------------- inside

    private function collectTotals(): void
    {
        // the totals are counted for the addresses, a new cart gets both of them here
        foreach ([$this->quote->getBillingAddress(), $this->quote->getShippingAddress()] as $address) {
            // the address remembers the products it had before
            $address->unsetData('cached_items_all');
        }
        $this->quote->setTotalsCollectedFlag(false)->collectTotals();
    }

    /**
     * The delivery can have another price after a change
     */
    private function changed(): self
    {
        $this->quote->getShippingAddress()->setCollectShippingRates(true);

        return $this->save();
    }

    private function totalsAddress(): Quote\Address
    {
        return $this->quote->isVirtual() ? $this->quote->getBillingAddress() : $this->quote->getShippingAddress();
    }

    private function item(string $sku): Item
    {
        return $this->items()->first(static fn (Item $item) => $item->getSku() === $sku)
            ?? throw new NoSuchEntityException(__('The cart has no product %1', $sku));
    }

    /**
     * ['color' => 'Red'] or ['color' => 49] to what Magento wants, [93 => 49]
     */
    private function readOptions(ProductModel $product, array $options): array
    {
        $result = [];
        foreach ($product->getTypeInstance()->getConfigurableAttributesAsArray($product) as $attribute) {
            $code = $attribute['attribute_code'];
            $wanted = $options[$code]
                ?? throw new LocalizedException(__('Choose "%1" of the product %2', $code, $product->getSku()));
            foreach ($attribute['values'] as $value) {
                if ((string)$value['value_index'] === (string)$wanted
                    || strcasecmp((string)$value['label'], (string)$wanted) === 0
                ) {
                    $result[$attribute['attribute_id']] = $value['value_index'];
                }
            }
            if (!isset($result[$attribute['attribute_id']])) {
                throw new LocalizedException(__(
                    'The product %1 has no %2 "%3". Possible: %4',
                    $product->getSku(),
                    $code,
                    $wanted,
                    implode(', ', array_column($attribute['values'], 'label'))
                ));
            }
        }

        return $result;
    }

    private function readAddress(array $address): array
    {
        return Shop::address($address) + ['save_in_address_book' => 0];
    }
}
