<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient;

use Gupalo\BeeperbzClient\Block\Block;
use Gupalo\BeeperbzClient\Block\Button;
use Gupalo\BeeperbzClient\Block\Buttons;
use Gupalo\BeeperbzClient\Block\Context;
use Gupalo\BeeperbzClient\Block\Divider;
use Gupalo\BeeperbzClient\Block\Fields;
use Gupalo\BeeperbzClient\Block\Header;
use Gupalo\BeeperbzClient\Block\Image;
use Gupalo\BeeperbzClient\Block\Section;
use Gupalo\BeeperbzClient\Internal\Text;

/** Immutable builder for a JSON block message; every method returns a new instance. */
final readonly class Message
{
    private const MESSAGE_LINES = 20;
    private const TRACE_FRAMES = 15;
    private const PREVIOUS_MAX = 3;

    /** @param list<Block> $blocks */
    private function __construct(
        private array $blocks = [],
        private ?string $text = null,
        private ?InlineSyntax $inline = null,
    ) {
    }

    public static function create(): self
    {
        return new self();
    }

    /**
     * A ready-made alert for an exception: header, class/location/code fields, a fenced section with
     * the full message and a trace capped at 15 frames, and up to 3 "Caused by" context lines.
     */
    public static function fromThrowable(\Throwable $e, ?string $title = null): self
    {
        $fallback = Text::header($title ?? sprintf('%s: %s', self::shortClass($e), $e->getMessage()));
        // The derived header and field values are exception text: escape them so the server shows them as written.
        $header = $title !== null ? $fallback : Markup::escape($fallback);

        $fields = ['Exception' => Markup::escape($e::class), 'Location' => Markup::escape(Text::clean($e->getFile()) . ':' . $e->getLine())];
        $code = $e->getCode();
        if ($code !== 0 && $code !== '') {
            $fields['Code'] = is_string($code) ? Markup::escape(Text::clean($code)) : $code;
        }

        $messageLines = explode("\n", str_replace("\r\n", "\n", Text::clean($e->getMessage())));
        $lines = array_slice($messageLines, 0, self::MESSAGE_LINES);
        if (count($messageLines) > self::MESSAGE_LINES) {
            $lines[] = sprintf('… %d more lines', count($messageLines) - self::MESSAGE_LINES);
        }
        $lines[] = '';
        $trace = explode("\n", Text::clean($e->getTraceAsString()));
        foreach (array_slice($trace, 0, self::TRACE_FRAMES) as $frame) {
            $lines[] = $frame;
        }
        if (count($trace) > self::TRACE_FRAMES) {
            $lines[] = sprintf('… %d more frames', count($trace) - self::TRACE_FRAMES);
        }

        $message = self::create()->header($header)->fields($fields);
        foreach (Text::fencedSections(array_map(static fn (string $l): string => Text::cap($l), $lines)) as $section) {
            $message = $message->section($section);
        }

        $previous = $e->getPrevious();
        for ($i = 0; $previous !== null && $i < self::PREVIOUS_MAX; ++$i, $previous = $previous->getPrevious()) {
            $text = Text::clean(sprintf(
                '%s: %s at %s:%d',
                $previous::class,
                $previous->getMessage(),
                $previous->getFile(),
                $previous->getLine(),
            ));
            $line = Text::cap(trim(preg_replace('/\s+/u', ' ', $text) ?? $text));
            $message = $message->context('Caused by: ' . Markup::escape($line));
        }

        return $message->fallbackText($fallback);
    }

    public function header(string $text): self
    {
        return $this->withBlock(new Header($text));
    }

    public function section(string $text): self
    {
        return $this->withBlock(new Section($text));
    }

    /** @param array<array-key, string|int|float|bool> $items */
    public function fields(array $items): self
    {
        return $this->withBlock(new Fields($items));
    }

    public function divider(): self
    {
        return $this->withBlock(new Divider());
    }

    public function context(string $text): self
    {
        return $this->withBlock(new Context($text));
    }

    public function image(string $url, ?string $alt = null): self
    {
        return $this->withBlock(new Image($url, $alt));
    }

    public function buttons(Button ...$buttons): self
    {
        return $this->withBlock(new Buttons(...$buttons));
    }

    public function fallbackText(string $text): self
    {
        return new self($this->blocks, $text, $this->inline);
    }

    public function inline(InlineSyntax $inline): self
    {
        return new self($this->blocks, $this->text, $inline);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $data = [];
        if ($this->text !== null) {
            $data['text'] = $this->text;
        }
        if ($this->inline !== null) {
            $data['inline'] = $this->inline->value;
        }
        $data['blocks'] = array_map(static fn (Block $block): array => $block->toArray(), $this->blocks);

        return $data;
    }

    private static function shortClass(\Throwable $e): string
    {
        $class = $e::class;
        $pos = strrpos($class, '\\');

        return $pos === false ? $class : substr($class, $pos + 1);
    }

    private function withBlock(Block $block): self
    {
        return new self([...$this->blocks, $block], $this->text, $this->inline);
    }
}
