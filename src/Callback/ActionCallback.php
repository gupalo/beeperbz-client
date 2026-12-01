<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient\Callback;

/**
 * An app action click as POSTed by the server. Get it from `CallbackVerifier::parse()` to have it
 * verified; `fromJson()` alone does not verify. Unknown JSON fields are ignored.
 *
 * Labels sent via rich markup (`toMarkup()`/`sendRich`) may arrive in `label` with backslash escapes on
 * current servers; JSON messages (`sendMessage`) deliver the label as written. Prefer the JSON builder
 * when the label matters.
 */
final readonly class ActionCallback
{
    public function __construct(
        public string $action,
        public string $label,
        public int $messageId,
        public string $messageText,
        public string $platform,
        public string $userId,
        public string $userName,
        public string $tokenName,
        public \DateTimeImmutable $clickedAt,
    ) {
    }

    /** @throws InvalidCallbackException "malformed body: <field>" */
    public static function fromJson(string $json): self
    {
        try {
            $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw self::malformed('json');
        }
        if (!is_array($data) || $data === [] || array_is_list($data)) {
            throw self::malformed('json');
        }
        if (($data['type'] ?? null) !== 'action') {
            throw self::malformed('type');
        }

        $message = is_array($data['message'] ?? null) ? $data['message'] : [];
        $user = is_array($data['user'] ?? null) ? $data['user'] : [];

        $id = $message['id'] ?? null;
        if (!is_int($id)) {
            throw self::malformed('message.id');
        }

        return new self(
            action: self::string($data, 'action', 'action'),
            label: self::string($data, 'label', 'label'),
            messageId: $id,
            messageText: self::string($message, 'text', 'message.text'),
            platform: self::string($user, 'platform', 'user.platform'),
            userId: self::string($user, 'id', 'user.id'),
            userName: self::string($user, 'name', 'user.name'),
            tokenName: self::string($data, 'token', 'token'),
            clickedAt: self::date(self::string($data, 'clicked_at', 'clicked_at')),
        );
    }

    /**
     * JSON body for the callback response (Content-Type: application/json, any 2xx).
     *
     * @throws \JsonException on invalid UTF-8
     */
    public static function reply(string $text): string
    {
        return json_encode(['text' => $text], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** @param array<mixed> $data */
    private static function string(array $data, string $key, string $field): string
    {
        $value = $data[$key] ?? null;
        if (!is_string($value)) {
            throw self::malformed($field);
        }

        return $value;
    }

    private static function date(string $value): \DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat(DATE_ATOM, $value)
            ?: \DateTimeImmutable::createFromFormat(DATE_RFC3339_EXTENDED, $value);
        if ($date === false) {
            throw self::malformed('clicked_at');
        }

        return $date;
    }

    private static function malformed(string $field): InvalidCallbackException
    {
        return new InvalidCallbackException('malformed body: ' . $field);
    }
}
