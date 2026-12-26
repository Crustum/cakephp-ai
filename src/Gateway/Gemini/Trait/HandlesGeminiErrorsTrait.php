<?php
declare(strict_types=1);

namespace Crustum\Ai\Gateway\Gemini\Trait;

use Cake\Utility\Hash;
use Crustum\Ai\Gateway\Trait\HandlesFailoverErrorsTrait;
use Crustum\Ai\Http\Contract\HttpResponseInterface;

/**
 * Handles Gemini rejected API key errors.
 */
trait HandlesGeminiErrorsTrait
{
    use HandlesFailoverErrorsTrait;

    /**
     * Determine if Gemini rejected the request for a missing or invalid API key.
     *
     * The Interactions API wraps its error body in a list.
     *
     * @param \Crustum\Ai\Http\Contract\HttpResponseInterface $response HTTP response
     * @return bool
     */
    protected function isInvalidApiKey(HttpResponseInterface $response): bool
    {
        $json = $response->getJson() ?? [];

        $error = Hash::get($json, '0.error') ?? Hash::get($json, 'error');

        if (!is_array($error)) {
            $error = [];
        }

        $message = is_string($error['message'] ?? null) ? $error['message'] : '';

        return match ($response->getStatusCode()) {
            401 => true,
            400 => collection(Hash::extract($error, 'details.{*}.reason'))->some(
                fn(mixed $reason): bool => $reason === 'API_KEY_INVALID',
            ),
            403 => str_contains($message, 'unregistered callers') || str_contains($message, 'reported as leaked'),
            default => false,
        };
    }
}
