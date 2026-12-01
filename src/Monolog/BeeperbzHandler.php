<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient\Monolog;

use Gupalo\BeeperbzClient\BeeperbzClientInterface;
use Gupalo\BeeperbzClient\Internal\Text;
use Gupalo\BeeperbzClient\Markup;
use Gupalo\BeeperbzClient\Message;
use Monolog\Handler\AbstractHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Monolog\Processor\PsrLogMessageProcessor;
use Psr\SimpleCache\CacheInterface;

/**
 * Buffers records at or above a level and sends them as one summary message on flush(), close()
 * or reset(). PSR-3 {placeholders} are interpolated, invalid UTF-8 is scrubbed and each record line
 * is capped. Send failures are swallowed: an alert must never break (or log into) the app.
 *
 * Repeats (same channel, level, message template and exception class/location) are grouped into
 * one line with a count, and a group already sent within $dedupeTtl seconds is suppressed and
 * counted instead. The window lives in $cache (PSR-16) when given, otherwise in this instance.
 * $dedupeTtl = 0 turns suppression off; grouping is always on.
 */
final class BeeperbzHandler extends AbstractHandler
{
    /** @var array<string, array{record: LogRecord, count: int, last: \DateTimeImmutable}> keyed by dedupe key */
    private array $buffer = [];
    private int $total = 0;
    private bool $sending = false;
    private readonly int $maxRecords;
    private readonly DedupeStore $store;
    /** Wrapped so var_export(), (array) casts and dumpers never show it; unwrapped only at send time. */
    private readonly \SensitiveParameterValue $token;
    private readonly PsrLogMessageProcessor $interpolator;

    public function __construct(
        private readonly BeeperbzClientInterface $client,
        #[\SensitiveParameter] string $token,
        int|string|Level $level = Level::Error,
        bool $bubble = true,
        int $maxRecords = 10,
        private readonly ?string $title = null,
        ?CacheInterface $cache = null,
        private readonly int $dedupeTtl = 300,
    ) {
        parent::__construct($level, $bubble);
        $this->token = new \SensitiveParameterValue($token);
        $this->interpolator = new PsrLogMessageProcessor();
        $this->maxRecords = max(1, $maxRecords);
        $this->store = $cache !== null ? new Psr16DedupeStore($cache) : new ArrayDedupeStore();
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
        $key = self::dedupeKey($record);
        if (isset($this->buffer[$key])) {
            ++$this->buffer[$key]['count'];
            $this->buffer[$key]['last'] = $record->datetime;
        } elseif (count($this->buffer) < $this->maxRecords) {
            try {
                $record = ($this->interpolator)($record);
            } catch (\Throwable) {
                // A context value whose __toString() throws: keep the raw message rather than break the app.
            }
            $this->buffer[$key] = ['record' => $record, 'count' => 1, 'last' => $record->datetime];
        }

        return false === $this->bubble;
    }

    public function flush(): void
    {
        if ($this->buffer === [] || $this->sending) {
            return;
        }

        $groups = $this->buffer;
        $overflow = $this->total - array_sum(array_column($groups, 'count'));
        $this->buffer = [];
        $this->total = 0;

        $this->sending = true;
        try {
            /** @var string $token */
            $token = $this->token->getValue();
            $entryTtl = max($this->dedupeTtl * 2, 3600);
            if ($this->store instanceof ArrayDedupeStore) {
                $this->store->prune();
            }

            $sent = [];
            foreach ($groups as $key => $group) {
                $suppressed = 0;
                if ($this->dedupeTtl > 0) {
                    // 57 chars of [a-z0-9.]: within the 64 that PSR-16 guarantees.
                    $cacheKey = 'beeperbz.' . substr(hash('sha256', $token . "\0" . $key), 0, 48);
                    $now = $group['last']->getTimestamp();
                    $entry = $this->store->get($cacheKey);
                    if ($entry !== null && $now - $entry['sentAt'] >= 0 && $now - $entry['sentAt'] < $this->dedupeTtl) {
                        $this->store->set($cacheKey, ['sentAt' => $entry['sentAt'], 'suppressed' => $entry['suppressed'] + $group['count']], $entryTtl);
                        continue;
                    }
                    $suppressed = $entry['suppressed'] ?? 0;
                    $group['cacheKey'] = $cacheKey;
                    $group['now'] = $now;
                }
                $group['suppressed'] = $suppressed;
                $sent[] = $group;
            }
            if ($sent === [] && $overflow <= 0) {
                return;
            }

            // Overflow records are never silently dropped: if every shown group is suppressed, the
            // overflow still goes out on its own (the new error could be among it).
            $message = $sent === []
                ? $this->buildOverflowMessage($groups[array_key_first($groups)]['record'], $overflow)
                : $this->buildMessage($sent, $overflow);
            $this->client->sendMessage($token, $message);

            // Only a send that returned starts a quiet window.
            foreach ($sent as $group) {
                if (isset($group['cacheKey'], $group['now'])) {
                    $this->store->set($group['cacheKey'], ['sentAt' => $group['now'], 'suppressed' => 0], $entryTtl);
                }
            }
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

    /** channel | LEVEL | raw template | exception class | exception file:line */
    private static function dedupeKey(LogRecord $record): string
    {
        $exception = $record->context['exception'] ?? null;
        $location = $exception instanceof \Throwable
            ? [$exception::class, $exception->getFile() . ':' . $exception->getLine()]
            : ['', ''];

        return implode('|', [$record->channel, strtoupper($record->level->getName()), $record->message, ...$location]);
    }

    /** Only overflow is left to report: header, Channel, Records and a `+N more` context, no section. */
    private function buildOverflowMessage(LogRecord $first, int $overflow): Message
    {
        $header = Text::header($this->title ?? sprintf('%d more log records', $overflow));

        return Message::create()
            ->header($header)
            ->fields(['Channel' => Markup::escape(Text::clean($first->channel)), 'Records' => $overflow])
            ->context(sprintf('+%d more', $overflow))
            ->fallbackText($header);
    }

    /** @param non-empty-list<array{record: LogRecord, count: int, suppressed: int}> $groups */
    private function buildMessage(array $groups, int $overflow): Message
    {
        $first = $groups[0]['record'];
        $highest = $first->level;
        $records = $overflow;
        foreach ($groups as $group) {
            if ($group['record']->level->value > $highest->value) {
                $highest = $group['record']->level;
            }
            $records += $group['count'];
        }
        $levelName = strtoupper($highest->getName());

        $fallback = Text::header($this->title ?? sprintf('%s: %s', $levelName, $first->message));
        // A derived header is log text: escape it so the server shows it as written. A title is the app's own markup.
        $header = $this->title !== null ? $fallback : Markup::escape($fallback);

        $lines = [];
        foreach ($groups as $group) {
            $record = $group['record'];
            $line = Text::cap(sprintf('%s %s %s', $record->datetime->format('H:i:s'), strtoupper($record->level->getName()), Text::clean($record->message)));
            if ($group['count'] > 1) {
                $line .= sprintf(' (×%d)', $group['count']);
            }
            if ($group['suppressed'] > 0) {
                $line .= sprintf(' (+%d repeats suppressed)', $group['suppressed']);
            }
            $lines[] = $line;
            $exception = $record->context['exception'] ?? null;
            if ($exception instanceof \Throwable) {
                $lines[] = Text::cap(Text::clean($exception::class . ': ' . $exception->getMessage()));
            }
        }

        $message = Message::create()
            ->header($header)
            ->fields(['Channel' => Markup::escape(Text::clean($first->channel)), 'Level' => $levelName, 'Records' => $records]);
        foreach (Text::fencedSections($lines) as $section) {
            $message = $message->section($section);
        }

        if ($overflow > 0) {
            $message = $message->context(sprintf('+%d more', $overflow));
        }

        return $message->fallbackText($fallback);
    }
}
