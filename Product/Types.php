<?php
declare(strict_types=1);

namespace Mage\Product;

use Illuminate\Support\Collection;
use Magento\Bundle\Api\Data\LinkInterfaceFactory;
use Magento\Bundle\Api\Data\OptionInterfaceFactory;
use Magento\Bundle\Model\Product\Type as Bundle;
use Magento\Catalog\Api\Data\ProductCustomOptionInterfaceFactory;
use Magento\Catalog\Api\Data\ProductLinkInterfaceFactory;
use Magento\Catalog\Model\Product as ProductModel;
use Magento\Catalog\Model\ProductFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\GroupedProduct\Model\Product\Type\Grouped;

/**
 * Grouped and bundle products, and options that a customer fills in
 */
trait Types
{
    /**
     * Several products on one page: Product::createGrouped(['sku' => 'set', 'name' => 'Set'], ['cup' => 2, 'plate' => 1])
     *
     * @param array $children SKU => quantity that is offered, or only SKUs
     */
    public static function createGrouped(array $data, array $children): ProductModel
    {
        $children = self::quantities($children);
        $product = \Mage::get(ProductFactory::class)->create()->setData(self::defaults($data, Grouped::TYPE_CODE));
        $product->setStockData(['use_config_manage_stock' => 1, 'is_in_stock' => 1]);
        $links = [];
        foreach ($children as $sku => $qty) {
            $link = \Mage::get(ProductLinkInterfaceFactory::class)->create()
                ->setSku($product->getSku())->setLinkedProductSku((string)$sku)
                ->setLinkedProductType(self::findOrFail((string)$sku)->getTypeId())
                ->setLinkType('associated')->setPosition(count($links) + 1);
            $link->getExtensionAttributes()->setQty($qty);
            $links[] = $link;
        }
        $product->setProductLinks($links);

        return self::store($product);
    }

    /**
     * A set that a customer puts together:
     * Product::createBundle(['sku' => 'kit', 'name' => 'Kit'], ['Ball' => ['ball-s', 'ball-m'], 'Strap' => ['strap' => 2]])
     *
     * The price is the sum of the chosen products; with 'price' in the data it is always this price.
     *
     * @param array $options title => products to choose from: SKU => quantity, or only SKUs
     */
    public static function createBundle(array $data, array $options): ProductModel
    {
        if (!$options) {
            throw new \InvalidArgumentException('A bundle needs options');
        }
        $isFixed = isset($data['price']);
        $product = \Mage::get(ProductFactory::class)->create()->setData(self::defaults($data, Bundle::TYPE_CODE) + [
            'price_type' => $isFixed ? 1 : 0, 'price_view' => 0, 'sku_type' => 1, 'weight_type' => 0,
            'shipment_type' => 0,
        ]);
        $product->setStockData(['use_config_manage_stock' => 1, 'is_in_stock' => 1]);
        $rows = [];
        foreach ($options as $title => $children) {
            $links = [];
            foreach (self::quantities((array)$children) as $sku => $qty) {
                $links[] = \Mage::get(LinkInterfaceFactory::class)->create()
                    ->setSku((string)$sku)->setQty($qty)->setPosition(count($links) + 1)
                    ->setIsDefault(!$links)->setPrice(0)->setPriceType(0)->setCanChangeQuantity(0);
            }
            $rows[] = \Mage::get(OptionInterfaceFactory::class)->create()
                ->setTitle((string)$title)->setType('select')->setRequired(true)->setPosition(count($rows) + 1)
                ->setSku($product->getSku())->setProductLinks($links);
        }
        $product->getExtensionAttributes()->setBundleProductOptions($rows);

        return self::store($product);
    }

    /**
     * What a customer fills in or chooses:
     * Product::addOption('cup', 'Text on the cup', price: 5) or
     * Product::addOption('cup', 'Paper', values: ['Simple' => 0, 'Gift' => 3])
     *
     * @param array $values name => how much it adds to the price; with them it is a list
     * @param string|null $type field, area, date, checkbox, radio, multiple...; field or drop_down if it is not given
     */
    public static function addOption(
        int|string $id,
        string $title,
        float $price = 0,
        array $values = [],
        bool $required = false,
        ?string $type = null,
        ?int $maxLength = null
    ): void {
        $product = self::edit($id);
        $option = \Mage::get(ProductCustomOptionInterfaceFactory::class)->create()
            ->setProductSku($product->getSku())->setTitle($title)
            ->setType($type ?? ($values ? 'drop_down' : 'field'))->setIsRequire($required)
            ->setSortOrder(count($product->getOptions() ?? []) + 1);
        if ($values) {
            $rows = [];
            foreach ($values as $name => $extra) {
                $rows[] = ['title' => (string)$name, 'price' => $extra, 'price_type' => 'fixed', 'sort_order' => count($rows) + 1];
            }
            $option->setData('values', $rows);
        } else {
            $option->setPrice($price)->setPriceType('fixed')->setMaxCharacters($maxLength);
        }
        self::saveOptions($product, [...array_values($product->getOptions() ?? []), $option]);
    }

    public static function removeOption(int|string $id, string $title): void
    {
        $product = self::edit($id);
        $options = array_values($product->getOptions() ?? []);
        $left = array_values(array_filter($options, static fn ($option) => $option->getTitle() !== $title));
        if (count($left) === count($options)) {
            throw new LocalizedException(__('The product %1 has no option "%2"', $id, $title));
        }
        self::saveOptions($product, $left);
    }

    /**
     * @return Collection<int, \Magento\Catalog\Model\Product\Option>
     */
    public static function customOptions(int|string $id): Collection
    {
        return new Collection(array_values(self::findOrFail($id)->getOptions() ?? []));
    }

    /**
     * With the product: Magento's service for one option does not tell the product that it has options now,
     * and a cart would not ask for them
     */
    private static function saveOptions(ProductModel $product, array $options): void
    {
        $product->setOptions($options)->setCanSaveCustomOptions(true);
        $product->setHasOptions((bool)$options);
        self::store($product);
    }

    /**
     * ['cup', 'plate' => 2] to ['cup' => 1, 'plate' => 2]
     */
    private static function quantities(array $children): array
    {
        $result = [];
        foreach ($children as $sku => $qty) {
            is_int($sku) && is_string($qty) ? $result[$qty] = 1.0 : $result[$sku] = (float)$qty;
        }
        if (!$result) {
            throw new \InvalidArgumentException('Give the products of the set');
        }
        self::toIds(array_map('strval', array_keys($result)));

        return $result;
    }
}
