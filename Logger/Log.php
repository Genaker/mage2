<?php
declare(strict_types=1);

namespace Mage\Logger;

use Monolog\Formatter\LineFormatter;
use Monolog\Handler\StreamHandler;
use Monolog\Logger;
use Psr\Log\LoggerInterface;

/**
 * Mage::log('text'), Mage::log($anything, 'import.log'), Mage::error('text', ['order' => 5])
 *
 * The files are in var/log of the shop, mage-log.log by default.
 */
trait Log
{
    public static string $logFile = 'mage-log.log';
    private static array $loggers = [];

    /**
     * @param mixed $message a text, an array, an object or an exception
     * @param string|array $file name of a file in var/log, or the context: Mage::log('Paid', ['order' => 5])
     * @param array|bool $context version 2 had a switch of the buffer here, it does nothing now
     */
    public static function log(mixed $message, string|array $file = '', array|bool $context = []): void
    {
        $context = is_array($context) ? $context : [];
        if (is_array($file)) {
            [$file, $context] = ['', $file];
        }
        self::logger($file)->info(self::toText($message), $context);
    }

    public static function debug(mixed $message, array $context = []): void
    {
        self::logger()->debug(self::toText($message), $context);
    }

    public static function info(mixed $message, array $context = []): void
    {
        self::logger()->info(self::toText($message), $context);
    }

    public static function warning(mixed $message, array $context = []): void
    {
        self::logger()->warning(self::toText($message), $context);
    }

    public static function error(mixed $message, array $context = []): void
    {
        self::logger()->error(self::toText($message), $context);
    }

    public static function alert(mixed $message, array $context = []): void
    {
        self::logger()->alert(self::toText($message), $context);
    }

    public static function critical(mixed $message, array $context = []): void
    {
        self::logger()->critical(self::toText($message), $context);
    }

    /**
     * A usual logger for one file of var/log, for classes that need one
     */
    public static function logger(string $file = ''): LoggerInterface
    {
        // only a name: the file never leaves var/log
        $file = basename(str_replace('\\', '/', $file)) ?: self::$logFile;
        if (!isset(self::$loggers[$file])) {
            $handler = new StreamHandler(BP . '/var/log/' . $file);
            $handler->setFormatter(new LineFormatter(null, 'Y-m-d H:i:s', true, true));
            self::$loggers[$file] = new Logger('mage', [$handler]);
        }

        return self::$loggers[$file];
    }

    private static function toText(mixed $message): string
    {
        return match (true) {
            is_string($message) => $message,
            $message === null, is_bool($message) => var_export($message, true),
            is_scalar($message), $message instanceof \Stringable => (string)$message,
            // the data of a model without the services inside, which are megabytes of text
            $message instanceof \Magento\Framework\DataObject => get_class($message) . ' '
                . print_r(array_filter($message->getData(), static fn ($value) => !is_object($value)), true),
            default => print_r($message, true),
        };
    }
}
