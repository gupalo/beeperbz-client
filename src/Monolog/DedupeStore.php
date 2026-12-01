<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient\Monolog;

/**
 * Where BeeperbzHandler remembers when a repeat was last sent. Implementations never throw:
 * a broken store means "no entry", so alerts fail open.
 *
 * @internal
 */
interface DedupeStore
{
    /** @return array{sentAt: int, suppressed: int}|null null when missing, malformed or unreadable */
    public function get(string $key): ?array;

    /** @param array{sentAt: int, suppressed: int} $entry */
    public function set(string $key, array $entry, int $ttl): void;
}
