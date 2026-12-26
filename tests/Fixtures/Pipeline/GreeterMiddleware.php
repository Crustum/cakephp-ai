<?php
declare(strict_types=1);

namespace Crustum\Ai\Test\Fixtures\Pipeline;

use Closure;

/**
 * Pipeline middleware fixture with a constructor dependency.
 */
class GreeterMiddleware
{
    /**
     * @param \Crustum\Ai\Test\Fixtures\Pipeline\GreetingService $greeter Greeting dependency
     */
    public function __construct(
        protected GreetingService $greeter,
    ) {
    }

    /**
     * @param mixed $passable Value passing through the pipeline
     * @param \Closure $next Next layer
     * @return mixed
     */
    public function handle(mixed $passable, Closure $next): mixed
    {
        return $next((string)$passable . '>' . $this->greeter->greet());
    }
}
