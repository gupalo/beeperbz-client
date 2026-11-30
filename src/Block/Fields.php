<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient\Block;

final readonly class Fields implements Block
{
    /** @param array<array-key, string|int|float|bool> $items */
    public function __construct(private array $items)
    {
    }

    public function toArray(): array
    {
        // Cast to object so an empty or list-like map still encodes as a JSON object.
        return ['type' => 'fields', 'items' => (object) $this->items];
    }
}
