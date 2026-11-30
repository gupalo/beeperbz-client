<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class BeeperbzClient implements BeeperbzClientInterface
{
    /** Seconds; above the server's 3-5 s delay for unknown tokens. */
    public const float DEFAULT_TIMEOUT = 15.0;

    public function __construct(private readonly HttpTransport $transport)
    {
    }

    /**
     * Builds a client with a ready transport. Without $httpClient it creates a Symfony client with
     * DEFAULT_TIMEOUT, no retries and no logger of its own, so Symfony never logs the token URL.
     */
    public static function create(
        string $baseUrl,
        ?LoggerInterface $logger = null,
        ?HttpClientInterface $httpClient = null,
    ): self {
        $httpClient ??= HttpClient::create(['timeout' => self::DEFAULT_TIMEOUT]);

        return new self(new HttpTransport($httpClient, $baseUrl, $logger));
    }

    public function send(#[\SensitiveParameter] string $token, string $text): void
    {
        $this->sendAsync($token, $text)->wait();
    }

    public function sendRich(#[\SensitiveParameter] string $token, string $markup, InlineSyntax $inline = InlineSyntax::Markdown): void
    {
        $this->sendRichAsync($token, $markup, $inline)->wait();
    }

    public function sendMessage(#[\SensitiveParameter] string $token, Message $message): void
    {
        $this->sendMessageAsync($token, $message)->wait();
    }

    /**
     * Starts a plain-text send and returns at once; call wait() on the result to read the outcome.
     */
    public function sendAsync(#[\SensitiveParameter] string $token, string $text): PendingSend
    {
        return $this->transport->start($token, ['body' => ['text' => $text]]);
    }

    public function sendRichAsync(#[\SensitiveParameter] string $token, string $markup, InlineSyntax $inline = InlineSyntax::Markdown): PendingSend
    {
        return $this->transport->start($token, ['body' => [
            'text' => $markup,
            'format' => 'rich',
            'inline' => $inline->value,
        ]]);
    }

    public function sendMessageAsync(#[\SensitiveParameter] string $token, Message $message): PendingSend
    {
        return $this->transport->start($token, ['json' => $message->toArray()]);
    }
}
