<?php
declare(strict_types=1);

namespace Mage\Cms;

use Mage\Support\Query;
use Magento\Cms\Model\Template\FilterProvider;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Model\AbstractModel;

/**
 * What pages and blocks have in common. A text is always an identifier ("about-us") and an integer is always an ID.
 */
abstract class Content
{
    protected const MODEL = '';
    protected const COLLECTION = '';
    protected const DEFAULTS = [];

    public static function query(): Query
    {
        return new Query(\Mage::create(static::COLLECTION));
    }

    public static function where(string|array $field, mixed ...$condition): Query
    {
        return self::query()->where($field, ...$condition);
    }

    /**
     * By the identifier it is the one of the current store, if there are several
     */
    public static function find(int|string $id): ?AbstractModel
    {
        if (is_string($id)) {
            $model = \Mage::create(static::MODEL)->setStoreId((int)\Mage::store()->getId())->load($id, 'identifier');
            if ($model->getId()) {
                return $model;
            }
        }
        $model = \Mage::create(static::MODEL)->load($id, is_string($id) ? 'identifier' : null);

        return $model->getId() ? $model : null;
    }

    public static function findOrFail(int|string $id): AbstractModel
    {
        return static::find($id) ?? throw new NoSuchEntityException(__('"%1" is not found', $id));
    }

    /**
     * create(['identifier' => 'about-us', 'title' => 'About us', 'content' => '<p>...</p>']), for all stores by default
     */
    public static function create(array $data): AbstractModel
    {
        $model = \Mage::create(static::MODEL)->setData($data + static::DEFAULTS + ['is_active' => 1, 'stores' => [0]]);
        $model->save();

        return static::findOrFail((int)$model->getId());
    }

    public static function update(int|string $id, array $data): AbstractModel
    {
        $model = static::findOrFail($id);
        $model->addData($data)->save();

        return static::findOrFail((int)$model->getId());
    }

    public static function delete(int|string $id): void
    {
        static::findOrFail($id)->delete();
    }

    /**
     * The content as visitors see it: {{media url="..."}}, widgets and variables are replaced
     */
    public static function html(int|string $id): string
    {
        return \Mage::get(FilterProvider::class)->getPageFilter()
            ->setStoreId((int)\Mage::store()->getId())->filter((string)static::findOrFail($id)->getContent());
    }
}
