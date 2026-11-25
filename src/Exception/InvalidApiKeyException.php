<?php
declare(strict_types=1);

namespace Crustum\Ai\Exception;

use Cake\Http\Client\Exception\ClientException;
use Throwable;

/**
 * Exception thrown when a provider rejects the request for a missing or invalid API key.
 *
 * Triggered when an AI provider returns a 401, or a provider-specific
 * rejected-key signal. Supports failover to alternative providers.
 */
class InvalidApiKeyException extends ClientException implements FailoverableException
{
    /**
     * Create a new exception for a provider with a missing or invalid API key.
     *
     * @param string $provider The provider name
     * @param int $code Exception code
     * @param \Throwable|null $previous Previous exception
     */
    public static function forProvider(string $provider, int $code = 0, ?Throwable $previous = null): self
    {
        return new self(
            'Missing or invalid API key for AI provider [' . $provider . '].',
            $code,
            $previous,
        );
    }
}
