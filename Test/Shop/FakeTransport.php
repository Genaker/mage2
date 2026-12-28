<?php
declare(strict_types=1);

namespace Mage\Test\Shop;

use Magento\Framework\Mail\EmailMessageInterface;
use Magento\Framework\Mail\TransportInterface;

/**
 * Keeps the e-mails instead of sending them
 */
class FakeTransport implements TransportInterface
{
    /** @var EmailMessageInterface[] */
    public static array $sent = [];

    public function __construct(private readonly EmailMessageInterface $message)
    {
    }

    public function sendMessage()
    {
        self::$sent[] = $this->message;
    }

    public function getMessage()
    {
        return $this->message;
    }
}
