<?php
declare(strict_types=1);

namespace Crustum\Ai\Exception;

use Cake\Http\Client\Exception\ClientException;
use Throwable;

/**
 * Exception thrown when a provider rejects the request for a missing or invalid API key.
 *
 * Triggered when an AI provider returns a 401, or a provider-specific
 * rejected-key signal. Auth failures are not failoverable: they surface
 * immediately instead of retrying the next provider with a bad key.
 */
class InvalidApiKeyException extends ClientException
{
    /**
     * Provider that rejected the key.
     */
    public string $provider = '';

    /**
     * @param string $message Exception message
     * @param int $code Exception code (HTTP status)
     * @param \Throwable|null $previous Previous exception
     * @param string $provider Provider that rejected the key
     * @param string|null $body Raw provider response body
     */
    public function __construct(string $message, int $code = 0, ?Throwable $previous = null, string $provider = '', protected ?string $body = null)
    {
        parent::__construct($message, $code, $previous);

        $this->provider = $provider;
    }

    /**
     * Create a new exception for a provider with a missing or invalid API key.
     *
     * @param string $provider The provider name
     * @param int $code Exception code
     * @param \Throwable|null $previous Previous exception
     * @param string|null $body Raw provider response body
     */
    public static function forProvider(string $provider, int $code = 0, ?Throwable $previous = null, ?string $body = null): self
    {
        return new self(
            'Missing or invalid API key for AI provider [' . $provider . '].',
            $code,
            $previous,
            $provider,
            $body,
        );
    }

    /**
     * Get the raw provider response body, when captured.
     *
     * @return string|null
     */
    public function body(): ?string
    {
        return $this->body;
    }
}
