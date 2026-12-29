<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Tests\Support;

use Psr\SimpleCache\CacheInterface;
use RuntimeException;

final class BrokenCache implements CacheInterface
{
    #[\Override]
    public function get(string $key, mixed $default = null): never
    {
        throw new RuntimeException('No cache');
    }

    #[\Override]
    public function set(string $key, mixed $value, \DateInterval|int|null $ttl = null): never
    {
        throw new RuntimeException('No cache');
    }

    #[\Override]
    public function delete(string $key): never
    {
        throw new RuntimeException('No cache');
    }

    #[\Override]
    public function clear(): never
    {
        throw new RuntimeException('No cache');
    }

    #[\Override]
    public function getMultiple(iterable $keys, mixed $default = null): never
    {
        throw new RuntimeException('No cache');
    }

    #[\Override]
    public function setMultiple(iterable $values, \DateInterval|int|null $ttl = null): never
    {
        throw new RuntimeException('No cache');
    }

    #[\Override]
    public function deleteMultiple(iterable $keys): never
    {
        throw new RuntimeException('No cache');
    }

    #[\Override]
    public function has(string $key): never
    {
        throw new RuntimeException('No cache');
    }
}
