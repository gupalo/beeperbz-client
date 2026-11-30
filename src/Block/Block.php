<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient\Block;

interface Block
{
    /** @return array<string, mixed> */
    public function toArray(): array;
}
