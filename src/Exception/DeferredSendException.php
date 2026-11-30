<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient\Exception;

use Throwable;

/**
 * Thrown by DeferredBeeperbzClient::flush() after every queued send was attempted and at least one
 * failed. Not a TransportException: it can also hold e.g. an InvalidArgumentException for a bad
 * token. No previous exception is chained; the originals are in getFailures().
 *
 * Failures are listed in the order they were observed, not queue order: with a BeeperbzClient inside,
 * failures at start time (bad token, invalid payload) come before failures read by wait(). "first"
 * in the message is the first failure observed.
 */
final class DeferredSendException extends BeeperbzException
{
    /**
     * @param non-empty-list<Throwable> $failures
     */
    public function __construct(private readonly array $failures)
    {
        parent::__construct(sprintf(
            '%d deferred beeperbz send(s) failed; first: %s',
            count($failures),
            $failures[0]->getMessage(),
        ));
    }

    /**
     * @return non-empty-list<Throwable> in the order observed: start-time failures before wait-time ones
     */
    public function getFailures(): array
    {
        return $this->failures;
    }
}
