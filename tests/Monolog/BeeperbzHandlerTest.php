<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient\Tests\Monolog;

use Gupalo\BeeperbzClient\Exception\TransportException;
use Gupalo\BeeperbzClient\Markup;
use Gupalo\BeeperbzClient\Message;
use Gupalo\BeeperbzClient\Monolog\BeeperbzHandler;
use Gupalo\BeeperbzClient\Testing\InMemoryBeeperbzClient;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;

final class BeeperbzHandlerTest extends TestCase
{
    private const TOKEN = 'tXXXXXXXXX';

    private InMemoryBeeperbzClient $client;

    protected function setUp(): void
    {
        $this->client = new InMemoryBeeperbzClient();
    }

    /** @param array<string, mixed> $context */
    private function record(Level $level, string $message, string $channel = 'app', array $context = [], string $time = '2026-01-02 03:04:05'): LogRecord
    {
        return new LogRecord(new \DateTimeImmutable($time), $channel, $level, $message, $context);
    }

    private function handler(int $maxRecords = 10, ?string $title = null, bool $bubble = true, Level $level = Level::Error): BeeperbzHandler
    {
        return new BeeperbzHandler($this->client, self::TOKEN, $level, $bubble, $maxRecords, $title);
    }

    /** @return array<string, mixed> */
    private function sentArray(int $index = 0): array
    {
        $message = $this->client->getSent()[$index]->message;
        self::assertInstanceOf(Message::class, $message);

        return $message->toArray();
    }

    /** @return list<array<string, mixed>> */
    private function blocks(string $type): array
    {
        $blocks = $this->sentArray()['blocks'];
        self::assertIsArray($blocks);

        return array_values(array_filter($blocks, static fn (array $b): bool => $b['type'] === $type));
    }

    public function testNothingSentUntilFlush(): void
    {
        $handler = $this->handler();
        $handler->handle($this->record(Level::Error, 'one'));
        $handler->handle($this->record(Level::Error, 'two'));

        self::assertCount(0, $this->client->getSent());

        $handler->flush();

        $sent = $this->client->getSent();
        self::assertCount(1, $sent);
        self::assertSame('sendMessage', $sent[0]->method);
        self::assertSame(self::TOKEN, $sent[0]->token);
    }

    public function testCloseAndResetFlush(): void
    {
        $handler = $this->handler();
        $handler->flush();
        self::assertCount(0, $this->client->getSent());

        $handler->handle($this->record(Level::Error, 'one'));
        $handler->close();
        self::assertCount(1, $this->client->getSent());

        $handler->handle($this->record(Level::Error, 'two'));
        $handler->reset();
        self::assertCount(2, $this->client->getSent());

        $handler->close();
        $handler->reset();
        self::assertCount(2, $this->client->getSent());
    }

    public function testBelowLevelIgnoredAndBubble(): void
    {
        $handler = $this->handler();
        self::assertFalse($handler->handle($this->record(Level::Warning, 'minor')));
        $handler->flush();
        self::assertCount(0, $this->client->getSent());

        self::assertFalse($handler->handle($this->record(Level::Error, 'bubbles')));
        self::assertTrue($this->handler(bubble: false)->handle($this->record(Level::Error, 'stops')));
    }

    public function testMessageLayout(): void
    {
        $handler = $this->handler();
        $handler->handle($this->record(Level::Error, 'db down', context: ['exception' => new \RuntimeException('conn refused')]));
        $handler->handle($this->record(Level::Critical, 'queue stuck', time: '2026-01-02 03:04:06'));
        $handler->flush();

        $data = $this->sentArray();
        self::assertSame('CRITICAL: db down', $data['text']);
        self::assertSame('CRITICAL\\: db down', $this->blocks('header')[0]['text']);
        self::assertEquals(
            ['Channel' => 'app', 'Level' => 'CRITICAL', 'Records' => 2],
            (array) $this->blocks('fields')[0]['items'],
        );

        $section = $this->blocks('section');
        self::assertCount(1, $section);
        $text = $section[0]['text'];
        self::assertIsString($text);
        self::assertStringStartsWith('```', $text);
        self::assertStringEndsWith('```', $text);
        self::assertStringContainsString('03:04:05 ERROR db down', $text);
        self::assertStringContainsString("RuntimeException: conn refused", $text);
        self::assertStringContainsString('03:04:06 CRITICAL queue stuck', $text);
        self::assertSame([], $this->blocks('context'));
    }

    public function testTitleOverridesHeader(): void
    {
        $handler = $this->handler(title: 'Prod alerts');
        $handler->handle($this->record(Level::Error, 'db down'));
        $handler->flush();

        self::assertSame('Prod alerts', $this->blocks('header')[0]['text']);
        self::assertSame('Prod alerts', $this->sentArray()['text']);
    }

    public function testMaxRecordsAddsMoreContext(): void
    {
        $handler = $this->handler(maxRecords: 2);
        for ($i = 1; $i <= 5; ++$i) {
            $handler->handle($this->record(Level::Error, "msg$i"));
        }
        $handler->flush();

        $text = $this->blocks('section')[0]['text'];
        self::assertIsString($text);
        self::assertSame(2, substr_count($text, ' ERROR msg'));
        self::assertStringContainsString('msg2', $text);
        self::assertStringNotContainsString('msg3', $text);
        self::assertSame(5, ((array) $this->blocks('fields')[0]['items'])['Records']);
        self::assertSame('+3 more', $this->blocks('context')[0]['text']);
    }

    public function testFenceCannotBeClosedByRecord(): void
    {
        $handler = $this->handler();
        $handler->handle($this->record(Level::Error, 'a```b'));
        $handler->flush();

        $text = $this->blocks('section')[0]['text'];
        self::assertIsString($text);
        self::assertStringContainsString("a'''b", $text);
        self::assertSame(2, substr_count($text, '```'));
    }

    public function testLongHeaderTrimmedTo150(): void
    {
        $handler = $this->handler();
        $handler->handle($this->record(Level::Error, str_repeat('é', 400)));
        $handler->flush();

        $header = $this->sentArray()['text'];
        self::assertIsString($header);
        self::assertLessThanOrEqual(150, mb_strlen($header));
        self::assertStringStartsWith('ERROR: é', $header);
        self::assertStringStartsWith('ERROR\\: é', (string) $this->blocks('header')[0]['text']);
    }

    public function testPsrPlaceholdersAreInterpolated(): void
    {
        $handler = $this->handler();
        $handler->handle($this->record(Level::Error, 'Error {class}', context: ['class' => 'Foo']));
        $handler->flush();

        self::assertSame('ERROR\\: Error Foo', $this->blocks('header')[0]['text']);
        $text = $this->blocks('section')[0]['text'];
        self::assertIsString($text);
        self::assertStringContainsString('ERROR Error Foo', $text);
    }

    public function testThrowingPlaceholderValueKeepsRawMessage(): void
    {
        $bad = new class () implements \Stringable {
            public function __toString(): string
            {
                throw new \RuntimeException('no');
            }
        };
        $handler = $this->handler();
        $handler->handle($this->record(Level::Error, 'Error {obj}', context: ['obj' => $bad]));
        $handler->flush();

        self::assertSame(Markup::escape('ERROR: Error {obj}'), $this->blocks('header')[0]['text']);
    }

    public function testInvalidUtf8StillSendsEncodableMessage(): void
    {
        $handler = new BeeperbzHandler($this->client, self::TOKEN, title: "Alerts \xff");
        $handler->handle($this->record(Level::Error, "bad \xff byte", channel: "ch\xff", context: ['exception' => new \RuntimeException("oops \xff")]));
        $handler->flush();
        $untitled = $this->handler();
        $untitled->handle($this->record(Level::Error, "bad \xff byte"));
        $untitled->flush();

        self::assertCount(2, $this->client->getSent());
        foreach ([0, 1] as $i) {
            $json = json_encode($this->sentArray($i), JSON_THROW_ON_ERROR);
            self::assertStringContainsString('bad ', $json);
        }
        self::assertStringStartsWith('Alerts ', (string) $this->sentArray(0)['text']);
        self::assertStringStartsWith('ERROR: bad ', (string) $this->sentArray(1)['text']);
    }

    public function testLongRecordLinesAreCapped(): void
    {
        $handler = $this->handler();
        for ($i = 0; $i < 10; ++$i) {
            // Distinct templates: identical records would be grouped into one line.
            $handler->handle($this->record(Level::Error, str_repeat('ж', 5000) . $i, context: ['exception' => new \RuntimeException(str_repeat('x', 5000))]));
        }
        $handler->flush();

        $lines = [];
        foreach ($this->blocks('section') as $section) {
            $text = $section['text'];
            self::assertIsString($text);
            self::assertStringStartsWith("```\n", $text);
            self::assertStringEndsWith("\n```", $text);
            self::assertLessThanOrEqual(2900, mb_strlen($text));
            array_push($lines, ...explode("\n", substr($text, 4, -4)));
        }
        self::assertCount(20, $lines);
        foreach ($lines as $line) {
            self::assertLessThanOrEqual(500, mb_strlen($line));
            self::assertStringEndsWith('…', $line);
            self::assertTrue(mb_check_encoding($line, 'UTF-8'));
        }
    }

    public function testLogTextInHeaderAndChannelIsEscapedTitleIsNot(): void
    {
        $handler = $this->handler();
        $handler->handle($this->record(Level::Error, 'bad *value* in [x](https://beeperbz.example.com)', channel: 'app_*'));
        $handler->flush();

        self::assertSame(Markup::escape('ERROR: bad *value* in [x](https://beeperbz.example.com)'), $this->blocks('header')[0]['text']);
        self::assertSame('ERROR: bad *value* in [x](https://beeperbz.example.com)', $this->sentArray()['text'], 'fallback stays plain');
        self::assertSame(Markup::escape('app_*'), ((array) $this->blocks('fields')[0]['items'])['Channel']);

        $titled = new BeeperbzHandler($this->client, self::TOKEN, title: 'Prod **api**');
        $titled->handle($this->record(Level::Error, 'x'));
        $titled->flush();
        self::assertSame('Prod **api**', $this->sentArray(1)['blocks'][0]['text']);
    }

    public function testThrowingClientIsSwallowed(): void
    {
        $client = new CallbackClient(static function (): void {
            throw new TransportException('boom');
        });
        $handler = new BeeperbzHandler($client, self::TOKEN);
        $handler->handle($this->record(Level::Error, 'x'));

        $handler->flush();
        $handler->flush();
        self::assertSame(1, $client->calls());
    }

    public function testReentrantRecordsDuringSendAreDropped(): void
    {
        $client = new CallbackClient();
        $handler = new BeeperbzHandler($client, self::TOKEN);
        $client->onSend = fn () => $handler->handle($this->record(Level::Error, 'inner'));
        $handler->handle($this->record(Level::Error, 'outer'));

        $handler->flush();
        $handler->flush();
        self::assertSame(1, $client->calls());
    }

    public function testDebugAndSerializeNeverExposeToken(): void
    {
        $handler = $this->handler();
        $handler->handle($this->record(Level::Error, 'x'));

        ob_start();
        var_dump($handler);
        print_r($handler);
        $dump = (string) ob_get_clean();
        self::assertStringNotContainsString(self::TOKEN, $dump);

        $this->expectException(\LogicException::class);
        serialize($handler);
    }

    public function testRawViewsNeverExposeToken(): void
    {
        $handler = $this->handler();
        $handler->handle($this->record(Level::Error, 'x'));

        ob_start();
        var_dump((array) $handler);
        $outputs = [
            'var_dump array cast' => (string) ob_get_clean(),
            'print_r array cast' => print_r((array) $handler, true),
            'var_export' => var_export($handler, true),
        ];
        foreach ($outputs as $name => $out) {
            self::assertStringNotContainsString(self::TOKEN, $out, $name);
        }
    }

    public function testUnserializeThrows(): void
    {
        $handler = $this->handler();
        $this->expectException(\LogicException::class);
        $handler->__unserialize([]);
    }
}
