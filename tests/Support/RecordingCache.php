<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Tests\Support;

use Psr\SimpleCache\CacheInterface;
use RuntimeException;

/**
 * A cache that tells what was written to it and for how long, answers several keys
 * with a generator, as PSR-16 allows, and can stop answering.
 */
final class RecordingCache implements CacheInterface
{
    /** @var array<string, mixed> */
    public array $values = [];

    /** @var list<array{string, mixed, \DateInterval|int|null}> */
    public array $written = [];

    public bool $readable = true;

    public bool $writable = true;

    public bool $deletable = true;

    #[\Override]
    public function get(string $key, mixed $default = null): mixed
    {
        return $this->readable ? $this->values[$key] ?? $default : throw new RuntimeException('No cache');
    }

    #[\Override]
    public function set(string $key, mixed $value, \DateInterval|int|null $ttl = null): bool
    {
        if (!$this->writable) {
            throw new \TypeError('No cache');
        }
        $this->values[$key] = $value;
        $this->written[] = [$key, $value, $ttl];

        return true;
    }

    #[\Override]
    public function delete(string $key): bool
    {
        if (!$this->deletable) {
            throw new \TypeError('No cache');
        }
        unset($this->values[$key]);

        return true;
    }

    #[\Override]
    public function clear(): bool
    {
        $this->values = [];

        return true;
    }

    #[\Override]
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        foreach ($keys as $key) {
            yield $key => $this->get($key, $default);
        }
    }

    #[\Override]
    public function setMultiple(iterable $values, \DateInterval|int|null $ttl = null): bool
    {
        foreach ($values as $key => $value) {
            $this->set((string) $key, $value, $ttl);
        }

        return true;
    }

    #[\Override]
    public function deleteMultiple(iterable $keys): bool
    {
        foreach ($keys as $key) {
            $this->delete($key);
        }

        return true;
    }

    #[\Override]
    public function has(string $key): bool
    {
        return isset($this->values[$key]);
    }
}
