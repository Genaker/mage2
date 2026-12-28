<?php
declare(strict_types=1);

namespace Mage\Attribute;

use Illuminate\Support\Collection;
use Magento\Catalog\Model\Product;
use Magento\Eav\Api\AttributeOptionManagementInterface;
use Magento\Eav\Api\Data\AttributeOptionInterfaceFactory;
use Magento\Eav\Model\Config;
use Magento\Eav\Model\Entity\Attribute\AbstractAttribute;
use Magento\Eav\Model\Entity\Attribute\Backend\ArrayBackend;
use Magento\Eav\Model\Entity\Attribute\ScopedAttributeInterface;
use Magento\Eav\Model\Entity\Attribute\Source\Boolean;
use Magento\Eav\Model\Entity\Attribute\Source\Table;
use Magento\Eav\Setup\EavSetupFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Setup\ModuleDataSetupInterface;

/**
 * Attributes like color or size, and the values of their lists.
 *
 * $entity is catalog_product by default; catalog_category, customer and customer_address are the others.
 */
class Attribute
{
    private const TYPES = [
        'text' => ['type' => 'varchar'],
        'textarea' => ['type' => 'text'],
        'select' => ['type' => 'int', 'source' => Table::class],
        'multiselect' => ['type' => 'varchar', 'backend' => ArrayBackend::class, 'source' => Table::class],
        'boolean' => ['type' => 'int', 'source' => Boolean::class],
        'price' => ['type' => 'decimal', 'backend' => \Magento\Catalog\Model\Product\Attribute\Backend\Price::class],
        'date' => ['type' => 'datetime', 'backend' => \Magento\Eav\Model\Entity\Attribute\Backend\Datetime::class],
    ];

    public static function find(string $code, string $entity = Product::ENTITY): ?AbstractAttribute
    {
        $attribute = \Mage::get(Config::class)->getAttribute($entity, $code);

        return $attribute && $attribute->getId() ? $attribute : null;
    }

    public static function findOrFail(string $code, string $entity = Product::ENTITY): AbstractAttribute
    {
        return self::find($code, $entity)
            ?? throw new NoSuchEntityException(__('There is no attribute "%1"', $code));
    }

    /**
     * An attribute of products: Attribute::create('material', 'select', 'Material', ['Wood', 'Steel'])
     *
     * @param string $input text, textarea, select, multiselect, boolean, price or date
     * @param string[] $options values of the list
     * @param array $data other properties, the names are the ones of Magento's EavSetup::addAttribute()
     */
    public static function create(
        string $code,
        string $input = 'text',
        ?string $label = null,
        array $options = [],
        array $data = []
    ): AbstractAttribute {
        $type = self::TYPES[$input]
            ?? throw new \InvalidArgumentException('The input is one of: ' . implode(', ', array_keys(self::TYPES)));
        if (self::find($code)) {
            throw new LocalizedException(__('The attribute "%1" is there already', $code));
        }
        self::setup()->addAttribute(Product::ENTITY, $code, $data + $type + [
            'input' => $input,
            'label' => $label ?? ucfirst(str_replace('_', ' ', $code)),
            'required' => false,
            'user_defined' => true,
            'global' => ScopedAttributeInterface::SCOPE_GLOBAL,
            'group' => 'General',
            'visible_on_front' => true,
            'used_in_product_listing' => true,
            'option' => ['values' => array_values($options)],
        ]);
        self::forget();

        return self::findOrFail($code);
    }

    public static function delete(string $code, string $entity = Product::ENTITY): void
    {
        if (!self::findOrFail($code, $entity)->getIsUserDefined()) {
            throw new LocalizedException(__('Magento needs the attribute "%1"', $code));
        }
        self::setup()->removeAttribute($entity, $code);
        self::forget();
    }

    /**
     * @return Collection<int|string, string> value => label
     */
    public static function options(string $code, string $entity = Product::ENTITY): Collection
    {
        $attribute = self::findOrFail($code, $entity);
        if (!$attribute->usesSource()) {
            return new Collection();
        }

        return (new Collection($attribute->getSource()->getAllOptions(false)))
            ->reject(static fn ($option) => is_array($option['value']))
            ->mapWithKeys(static fn ($option) => [$option['value'] => (string)$option['label']]);
    }

    /**
     * The value with this label, null when there is none: Attribute::optionId('color', 'Red')
     */
    public static function optionId(string $code, string $label, string $entity = Product::ENTITY): ?int
    {
        $id = self::options($code, $entity)
            ->search(static fn (string $option) => mb_strtolower($option) === mb_strtolower($label));

        return $id === false ? null : (int)$id;
    }

    /**
     * Adds a value to the list; one that is there already is not added again
     *
     * @return int its ID
     */
    public static function addOption(string $code, string $label, string $entity = Product::ENTITY): int
    {
        $id = self::optionId($code, $label, $entity);
        if ($id !== null) {
            return $id;
        }
        \Mage::get(AttributeOptionManagementInterface::class)->add(
            $entity,
            $code,
            \Mage::get(AttributeOptionInterfaceFactory::class)->create()->setLabel($label)->setSortOrder(0)
        );
        self::forget();

        return self::optionId($code, $label, $entity)
            ?? throw new LocalizedException(__('"%1" is not added to "%2"', $label, $code));
    }

    private static function setup(): \Magento\Eav\Setup\EavSetup
    {
        return \Mage::get(EavSetupFactory::class)->create(['setup' => \Mage::get(ModuleDataSetupInterface::class)]);
    }

    private static function forget(): void
    {
        \Mage::get(Config::class)->clear();
    }
}
