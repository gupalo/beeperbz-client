<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient\Monolog;

/**
 * In-process store used when no PSR-16 cache is given. Entries expire by wall clock like a cache
 * would; at most MAX_KEYS are kept, dropping the least recently written.
 *
 * @internal
 */
final class ArrayDedupeStore implements DedupeStore
{
    private const int MAX_KEYS = 1000;

    /** @var array<string, array{entry: array{sentAt: int, suppressed: int}, expiresAt: int}> in write order */
    private array $items = [];

    public function get(string $key): ?array
    {
        $item = $this->items[$key] ?? null;
        if ($item === null) {
            return null;
        }
        if ($item['expiresAt'] <= time()) {
            unset($this->items[$key]);

            return null;
        }

        return $item['entry'];
    }

    public function set(string $key, array $entry, int $ttl): void
    {
        unset($this->items[$key]);
        if (count($this->items) >= self::MAX_KEYS) {
            $this->prune();
        }
        while (count($this->items) >= self::MAX_KEYS) {
            unset($this->items[array_key_first($this->items)]);
        }
        $this->items[$key] = ['entry' => $entry, 'expiresAt' => time() + $ttl];
    }

    /** Drops expired entries. */
    public function prune(): void
    {
        $now = time();
        foreach ($this->items as $key => $item) {
            if ($item['expiresAt'] <= $now) {
                unset($this->items[$key]);
            }
        }
    }
}
