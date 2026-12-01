<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient\Tests\Monolog;

use Gupalo\BeeperbzClient\Exception\TransportException;
use Gupalo\BeeperbzClient\Message;
use Gupalo\BeeperbzClient\Monolog\ArrayDedupeStore;
use Gupalo\BeeperbzClient\Monolog\BeeperbzHandler;
use Gupalo\BeeperbzClient\Testing\InMemoryBeeperbzClient;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;

final class BeeperbzHandlerDedupeTest extends TestCase
{
    private const TOKEN = 'tXXXXXXXXX';

    private InMemoryBeeperbzClient $client;

    protected function setUp(): void
    {
        $this->client = new InMemoryBeeperbzClient();
    }

    /** @param array<string, mixed> $context */
    private function record(string $message = 'Order {id} failed', string $time = '2026-01-02 10:00:00', Level $level = Level::Error, array $context = []): LogRecord
    {
        return new LogRecord(new \DateTimeImmutable($time), 'app', $level, $message, $context);
    }

    private function handler(int $maxRecords = 10, ?CacheInterface $cache = null, int $dedupeTtl = 300, string $token = self::TOKEN): BeeperbzHandler
    {
        return new BeeperbzHandler($this->client, $token, Level::Error, true, $maxRecords, null, $cache, $dedupeTtl);
    }

    /** @return array<string, mixed> */
    private function sentArray(int $index = 0): array
    {
        $message = $this->client->getSent()[$index]->message;
        self::assertInstanceOf(Message::class, $message);

        return $message->toArray();
    }

    /** @return list<array<string, mixed>> */
    private function blocks(string $type, int $index = 0): array
    {
        $blocks = $this->sentArray($index)['blocks'];
        self::assertIsArray($blocks);

        return array_values(array_filter($blocks, static fn (array $b): bool => $b['type'] === $type));
    }

    private function section(int $index = 0): string
    {
        $text = $this->blocks('section', $index)[0]['text'];
        self::assertIsString($text);

        return $text;
    }

    /** @return list<string> the record lines inside the fence */
    private function lines(int $index = 0): array
    {
        return explode("\n", substr($this->section($index), 4, -4));
    }

    /** @return array<string, mixed> */
    private function fields(int $index = 0): array
    {
        return (array) $this->blocks('fields', $index)[0]['items'];
    }

    public function testIdenticalRecordsGroupedWithCount(): void
    {
        $handler = $this->handler();
        foreach ([1, 2, 3] as $i) {
            $handler->handle($this->record(time: "2026-01-02 10:00:0$i", context: ['id' => $i]));
        }
        $handler->flush();

        self::assertCount(1, $this->client->getSent());
        $lines = $this->lines();
        self::assertCount(1, $lines);
        self::assertSame('10:00:01 ERROR Order 1 failed (×3)', $lines[0]);
        self::assertSame(3, $this->fields()['Records']);
        self::assertSame([], $this->blocks('context'));
    }

    public function testDifferentExceptionLocationNotGrouped(): void
    {
        $first = new \RuntimeException('boom');
        $second = new \RuntimeException('boom');
        $handler = $this->handler();
        $handler->handle($this->record(context: ['exception' => $first]));
        $handler->handle($this->record(context: ['exception' => $second]));
        $handler->flush();

        $section = $this->section();
        self::assertSame(2, substr_count($section, ' ERROR Order {id} failed'));
        self::assertStringNotContainsString('×', $section);
        self::assertSame(2, $this->fields()['Records']);
    }

    public function testMaxRecordsCapsGroups(): void
    {
        $handler = $this->handler(maxRecords: 2);
        foreach (['a', 'b', 'c', 'a'] as $template) {
            $handler->handle($this->record($template));
        }
        $handler->flush();

        $lines = $this->lines();
        self::assertCount(2, $lines);
        self::assertSame('10:00:00 ERROR a (×2)', $lines[0]);
        self::assertSame('10:00:00 ERROR b', $lines[1]);
        self::assertSame(4, $this->fields()['Records']);
        self::assertSame('+1 more', $this->blocks('context')[0]['text']);
    }

    public function testOverflowIsReportedWhenEveryShownGroupIsSuppressed(): void
    {
        $handler = $this->handler(maxRecords: 1);
        $handler->handle($this->record('a'));
        $handler->flush();
        self::assertCount(1, $this->client->getSent());

        $handler->handle($this->record('a', '2026-01-02 10:01:00'));
        $handler->handle($this->record('b', '2026-01-02 10:01:00'));
        $handler->flush();

        self::assertCount(2, $this->client->getSent());
        self::assertSame('1 more log records', $this->blocks('header', 1)[0]['text']);
        self::assertSame(['Channel' => 'app', 'Records' => 1], $this->fields(1));
        self::assertCount(0, $this->blocks('section', 1));
        self::assertSame('+1 more', $this->blocks('context', 1)[0]['text']);
    }

    public function testSuppressedWithinTtlInProcess(): void
    {
        $handler = $this->handler();
        $handler->handle($this->record(time: '2026-01-02 10:00:00'));
        $handler->flush();
        $handler->handle($this->record(time: '2026-01-02 10:02:00'));
        $handler->flush();

        self::assertCount(1, $this->client->getSent());

        $handler->handle($this->record(time: '2026-01-02 10:06:00'));
        $handler->flush();

        self::assertCount(2, $this->client->getSent());
        self::assertSame(['10:06:00 ERROR Order {id} failed (+1 repeats suppressed)'], $this->lines(1));
        self::assertSame(1, $this->fields(1)['Records']);

        // The counter was reset by the successful send.
        $handler->handle($this->record(time: '2026-01-02 10:12:00'));
        $handler->flush();
        self::assertSame(['10:12:00 ERROR Order {id} failed'], $this->lines(2));
    }

    public function testPartialSuppressionBuildsFromSentGroupsOnly(): void
    {
        $handler = $this->handler();
        $handler->handle($this->record('A happened', level: Level::Critical));
        $handler->flush();

        $handler->handle($this->record('A happened', time: '2026-01-02 10:01:00', level: Level::Critical));
        $handler->handle($this->record('B happened', time: '2026-01-02 10:01:00'));
        $handler->flush();

        self::assertCount(2, $this->client->getSent());
        $data = $this->sentArray(1);
        self::assertSame('ERROR: B happened', $data['text']);
        self::assertSame('ERROR\\: B happened', $this->blocks('header', 1)[0]['text']);
        self::assertSame(['Channel' => 'app', 'Level' => 'ERROR', 'Records' => 1], $this->fields(1));
        self::assertStringNotContainsString('A happened', json_encode($data, JSON_THROW_ON_ERROR));
    }

    public function testDedupeTtlZeroDisables(): void
    {
        $handler = $this->handler(dedupeTtl: 0);
        $handler->handle($this->record());
        $handler->flush();
        $handler->handle($this->record(time: '2026-01-02 10:00:01'));
        $handler->flush();

        self::assertCount(2, $this->client->getSent());
    }

    public function testSharedPsr16CacheAcrossHandlers(): void
    {
        $cache = new ArrayCache();
        $first = $this->handler(cache: $cache);
        $first->handle($this->record());
        $first->flush();

        $second = $this->handler(cache: $cache);
        $second->handle($this->record(time: '2026-01-02 10:01:00'));
        $second->flush();
        self::assertCount(1, $this->client->getSent());

        $other = $this->handler(cache: $cache, token: 'tYYYYYYYYY');
        $other->handle($this->record(time: '2026-01-02 10:01:00'));
        $other->flush();
        self::assertCount(2, $this->client->getSent());

        self::assertCount(2, $cache->items);
        foreach ($cache->items as $key => $entry) {
            self::assertMatchesRegularExpression('/^beeperbz\.[0-9a-f]{48}$/', $key);
            self::assertLessThanOrEqual(64, strlen($key));
            self::assertMatchesRegularExpression('/^[A-Za-z0-9_.]+$/', $key);
            self::assertStringNotContainsString(self::TOKEN, $key);
            self::assertStringNotContainsString('tYYYYYYYYY', $key);
            self::assertIsArray($entry);
            self::assertSame(['sentAt', 'suppressed'], array_keys($entry));
        }
        $expected = 'beeperbz.' . substr(hash('sha256', self::TOKEN . "\0" . 'app|ERROR|Order {id} failed||'), 0, 48);
        self::assertSame(['sentAt' => strtotime('2026-01-02 10:00:00'), 'suppressed' => 1], $cache->items[$expected]);
    }

    public function testBackdatedRecordIsSent(): void
    {
        $handler = $this->handler();
        $handler->handle($this->record(time: '2026-01-02 10:00:00'));
        $handler->flush();
        $handler->handle($this->record(time: '2026-01-02 09:59:00'));
        $handler->flush();

        self::assertCount(2, $this->client->getSent());
    }

    public function testThrowingAndGarbageCacheFailOpen(): void
    {
        $throwing = new class () extends ArrayCache {
            public function get(string $key, mixed $default = null): mixed
            {
                throw new \RuntimeException('cache down');
            }

            public function set(string $key, mixed $value, null|int|\DateInterval $ttl = null): bool
            {
                throw new \RuntimeException('cache down');
            }
        };
        $handler = $this->handler(cache: $throwing);
        $handler->handle($this->record());
        $handler->flush();
        $handler->handle($this->record(time: '2026-01-02 10:01:00'));
        $handler->flush();
        self::assertCount(2, $this->client->getSent());

        foreach (['junk', ['sentAt' => 'x', 'suppressed' => 0], ['sentAt' => 1], null] as $i => $junk) {
            $cache = new class ($junk) extends ArrayCache {
                public function __construct(private readonly mixed $junk)
                {
                }

                public function get(string $key, mixed $default = null): mixed
                {
                    return $this->junk;
                }
            };
            $handler = $this->handler(cache: $cache);
            $handler->handle($this->record());
            $handler->flush();
            self::assertCount(3 + $i, $this->client->getSent());
        }
    }

    public function testFailedSendDoesNotStartWindow(): void
    {
        $client = new CallbackClient();
        $client->onSend = static function () use ($client): void {
            if ($client->calls() === 1) {
                throw new TransportException('boom');
            }
        };
        $handler = new BeeperbzHandler($client, self::TOKEN);
        $handler->handle($this->record(time: '2026-01-02 10:00:00'));
        $handler->flush();
        $handler->handle($this->record(time: '2026-01-02 10:01:00'));
        $handler->flush();

        self::assertSame(2, $client->calls());
    }

    public function testArrayStoreEvictsBeyond1000(): void
    {
        $store = new ArrayDedupeStore();
        for ($i = 0; $i <= 1000; ++$i) {
            $store->set("k$i", ['sentAt' => 1, 'suppressed' => 0], 3600);
        }

        self::assertNull($store->get('k0'));
        self::assertSame(['sentAt' => 1, 'suppressed' => 0], $store->get('k1'));
        self::assertSame(['sentAt' => 1, 'suppressed' => 0], $store->get('k1000'));
    }

    public function testArrayStoreDropsExpiredEntries(): void
    {
        $store = new ArrayDedupeStore();
        $store->set('gone', ['sentAt' => 1, 'suppressed' => 0], 0);

        self::assertNull($store->get('gone'));
    }

    public function testDebugInfoStaysTokenFree(): void
    {
        $handler = $this->handler(cache: new ArrayCache());
        $handler->handle($this->record());

        ob_start();
        var_dump($handler);
        print_r($handler);
        var_dump((array) $handler);
        $dump = (string) ob_get_clean() . var_export($handler, true);
        self::assertStringNotContainsString(self::TOKEN, $dump);
    }
}
