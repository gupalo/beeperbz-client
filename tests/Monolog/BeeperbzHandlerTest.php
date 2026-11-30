<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient\Tests\Monolog;

use Gupalo\BeeperbzClient\BeeperbzClientInterface;
use Gupalo\BeeperbzClient\Exception\TransportException;
use Gupalo\BeeperbzClient\InlineSyntax;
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

        self::assertSame([], $this->client->getSent());

        $handler->flush();

        self::assertCount(1, $this->client->getSent());
        self::assertSame('sendMessage', $this->client->getSent()[0]->method);
        self::assertSame(self::TOKEN, $this->client->getSent()[0]->token);
    }

    public function testCloseAndResetFlush(): void
    {
        $handler = $this->handler();
        $handler->flush();
        self::assertSame([], $this->client->getSent());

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
        self::assertSame([], $this->client->getSent());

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
        self::assertSame('CRITICAL: db down', $this->blocks('header')[0]['text']);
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

        $header = $this->blocks('header')[0]['text'];
        self::assertIsString($header);
        self::assertLessThanOrEqual(150, mb_strlen($header));
        self::assertStringStartsWith('ERROR: é', $header);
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

    public function testUnserializeThrows(): void
    {
        $handler = $this->handler();
        $this->expectException(\LogicException::class);
        $handler->__unserialize([]);
    }
}

final class CallbackClient implements BeeperbzClientInterface
{
    private int $calls = 0;

    public function __construct(public ?\Closure $onSend = null)
    {
    }

    public function calls(): int
    {
        return $this->calls;
    }

    public function send(#[\SensitiveParameter] string $token, string $text): void
    {
    }

    public function sendRich(#[\SensitiveParameter] string $token, string $markup, InlineSyntax $inline = InlineSyntax::Markdown): void
    {
    }

    public function sendMessage(#[\SensitiveParameter] string $token, Message $message): void
    {
        ++$this->calls;
        if ($this->onSend !== null) {
            ($this->onSend)();
        }
    }
}
