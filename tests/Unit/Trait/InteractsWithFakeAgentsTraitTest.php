<?php
declare(strict_types=1);

use Crustum\Ai\Trait\InteractsWithFakeAgentsTrait;

test('re-faking an agent preserves recorded prompts', function (): void {
    $manager = new class {
        use InteractsWithFakeAgentsTrait;
    };

    $recorded = new ReflectionProperty($manager, 'recordedPrompts');
    $recorded->setValue($manager, ['SomeAgent' => ['prompt-1']]);

    $queued = new ReflectionProperty($manager, 'recordedQueuedPrompts');
    $queued->setValue($manager, ['SomeAgent' => ['queued-1']]);

    $manager->fakeAgent('SomeAgent', ['first']);
    $manager->fakeAgent('SomeAgent', ['second']);

    expect($recorded->getValue($manager))->toBe(['SomeAgent' => ['prompt-1']])
        ->and($queued->getValue($manager))->toBe(['SomeAgent' => ['queued-1']]);
});
