<?php
declare(strict_types=1);

namespace Crustum\Ai\Storage;

use InvalidArgumentException;

/**
 * Pagination cursor for stored conversation messages.
 *
 * Carries the id of the last message on the previous page; the next page
 * continues with messages older than that id.
 */
class ConversationCursor
{
    /**
     * @param string $lastId Id of the last message on the previous page
     */
    public function __construct(public readonly string $lastId)
    {
    }

    /**
     * Encode the cursor for transport as a query parameter.
     *
     * Uses the URL-safe base64 alphabet without padding, so the token
     * survives being placed in a query string as-is.
     */
    public function encode(): string
    {
        return rtrim(strtr(base64_encode((string)json_encode(['last_id' => $this->lastId])), '+/', '-_'), '=');
    }

    /**
     * Decode a transported cursor.
     *
     * An empty cursor means "first page" and yields null. A non-empty
     * cursor that cannot be decoded is rejected instead of silently
     * restarting pagination from the newest page. Legacy standard-base64
     * tokens (with `+`/`/` and padding) are still accepted.
     *
     * @param string $encoded Encoded cursor
     * @throws \InvalidArgumentException When a non-empty cursor is malformed
     */
    public static function decode(string $encoded): ?self
    {
        $normalized = trim($encoded);

        if ($normalized === '') {
            return null;
        }

        $decoded = json_decode((string)base64_decode(strtr($normalized, '-_', '+/'), true), true);
        $lastId = is_array($decoded) ? ($decoded['last_id'] ?? null) : null;

        if (!is_string($lastId) || $lastId === '') {
            throw new InvalidArgumentException('Invalid conversation cursor.');
        }

        return new self($lastId);
    }
}
