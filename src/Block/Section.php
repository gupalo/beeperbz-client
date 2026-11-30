<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient\Block;

final readonly class Section implements Block
{
    public function __construct(private string $text)
    {
    }

    public function toArray(): array
    {
        return ['type' => 'section', 'text' => $this->text];
    }
}
