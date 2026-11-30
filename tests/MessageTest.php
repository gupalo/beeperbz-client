<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient\Tests;

use Gupalo\BeeperbzClient\Block\Button;
use Gupalo\BeeperbzClient\ButtonStyle;
use Gupalo\BeeperbzClient\InlineSyntax;
use Gupalo\BeeperbzClient\Message;
use PHPUnit\Framework\TestCase;

final class MessageTest extends TestCase
{
    public function testFullMessageSerialisesToServerSchema(): void
    {
        $message = Message::create()
            ->fallbackText('Deploy finished')
            ->inline(InlineSyntax::Markdown)
            ->header('Deploy finished')
            ->section('All checks **green**')
            ->fields(['Service' => 'api', 'Version' => '1.4.2'])
            ->divider()
            ->context('by CI')
            ->image('https://example.com/p.png', 'graph')
            ->buttons(
                Button::link('Logs', 'https://example.com/logs'),
                Button::link('Open', 'https://example.com', ButtonStyle::Primary),
            );

        self::assertSame(
            '{"text":"Deploy finished","inline":"markdown","blocks":['
            . '{"type":"header","text":"Deploy finished"},'
            . '{"type":"section","text":"All checks **green**"},'
            . '{"type":"fields","items":{"Service":"api","Version":"1.4.2"}},'
            . '{"type":"divider"},'
            . '{"type":"context","text":"by CI"},'
            . '{"type":"image","url":"https://example.com/p.png","alt":"graph"},'
            . '{"type":"buttons","items":[{"text":"Logs","url":"https://example.com/logs"},'
            . '{"text":"Open","url":"https://example.com","style":"primary"}]}]}',
            json_encode($message->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        );
    }

    public function testOptionalKeysOmitted(): void
    {
        self::assertSame(
            ['blocks' => [['type' => 'image', 'url' => 'https://example.com/p.png']]],
            Message::create()->image('https://example.com/p.png')->toArray(),
        );
    }

    public function testFieldsKeepScalarTypesAndAlwaysEncodeAsObject(): void
    {
        $typed = Message::create()->fields(['1' => 'a', 'n' => 3, 'b' => true]);
        self::assertSame(
            '{"blocks":[{"type":"fields","items":{"1":"a","n":3,"b":true}}]}',
            json_encode($typed->toArray(), JSON_THROW_ON_ERROR),
        );

        $empty = Message::create()->fields([]);
        self::assertSame(
            '{"blocks":[{"type":"fields","items":{}}]}',
            json_encode($empty->toArray(), JSON_THROW_ON_ERROR),
        );
    }

    public function testBuilderIsImmutable(): void
    {
        $a = Message::create();
        $b = $a->header('x');

        self::assertSame(['blocks' => []], $a->toArray());
        self::assertCount(1, $b->toArray()['blocks']);
        self::assertNotSame($a, $b);
    }
}
