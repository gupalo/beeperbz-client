<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient\Tests;

use Gupalo\BeeperbzClient\Markup;
use Gupalo\BeeperbzClient\Message;
use PHPUnit\Framework\TestCase;

final class MessageFromThrowableTest extends TestCase
{
    public function testHeaderAndFields(): void
    {
        $e = new \RuntimeException('conn refused', 42);
        $a = Message::fromThrowable($e)->toArray();

        self::assertSame('RuntimeException: conn refused', $a['text']);
        self::assertSame(['type' => 'header', 'text' => 'RuntimeException: conn refused'], $a['blocks'][0]);
        self::assertSame('fields', $a['blocks'][1]['type']);
        self::assertSame(
            ['Exception' => 'RuntimeException', 'Location' => __FILE__ . ':' . $e->getLine(), 'Code' => 42],
            (array) $a['blocks'][1]['items'],
        );
    }

    public function testZeroCodeOmitted(): void
    {
        $a = Message::fromThrowable(new \RuntimeException('x'))->toArray();

        self::assertArrayNotHasKey('Code', (array) $a['blocks'][1]['items']);
    }

    public function testStringCodeKept(): void
    {
        $e = new \PDOException('boom');
        (new \ReflectionProperty(\Exception::class, 'code'))->setValue($e, '23000');
        $a = Message::fromThrowable($e)->toArray();

        self::assertSame('23000', ((array) $a['blocks'][1]['items'])['Code']);
    }

    public function testTitleOverridesHeader(): void
    {
        $a = Message::fromThrowable(new \RuntimeException('x'), 'Prod')->toArray();

        self::assertSame('Prod', $a['blocks'][0]['text']);
        self::assertSame('Prod', $a['text']);
    }

    public function testSectionHasFullMessageThenTrace(): void
    {
        $a = Message::fromThrowable(new \RuntimeException("line1\nline2 " . str_repeat('x', 300)))->toArray();
        $section = $a['blocks'][2]['text'];

        self::assertStringStartsWith("```\nline1\nline2 ", $section);
        self::assertStringEndsWith("\n```", $section);
        self::assertStringContainsString('#0 ', $section);
        self::assertLessThanOrEqual(150, mb_strlen($a['blocks'][0]['text']));
        self::assertStringNotContainsString("\n", $a['blocks'][0]['text']);
    }

    public function testTraceCappedAt15Frames(): void
    {
        $deep = static function (int $n) use (&$deep): never {
            if ($n === 0) {
                throw new \RuntimeException('deep');
            }
            $deep($n - 1);
        };
        try {
            $deep(20);
        } catch (\RuntimeException $e) {
        }
        $section = Message::fromThrowable($e)->toArray()['blocks'][2]['text'];

        self::assertSame(15, preg_match_all('/^#\d+ /m', $section));
        self::assertMatchesRegularExpression('/… \d+ more frames/', $section);
    }

    public function testPreviousChainUpTo3AndEscaped(): void
    {
        $e = new \LogicException('e');
        for ($i = 0; $i < 4; ++$i) {
            $e = new \LogicException('a*b', 0, $e);
        }
        $first = $e->getPrevious();
        self::assertNotNull($first);
        $blocks = Message::fromThrowable($e)->toArray()['blocks'];
        $contexts = array_values(array_filter($blocks, static fn (array $b): bool => $b['type'] === 'context'));

        self::assertCount(3, $contexts);
        self::assertSame(
            'Caused by: ' . Markup::escape('LogicException: a*b at ' . $first->getFile() . ':' . $first->getLine()),
            $contexts[0]['text'],
        );
    }

    public function testNoPreviousMeansNoContext(): void
    {
        $blocks = Message::fromThrowable(new \RuntimeException('x'))->toArray()['blocks'];

        self::assertCount(3, $blocks);
    }

    public function testFenceGuardAndInvalidUtf8(): void
    {
        $a = Message::fromThrowable(new \RuntimeException("a```b \xff"))->toArray();

        self::assertStringContainsString("a'''b", $a['blocks'][2]['text']);
        self::assertNotFalse(json_encode($a, JSON_THROW_ON_ERROR));
    }
}
