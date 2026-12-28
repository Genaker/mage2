<?php
declare(strict_types=1);

namespace Mage\Debug;

use Symfony\Component\VarDumper\VarDumper;

/**
 * Quick looks at values while you write code
 */
trait Dump
{
    public static function dump(mixed ...$values): void
    {
        foreach ($values as $value) {
            VarDumper::dump($value);
        }
    }

    /**
     * Shows the values and stops
     */
    public static function dd(mixed ...$values): never
    {
        self::dump(...$values);
        exit(1);
    }

    public static function d(mixed ...$values): void
    {
        self::dump(...$values);
    }

    /**
     * Where the code came from, a short text for each call: Mage::log(Mage::trace())
     */
    public static function trace(int $limit = 20): array
    {
        $trace = [];
        foreach (array_slice(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 0, $limit) as $call) {
            $file = isset($call['file']) ? str_replace((defined('BP') ? BP : '') . '/', '', $call['file']) : '-';
            $trace[] = sprintf('%s:%s %s%s()', $file, $call['line'] ?? '', ($call['class'] ?? '') . ($call['type'] ?? ''), $call['function']);
        }

        return $trace;
    }

    public static function backtrace(int $limit = 20): void
    {
        self::dump(self::trace($limit));
    }

    /**
     * Shows where the code came from and stops
     */
    public static function btd(int $limit = 20): never
    {
        self::dd(self::trace($limit));
    }
}
