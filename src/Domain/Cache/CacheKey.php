<?php

declare(strict_types=1);

namespace RichId\CacheBundle\Domain\Cache;

use Symfony\Contracts\Cache\ItemInterface;

final class CacheKey
{
    /** @var array<string, string>|null */
    private static ?array $map = null;

    public static function escape(string $key): string
    {
        if (null === self::$map) {
            self::$map = ['%' => '%' . \bin2hex('%')];

            foreach (\str_split(ItemInterface::RESERVED_CHARACTERS) as $char) {
                self::$map[$char] = '%' . \bin2hex($char);
            }
        }

        return \strtr($key, self::$map);
    }

    /**
     * @template K of array-key
     *
     * @param array<K, string> $keys
     *
     * @return array<K, string>
     */
    public static function escapeAll(array $keys): array
    {
        return \array_map(self::escape(...), $keys);
    }
}
