<?php
declare(strict_types=1);

use Cake\Queue\Job\Message;
use Crustum\Ai\Ai;
use Crustum\Ai\AiManager;
use Crustum\Ai\Job\PendingDispatch;
use Crustum\Ai\Queue\AiJobProcessor;
use Crustum\Ai\Registry\ProviderRegistry;
use Crustum\Ai\Test\Fixtures\Jobs\FailingJob;
use Crustum\Ai\Test\Fixtures\Jobs\NestedOnDemandDispatchJob;
use Crustum\Ai\Test\Fixtures\Jobs\OnDemandBuildingJob;
use Crustum\Ai\Test\Fixtures\Jobs\PlainJob;
use Crustum\Ai\Test\Fixtures\Jobs\ResponseReturningJob;
use Crustum\Ai\Test\Fixtures\Jobs\SucceedingJob;
use Crustum\Ai\Test\Fixtures\Jobs\UnbuildableJob;
use Enqueue\Null\NullContext;
use Enqueue\Null\NullMessage;
use Interop\Queue\Processor;
use Psr\Log\NullLogger;

function aiProcessorMessage(string $jobClass, array $data): Message
{
    $body = [
        'class' => [$jobClass, 'execute'],
        'args' => [$data],
        'data' => $data,
    ];

    return new Message(
        new NullMessage(json_encode($body, JSON_THROW_ON_ERROR)),
        new NullContext(),
    );
}

function aiTestProcessor(): AiJobProcessor
{
    return new AiJobProcessor(new NullLogger());
}

function aiOnDemandProviderFlushed(?string $name): bool
{
    if ($name === null) {
        return false;
    }

    try {
        Ai::manager()->provider($name);
    } catch (InvalidArgumentException) {
        return true;
    }

    return false;
}

beforeEach(function (): void {
    FailingJob::reset();
});

test('successful ai job fires then callbacks with the response', function (): void {
    aiSyncQueue();

    $GLOBALS['processorReceived'] = null;

    $dispatch = new PendingDispatch(SucceedingJob::class, ['value' => 'job-response']);
    $dispatch->getJob()->then(function ($response): void {
        $GLOBALS['processorReceived'] = $response;
    });
    unset($dispatch);

    expect($GLOBALS['processorReceived'])->toBe('job-response');
});

test('failing ai job invokes the failed hook and catch callbacks, then requeues', function (): void {
    $processor = aiTestProcessor();
    $result = $processor->process(
        aiProcessorMessage(FailingJob::class, ['marker' => 'abc'])->getOriginalMessage(),
        new NullContext(),
    );

    expect(FailingJob::$failedCalls)->toHaveCount(1)
        ->and(FailingJob::$failedCalls[0]['exception'])->toBeInstanceOf(RuntimeException::class)
        ->and(FailingJob::$failedCalls[0]['data']['marker'])->toBe('abc')
        ->and($result->getStatus())->toBe(Processor::REQUEUE);

    aiSyncQueue();

    $GLOBALS['processorCaught'] = null;
    $GLOBALS['processorCaughtCount'] = 0;

    $dispatch = new PendingDispatch(FailingJob::class, []);
    $dispatch->getJob()->catch(function ($exception): void {
        $GLOBALS['processorCaught'] = $exception;
        $GLOBALS['processorCaughtCount']++;
    });
    unset($dispatch);

    expect($GLOBALS['processorCaught'])->toBeInstanceOf(RuntimeException::class)
        ->and($GLOBALS['processorCaughtCount'])->toBe(1);
});

test('a dispatch failure invokes catch callbacks with the dispatch exception', function (): void {
    aiSyncQueue();

    $GLOBALS['dispatchCaught'] = null;

    $dispatch = new PendingDispatch(SucceedingJob::class, [], ['dtoClass' => 'DoesNotExistDtoClass']);
    $dispatch->getJob()->catch(function ($exception): void {
        $GLOBALS['dispatchCaught'] = $exception;
    });
    unset($dispatch);

    expect($GLOBALS['dispatchCaught'])->toBeInstanceOf(InvalidArgumentException::class)
        ->and($GLOBALS['dispatchCaught']->getMessage())->toContain('DoesNotExistDtoClass');
});

test('a throwing catch callback on dispatch failure does not escape the destructor', function (): void {
    aiSyncQueue();

    $dispatch = new PendingDispatch(SucceedingJob::class, [], ['dtoClass' => 'DoesNotExistDtoClass']);
    $dispatch->getJob()->catch(function (): void {
        throw new RuntimeException('catch callback boom');
    });

    expect(function () use (&$dispatch): void {
        unset($dispatch);
    })->not->toThrow(Throwable::class);
});

test('message with an invalid target is rejected, not fatal', function (): void {
    $processor = aiTestProcessor();

    $result = $processor->process(
        new NullMessage(json_encode(['nope' => true], JSON_THROW_ON_ERROR)),
        new NullContext(),
    );

    expect($result)->toBe(Processor::REJECT);
});

test('unbuildable ai job is rejected instead of killing the worker', function (): void {
    $processor = aiTestProcessor();

    $result = $processor->process(
        aiProcessorMessage(UnbuildableJob::class, [])->getOriginalMessage(),
        new NullContext(),
    );

    expect($result)->toBe(Processor::REJECT)
        ->and(FailingJob::$failedCalls)->toBeEmpty();
});

test('non-ai jobs run through the same generic lifecycle', function (): void {
    $processor = aiTestProcessor();

    $result = $processor->process(
        aiProcessorMessage(PlainJob::class, [])->getOriginalMessage(),
        new NullContext(),
    );

    expect($result)->toBe(Processor::ACK);
});

test('a throwing then callback does not alter the job result', function (): void {
    aiSyncQueue();

    $GLOBALS['processorSecondRan'] = false;

    $dispatch = new PendingDispatch(SucceedingJob::class, ['value' => 'job-response']);
    $dispatch->getJob()->then(function (): void {
        throw new RuntimeException('observer boom');
    });
    $dispatch->getJob()->then(function (): void {
        $GLOBALS['processorSecondRan'] = true;
    });
    unset($dispatch);

    expect($GLOBALS['processorSecondRan'])->toBeTrue();
});

test('ai jobs dispatch seen before terminal events like the base processor', function (): void {
    $processor = aiTestProcessor();
    $fired = [];
    foreach (['Processor.message.seen', 'Processor.message.success', 'Processor.message.invalid'] as $name) {
        $processor->getEventManager()->on($name, function () use (&$fired, $name): void {
            $fired[] = $name;
        });
    }

    $result = $processor->process(
        aiProcessorMessage(SucceedingJob::class, ['value' => 'x'])->getOriginalMessage(),
        new NullContext(),
    );

    expect($result)->toBe(Processor::ACK)
        ->and($fired)->toBe(['Processor.message.seen', 'Processor.message.success']);
});

test('a job returning null succeeds with a success event, not a requeue', function (): void {
    $processor = aiTestProcessor();
    $fired = [];
    foreach (['Processor.message.seen', 'Processor.message.success', 'Processor.message.failure'] as $name) {
        $processor->getEventManager()->on($name, function () use (&$fired, $name): void {
            $fired[] = $name;
        });
    }

    $result = $processor->process(
        aiProcessorMessage(ResponseReturningJob::class, ['value' => 'streamed'])->getOriginalMessage(),
        new NullContext(),
    );

    expect($result)->toBe(Processor::ACK)
        ->and($fired)->toBe(['Processor.message.seen', 'Processor.message.success']);
});

test('non-ai jobs run through the same generic lifecycle with exactly one seen event', function (): void {
    $processor = aiTestProcessor();
    $seen = 0;
    $processor->getEventManager()->on('Processor.message.seen', function () use (&$seen): void {
        $seen++;
    });

    $result = $processor->process(
        aiProcessorMessage(PlainJob::class, [])->getOriginalMessage(),
        new NullContext(),
    );

    expect($result)->toBe(Processor::ACK)->and($seen)->toBe(1);
});

test('on-demand providers built during a job are flushed after the message', function (): void {
    Ai::manager()->flushState();
    OnDemandBuildingJob::reset();

    $processor = aiTestProcessor();
    $result = $processor->process(
        aiProcessorMessage(OnDemandBuildingJob::class, [])->getOriginalMessage(),
        new NullContext(),
    );

    expect($result)->toBe(Processor::ACK)
        ->and(OnDemandBuildingJob::$builtName)->not->toBeNull()
        ->and(OnDemandBuildingJob::$resolvableDuringJob)->toBeTrue()
        ->and(aiOnDemandProviderFlushed(OnDemandBuildingJob::$builtName))->toBeTrue();
});

test('on-demand providers are flushed even when the job fails', function (): void {
    Ai::manager()->flushState();
    OnDemandBuildingJob::reset();

    $processor = aiTestProcessor();
    $result = $processor->process(
        aiProcessorMessage(OnDemandBuildingJob::class, ['fail' => true])->getOriginalMessage(),
        new NullContext(),
    );

    expect($result->getStatus())->toBe(Processor::REQUEUE)
        ->and(OnDemandBuildingJob::$resolvableDuringJob)->toBeTrue()
        ->and(aiOnDemandProviderFlushed(OnDemandBuildingJob::$builtName))->toBeTrue();
});

test('on-demand providers survive a nested sync dispatch and flush after the outer job', function (): void {
    aiSyncQueue();
    Ai::manager()->flushState();
    OnDemandBuildingJob::reset();
    NestedOnDemandDispatchJob::reset();

    $processor = aiTestProcessor();
    $result = $processor->process(
        aiProcessorMessage(NestedOnDemandDispatchJob::class, [])->getOriginalMessage(),
        new NullContext(),
    );

    expect(NestedOnDemandDispatchJob::$error)->toBeNull()
        ->and($result)->toBe(Processor::ACK)
        ->and(NestedOnDemandDispatchJob::$builtName)->not->toBeNull()
        ->and(NestedOnDemandDispatchJob::$resolvableAfterInner)->toBeTrue()
        ->and(aiOnDemandProviderFlushed(NestedOnDemandDispatchJob::$builtName))->toBeTrue();
});

test('on-demand providers flush for a manager override without a container', function (): void {
    $container = Ai::container();
    $manager = new AiManager(new ProviderRegistry());
    $built = $manager->build([
        'driver' => 'anthropic',
        'key' => 'tenant-key',
        'url' => 'https://tenant.example.com/v1',
    ]);

    Ai::setManager($manager);
    (new ReflectionProperty(Ai::class, 'container'))->setValue(null, null);

    try {
        $processor = aiTestProcessor();
        $processor->process(
            aiProcessorMessage(FailingJob::class, [])->getOriginalMessage(),
            new NullContext(),
        );

        expect(aiOnDemandProviderFlushed($built->name()))->toBeTrue();
    } finally {
        Ai::setContainer($container);
    }
});

test('on-demand providers are flushed even for an invalid message', function (): void {
    Ai::manager()->flushState();
    $built = Ai::manager()->build([
        'driver' => 'anthropic',
        'key' => 'tenant-key',
        'url' => 'https://tenant.example.com/v1',
    ]);

    $processor = aiTestProcessor();
    $result = $processor->process(
        new NullMessage(json_encode(['nope' => true], JSON_THROW_ON_ERROR)),
        new NullContext(),
    );

    expect($result)->toBe(Processor::REJECT)
        ->and(aiOnDemandProviderFlushed($built->name()))->toBeTrue();
});
