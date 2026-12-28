<?php
declare(strict_types=1);

use Cake\Container\Container;
use Cake\Container\ReflectionContainer;
use Crustum\Ai\Pipeline\Pipeline;
use Crustum\Ai\Test\Fixtures\Pipeline\GreeterMiddleware;
use Crustum\Ai\Test\Fixtures\Pipeline\GreetingService;
use Crustum\Ai\Test\Fixtures\Pipeline\MethodMiddleware;
use Crustum\Ai\Test\Fixtures\Pipeline\RequiredScalarMiddleware;
use Crustum\Ai\Test\Fixtures\Pipeline\SuffixMiddleware;

test('string pipes are resolved to middleware instances', function (): void {
    $result = (new Pipeline())
        ->send('start')
        ->through([SuffixMiddleware::class])
        ->then(fn($passable) => $passable);

    expect($result)->toBe('start>suffix');
});

test('string pipes are resolved through the injected container', function (): void {
    $container = new Container();
    $container->delegate(new ReflectionContainer());
    $container->addShared(GreetingService::class, fn(): GreetingService => new GreetingService());

    $result = (new Pipeline($container))
        ->send('start')
        ->through([GreeterMiddleware::class])
        ->then(fn($passable) => $passable);

    expect($result)->toBe('start>hello');
});

test('class at method pipes are resolved to the named method', function (): void {
    $result = (new Pipeline())
        ->send('start')
        ->through([MethodMiddleware::class . '@wrap'])
        ->then(fn($passable) => $passable);

    expect($result)->toBe('start>wrapped');
});

test('unknown and unresolvable string pipes throw an invalid argument exception', function (): void {
    expect(fn(): mixed => (new Pipeline())->send('start')->through(['No\Such\Pipe'])->then(fn($passable) => $passable))
        ->toThrow(InvalidArgumentException::class);

    expect(fn(): mixed => (new Pipeline())->send('start')->through([RequiredScalarMiddleware::class])->then(fn($passable) => $passable))
        ->toThrow(InvalidArgumentException::class);
});

test('closure and instance pipes keep working in declaration order', function (): void {
    $result = (new Pipeline())
        ->send('start')
        ->through([
            fn($passable, $next) => $next($passable . '>closure'),
            new SuffixMiddleware(),
        ])
        ->then(fn($passable) => $passable);

    expect($result)->toBe('start>closure>suffix');
});
