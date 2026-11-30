<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient\Block;

use Gupalo\BeeperbzClient\ButtonStyle;

final readonly class Button
{
    private function __construct(
        private string $text,
        private string $url,
        private ?ButtonStyle $style,
    ) {
    }

    public static function link(string $text, string $url, ?ButtonStyle $style = null): self
    {
        return new self($text, $url, $style);
    }

    /** @return array<string, string> */
    public function toArray(): array
    {
        $data = ['text' => $this->text, 'url' => $this->url];
        if ($this->style !== null) {
            $data['style'] = $this->style->value;
        }

        return $data;
    }
}
