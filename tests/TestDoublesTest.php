<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient\Tests;

use Gupalo\BeeperbzClient\BeeperbzClientInterface;
use Gupalo\BeeperbzClient\InlineSyntax;
use Gupalo\BeeperbzClient\Message;
use Gupalo\BeeperbzClient\Testing\InMemoryBeeperbzClient;
use Gupalo\BeeperbzClient\Testing\NullBeeperbzClient;
use Gupalo\BeeperbzClient\Testing\SentMessage;
use PHPUnit\Framework\TestCase;

final class TestDoublesTest extends TestCase
{
    public function testNullClientImplementsInterfaceAndDoesNothing(): void
    {
        $client = new NullBeeperbzClient();

        self::assertInstanceOf(BeeperbzClientInterface::class, $client);
        $client->send('t1', 'a');
        $client->sendRich('t1', '# a');
        $client->sendMessage('t1', Message::create()->section('a'));
        $this->addToAssertionCount(1);
    }

    public function testInMemoryClientRecordsEverySendInOrder(): void
    {
        $client = new InMemoryBeeperbzClient();
        $message = Message::create()->header('Deploy')->section('done');

        $client->send('t1', 'plain');
        $client->sendRich('t2', '# rich', InlineSyntax::Mrkdwn);
        $client->sendMessage('t3', $message);

        $sent = $client->getSent();
        self::assertCount(3, $sent);

        self::assertEquals(new SentMessage(SentMessage::SEND, 't1', 'plain', null, null), $sent[0]);
        self::assertEquals(new SentMessage(SentMessage::SEND_RICH, 't2', '# rich', InlineSyntax::Mrkdwn, null), $sent[1]);
        self::assertSame(SentMessage::SEND_MESSAGE, $sent[2]->method);
        self::assertSame('t3', $sent[2]->token);
        self::assertNull($sent[2]->text);
        self::assertSame($message, $sent[2]->message);
    }

    public function testInMemoryClientDefaultsRichInlineToMarkdown(): void
    {
        $client = new InMemoryBeeperbzClient();
        $client->sendRich('t1', '# rich');

        self::assertSame(InlineSyntax::Markdown, $client->getSent()[0]->inline);
    }

    public function testInMemoryClientReset(): void
    {
        $client = new InMemoryBeeperbzClient();
        $client->send('t1', 'a');
        $client->reset();

        self::assertSame([], $client->getSent());
    }
}
