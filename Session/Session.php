<?php
declare(strict_types=1);

namespace Mage\Session;

use Magento\Framework\Session\Generic;

/**
 * Data of the visitor until the browser is closed: Mage::session()->put('color', 'red'), Mage::session('color')
 */
class Session
{
    private const KEY = 'mage';

    public static function all(): array
    {
        return self::session()->getData(self::KEY) ?: [];
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return self::all()[$key] ?? $default;
    }

    public static function has(string $key): bool
    {
        return isset(self::all()[$key]);
    }

    public static function put(string $key, mixed $value): void
    {
        self::session()->setData(self::KEY, [$key => $value] + self::all());
    }

    /**
     * The value, and it is not in the session any more
     */
    public static function pull(string $key, mixed $default = null): mixed
    {
        $value = self::get($key, $default);
        self::forget($key);

        return $value;
    }

    public static function forget(string $key): void
    {
        self::session()->setData(self::KEY, array_diff_key(self::all(), [$key => true]));
    }

    /**
     * Only what was put here; the login and the cart stay
     */
    public static function flush(): void
    {
        self::session()->unsetData(self::KEY);
    }

    private static function session(): Generic
    {
        return \Mage::get(Generic::class);
    }
}
