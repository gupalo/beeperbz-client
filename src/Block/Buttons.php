<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient\Block;

final readonly class Buttons implements Block
{
    /** @var list<Button> */
    private array $buttons;

    public function __construct(Button ...$buttons)
    {
        $this->buttons = array_values($buttons);
    }

    public function toArray(): array
    {
        return [
            'type' => 'buttons',
            'items' => array_map(static fn (Button $button): array => $button->toArray(), $this->buttons),
        ];
    }
}
