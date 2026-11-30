<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient;

use Closure;
use LogicException;
use Throwable;

/**
 * A request that has been issued but whose status has not been read yet. wait() reads it, maps
 * errors and logs; it is idempotent. Dropping an unwaited instance reads the status too, so Symfony's
 * own response destructor never throws, and the failure is still logged once.
 */
final class PendingSend
{
    private bool $done = false;
    private ?Throwable $failure = null;

    /**
     * @internal Created by HttpTransport only.
     *
     * @param Closure(): void $finish Reads the status, logs and throws the mapped exception
     */
    public function __construct(private readonly Closure $finish)
    {
    }

    public function __destruct()
    {
        if ($this->done) {
            return;
        }

        try {
            $this->wait();
        } catch (Throwable) {
            // Already logged by wait(); a destructor must not throw.
        }
    }

    /**
     * @throws Throwable the mapped transport exception; later calls rethrow the same instance
     */
    public function wait(): void
    {
        if (!$this->done) {
            $this->done = true;
            try {
                ($this->finish)();
            } catch (Throwable $e) {
                $this->failure = $e;
            }
        }

        if ($this->failure !== null) {
            throw $this->failure;
        }
    }

    public function isDone(): bool
    {
        return $this->done;
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['done' => $this->done];
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new LogicException('PendingSend cannot be serialized');
    }

    /**
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        throw new LogicException('PendingSend cannot be unserialized');
    }
}
