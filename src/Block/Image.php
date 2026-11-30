<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient\Block;

final readonly class Image implements Block
{
    public function __construct(private string $url, private ?string $alt = null)
    {
    }

    public function toArray(): array
    {
        $data = ['type' => 'image', 'url' => $this->url];
        if ($this->alt !== null) {
            $data['alt'] = $this->alt;
        }

        return $data;
    }
}
