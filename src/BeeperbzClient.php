<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient;

final class BeeperbzClient implements BeeperbzClientInterface
{
    public function __construct(private readonly HttpTransport $transport)
    {
    }

    public function send(#[\SensitiveParameter] string $token, string $text): void
    {
        $this->transport->post($token, ['body' => ['text' => $text]]);
    }

    public function sendRich(#[\SensitiveParameter] string $token, string $markup, InlineSyntax $inline = InlineSyntax::Markdown): void
    {
        $this->transport->post($token, ['body' => [
            'text' => $markup,
            'format' => 'rich',
            'inline' => $inline->value,
        ]]);
    }

    public function sendMessage(#[\SensitiveParameter] string $token, Message $message): void
    {
        $this->transport->post($token, ['json' => $message->toArray()]);
    }
}
