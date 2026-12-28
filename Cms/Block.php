<?php
declare(strict_types=1);

namespace Mage\Cms;

class Block extends Content
{
    protected const MODEL = \Magento\Cms\Model\Block::class;
    protected const COLLECTION = \Magento\Cms\Model\ResourceModel\Block\Collection::class;
}
