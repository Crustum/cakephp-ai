<?php
declare(strict_types=1);

namespace Crustum\Ai\Gateway\LaravelCloud\Trait;

use Cake\Utility\Hash;
use Crustum\Ai\Http\Contract\HttpResponseInterface;

/**
 * Handles Laravel Cloud AI gateway errors.
 */
trait HandlesLaravelCloudErrorsTrait
{
    /**
     * Determine if the key was rejected: a 401, a 403, or a 429 "rate_limited" lockout without a Retry-After header.
     *
     * @param \Crustum\Ai\Http\Contract\HttpResponseInterface $response HTTP response
     * @return bool
     */
    protected function isInvalidApiKey(HttpResponseInterface $response): bool
    {
        $status = $response->getStatusCode();

        if ($status === 401 || $status === 403) {
            return true;
        }

        $json = $response->getJson();

        return $status === 429
            && Hash::get(is_array($json) ? $json : [], 'error.code') === 'rate_limited'
            && $response->getHeaderLine('Retry-After') === '';
    }

    /**
     * The status codes that indicate the gateway or its upstream is transiently unavailable.
     *
     * @return list<int>
     */
    protected function overloadedStatusCodes(): array
    {
        return [500, 502, 503, 504, 520, 522, 524, 529];
    }
}
