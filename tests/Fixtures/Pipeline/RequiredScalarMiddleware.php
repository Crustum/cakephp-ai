<?php
declare(strict_types=1);

namespace Crustum\Ai\Test\Fixtures\Pipeline;

use Closure;

/**
 * Pipeline middleware fixture that cannot be constructed without arguments.
 */
class RequiredScalarMiddleware
{
    /**
     * @param string $required Required scalar dependency
     */
    public function __construct(
        protected string $required,
    ) {
    }

    /**
     * @param mixed $passable Value passing through the pipeline
     * @param \Closure $next Next layer
     * @return mixed
     */
    public function handle(mixed $passable, Closure $next): mixed
    {
        return $next($passable);
    }
}
