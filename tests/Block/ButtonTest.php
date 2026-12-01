<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient\Tests\Block;

use Gupalo\BeeperbzClient\Block\Button;
use Gupalo\BeeperbzClient\ButtonStyle;
use Gupalo\BeeperbzClient\Message;
use Gupalo\BeeperbzClient\SnoozePeriod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ButtonTest extends TestCase
{
    public function testAckToArray(): void
    {
        self::assertSame(['text' => 'Ack', 'action' => 'bz:ack'], Button::ack()->toArray());
    }

    public function testSnoozeDefaults(): void
    {
        self::assertSame(['text' => 'Snooze 1h', 'action' => 'bz:snooze:1h'], Button::snooze(SnoozePeriod::OneHour)->toArray());
        self::assertSame(['text' => 'Snooze 24h', 'action' => 'bz:snooze:24h'], Button::snooze(SnoozePeriod::OneDay)->toArray());
    }

    public function testReplyAndStyle(): void
    {
        self::assertSame(
            ['text' => 'Reply', 'action' => 'bz:reply', 'style' => 'primary'],
            Button::reply(style: ButtonStyle::Primary)->toArray(),
        );
    }

    public function testAppButton(): void
    {
        self::assertSame(
            ['text' => 'Approve', 'action' => 'app:deploy.42', 'style' => 'danger'],
            Button::app('Approve', 'deploy.42', ButtonStyle::Danger)->toArray(),
        );
    }

    public function testBlankLabelGetsDefault(): void
    {
        self::assertSame('reject:42', Button::app('  ', 'reject:42')->toArray()['text']);
        self::assertSame('Ack', Button::ack(' ')->toArray()['text']);
    }

    #[DataProvider('invalidPayloads')]
    public function testInvalidPayloadThrows(string $payload): void
    {
        try {
            Button::app('X', $payload);
            self::fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Invalid app action payload: expected 1-64 chars of A-Z a-z 0-9 . _ : -', $e->getMessage());
            if ($payload !== '') {
                self::assertStringNotContainsString($payload, $e->getMessage());
            }
        }
    }

    /** @return iterable<string, array{string}> */
    public static function invalidPayloads(): iterable
    {
        yield 'empty' => [''];
        yield 'too long' => [str_repeat('a', 65)];
        yield 'space' => ['a b'];
        yield 'non-ascii' => ['é'];
        yield 'trailing newline' => ["a\n"];
        yield 'slash' => ['a/b'];
    }

    public function testValidPayloadsAccepted(): void
    {
        self::assertSame('app:'.str_repeat('a', 64), Button::app('X', str_repeat('a', 64))->toArray()['action']);
        self::assertSame('app:A-z_0.9:x', Button::app('X', 'A-z_0.9:x')->toArray()['action']);
    }

    public function testToMarkup(): void
    {
        self::assertSame('[Approve](app:deploy.42){button primary}', Button::app('Approve', 'deploy.42', ButtonStyle::Primary)->toMarkup());
        self::assertSame('[Ack](bz:ack){button}', Button::ack()->toMarkup());
        self::assertSame(
            '[Logs](https://beeperbz.example.com/logs){button}',
            Button::link('Logs', 'https://beeperbz.example.com/logs')->toMarkup(),
        );
        self::assertSame('[a\]\*b](bz:ack){button}', Button::ack('a]*b')->toMarkup());
    }

    public function testToMarkupCollapsesLabelWhitespace(): void
    {
        self::assertSame('[a b c](bz:ack){button}', Button::ack("a\nb \r\n\t c")->toMarkup());
        self::assertStringContainsString('(bz:ack)', Button::ack("bad\xFF\nlabel")->toMarkup());
    }

    public function testToMarkupNeutralisesHostileLinkUrl(): void
    {
        self::assertSame(
            '[x](https://beeperbz.example.com/a%20b%29%0A#%20hi%7Bbutton%7D){button}',
            Button::link('x', "https://beeperbz.example.com/a b)\n# hi{button}")->toMarkup(),
        );
        self::assertSame('[x](a%5Cb%60c%3Cd%3E%5B%5D){button}', Button::link('x', 'a\\b`c<d>[]')->toMarkup());
        self::assertSame(
            '[x](https://beeperbz.example.com/logs?a=1&b=2#frag){button}',
            Button::link('x', 'https://beeperbz.example.com/logs?a=1&b=2#frag')->toMarkup(),
        );
    }

    public function testMessageJson(): void
    {
        $message = Message::create()->buttons(Button::ack(), Button::link('Logs', 'https://beeperbz.example.com'));

        self::assertSame(
            '{"blocks":[{"type":"buttons","items":[{"text":"Ack","action":"bz:ack"},{"text":"Logs","url":"https://beeperbz.example.com"}]}]}',
            json_encode($message->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        );
    }
}
