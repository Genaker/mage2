<?php
/**
 * Product management class
 * 
 * Provides simplified access to Magento product operations with
 * performance monitoring for single product loads.
 * 
 * @category   Mage
 * @package    Mage_Product
 * @author     Mage Development Team
 * @copyright  Copyright © All rights reserved.
 * @license    GPL-3.0
 * @since      1.0.0
 */

namespace Mage\Product;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\FilterBuilder;

/**
 * Product Class
 * 
 * Provides methods for retrieving products with built-in performance
 * warnings when loading too many single products.
 * 
 * @package Mage\Product
 * @since   1.0.0
 */
class Product
{
    /**
     * Counter for single product loads
     * 
     * @var int
     */
    public static $counter = 0;
    
    /**
     * Cached product repository instance
     * 
     * @var ProductRepositoryInterface|null
     */
    public static $repository = null;
    
    /**
     * Warning threshold for single product loads
     * 
     * @var int
     */
    public static $warningLimit = 5;
    
    /**
     * Get product by ID
     * 
     * Retrieves a product by its entity ID. Triggers a warning if called
     * more than $warningLimit times to encourage batch loading.
     * 
     * @param int $productId The product entity ID
     * 
     * @return \Magento\Catalog\Api\Data\ProductInterface The product object
     * 
     * @example
     * ```php
     * $product = Product::getById(123);
     * ```
     */
    public static function getById($productId){
        if (self::$counter > self::$warningLimit){
            trigger_error("You are loading single product too many times. Use Collection load instead ", E_USER_WARNING);
        }
        static::$counter++;
        if (!static::$repository){
            static::$repository = \Mage::get(ProductRepositoryInterface::class);     
        }
        return static::$repository->getById($productId);
    }

    /**
     * Get product by SKU
     * 
     * Retrieves a product by its SKU. Can also accept an array of SKUs
     * to load multiple products using filters. Triggers a warning if called
     * more than $warningLimit times to encourage batch loading.
     * 
     * @param string|array $productSku The product SKU or array of SKUs
     * 
     * @return \Magento\Catalog\Api\Data\ProductInterface|\Magento\Catalog\Api\Data\ProductInterface[] 
     *         Single product or array of products
     * 
     * @example
     * ```php
     * // Get single product
     * $product = Product::getBySku('ABC-123');
     * 
     * // Get multiple products
     * $products = Product::getBySku(['ABC-123', 'DEF-456']);
     * ```
     */
    public static function getBySku($productSku){
        if (self::$counter > self::$warningLimit){
            trigger_error("You are loading single product too many times. Use Collection load instead ", E_USER_WARNING);
        }
        static::$counter++;
        if (!static::$repository){
            static::$repository = \Mage::get(ProductRepositoryInterface::class);     
        }
        if (is_array($productSku)){
            return self::getbyFilter(['sku' => $productSku]);
        }
        return static::$repository->get($productSku);
    }

    /**
     * Get products by filter criteria
     * 
     * Retrieves products using custom filter criteria. Supports both
     * simple key-value filters and advanced SearchCriteria objects.
     * 
     * @param array $filters Array of filters ['field' => 'value'] or ['field' => ['operation' => 'value']]
     * @param SearchCriteriaInterface|null $searchCriteria Optional pre-built search criteria
     * @param FilterBuilder|null $searchFilters Optional filter builder
     * 
     * @return \Magento\Catalog\Api\Data\ProductInterface[] Array of products
     * 
     * @throws \Exception If filters are empty and searchCriteria is null
     * 
     * @example
     * ```php
     * // Simple filter
     * $products = Product::getByFilter(['sku' => ['ABC-123', 'DEF-456']]);
     * 
     * // Advanced filter with operation
     * $products = Product::getByFilter([
     *     'price' => ['gteq' => 10.00],
     *     'status' => 1
     * ]);
     * ```
     */
    public static function getByFilter($filters = [], SearchCriteriaInterface $searchCriteria = null, FilterBuilder $searchFilters = null){
        if (empty($filters) && $searchCriteria === null){
            throw new \Exception("Filters are empty");
        }
        if ($searchCriteria === null){
            $filterBuilder = \Mage::get(FilterBuilder::class);
            $searchCriteriaBuilder = \Mage::get(SearchCriteriaBuilder::class);
            $searchCriteria = \Mage::get(SearchCriteriaInterface::class);

            if (!isset($searchFilters)){
            $searchFilters = [];
            
            foreach ($filters as $filterKey => $filterValue){

                $operation = 'in';
                //if associated array
                if (!isset($filterValue[0])){
                    $operation = key($filterValue);
                    $filterValue = value($filterValue);
                }

                $searchFilters[] = $filterBuilder
                ->setField($filterKey)
                ->setConditionType($operation)
                ->setValue($filterValue)
                ->create();
            }
        }

            $searchCriteria = $searchCriteriaBuilder->addFilters($searchFilters)->create();
        }
        if (!static::$repository){
            static::$repository = \Mage::get(ProductRepositoryInterface::class);     
        }
        return static::$repository->getList($searchCriteria)->getItems();
    }
}   