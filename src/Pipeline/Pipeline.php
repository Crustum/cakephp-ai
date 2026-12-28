<?php
declare(strict_types=1);

namespace Crustum\Ai\Pipeline;

use Cake\Container\ContainerInterface;
use Closure;
use Crustum\Ai\Support\PipeResolver;

/**
 * Middleware pipeline for agent prompts.
 *
 * Pipes may be closures, invokables, middleware objects exposing
 * handle($passable, $next), or class strings (optionally `Class@method`)
 * resolved through the injected container, falling back to the container
 * bound on Ai and finally to plain instantiation. To add middleware
 * behavior, create a small middleware object or closure and pass it to
 * through() — or extend this class and override then() when custom pipe
 * resolution is needed.
 */
class Pipeline
{
    protected mixed $passable;

    /**
     * @var array<int, mixed>
     */
    protected array $pipes = [];

    /**
     * @param \Cake\Container\ContainerInterface|null $container Container for class-string pipe resolution
     */
    public function __construct(
        protected ?ContainerInterface $container = null,
    ) {
    }

    /**
     * Set the object being sent through the pipeline.
     *
     * @param mixed $passable Object to send
     */
    public function send(mixed $passable): static
    {
        $this->passable = $passable;

        return $this;
    }

    /**
     * Set the array of pipes.
     *
     * @param array<int, mixed> $pipes Middleware pipes
     */
    public function through(array $pipes): static
    {
        $this->pipes = $pipes;

        return $this;
    }

    /**
     * Run the pipeline with a final destination callback.
     *
     * @param \Closure $destination Final callback
     */
    public function then(Closure $destination): mixed
    {
        $container = $this->container;
        $pipeline = array_reduce(
            array_reverse($this->pipes),
            fn(Closure $next, mixed $pipe): Closure => function (mixed $passable) use ($next, $pipe, $container): mixed {
                $resolved = PipeResolver::resolve($pipe, $container);

                if (is_callable($resolved)) {
                    return $resolved($passable, $next);
                }

                return $resolved->handle($passable, $next);
            },
            $destination,
        );

        return $pipeline($this->passable);
    }
}
