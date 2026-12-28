<?php
declare(strict_types=1);

namespace Mage\Review;

use Mage\Product\Product;
use Mage\Support\Query;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Review\Model\RatingFactory;
use Magento\Review\Model\ResourceModel\Rating\CollectionFactory as RatingCollectionFactory;
use Magento\Review\Model\ResourceModel\Review\Collection;
use Magento\Review\Model\Review as ReviewModel;
use Magento\Review\Model\ReviewFactory;
use Magento\Store\Model\Store;

class Review
{
    public static function query(): Query
    {
        return new Query(\Mage::create(Collection::class));
    }

    /**
     * Reviews of a product (SKU or ID) that visitors see
     */
    public static function of(int|string $product): Query
    {
        return self::query()
            ->where('main_table.entity_pk_value', '=', (int)Product::findOrFail($product)->getId())
            ->where('main_table.status_id', '=', ReviewModel::STATUS_APPROVED);
    }

    /**
     * Review::create('24-MB01', ['nickname' => 'Anna', 'title' => 'Good', 'detail' => 'I like it', 'stars' => 5])
     *
     * It waits for the approval, unless $approved is true.
     */
    public static function create(int|string $product, array $data, bool $approved = false): ReviewModel
    {
        $productId = (int)Product::findOrFail($product)->getId();
        $stars = isset($data['stars']) ? (int)$data['stars'] : null;
        if ($stars !== null && ($stars < 1 || $stars > 5)) {
            throw new \InvalidArgumentException('Stars are from 1 to 5');
        }
        unset($data['stars']);
        $store = (int)\Mage::store()->getId()
            ?: (int)\Mage::get(\Magento\Store\Model\StoreManagerInterface::class)->getDefaultStoreView()->getId();
        $review = \Mage::get(ReviewFactory::class)->create()->setData($data + ['title' => '', 'customer_id' => null]);
        $errors = $review->validate();
        if (is_array($errors)) {
            throw new \Magento\Framework\Exception\LocalizedException($errors[0]);
        }
        $review->setEntityId($review->getEntityIdByCode(ReviewModel::ENTITY_PRODUCT_CODE))
            ->setEntityPkValue($productId)
            ->setStatusId($approved ? ReviewModel::STATUS_APPROVED : ReviewModel::STATUS_PENDING)
            ->setStoreId($store)->setStores([Store::DEFAULT_STORE_ID, $store])
            ->save();
        if ($stars !== null) {
            self::rate($review, $productId, $stars, $store);
        }
        $review->aggregate();

        return $review;
    }

    public static function approve(int $id): ReviewModel
    {
        return self::setStatus($id, ReviewModel::STATUS_APPROVED);
    }

    public static function reject(int $id): ReviewModel
    {
        return self::setStatus($id, ReviewModel::STATUS_NOT_APPROVED);
    }

    public static function delete(int $id): void
    {
        \Mage\Support\Shop::secure(static fn () => self::load($id)->delete());
    }

    private static function setStatus(int $id, int $status): ReviewModel
    {
        $review = self::load($id);
        $review->setStatusId($status)->save();
        $review->aggregate();

        return $review;
    }

    private static function load(int $id): ReviewModel
    {
        $review = \Mage::get(ReviewFactory::class)->create()->load($id);

        return $review->getId() ? $review : throw new NoSuchEntityException(__('There is no review with the ID %1', $id));
    }

    private static function rate(ReviewModel $review, int $productId, int $stars, int $store): void
    {
        $ratings = \Mage::get(RatingCollectionFactory::class)->create()
            ->addEntityFilter('product')->setStoreFilter($store)->setActiveFilter(true);
        foreach ($ratings as $rating) {
            foreach ($rating->getOptions() as $option) {
                if ((int)$option->getValue() === $stars) {
                    \Mage::get(RatingFactory::class)->create()->setRatingId($rating->getId())
                        ->setReviewId($review->getId())->setCustomerId($review->getCustomerId())
                        ->addOptionVote($option->getId(), $productId);
                }
            }
        }
    }
}
