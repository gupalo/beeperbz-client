<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient\Tests\Internal;

use Gupalo\BeeperbzClient\Internal\Text;
use PHPUnit\Framework\TestCase;

final class TextTest extends TestCase
{
    public function testCleanReplacesInvalidUtf8(): void
    {
        self::assertTrue(mb_check_encoding(Text::clean("a\xffb"), 'UTF-8'));
        self::assertSame('abc', Text::clean('abc'));
    }

    public function testCapBoundaries(): void
    {
        $exact = str_repeat('é', 500);
        self::assertSame($exact, Text::cap($exact));

        $over = str_repeat('é', 501);
        self::assertSame(str_repeat('é', 499) . '…', Text::cap($over));
        self::assertSame(500, mb_strlen(Text::cap($over)));
        self::assertSame('ab…', Text::cap('abcdef', 3));
    }

    public function testHeaderCollapsesTrimsAndLimits(): void
    {
        self::assertSame('a b c', Text::header("  a \n\t b   c \n"));
        self::assertSame(150, mb_strlen(Text::header(str_repeat('x', 400))));
        self::assertTrue(mb_check_encoding(Text::header("a\xff b"), 'UTF-8'));
    }

    public function testFenceGuardsInnerFence(): void
    {
        self::assertSame("```\nplain\n```", Text::fence('plain'));
        self::assertSame("```\na'''b\n```", Text::fence('a```b'));
    }
}
