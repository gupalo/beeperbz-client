<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient\Monolog;

use Gupalo\BeeperbzClient\BeeperbzClientInterface;
use Gupalo\BeeperbzClient\Message;
use Monolog\Handler\AbstractHandler;
use Monolog\Level;
use Monolog\LogRecord;

/**
 * Buffers records at or above a level and sends them as one summary message on flush(), close()
 * or reset(). Send failures are swallowed: an alert must never break (or log into) the app.
 */
final class BeeperbzHandler extends AbstractHandler
{
    private const HEADER_MAX = 150;

    /** @var list<LogRecord> */
    private array $buffer = [];
    private int $total = 0;
    private bool $sending = false;
    private readonly int $maxRecords;

    public function __construct(
        private readonly BeeperbzClientInterface $client,
        #[\SensitiveParameter] private readonly string $token,
        int|string|Level $level = Level::Error,
        bool $bubble = true,
        int $maxRecords = 10,
        private readonly ?string $title = null,
    ) {
        parent::__construct($level, $bubble);
        $this->maxRecords = max(1, $maxRecords);
    }

    public function handle(LogRecord $record): bool
    {
        if (!$this->isHandling($record)) {
            return false;
        }

        if ($this->sending) {
            return false === $this->bubble;
        }

        ++$this->total;
        if (count($this->buffer) < $this->maxRecords) {
            $this->buffer[] = $record;
        }

        return false === $this->bubble;
    }

    public function flush(): void
    {
        if ($this->buffer === [] || $this->sending) {
            return;
        }

        $records = $this->buffer;
        $total = $this->total;
        $this->buffer = [];
        $this->total = 0;

        $this->sending = true;
        try {
            $this->client->sendMessage($this->token, $this->buildMessage($records, $total));
        } catch (\Throwable) {
            // Swallowed on purpose: no rethrow, and no logging that could feed back into this handler.
        } finally {
            $this->sending = false;
        }
    }

    public function close(): void
    {
        $this->flush();
    }

    public function reset(): void
    {
        $this->flush();
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['buffered' => count($this->buffer), 'total' => $this->total];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new \LogicException('BeeperbzHandler cannot be serialized: it holds a token.');
    }

    /** @param array<mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new \LogicException('BeeperbzHandler cannot be unserialized.');
    }

    /** @param non-empty-list<LogRecord> $records */
    private function buildMessage(array $records, int $total): Message
    {
        $highest = $records[0]->level;
        foreach ($records as $record) {
            if ($record->level->value > $highest->value) {
                $highest = $record->level;
            }
        }
        $levelName = strtoupper($highest->getName());

        $header = $this->title ?? sprintf('%s: %s', $levelName, $records[0]->message);
        $header = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $header)), 0, self::HEADER_MAX);

        $lines = [];
        foreach ($records as $record) {
            $lines[] = sprintf('%s %s %s', $record->datetime->format('H:i:s'), strtoupper($record->level->getName()), $record->message);
            $exception = $record->context['exception'] ?? null;
            if ($exception instanceof \Throwable) {
                $lines[] = $exception::class . ': ' . $exception->getMessage();
            }
        }
        // The server has no escape syntax; a fenced block is kept verbatim, so only the fence needs guarding.
        $body = str_replace('```', "'''", implode("\n", $lines));

        $message = Message::create()
            ->header($header)
            ->fields(['Channel' => $records[0]->channel, 'Level' => $levelName, 'Records' => $total])
            ->section("```\n" . $body . "\n```");

        if ($total > count($records)) {
            $message = $message->context(sprintf('+%d more', $total - count($records)));
        }

        return $message->fallbackText($header);
    }
}
