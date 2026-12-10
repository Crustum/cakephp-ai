<?php
declare(strict_types=1);

namespace Crustum\Ai\Attributes;

use Attribute;

/**
 * Cache Messages Attribute
 *
 * Marks an agent's conversation history for automatic prompt caching.
 * Adds a cache point after the last message so the next step reads the
 * history from cache. Accepts an optional TTL ('5m' or '1h').
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class CacheMessages
{
    /**
     * Constructor.
     *
     * @param string|null $ttl Cache TTL ('5m' or '1h')
     */
    public function __construct(public ?string $ttl = null)
    {
    }
}
