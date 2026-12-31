<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Tests\Support;

use Psr\SimpleCache\CacheInterface;
use Rasuvaeff\PropertyTesting\Sim\Faults;

/**
 * A cache whose calls the sweep can fail.
 */
final readonly class FaultyCache implements CacheInterface
{
    public RecordingCache $entries;

    public function __construct(private Faults $faults)
    {
        $this->entries = new RecordingCache();
    }

    #[\Override]
    public function get(string $key, mixed $default = null): mixed
    {
        return $this->faults->around('cache.get', fn(): mixed => $this->entries->get($key, $default));
    }

    #[\Override]
    public function set(string $key, mixed $value, \DateInterval|int|null $ttl = null): bool
    {
        return $this->faults->around('cache.set', fn(): bool => $this->entries->set($key, $value, $ttl));
    }

    #[\Override]
    public function delete(string $key): bool
    {
        return $this->faults->around('cache.delete', fn(): bool => $this->entries->delete($key));
    }

    #[\Override]
    public function clear(): bool
    {
        return $this->faults->around('cache.clear', $this->entries->clear(...));
    }

    #[\Override]
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        return $this->faults->around('cache.get', fn(): iterable => $this->entries->getMultiple($keys, $default));
    }

    #[\Override]
    public function setMultiple(iterable $values, \DateInterval|int|null $ttl = null): bool
    {
        return $this->faults->around('cache.set', fn(): bool => $this->entries->setMultiple($values, $ttl));
    }

    #[\Override]
    public function deleteMultiple(iterable $keys): bool
    {
        return $this->faults->around('cache.delete', fn(): bool => $this->entries->deleteMultiple($keys));
    }

    #[\Override]
    public function has(string $key): bool
    {
        return $this->faults->around('cache.get', fn(): bool => $this->entries->has($key));
    }
}
