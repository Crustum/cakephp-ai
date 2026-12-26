<?php
declare(strict_types=1);

namespace Crustum\Ai\Test\Fixtures\Pipeline;

use Closure;

/**
 * Pipeline middleware fixture invoked through a named method.
 */
class MethodMiddleware
{
    /**
     * @param mixed $passable Value passing through the pipeline
     * @param \Closure $next Next layer
     * @return mixed
     */
    public function wrap(mixed $passable, Closure $next): mixed
    {
        return $next((string)$passable . '>wrapped');
    }
}
