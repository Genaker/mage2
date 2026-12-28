<?php
declare(strict_types=1);

namespace Mage\Product;

use Illuminate\Support\Collection;
use Mage\Attribute\Attribute;
use Mage\Support\Shop;
use Magento\Catalog\Api\CategoryLinkManagementInterface;
use Magento\Catalog\Api\Data\ProductLinkInterfaceFactory;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product as ProductModel;
use Magento\Catalog\Model\ProductFactory;
use Magento\ConfigurableProduct\Helper\Product\Options\Factory as OptionsFactory;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Customer\Api\Data\GroupInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Filesystem;

/**
 * Images, prices, categories, links and options of a product. The product is its SKU (text) or its ID (integer).
 */
trait Details
{
    // ---------------------------------------------------------------- images

    /**
     * Product::addImage('cup', '/tmp/cup.jpg'); the file is copied
     *
     * @param string[] $roles image, small_image, thumbnail, swatch_image; [] is only one more picture of the gallery
     */
    public static function addImage(
        int|string $id,
        string $file,
        array $roles = ['image', 'small_image', 'thumbnail'],
        string $label = ''
    ): void {
        if (!is_file($file)) {
            throw new LocalizedException(__('There is no file %1', $file));
        }
        if (!@getimagesize($file)) {
            throw new LocalizedException(__('The file %1 is not an image', $file));
        }
        $product = self::edit($id);
        // Magento takes pictures only from its own folder
        $media = \Mage::get(Filesystem::class)->getDirectoryWrite(DirectoryList::MEDIA);
        $copy = 'tmp/mage/' . bin2hex(random_bytes(8)) . '/' . basename($file);
        $media->writeFile($copy, file_get_contents($file));
        try {
            $product->addImageToMediaGallery($media->getAbsolutePath($copy), $roles ?: null, false, false);
            if ($label !== '') {
                $gallery = $product->getData('media_gallery');
                $gallery['images'][array_key_last($gallery['images'])]['label'] = $label;
                $product->setData('media_gallery', $gallery);
            }
            $product->save();
        } finally {
            $media->delete(dirname($copy));
        }
        self::forget();
    }

    /**
     * @return Collection<int, string> addresses of the pictures
     */
    public static function images(int|string $id): Collection
    {
        $images = self::findOrFail($id)->getMediaGalleryImages();

        return new Collection($images ? array_values($images->getColumnValues('url')) : []);
    }

    public static function removeImages(int|string $id): void
    {
        $product = self::edit($id);
        $gallery = $product->getData('media_gallery') ?: ['images' => []];
        foreach ($gallery['images'] as &$image) {
            $image['removed'] = 1;
        }
        unset($image);
        $product->setData('media_gallery', $gallery)->save();
        self::forget();
    }

    // ---------------------------------------------------------------- prices

    /**
     * Product::specialPrice('cup', 4.5, to: '2027-01-31'); null takes the special price away
     */
    public static function specialPrice(int|string|array $ids, ?float $price, ?string $from = null, ?string $to = null): void
    {
        self::update($ids, [
            'special_price' => $price ?? '',
            'special_from_date' => $price === null ? '' : $from ?? \Mage::now()->format('Y-m-d'),
            'special_to_date' => $price === null ? '' : $to ?? '',
        ]);
    }

    /**
     * Cheaper when somebody takes more: Product::tierPrices('cup', [10 => 4.5, 50 => 4])
     *
     * They replace the old ones of the same customer group.
     *
     * @param array $prices quantity => price
     * @param int|null $group ID of a customer group, everybody by default
     */
    public static function tierPrices(int|string $id, array $prices, ?int $group = null): void
    {
        $group ??= GroupInterface::CUST_GROUP_ALL;
        $product = self::edit($id);
        $rows = array_filter(
            $product->getData('tier_price') ?: [],
            static fn ($row) => (int)$row['cust_group'] !== $group
        );
        foreach ($prices as $qty => $price) {
            $rows[] = ['website_id' => 0, 'cust_group' => $group, 'price_qty' => $qty, 'price' => $price];
        }
        $product->setData('tier_price', array_values($rows))->save();
        self::forget();
    }

    // ---------------------------------------------------------------- categories and links

    /**
     * The product is in these categories and in no others
     *
     * @param int[] $categoryIds
     */
    public static function setCategories(int|string $id, array $categoryIds): void
    {
        \Mage::get(CategoryLinkManagementInterface::class)
            ->assignProductToCategories(self::findOrFail($id)->getSku(), $categoryIds);
        self::forget();
    }

    /**
     * Other products on the page of this one: Product::link('cup', ['plate', 'spoon'], 'upsell')
     *
     * They replace the old ones of the same type, [] takes them away.
     *
     * @param string $type related, upsell or crosssell
     */
    public static function link(int|string $id, array $skus, string $type = 'related'): void
    {
        self::checkLink($type);
        self::toIds($skus);
        $product = self::edit($id);
        $links = array_filter($product->getProductLinks() ?? [], static fn ($link) => $link->getLinkType() !== $type);
        foreach (array_values($skus) as $position => $sku) {
            $links[] = \Mage::get(ProductLinkInterfaceFactory::class)->create()
                ->setSku($product->getSku())->setLinkedProductSku($sku)->setLinkType($type)->setPosition($position + 1);
        }
        $product->setProductLinks(array_values($links));
        self::store($product);
    }

    /**
     * @param string $type related, upsell or crosssell
     * @return Collection<int, string> SKUs
     */
    public static function linked(int|string $id, string $type = 'related'): Collection
    {
        self::checkLink($type);

        return (new Collection(self::findOrFail($id)->getProductLinks() ?? []))
            ->filter(static fn ($link) => $link->getLinkType() === $type)
            ->sortBy(static fn ($link) => (int)$link->getPosition())
            ->map(static fn ($link) => $link->getLinkedProductSku())->values();
    }

    // ---------------------------------------------------------------- products with options

    /**
     * One product from several: Product::createConfigurable(['sku' => 'shirt', 'name' => 'Shirt'], ['size'], ['shirt-s', 'shirt-m'])
     *
     * @param string[] $attributes what a customer chooses; every child has its own value
     * @param array $children SKUs or IDs of simple products
     */
    public static function createConfigurable(array $data, array $attributes, array $children): ProductModel
    {
        $childIds = self::toIds($children);
        if (!$childIds || !$attributes) {
            throw new \InvalidArgumentException('A configurable product needs attributes and children');
        }
        $models = self::query()->whereIn('entity_id', $childIds)->get();
        $options = [];
        foreach (array_values($attributes) as $position => $code) {
            $attribute = Attribute::findOrFail($code);
            $values = [];
            foreach ($models as $child) {
                $value = $child->getData($code) ?? throw new LocalizedException(
                    __('The product %1 has no value of "%2"', $child->getSku(), $code)
                );
                $values[$value] = [
                    'label' => $attribute->getStoreLabel(), 'attribute_id' => $attribute->getId(), 'value_index' => $value,
                ];
            }
            $options[] = [
                'attribute_id' => $attribute->getId(), 'code' => $code, 'label' => $attribute->getStoreLabel(),
                'position' => $position, 'values' => array_values($values),
            ];
        }
        $product = \Mage::get(ProductFactory::class)->create()->setData(self::defaults($data, Configurable::TYPE_CODE));
        $product->setStockData(['use_config_manage_stock' => 1, 'is_in_stock' => 1]);
        $product->getExtensionAttributes()
            ->setConfigurableProductOptions(\Mage::get(OptionsFactory::class)->create($options))
            ->setConfigurableProductLinks($childIds);

        return self::store($product);
    }

    /**
     * @return Collection<int, ProductModel> simple products of a configurable one
     */
    public static function children(int|string $id): Collection
    {
        $product = self::findOrFail($id);

        return new Collection($product->getTypeId() === Configurable::TYPE_CODE
            ? array_values($product->getTypeInstance()->getUsedProducts($product))
            : []);
    }

    /**
     * What a customer can choose: ['color' => ['Black', 'Gray'], 'size' => ['S', 'M']]
     */
    public static function options(int|string $id): array
    {
        $product = self::findOrFail($id);
        $options = [];
        if ($product->getTypeId() === Configurable::TYPE_CODE) {
            foreach ($product->getTypeInstance()->getConfigurableAttributesAsArray($product) as $attribute) {
                $options[$attribute['attribute_code']] = array_column($attribute['values'], 'label');
            }
        }

        return $options;
    }

    // ---------------------------------------------------------------- inside

    /**
     * The product with its values for all stores, so that saving does not copy the ones of the current store
     */
    private static function edit(int|string $id): ProductModel
    {
        $repository = \Mage::get(ProductRepositoryInterface::class);

        return is_int($id) ? $repository->getById($id, true, 0, true) : $repository->get($id, true, 0, true);
    }

    private static function store(ProductModel $product): ProductModel
    {
        $id = (int)Shop::forAllStores(
            static fn () => \Mage::get(ProductRepositoryInterface::class)->save($product)
        )->getId();
        self::forget();

        return self::findOrFail($id);
    }

    private static function forget(): void
    {
        \Mage::get(ProductRepositoryInterface::class)->cleanCache();
    }

    private static function checkLink(string $type): void
    {
        if (!in_array($type, ['related', 'upsell', 'crosssell'], true)) {
            throw new \InvalidArgumentException('The type of the link is related, upsell or crosssell');
        }
    }
}
