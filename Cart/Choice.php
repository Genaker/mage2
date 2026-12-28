<?php
declare(strict_types=1);

namespace Mage\Cart;

use Magento\Bundle\Model\Product\Type as Bundle;
use Magento\Catalog\Model\Product as ProductModel;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\Exception\LocalizedException;
use Magento\GroupedProduct\Model\Product\Type\Grouped;

/**
 * What a customer has chosen, by names, to the numbers that Magento wants
 */
trait Choice
{
    /** Names of Magento's own form; a choice with them is passed as it is */
    private const FORM = ['super_attribute', 'super_group', 'bundle_option', 'options', 'links'];

    private function request(ProductModel $product, float $qty, array $choice): array
    {
        $request = ['qty' => $qty];
        if (array_intersect(self::FORM, array_keys($choice))) {
            return $request + $choice;
        }
        foreach ($product->getOptions() ?? [] as $option) {
            if (array_key_exists($option->getTitle(), $choice)) {
                $request['options'][$option->getId()] = $this->readCustomOption($option, $choice[$option->getTitle()]);
                unset($choice[$option->getTitle()]);
            }
        }
        if (!$choice) {
            return $request;
        }

        return $request + match ($product->getTypeId()) {
            Configurable::TYPE_CODE => ['super_attribute' => $this->readOptions($product, $choice)],
            Bundle::TYPE_CODE => $this->readBundle($product, $choice),
            Grouped::TYPE_CODE => ['super_group' => $this->readGroup($product, $choice)],
            default => $choice,
        };
    }

    private function readCustomOption($option, mixed $wanted): mixed
    {
        if (!$option->getValues()) {
            return $wanted;
        }
        $ids = [];
        foreach ((array)$wanted as $name) {
            foreach ($option->getValues() as $value) {
                if (strcasecmp((string)$value->getTitle(), (string)$name) === 0) {
                    $ids[] = $value->getOptionTypeId();
                    continue 2;
                }
            }
            throw new LocalizedException(__('The option "%1" has no "%2"', $option->getTitle(), $name));
        }

        return in_array($option->getType(), ['checkbox', 'multiple'], true) ? $ids : $ids[0];
    }

    /**
     * ['Ball' => 'ball-m', 'Strap' => ['strap-a', 'strap-b']]
     */
    private function readBundle(ProductModel $product, array $choice): array
    {
        $type = $product->getTypeInstance();
        $selections = $type->getSelectionsCollection($type->getOptionsIds($product), $product);
        $result = [];
        foreach ($type->getOptionsCollection($product) as $option) {
            $title = (string)($option->getTitle() ?: $option->getDefaultTitle());
            if (!array_key_exists($title, $choice)) {
                continue;
            }
            $ids = [];
            foreach ((array)$choice[$title] as $sku) {
                $selection = $selections->getItemsByColumnValue('sku', $sku);
                $selection = array_filter($selection, static fn ($item) => $item->getOptionId() == $option->getId());
                $ids[] = $selection
                    ? reset($selection)->getSelectionId()
                    : throw new LocalizedException(__('The option "%1" has no product %2', $title, $sku));
            }
            $result[$option->getId()] = in_array($option->getType(), ['checkbox', 'multi'], true) ? $ids : $ids[0];
            unset($choice[$title]);
        }
        if ($choice) {
            throw new LocalizedException(
                __('The product %1 has no option "%2"', $product->getSku(), implode(', ', array_keys($choice)))
            );
        }

        return ['bundle_option' => $result];
    }

    /**
     * ['cup' => 2, 'plate' => 1]
     */
    private function readGroup(ProductModel $product, array $choice): array
    {
        $result = [];
        foreach ($product->getTypeInstance()->getAssociatedProducts($product) as $child) {
            $result[$child->getId()] = $choice[$child->getSku()] ?? 0;
            unset($choice[$child->getSku()]);
        }
        if ($choice) {
            throw new LocalizedException(
                __('The product %1 has no product %2', $product->getSku(), implode(', ', array_keys($choice)))
            );
        }

        return $result;
    }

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
}
