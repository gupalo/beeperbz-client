<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient\Block;

use Gupalo\BeeperbzClient\ButtonStyle;
use Gupalo\BeeperbzClient\Markup;
use Gupalo\BeeperbzClient\SnoozePeriod;

final readonly class Button
{
    private function __construct(
        private string $text,
        private ?string $url,
        private ?string $action,
        private ?ButtonStyle $style,
    ) {
    }

    public static function link(string $text, string $url, ?ButtonStyle $style = null): self
    {
        return new self($text, $url, null, $style);
    }

    /** Acknowledge the alert (`bz:ack`). */
    public static function ack(string $text = 'Ack', ?ButtonStyle $style = null): self
    {
        return new self(self::label($text, 'Ack'), null, 'bz:ack', $style);
    }

    /** Snooze the alert for the given period (`bz:snooze:1h` / `bz:snooze:24h`). */
    public static function snooze(SnoozePeriod $period, ?string $text = null, ?ButtonStyle $style = null): self
    {
        return new self(self::label($text ?? '', 'Snooze '.$period->value), null, 'bz:snooze:'.$period->value, $style);
    }

    /**
     * Reply to the alert (`bz:reply`). Slack only: dropped on Telegram.
     */
    public static function reply(string $text = 'Reply', ?ButtonStyle $style = null): self
    {
        return new self(self::label($text, 'Reply'), null, 'bz:reply', $style);
    }

    /**
     * Application action (`app:{payload}`); the label defaults to the payload.
     *
     * @throws \InvalidArgumentException when the payload is not 1-64 chars of A-Z a-z 0-9 . _ : -
     */
    public static function app(string $text, string $payload, ?ButtonStyle $style = null): self
    {
        if (preg_match('/^[A-Za-z0-9._:-]{1,64}$/D', $payload) !== 1) {
            throw new \InvalidArgumentException('Invalid app action payload: expected 1-64 chars of A-Z a-z 0-9 . _ : -');
        }

        return new self(self::label($text, $payload), null, 'app:'.$payload, $style);
    }

    /** @return array<string, string> */
    public function toArray(): array
    {
        $data = ['text' => $this->text];
        if ($this->url !== null) {
            $data['url'] = $this->url;
        } else {
            $data['action'] = (string) $this->action;
        }
        if ($this->style !== null) {
            $data['style'] = $this->style->value;
        }

        return $data;
    }

    /**
     * Rich-markup form: `[label](target){button}` or `{button primary}`.
     *
     * Link URLs are percent-encoded for control/space and markup delimiters
     * `()[]{}<>\` and backtick, so untrusted URLs cannot inject markup; toArray() is unchanged.
     * Whitespace runs in the label (newlines included) collapse to one space. The label escaping
     * assumes `InlineSyntax::Markdown` (the default); with `Mrkdwn` the server keeps the backslashes.
     */
    public function toMarkup(): string
    {
        $target = $this->url !== null
            ? preg_replace_callback(
                '/[\x00-\x20\x7F()\[\]{}<>\\\\`]/',
                static fn (array $m): string => rawurlencode($m[0]),
                $this->url,
            )
            : (string) $this->action;
        \assert(\is_string($target));
        $style = $this->style !== null ? ' '.$this->style->value : '';

        $label = preg_replace('/\s+/u', ' ', $this->text)
            ?? preg_replace('/\s+/u', ' ', mb_scrub($this->text))
            ?? $this->text;

        return '['.Markup::escape($label).']('.$target.'){button'.$style.'}';
    }

    private static function label(string $text, string $default): string
    {
        return trim($text) === '' ? $default : $text;
    }
}
