<?php
declare(strict_types=1);

namespace Crustum\Ai\Gateway\Xai\Trait;

use Cake\Utility\Hash;
use Crustum\Ai\Gateway\Trait\HandlesFailoverErrorsTrait;
use Crustum\Ai\Http\Contract\HttpResponseInterface;

/**
 * Handles xAI rejected API key errors.
 */
trait HandlesXaiErrorsTrait
{
    use HandlesFailoverErrorsTrait;

    /**
     * Determine if xAI rejected the request for a missing or invalid API key.
     *
     * @param \Crustum\Ai\Http\Contract\HttpResponseInterface $response HTTP response
     * @return bool
     */
    protected function isInvalidApiKey(HttpResponseInterface $response): bool
    {
        $error = Hash::get($response->getJson() ?? [], 'error');

        return match ($response->getStatusCode()) {
            401 => true,
            400 => is_string($error) && str_starts_with($error, 'Incorrect API key'),
            default => false,
        };
    }
}
