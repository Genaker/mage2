<?php

namespace Mage;

use Magento\Framework\App\RequestInterface;

class Request
{
    public static function getRequest(): RequestInterface
    {
        return \Mage::request();
    }
}
