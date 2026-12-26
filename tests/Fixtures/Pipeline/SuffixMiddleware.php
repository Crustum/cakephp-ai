<?php
declare(strict_types=1);

namespace Crustum\Ai\Test\Fixtures\Pipeline;

use Closure;

/**
 * No-argument string-resolvable pipeline middleware fixture.
 */
class SuffixMiddleware
{
    /**
     * @param mixed $passable Value passing through the pipeline
     * @param \Closure $next Next layer
     * @return mixed
     */
    public function handle(mixed $passable, Closure $next): mixed
    {
        return $next((string)$passable . '>suffix');
    }
}
