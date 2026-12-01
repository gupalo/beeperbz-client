<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient\Monolog;

use Psr\SimpleCache\CacheInterface;

/**
 * Shares repeat suppression across processes through a PSR-16 cache. Every cache error is
 * swallowed and an unexpected value counts as no entry, so a broken cache never blocks an alert.
 *
 * @internal
 */
final readonly class Psr16DedupeStore implements DedupeStore
{
    public function __construct(private CacheInterface $cache)
    {
    }

    public function get(string $key): ?array
    {
        try {
            $value = $this->cache->get($key);
        } catch (\Throwable) {
            return null;
        }

        if (!is_array($value) || !is_int($value['sentAt'] ?? null) || !is_int($value['suppressed'] ?? null)) {
            return null;
        }

        return ['sentAt' => $value['sentAt'], 'suppressed' => max(0, $value['suppressed'])];
    }

    public function set(string $key, array $entry, int $ttl): void
    {
        try {
            $this->cache->set($key, $entry, $ttl);
        } catch (\Throwable) {
            // Fail open: the next flush simply sees no entry.
        }
    }
}
