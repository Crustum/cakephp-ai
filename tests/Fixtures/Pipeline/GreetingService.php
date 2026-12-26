<?php
declare(strict_types=1);

namespace Crustum\Ai\Test\Fixtures\Pipeline;

/**
 * Dependency fixture for container-resolved pipeline middleware.
 */
class GreetingService
{
    /**
     * @return string
     */
    public function greet(): string
    {
        return 'hello';
    }
}
