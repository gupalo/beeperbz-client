<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient;

use Countable;
use Gupalo\BeeperbzClient\Exception\DeferredSendException;
use LogicException;
use Throwable;

/**
 * Queues sends and fires them together on flush(). With a BeeperbzClient inside, the requests
 * overlap, so they may reach the chat out of order. Call flush() (or reset(), which never throws)
 * explicitly, e.g. on kernel.terminate or after each worker message; the destructor flushes what is
 * left and swallows failures, which the transport has already logged.
 */
final class DeferredBeeperbzClient implements BeeperbzClientInterface, Countable
{
    /** @var list<array{0: string, 1: \SensitiveParameterValue, 2: list<mixed>}> Tokens stay wrapped until send time. */
    private array $queue = [];

    public function __construct(private readonly BeeperbzClientInterface $client)
    {
    }

    public function __destruct()
    {
        try {
            $this->flush();
        } catch (Throwable) {
            // Transport failures are already logged; a destructor must not throw.
        }
    }

    public function send(#[\SensitiveParameter] string $token, string $text): void
    {
        $this->queue[] = ['send', new \SensitiveParameterValue($token), [$text]];
    }

    public function sendRich(#[\SensitiveParameter] string $token, string $markup, InlineSyntax $inline = InlineSyntax::Markdown): void
    {
        $this->queue[] = ['sendRich', new \SensitiveParameterValue($token), [$markup, $inline]];
    }

    public function sendMessage(#[\SensitiveParameter] string $token, Message $message): void
    {
        $this->queue[] = ['sendMessage', new \SensitiveParameterValue($token), [$message]];
    }

    /**
     * Sends everything queued, keeps going after failures, then throws one aggregate.
     *
     * @throws DeferredSendException if any send failed
     */
    public function flush(): void
    {
        $queue = $this->queue;
        $this->queue = [];

        $failures = [];
        $pending = [];

        foreach ($queue as [$method, $secret, $args]) {
            try {
                /** @var string $token */
                $token = $secret->getValue();
                if ($this->client instanceof BeeperbzClient) {
                    $pending[] = match ($method) {
                        'send' => $this->client->sendAsync($token, $args[0]),
                        'sendRich' => $this->client->sendRichAsync($token, $args[0], $args[1]),
                        default => $this->client->sendMessageAsync($token, $args[0]),
                    };
                } else {
                    match ($method) {
                        'send' => $this->client->send($token, $args[0]),
                        'sendRich' => $this->client->sendRich($token, $args[0], $args[1]),
                        default => $this->client->sendMessage($token, $args[0]),
                    };
                }
            } catch (Throwable $e) {
                $failures[] = $e;
            }
        }

        foreach ($pending as $send) {
            try {
                $send->wait();
            } catch (Throwable $e) {
                $failures[] = $e;
            }
        }

        if ($failures !== []) {
            throw new DeferredSendException($failures);
        }
    }

    /**
     * Flushes, for long-running runtimes between jobs (e.g. Symfony's kernel.reset tag, called by the
     * services resetter after each Messenger message). Unlike flush() it never throws: it swallows
     * DeferredSendException, because the resetter runs outside the worker's error handling and a
     * beeperbz outage must not stop the worker. Each failure was already logged by the transport.
     */
    public function reset(): void
    {
        try {
            $this->flush();
        } catch (DeferredSendException) {
            // Already logged by the transport; a failed alert must not stop the worker.
        }
    }

    public function count(): int
    {
        return count($this->queue);
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['queued' => count($this->queue)];
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new LogicException('DeferredBeeperbzClient cannot be serialized');
    }

    /**
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        throw new LogicException('DeferredBeeperbzClient cannot be unserialized');
    }
}
