<?php
declare(strict_types=1);

use Crustum\Ai\Contracts\Agent;
use Crustum\Ai\Test\Fixtures\Agents\AssistantAgent;
use Crustum\Ai\Trait\PromptableTrait;

test('broadcast channel parameters are typed as channel or channel list', function (): void {
    foreach ([Agent::class, PromptableTrait::class] as $class) {
        foreach (['broadcast', 'broadcastNow', 'broadcastOnQueue'] as $method) {
            $parameters = (new ReflectionMethod($class, $method))->getParameters();
            $channels = $parameters[1];
            $type = $channels->getType();
            $types = $type instanceof ReflectionUnionType
                ? array_map(static fn(ReflectionNamedType $named): string => $named->getName(), $type->getTypes())
                : [$type?->getName()];

            expect($types)->toContain('Crustum\\Broadcasting\\Channel\\Channel')
                ->and($types)->toContain('array')
                ->and($types)->not->toContain('mixed');
        }
    }
});

test('broadcasting to an invalid channel value fails at the type boundary', function (): void {
    expect(fn() => (new AssistantAgent())->broadcast('Hi', 123))
        ->toThrow(TypeError::class);
});
