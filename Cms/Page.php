<?php
declare(strict_types=1);

namespace Mage\Cms;

class Page extends Content
{
    protected const MODEL = \Magento\Cms\Model\Page::class;
    protected const COLLECTION = \Magento\Cms\Model\ResourceModel\Page\Collection::class;
    protected const DEFAULTS = ['page_layout' => '1column', 'content_heading' => ''];
}
