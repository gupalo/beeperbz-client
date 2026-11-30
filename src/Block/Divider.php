<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient\Block;

final readonly class Divider implements Block
{
    public function toArray(): array
    {
        return ['type' => 'divider'];
    }
}
