<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient\Tests;

use Gupalo\BeeperbzClient\Markup;
use PHPUnit\Framework\TestCase;

final class MarkupTest extends TestCase
{
    /** The server's escapable set (beeperbz doc/rich-messages.md "Escaping"). */
    private const PUNCTUATION = '!"#$%&\'()*+,-./:;<=>?@[\]^_`{|}~';

    public function testEscapesEveryAsciiPunctuationCharacter(): void
    {
        self::assertSame(32, strlen(self::PUNCTUATION));

        foreach (str_split(self::PUNCTUATION) as $char) {
            self::assertSame('\\' . $char, Markup::escape($char), sprintf('char %s', $char));
        }
    }

    public function testLeavesEverythingElseUnchanged(): void
    {
        $text = "abc XYZ 0123 é ü Привіт 🚀\ttab\nnew line";

        self::assertSame($text, Markup::escape($text));
    }

    public function testEscapesMarkupInRealText(): void
    {
        self::assertSame(
            '\*\*not bold\*\* \_x\_ \~\~s\~\~ \`c\`',
            Markup::escape('**not bold** _x_ ~~s~~ `c`'),
        );
        self::assertSame("\\# not a header\n\\-\\-\\-\nKey\\:\\: v", Markup::escape("# not a header\n---\nKey:: v"));
        self::assertSame('\[a\]\(https\:\/\/u\)\{button\}', Markup::escape('[a](https://u){button}'));
    }

    public function testBackslashIsEscaped(): void
    {
        self::assertSame('C\:\\\\Users', Markup::escape('C:\Users'));
    }

    public function testEmptyString(): void
    {
        self::assertSame('', Markup::escape(''));
    }

    public function testNotIdempotent(): void
    {
        self::assertSame('\\\\\*', Markup::escape(Markup::escape('*')));
    }
}
