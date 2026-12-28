<?php
declare(strict_types=1);

namespace Mage\Core;

/**
 * Values that live until the end of the request
 */
trait Registry
{
    private static array $registry = [];

    public static function rset(string $key, mixed $value): mixed
    {
        return self::$registry[$key] = $value;
    }

    /**
     * @param bool $exception false gives false for a key that is not there
     */
    public static function rget(string $key, bool $exception = true): mixed
    {
        if (!array_key_exists($key, self::$registry)) {
            return $exception ? throw new \OutOfBoundsException("No such key ($key) in the registry") : false;
        }

        return self::$registry[$key];
    }

    public static function rhas(string $key): bool
    {
        return array_key_exists($key, self::$registry);
    }

    public static function rdel(string $key, bool $exception = true): bool
    {
        self::rget($key, $exception);
        $isFound = self::rhas($key);
        unset(self::$registry[$key]);

        return $isFound;
    }
}
