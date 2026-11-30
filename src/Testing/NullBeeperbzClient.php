<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient\Testing;

use Gupalo\BeeperbzClient\BeeperbzClientInterface;
use Gupalo\BeeperbzClient\InlineSyntax;
use Gupalo\BeeperbzClient\Message;

/**
 * Sends nothing. For tests, and for environments where notifications are switched off.
 */
final class NullBeeperbzClient implements BeeperbzClientInterface
{
    public function send(#[\SensitiveParameter] string $token, string $text): void
    {
    }

    public function sendRich(#[\SensitiveParameter] string $token, string $markup, InlineSyntax $inline = InlineSyntax::Markdown): void
    {
    }

    public function sendMessage(#[\SensitiveParameter] string $token, Message $message): void
    {
    }
}
