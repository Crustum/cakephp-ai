<?php
declare(strict_types=1);

namespace Crustum\Ai\Test\Fixtures\Pipeline;

use Closure;
use Crustum\Ai\Gateway\StepResult;
use Crustum\Ai\PendingStep;

/**
 * Step middleware fixture with a constructor dependency.
 */
class DependentStepMiddleware
{
    public static int $invocations = 0;

    /**
     * @param \Crustum\Ai\Test\Fixtures\Pipeline\GreetingService $greeter Greeting dependency
     */
    public function __construct(
        protected GreetingService $greeter,
    ) {
    }

    /**
     * @param \Crustum\Ai\PendingStep $step Pending step
     * @param \Closure $next Next layer
     * @return \Crustum\Ai\Gateway\StepResult
     */
    public function handle(PendingStep $step, Closure $next): StepResult
    {
        static::$invocations++;

        return $next($step);
    }
}
