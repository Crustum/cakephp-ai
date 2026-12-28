<?php
declare(strict_types=1);

namespace Crustum\Ai\Support;

use Cake\Container\ContainerInterface;
use Crustum\Ai\Ai;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionMethod;
use Throwable;

/**
 * Resolves pipeline pipes to callables or middleware objects.
 */
final class PipeResolver
{
    /**
     * Resolve a pipe to a callable or middleware object.
     *
     * @param mixed $pipe Closure, invokable, middleware object, or `Class@method` string
     * @param \Cake\Container\ContainerInterface|null $container Container for class-string resolution
     * @return mixed
     * @throws \InvalidArgumentException When a string pipe cannot be resolved.
     */
    public static function resolve(mixed $pipe, ?ContainerInterface $container = null): mixed
    {
        if (!is_string($pipe)) {
            return $pipe;
        }

        $method = null;
        $class = $pipe;

        if (str_contains($pipe, '@')) {
            [$class, $method] = explode('@', $pipe, 2);
        }

        $instance = self::resolveInstance($class, $container);

        if ($method === null) {
            return $instance;
        }

        if (!method_exists($instance, $method)) {
            throw new InvalidArgumentException(sprintf('Pipe method [%s] does not exist on [%s].', $method, $class));
        }

        return [$instance, $method];
    }

    /**
     * Resolve a pipe class to an instance.
     *
     * @param string $class Pipe class name
     * @param \Cake\Container\ContainerInterface|null $container Container for resolution
     * @return object
     * @throws \InvalidArgumentException When the class cannot be resolved.
     */
    protected static function resolveInstance(string $class, ?ContainerInterface $container): object
    {
        $container ??= Ai::hasContainer() ? Ai::container() : null;

        if ($container instanceof ContainerInterface && $container->has($class)) {
            try {
                $resolved = $container->get($class);

                if (is_object($resolved)) {
                    return $resolved;
                }
            } catch (Throwable) {
                // Fall through to make() and plain instantiation.
            }
        }

        if ($container instanceof ContainerInterface) {
            try {
                return Ai::make($class);
            } catch (Throwable) {
                // Fall through to plain instantiation.
            }
        }

        if (!class_exists($class)) {
            throw new InvalidArgumentException(sprintf('Pipe class [%s] does not exist.', $class));
        }

        $reflection = new ReflectionClass($class);
        $constructor = $reflection->getConstructor();

        if ($reflection->isInstantiable() && (!$constructor instanceof ReflectionMethod || $constructor->getNumberOfRequiredParameters() === 0)) {
            return $reflection->newInstance();
        }

        throw new InvalidArgumentException(sprintf('Pipe class [%s] could not be resolved.', $class));
    }
}
