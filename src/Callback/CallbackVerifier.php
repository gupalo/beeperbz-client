<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient\Callback;

/**
 * Verifies the HMAC-SHA256 signature of an app action callback: "v1=" . hmac("v1:{timestamp}:{rawBody}"),
 * plus a replay window around the timestamp. Pass the raw request body, byte for byte.
 */
final class CallbackVerifier
{
    /** Wrapped so var_export(), (array) casts and dumpers never show it. */
    private readonly \SensitiveParameterValue $secret;

    public function __construct(#[\SensitiveParameter] string $secret, private readonly int $tolerance = 300)
    {
        if ($secret === '') {
            throw new \InvalidArgumentException('The callback secret must not be empty.');
        }
        if ($tolerance < 0) {
            throw new \InvalidArgumentException('The tolerance must not be negative.');
        }
        $this->secret = new \SensitiveParameterValue($secret);
    }

    public function verify(string $rawBody, ?string $timestamp, #[\SensitiveParameter] ?string $signature, ?int $now = null): bool
    {
        return $this->check($rawBody, $timestamp, $signature, $now) === null;
    }

    /** @throws InvalidCallbackException */
    public function parse(string $rawBody, ?string $timestamp, #[\SensitiveParameter] ?string $signature, ?int $now = null): ActionCallback
    {
        $failure = $this->check($rawBody, $timestamp, $signature, $now);
        if ($failure !== null) {
            throw new InvalidCallbackException($failure);
        }

        return ActionCallback::fromJson($rawBody);
    }

    /** @return string|null the failure message, or null when valid */
    private function check(string $rawBody, ?string $timestamp, ?string $signature, ?int $now): ?string
    {
        if ($timestamp === null || $signature === null || preg_match('/^\d{1,12}$/D', $timestamp) !== 1) {
            return 'invalid signature';
        }

        /** @var string $secret */
        $secret = $this->secret->getValue();
        $expected = 'v1=' . hash_hmac('sha256', "v1:$timestamp:$rawBody", $secret);
        if (!hash_equals($expected, $signature)) {
            return 'invalid signature';
        }
        if (abs(($now ?? time()) - (int) $timestamp) > $this->tolerance) {
            return 'timestamp outside the allowed window';
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['tolerance' => $this->tolerance];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new \LogicException('CallbackVerifier cannot be serialized: it holds a secret.');
    }

    /** @param array<mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new \LogicException('CallbackVerifier cannot be unserialized.');
    }
}
