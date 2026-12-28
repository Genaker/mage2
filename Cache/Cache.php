<?php
declare(strict_types=1);

namespace Mage\Cache;

use Magento\Framework\App\CacheInterface;

/**
 * Magento's cache with the methods of Laravel. Values can be texts, numbers, true, false and arrays of them.
 */
class Cache
{
    /** Marks a value of put(); another text in the cache is given back as it is */
    private const MARK = 'mage:';

    public static function get(string $key, mixed $default = null): mixed
    {
        [$isFound, $value] = self::read($key);

        return $isFound ? $value : ($default instanceof \Closure ? $default() : $default);
    }

    public static function has(string $key): bool
    {
        return self::read($key)[0];
    }

    /**
     * @param int|null $seconds null keeps it until the cache is cleaned
     * @param string[] $tags for flush() and for Magento itself, for example ["cat_p_12"]
     */
    public static function put(string $key, mixed $value, ?int $seconds = null, array $tags = []): bool
    {
        if (is_object($value) && !$value instanceof \JsonSerializable) {
            throw new \InvalidArgumentException('An object can not be in the cache, give an array');
        }
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

        return (bool)self::getInstance()->save(self::MARK . json_encode($value, $flags), $key, $tags, $seconds);
    }

    public static function forever(string $key, mixed $value, array $tags = []): bool
    {
        return self::put($key, $value, null, $tags);
    }

    /**
     * The value from the cache, or the result of the function, which is then in the cache
     */
    public static function remember(string $key, ?int $seconds, callable $callback, array $tags = []): mixed
    {
        [$isFound, $value] = self::read($key);
        if (!$isFound) {
            $value = $callback();
            self::put($key, $value, $seconds, $tags);
        }

        return $value;
    }

    /**
     * Gives the value and removes it
     */
    public static function pull(string $key, mixed $default = null): mixed
    {
        $value = self::get($key, $default);
        self::forget($key);

        return $value;
    }

    public static function forget(string $key): bool
    {
        return (bool)self::getInstance()->remove($key);
    }

    /**
     * Removes everything with one of the tags
     */
    public static function flush(string|array $tags): bool
    {
        if (!$tags) {
            throw new \InvalidArgumentException('Give a tag. For the whole cache there is bin/magento cache:flush');
        }

        return (bool)self::getInstance()->clean((array)$tags);
    }

    public static function getInstance(): CacheInterface
    {
        return \Mage::get(CacheInterface::class);
    }

    // ---------------------------------------------------------------- names of version 2

    public static function save(string $value, string $key, array $tags = [], ?int $ttl = 3600): bool
    {
        return (bool)self::getInstance()->save($value, $key, $tags, $ttl);
    }

    public static function set(string $key, mixed $value, array $tags = [], ?int $ttl = 3600): bool
    {
        return self::put($key, $value, $ttl, $tags);
    }

    public static function load(string $key): string|false
    {
        return self::getInstance()->load($key);
    }

    public static function test(string $key): bool
    {
        return self::has($key);
    }

    public static function remove(string $key): bool
    {
        return self::forget($key);
    }

    private static function read(string $key): array
    {
        $text = self::getInstance()->load($key);
        if ($text === false || $text === null) {
            return [false, null];
        }
        if (!str_starts_with((string)$text, self::MARK)) {
            return [true, $text];
        }

        return [true, json_decode(substr($text, strlen(self::MARK)), true, 512, JSON_THROW_ON_ERROR)];
    }
}
