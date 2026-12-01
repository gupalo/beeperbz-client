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

    public function testSlackLengthCountsEntityExpansion(): void
    {
        self::assertSame(3, Text::slackLength('abc'));
        // & -> &amp; (+4), < -> &lt; (+3), > -> &gt; (+3)
        self::assertSame(1 + 5 + 1 + 4 + 1 + 4, Text::slackLength('a&b<c>'));
        self::assertSame(2, Text::slackLength('éж'));
    }

    public function testFencedSectionsKeepsEachSectionWithinBudget(): void
    {
        $lines = array_fill(0, 30, str_repeat('<', 400));
        $sections = Text::fencedSections($lines);

        self::assertGreaterThan(1, count($sections));
        $rejoined = [];
        foreach ($sections as $section) {
            self::assertStringStartsWith("```\n", $section);
            self::assertStringEndsWith("\n```", $section);
            self::assertLessThanOrEqual(2900, Text::slackLength($section));
            foreach (explode("\n", substr($section, 4, -4)) as $line) {
                $rejoined[] = $line;
            }
        }
        self::assertSame($lines, $rejoined, 'no line is lost, split or reordered');
    }

    public function testFencedSectionsSmallInput(): void
    {
        self::assertSame(["```\na\nb\n```"], Text::fencedSections(['a', 'b']));
        self::assertSame(["```\na'''b\n```"], Text::fencedSections(['a```b']));
        self::assertCount(0, Text::fencedSections([]));
    }
}
