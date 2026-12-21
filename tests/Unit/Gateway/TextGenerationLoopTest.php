<?php
declare(strict_types=1);

use Cake\Event\EventManager;
use Cake\Log\Engine\ArrayLog;
use Cake\Log\Log;
use Crustum\Ai\Approvals\ApprovalMismatchException;
use Crustum\Ai\Approvals\Decision;
use Crustum\Ai\Attributes\RepairToolCalls;
use Crustum\Ai\Contracts\Agent;
use Crustum\Ai\Contracts\CanActAsTool;
use Crustum\Ai\Contracts\HasStructuredOutput;
use Crustum\Ai\Contracts\Providers\SupportsToolSearch;
use Crustum\Ai\Contracts\Providers\SupportsWebSearch;
use Crustum\Ai\Contracts\Providers\TextProvider;
use Crustum\Ai\Contracts\RunProviderEnricher;
use Crustum\Ai\Event\InvokingTool;
use Crustum\Ai\Event\ToolInvoked;
use Crustum\Ai\Exception\NoSuchToolException;
use Crustum\Ai\Exception\StreamErrorException;
use Crustum\Ai\Gateway\ParentInvocation;
use Crustum\Ai\Gateway\RunContext;
use Crustum\Ai\Gateway\StepResponse;
use Crustum\Ai\Gateway\TextGenerationLoop;
use Crustum\Ai\Gateway\TextGenerationOptions;
use Crustum\Ai\Messages\AssistantMessage;
use Crustum\Ai\Messages\Message;
use Crustum\Ai\Messages\ToolResultMessage;
use Crustum\Ai\Providers\Tools\CodeExecution;
use Crustum\Ai\Providers\Tools\ToolSearch;
use Crustum\Ai\Providers\Tools\WebFetch;
use Crustum\Ai\Providers\Tools\WebSearch;
use Crustum\Ai\Responses\AgentResponse;
use Crustum\Ai\Responses\Data\FinishReason;
use Crustum\Ai\Responses\Data\Meta;
use Crustum\Ai\Responses\Data\TextUsage;
use Crustum\Ai\Responses\Data\ToolCall;
use Crustum\Ai\Responses\Data\ToolResult as ToolResultData;
use Crustum\Ai\Responses\StreamableAgentResponse;
use Crustum\Ai\Responses\StructuredAgentResponse;
use Crustum\Ai\Responses\TextResponse;
use Crustum\Ai\Streaming\Event\Error;
use Crustum\Ai\Streaming\Event\StreamEnd;
use Crustum\Ai\Streaming\Event\StreamEvent;
use Crustum\Ai\Streaming\Event\TextDelta;
use Crustum\Ai\Streaming\Event\ToolApprovalRequest;
use Crustum\Ai\Streaming\Event\ToolCall as ToolCallEvent;
use Crustum\Ai\Streaming\Event\ToolInputDelta;
use Crustum\Ai\Streaming\Event\ToolInputError;
use Crustum\Ai\Streaming\Event\ToolInputStart;
use Crustum\Ai\Streaming\Event\ToolResult as ToolResultEvent;
use Crustum\Ai\Test\Fixtures\Gateway\TextGenerationLoopFakeGateway;
use Crustum\Ai\Test\Fixtures\Tools\TextGenerationLoopApprovableTool;
use Crustum\Ai\Test\Fixtures\Tools\TextGenerationLoopCountingTool;
use Crustum\Ai\Tools\AgentTool;
use Crustum\Ai\Trait\PromptableTrait;
use JMac\Testing\Double;

test('it does not execute tool calls on the final generation step', function (): void {
    $tool = new TextGenerationLoopCountingTool();
    $gateway = new TextGenerationLoopFakeGateway([
        new StepResponse(
            text: '',
            toolCalls: [new ToolCall('call-1', 'TextGenerationLoopCountingTool', [], 'call-1')],
            finishReason: FinishReason::ToolCalls,
            usage: new TextUsage(),
            meta: new Meta('fake', 'model'),
            continuationToken: 'response-1',
        ),
    ]);

    $response = (new TextGenerationLoop($gateway))->generate(
        textGenerationLoopProvider(),
        'model',
        null,
        [],
        [$tool],
        null,
        new TextGenerationOptions(maxSteps: 1),
    );

    expect($tool->calls)->toBe(0)
        ->and($gateway->generateCalls)->toBe(1)
        ->and($gateway->contexts[0]->isFinalStep)->toBeTrue()
        ->and($response->toolCalls)->toHaveCount(1)
        ->and($response->toolResults)->toHaveCount(1)
        ->and($response->toolResults->first()->result)->toBe('The agent reached its maximum number of steps without running this tool call.')
        ->and($response->toolResults->first()->successful())->toBeFalse()
        ->and($response->toolResults->first()->error())->toBe('The agent reached its maximum number of steps without running this tool call.')
        ->and($response->steps)->toHaveCount(1)
        ->and($response->steps->first()->toolResults)->toHaveCount(1);
});

test('it holds stream end until the streamed tool loop is complete', function (): void {
    $tool = new TextGenerationLoopCountingTool();
    $firstToolCall = new ToolCall('call-1', 'TextGenerationLoopCountingTool', [], 'call-1');
    $gateway = new TextGenerationLoopFakeGateway(streams: [
        textGenerationLoopStreamStep(
            events: [new ToolCallEvent('tool-call-event', $firstToolCall, time())],
            returns: new StepResponse(text: '', toolCalls: [$firstToolCall], finishReason: FinishReason::ToolCalls, usage: new TextUsage(10, 1), meta: new Meta('fake', 'model'), continuationToken: 'response-1'),
        ),
        textGenerationLoopStreamStep(
            events: [new TextDelta('text-delta', 'message-1', 'Done', time())],
            returns: new StepResponse(text: 'Done', toolCalls: [], finishReason: FinishReason::Stop, usage: new TextUsage(5, 2), meta: new Meta('fake', 'model'), continuationToken: 'response-2'),
        ),
    ]);

    $events = iterator_to_array((new TextGenerationLoop($gateway))->stream(
        'invocation-1',
        textGenerationLoopProvider(),
        'model',
        null,
        [],
        [$tool],
        null,
        new TextGenerationOptions(maxSteps: 2),
    ));

    $streamEnds = collect($events)->filter(fn($item): bool => $item instanceof StreamEnd);

    expect($tool->calls)->toBe(1)
        ->and($gateway->streamCalls)->toBe(2)
        ->and($streamEnds)->toHaveCount(1)
        ->and(collect($events)->filter(fn($item): bool => $item instanceof ToolResultEvent))->toHaveCount(1)
        ->and($streamEnds->first()->reason)->toBe(FinishReason::Stop->value)
        ->and($streamEnds->first()->usage->inputTokens)->toBe(15)
        ->and($streamEnds->first()->usage->outputTokens)->toBe(3);
});

test('it does not execute streamed tool calls on the final step', function (): void {
    $tool = new TextGenerationLoopCountingTool();
    $toolCall = new ToolCall('call-1', 'TextGenerationLoopCountingTool', [], 'call-1');
    $gateway = new TextGenerationLoopFakeGateway(streams: [
        textGenerationLoopStreamStep(
            events: [new ToolCallEvent('tool-call-event', $toolCall, time())],
            returns: new StepResponse(text: '', toolCalls: [$toolCall], finishReason: FinishReason::ToolCalls, usage: new TextUsage(10, 1), meta: new Meta('fake', 'model'), continuationToken: 'response-1'),
        ),
    ]);

    $events = iterator_to_array((new TextGenerationLoop($gateway))->stream(
        'invocation-1',
        textGenerationLoopProvider(),
        'model',
        null,
        [],
        [$tool],
        null,
        new TextGenerationOptions(maxSteps: 1),
    ));

    expect($tool->calls)->toBe(0)
        ->and($gateway->streamCalls)->toBe(1)
        ->and(collect($events)->filter(fn($item): bool => $item instanceof ToolResultEvent))->toHaveCount(1)
        ->and(collect($events)->filter(fn($item): bool => $item instanceof ToolResultEvent)->first()->successful)->toBeFalse()
        ->and(collect($events)->filter(fn($item): bool => $item instanceof ToolResultEvent)->first()->error)->toBe('The agent reached its maximum number of steps without running this tool call.')
        ->and(collect($events)->filter(fn($item): bool => $item instanceof StreamEnd))->toHaveCount(1);
});

test('it clamps non-positive maxSteps to at least one turn', function (int $maxSteps): void {
    $gateway = new TextGenerationLoopFakeGateway([
        new StepResponse(
            text: 'hi',
            toolCalls: [],
            finishReason: FinishReason::Stop,
            usage: new TextUsage(1, 1),
            meta: new Meta('fake', 'model'),
        ),
    ]);

    $response = (new TextGenerationLoop($gateway))->generate(
        textGenerationLoopProvider(),
        'model',
        null,
        [],
        [],
        null,
        new TextGenerationOptions(maxSteps: $maxSteps),
    );

    expect($gateway->generateCalls)->toBe(1)
        ->and($response->text)->toBe('hi');
})->with([
    'zero' => 0,
    'negative' => -3,
]);

test('it accumulates streamed usage across multi-step turns', function (): void {
    $tool = new TextGenerationLoopCountingTool();
    $toolCall = new ToolCall('call-1', 'TextGenerationLoopCountingTool', [], 'call-1');
    $gateway = new TextGenerationLoopFakeGateway(streams: [
        textGenerationLoopStreamStep(
            events: [new ToolCallEvent('tool-call', $toolCall, time())],
            returns: new StepResponse(text: '', toolCalls: [$toolCall], finishReason: FinishReason::ToolCalls, usage: new TextUsage(10, 1), meta: new Meta('fake', 'model')),
        ),
        textGenerationLoopStreamStep(
            events: [new TextDelta('delta', 'msg-1', 'done', time())],
            returns: new StepResponse(text: 'done', toolCalls: [], finishReason: FinishReason::Stop, usage: new TextUsage(5, 2), meta: new Meta('fake', 'model')),
        ),
    ]);

    $events = iterator_to_array((new TextGenerationLoop($gateway))->stream(
        'invocation-1',
        textGenerationLoopProvider(),
        'model',
        null,
        [],
        [$tool],
        null,
        new TextGenerationOptions(maxSteps: 2),
    ));

    $streamEnd = collect($events)->filter(fn($item): bool => $item instanceof StreamEnd)->first();

    expect($streamEnd)->toBeInstanceOf(StreamEnd::class)
        ->and($streamEnd->usage->inputTokens)->toBe(15)
        ->and($streamEnd->usage->outputTokens)->toBe(3)
        ->and($streamEnd->reason)->toBe(FinishReason::Stop->value);
});

test('it throws when generation tool calls do not match local tools', function (): void {
    $gateway = new TextGenerationLoopFakeGateway([
        new StepResponse(
            text: '',
            toolCalls: [new ToolCall('call-1', 'MissingTool', [], 'call-1')],
            finishReason: FinishReason::ToolCalls,
            usage: new TextUsage(10, 1),
            meta: new Meta('fake', 'model'),
            continuationToken: 'response-1',
        ),
    ]);

    expect(fn(): TextResponse => (new TextGenerationLoop($gateway))->generate(
        textGenerationLoopProvider(),
        'model',
        null,
        [],
        [],
    ))->toThrow(NoSuchToolException::class, "Model tried to call unavailable tool 'MissingTool'.");
});

test('it throws when streaming tool calls do not match local tools', function (): void {
    $toolCall = new ToolCall('call-1', 'MissingTool', [], 'call-1');
    $gateway = new TextGenerationLoopFakeGateway(streams: [
        textGenerationLoopStreamStep(
            events: [new ToolCallEvent('tool-call-event', $toolCall, time())],
            returns: new StepResponse(text: '', toolCalls: [$toolCall], finishReason: FinishReason::ToolCalls, usage: new TextUsage(10, 1), meta: new Meta('fake', 'model'), continuationToken: 'response-1'),
        ),
    ]);

    expect(fn(): array => iterator_to_array((new TextGenerationLoop($gateway))->stream(
        'invocation-1',
        textGenerationLoopProvider(),
        'model',
        null,
        [],
        [],
    )))->toThrow(NoSuchToolException::class);
});

test('it throws when a turn completes without a step response', function (): void {
    $gateway = new TextGenerationLoopFakeGateway(streams: [
        textGenerationLoopStreamStep(events: [new TextDelta('text-delta', 'message-1', 'partial', time())]),
    ]);

    expect(fn(): array => iterator_to_array((new TextGenerationLoop($gateway))->stream(
        'invocation-1',
        textGenerationLoopProvider(),
        'model',
        null,
        [],
        [],
    )))->toThrow(StreamErrorException::class, 'The provider ended the stream without completing the step.');
});

test('it yields the error and then throws it when a turn errors without a stream end', function (): void {
    $error = new Error('error-1', 'server_error', 'Server overloaded', false, time());

    $gateway = new TextGenerationLoopFakeGateway(streams: [
        textGenerationLoopStreamStep(events: [$error]),
    ]);

    $events = [];
    $thrown = null;

    try {
        foreach (
            (new TextGenerationLoop($gateway))->stream(
                'invocation-1',
                textGenerationLoopProvider(),
                'model',
                null,
                [],
                [],
            ) as $event
        ) {
            $events[] = $event;
        }
    } catch (StreamErrorException $streamErrorException) {
        $thrown = $streamErrorException;
    }

    expect(collect($events)->filter(fn($item): bool => $item instanceof StreamEnd))->toHaveCount(0)
        ->and(collect($events)->filter(fn($item): bool => $item instanceof Error))->toHaveCount(1)
        ->and($thrown?->error)->toBe($error)
        ->and($thrown?->getMessage())->toBe('Server overloaded');
});

test('it fails a streamed tool input that the step never called', function (): void {
    $toolCall = new ToolCall('call-done', 'search', ['q' => 'a'], 'call-done');
    $gateway = new TextGenerationLoopFakeGateway(streams: [
        textGenerationLoopStreamStep(
            events: [
                new ToolInputStart('input-start-1', 'call-done', 'search', time()),
                new ToolInputDelta('input-delta-1', 'call-done', '{"q":"a"}', time()),
                new ToolCallEvent('tool-call-event', $toolCall, time()),
                new ToolInputStart('input-start-2', 'call-cut', 'search', time()),
                new ToolInputDelta('input-delta-2', 'call-cut', '{"q":', time()),
            ],
            returns: new StepResponse('', [], FinishReason::Length, new TextUsage(), new Meta('fake', 'model')),
        ),
    ]);

    $events = array_values(iterator_to_array((new TextGenerationLoop($gateway))->stream('invocation-1', textGenerationLoopProvider(), 'model', null)));

    expect(array_map(fn(StreamEvent $event): string => $event::class, $events))->toBe([
        ToolInputStart::class,
        ToolInputDelta::class,
        ToolCallEvent::class,
        ToolInputStart::class,
        ToolInputDelta::class,
        ToolInputError::class,
        StreamEnd::class,
    ])->and($events[5])
        ->toolId->toBe('call-cut')
        ->toolName->toBe('search')
        ->input->toBe('{"q":')
        ->error->toBe('This tool call was not executed because its input did not complete.');
});

test('it fails an unfinished tool input once, in the step that started it', function (): void {
    $tool = new TextGenerationLoopCountingTool();
    $toolCall = new ToolCall('call-done', 'TextGenerationLoopCountingTool', [], 'call-done');
    $gateway = new TextGenerationLoopFakeGateway(streams: [
        textGenerationLoopStreamStep(
            events: [
                new ToolInputStart('input-start-1', 'call-cut', 'search', time()),
                new ToolCallEvent('tool-call-event', $toolCall, time()),
            ],
            returns: new StepResponse('', [$toolCall], FinishReason::ToolCalls, new TextUsage(), new Meta('fake', 'model')),
        ),
        textGenerationLoopStreamStep(
            events: [new TextDelta('text-delta', 'message-2', 'done', time())],
            returns: new StepResponse('done', [], FinishReason::Stop, new TextUsage(), new Meta('fake', 'model')),
        ),
    ]);

    $events = iterator_to_array((new TextGenerationLoop($gateway))->stream(
        'invocation-1',
        textGenerationLoopProvider(),
        'model',
        null,
        [],
        [$tool],
        null,
        new TextGenerationOptions(maxSteps: 2),
    ));

    expect(array_map(fn(StreamEvent $event): string => $event::class, array_values($events)))->toBe([
        ToolInputStart::class,
        ToolCallEvent::class,
        ToolInputError::class,
        ToolResultEvent::class,
        TextDelta::class,
        StreamEnd::class,
    ]);
});

test('it does not fail a streamed tool input when the step errors', function (): void {
    $gateway = new TextGenerationLoopFakeGateway(streams: [
        textGenerationLoopStreamStep(events: [
            new ToolInputStart('input-start-1', 'call-cut', 'search', time()),
            new Error('error-1', 'server_error', 'Server overloaded', false, time()),
        ]),
    ]);

    $events = [];

    expect(function () use ($gateway, &$events): void {
        foreach ((new TextGenerationLoop($gateway))->stream('invocation-1', textGenerationLoopProvider(), 'model', null) as $event) {
            $events[] = $event;
        }
    })->toThrow(StreamErrorException::class)
        ->and(collect($events)->filter(fn($item): bool => $item instanceof ToolInputError))->toBeEmpty();
});

function textGenerationLoopProvider(): TextProvider
{
    $provider = Double::for(TextProvider::class);
    $provider->allows('name')->returns('fake');

    return $provider;
}

test('it pauses gated tool calls without executing them while running ungated calls immediately', function (): void {
    $gated = new TextGenerationLoopApprovableTool();
    $ungated = new TextGenerationLoopCountingTool();
    $gatedCall = new ToolCall('call-gated', 'TextGenerationLoopApprovableTool', ['value' => 'danger'], 'call-gated');
    $ungatedCall = new ToolCall('call-ungated', 'TextGenerationLoopCountingTool', [], 'call-ungated');
    $gateway = new TextGenerationLoopFakeGateway([
        new StepResponse('', [$gatedCall, $ungatedCall], FinishReason::ToolCalls, new TextUsage(), new Meta('fake', 'model')),
    ]);

    $response = (new TextGenerationLoop($gateway))->generate(
        textGenerationLoopProvider(),
        'model',
        null,
        [],
        [$gated, $ungated],
        null,
        new TextGenerationOptions(maxSteps: 2),
    );

    expect($gated->calls)->toBe(0)
        ->and($ungated->calls)->toBe(1)
        ->and($gateway->generateCalls)->toBe(1)
        ->and($response->hasPendingApprovals())->toBeTrue()
        ->and($response->pendingApprovals)->toHaveCount(1)
        ->and($response->pendingApprovals->first()->id)->toBe('call-gated')
        ->and($response->toolCalls)->toHaveCount(2)
        ->and($response->toolResults)->toHaveCount(1)
        ->and($response->toolResults->first()->id)->toBe('call-ungated')
        ->and($response->toolResults->first()->result)->toBe('counted')
        ->and($gated->approvalToolCallId)->toBe('call-gated');
});

test('it resumes a mixed batch of approved, edited, and rejected calls', function (): void {
    $tool = new TextGenerationLoopApprovableTool();
    $approvedCall = new ToolCall('call-1', 'TextGenerationLoopApprovableTool', ['value' => 'approved'], 'call-1');
    $editedCall = new ToolCall('call-2', 'TextGenerationLoopApprovableTool', ['value' => 'original'], 'call-2');
    $rejectedCall = new ToolCall('call-3', 'TextGenerationLoopApprovableTool', ['value' => 'blocked'], 'call-3');
    $gateway = new TextGenerationLoopFakeGateway([
        new StepResponse('done', [], FinishReason::Stop, new TextUsage(), new Meta('fake', 'model')),
    ]);

    $response = (new TextGenerationLoop($gateway))->generate(
        textGenerationLoopProvider(),
        'model',
        null,
        [new AssistantMessage('', collect([$approvedCall, $editedCall, $rejectedCall]))],
        [$tool],
        null,
        new TextGenerationOptions(maxSteps: 2),
        null,
        [
            'call-1' => Decision::approve(),
            'call-2' => Decision::edit(['value' => 'edited']),
            'call-3' => Decision::reject('Not that file'),
        ],
    );

    expect($tool->calls)->toBe(2)
        ->and($tool->handledArguments)->toBe([['value' => 'approved'], ['value' => 'edited']])
        ->and($gateway->generateCalls)->toBe(1)
        ->and($response->hasPendingApprovals())->toBeFalse()
        ->and($response->toolResults)->toHaveCount(3)
        ->and($response->toolResults->filter(fn($r): bool => $r->id === 'call-1')->first()->result)->toBe('handled approved')
        ->and($response->toolResults->filter(fn($r): bool => $r->id === 'call-2')->first()->result)->toBe('handled edited')
        ->and($response->toolResults->filter(fn($r): bool => $r->id === 'call-3')->first()->result)->toBe('Not that file')
        ->and($response->text)->toBe('done');
});

test('mismatched or stale approval decisions are rejected', function (): void {
    $tool = new TextGenerationLoopApprovableTool();
    $pendingCall = new ToolCall('call-1', 'TextGenerationLoopApprovableTool', ['value' => 'pending'], 'call-1');

    expect(fn(): TextResponse => (new TextGenerationLoop(new TextGenerationLoopFakeGateway()))->generate(
        textGenerationLoopProvider(),
        'model',
        null,
        [new AssistantMessage('', collect([$pendingCall]))],
        [$tool],
        null,
        new TextGenerationOptions(maxSteps: 2),
        null,
        ['call-2' => Decision::approve()],
    ))->toThrow(ApprovalMismatchException::class);

    $settledCall = new ToolCall('call-1', 'TextGenerationLoopApprovableTool', ['value' => 'approved'], 'call-1');

    expect(fn(): TextResponse => (new TextGenerationLoop(new TextGenerationLoopFakeGateway()))->generate(
        textGenerationLoopProvider(),
        'model',
        null,
        [
            new AssistantMessage('', collect([$settledCall])),
            new ToolResultMessage(collect([
                new ToolResultData('call-1', 'TextGenerationLoopApprovableTool', ['value' => 'approved'], 'handled approved', 'call-1'),
            ])),
        ],
        [$tool],
        null,
        new TextGenerationOptions(maxSteps: 2),
        null,
        ['*' => Decision::approve()],
    ))->toThrow(ApprovalMismatchException::class, 'There are no tool calls pending approval.');
});

test('it emits streamed approval requests without executing gated tools', function (): void {
    $tool = new TextGenerationLoopApprovableTool();
    $toolCall = new ToolCall('call-1', 'TextGenerationLoopApprovableTool', ['value' => 'danger'], 'call-1');
    $gateway = new TextGenerationLoopFakeGateway(streams: [
        textGenerationLoopStreamStep(
            events: [new ToolCallEvent('tool-call-event', $toolCall, time())],
            returns: new StepResponse('', [$toolCall], FinishReason::ToolCalls, new TextUsage(), new Meta('fake', 'model')),
        ),
    ]);

    $events = iterator_to_array((new TextGenerationLoop($gateway))->stream(
        'invocation-1',
        textGenerationLoopProvider(),
        'model',
        null,
        [],
        [$tool],
        null,
        new TextGenerationOptions(maxSteps: 2),
    ));

    $approvalEvents = collect($events)->filter(fn($item): bool => $item instanceof ToolApprovalRequest);

    expect($tool->calls)->toBe(0)
        ->and($approvalEvents)->toHaveCount(1)
        ->and($approvalEvents->first()->pendingApprovals->first()->id)->toBe('call-1')
        ->and(collect($events)->filter(fn($item): bool => $item instanceof ToolResultEvent))->toHaveCount(0)
        ->and(collect($events)->filter(fn($item): bool => $item instanceof StreamEnd))->toHaveCount(1);
});

test('it resumes a paused step running only the still-pending gated call', function (): void {
    $gated = new TextGenerationLoopApprovableTool();
    $ungated = new TextGenerationLoopCountingTool();
    $gatedCall = new ToolCall('call-gated', 'TextGenerationLoopApprovableTool', ['value' => 'approved'], 'call-gated');
    $ungatedCall = new ToolCall('call-ungated', 'TextGenerationLoopCountingTool', [], 'call-ungated');
    $gateway = new TextGenerationLoopFakeGateway([
        new StepResponse('done', [], FinishReason::Stop, new TextUsage(), new Meta('fake', 'model')),
    ]);

    $response = (new TextGenerationLoop($gateway))->generate(
        textGenerationLoopProvider(),
        'model',
        null,
        [
            new AssistantMessage('', collect([$gatedCall, $ungatedCall])),
            new ToolResultMessage(collect([
                new ToolResultData('call-ungated', 'TextGenerationLoopCountingTool', [], 'counted', 'call-ungated'),
            ])),
        ],
        [$gated, $ungated],
        null,
        new TextGenerationOptions(maxSteps: 2),
        null,
        ['call-gated' => Decision::approve()],
    );

    expect($gated->calls)->toBe(1)
        ->and($ungated->calls)->toBe(0)
        ->and($response->hasPendingApprovals())->toBeFalse()
        ->and($response->toolResults->map(fn($r): string => $r->id)->toList())->toBe(['call-gated', 'call-ungated'])
        ->and(collect($gateway->messages[0])->filter(fn($message): bool => $message instanceof ToolResultMessage)->first()->toolResults->map(fn($r): string => $r->id)->toList())->toBe(['call-gated', 'call-ungated'])
        ->and($response->text)->toBe('done');
});

test('a bare rejection stops the loop without another model call', function (): void {
    $tool = new TextGenerationLoopApprovableTool();
    $toolCall = new ToolCall('call-1', 'TextGenerationLoopApprovableTool', ['value' => 'blocked'], 'call-1');
    $gateway = new TextGenerationLoopFakeGateway();

    $response = (new TextGenerationLoop($gateway))->generate(
        textGenerationLoopProvider(),
        'model',
        null,
        [new AssistantMessage('', collect([$toolCall]))],
        [$tool],
        null,
        new TextGenerationOptions(maxSteps: 2),
        null,
        ['call-1' => Decision::reject()],
    );

    expect($tool->calls)->toBe(0)
        ->and($gateway->generateCalls)->toBe(0)
        ->and($response->toolResults)->toHaveCount(1)
        ->and($response->toolResults->first()->result)->toBe('The user rejected this tool call.');
});

test('a gated tool with approval disabled executes without pausing', function (): void {
    $tool = (new TextGenerationLoopApprovableTool())->withoutApproval();
    $toolCall = new ToolCall('call-1', 'TextGenerationLoopApprovableTool', ['value' => 'safe'], 'call-1');
    $gateway = new TextGenerationLoopFakeGateway([
        new StepResponse('', [$toolCall], FinishReason::ToolCalls, new TextUsage(), new Meta('fake', 'model')),
        new StepResponse('done', [], FinishReason::Stop, new TextUsage(), new Meta('fake', 'model')),
    ]);

    $response = (new TextGenerationLoop($gateway))->generate(
        textGenerationLoopProvider(),
        'model',
        null,
        [],
        [$tool],
        null,
        new TextGenerationOptions(maxSteps: 2),
    );

    expect($tool->calls)->toBe(1)
        ->and($response->hasPendingApprovals())->toBeFalse()
        ->and($response->text)->toBe('done');
});

test('a bare rejection beside an approved call records the executed result and stops the loop', function (): void {
    $tool = new TextGenerationLoopApprovableTool();
    $firstCall = new ToolCall('call-1', 'TextGenerationLoopApprovableTool', ['value' => 'approved'], 'call-1');
    $secondCall = new ToolCall('call-2', 'TextGenerationLoopApprovableTool', ['value' => 'blocked'], 'call-2');
    $gateway = new TextGenerationLoopFakeGateway();

    $recorded = null;

    $response = (new TextGenerationLoop($gateway))->generate(
        textGenerationLoopProvider(),
        'model',
        null,
        [new AssistantMessage('', collect([$firstCall, $secondCall]))],
        [$tool],
        null,
        new TextGenerationOptions(maxSteps: 2),
        null,
        ['call-1' => Decision::approve(), 'call-2' => Decision::reject()],
        function (array $toolResults) use (&$recorded): void {
            $recorded = $toolResults;
        },
    );

    expect($tool->calls)->toBe(1)
        ->and($gateway->generateCalls)->toBe(0)
        ->and($response->toolResults)->toHaveCount(2)
        ->and($response->toolResults->first()->result)->toBe('handled approved')
        ->and($response->toolResults->skip(1)->first()->result)->toBe('The user rejected this tool call.')
        ->and($recorded)->not->toBeNull()
        ->and(collect($recorded)->filter(fn($r): bool => $r->id === 'call-1')->first()->result)->toBe('handled approved');
});

test('a streamed bare rejection stops the loop even beside an approved call', function (): void {
    $tool = new TextGenerationLoopApprovableTool();
    $firstCall = new ToolCall('call-1', 'TextGenerationLoopApprovableTool', ['value' => 'approved'], 'call-1');
    $secondCall = new ToolCall('call-2', 'TextGenerationLoopApprovableTool', ['value' => 'blocked'], 'call-2');
    $gateway = new TextGenerationLoopFakeGateway();

    $events = iterator_to_array((new TextGenerationLoop($gateway))->stream(
        'invocation-1',
        textGenerationLoopProvider(),
        'model',
        null,
        [new AssistantMessage('', collect([$firstCall, $secondCall]))],
        [$tool],
        null,
        new TextGenerationOptions(maxSteps: 2),
        null,
        ['call-1' => Decision::approve(), 'call-2' => Decision::reject()],
    ));

    $toolResults = collect($events)->filter(fn($item): bool => $item instanceof ToolResultEvent);

    expect($tool->calls)->toBe(1)
        ->and($gateway->streamCalls)->toBe(0)
        ->and($toolResults)->toHaveCount(2)
        ->and($toolResults->filter(fn($event): bool => $event->toolResult->id === 'call-1')->first()->successful)->toBeTrue()
        ->and($toolResults->filter(fn($event): bool => $event->toolResult->id === 'call-2')->first()->denied)->toBeTrue()
        ->and(collect($events)->filter(fn($item): bool => $item instanceof StreamEnd))->toHaveCount(1);
});

test('a relaxed gate with no decision fails closed instead of auto-running the tool', function (): void {
    $tool = (new TextGenerationLoopApprovableTool())->withoutApproval();
    $toolCall = new ToolCall('call-1', 'TextGenerationLoopApprovableTool', ['value' => 'approved'], 'call-1');
    $gateway = new TextGenerationLoopFakeGateway([
        new StepResponse('done', [], FinishReason::Stop, new TextUsage(), new Meta('fake', 'model')),
    ]);

    $response = (new TextGenerationLoop($gateway))->generate(
        textGenerationLoopProvider(),
        'model',
        null,
        [new AssistantMessage('', collect([$toolCall]))],
        [$tool],
        null,
        new TextGenerationOptions(maxSteps: 2),
        null,
        [],
    );

    expect($tool->calls)->toBe(0)
        ->and($response->toolResults->filter(fn($r): bool => $r->id === 'call-1')->first()->result)->toBe('The user rejected this tool call.');
});

test('a resumed mixed batch merges its results into the pause turn answering message', function (): void {
    $gated = new TextGenerationLoopApprovableTool();
    $ungated = new TextGenerationLoopCountingTool();
    $gatedCall = new ToolCall('call-gated', 'TextGenerationLoopApprovableTool', ['value' => 'approved'], 'call-gated');
    $ungatedCall = new ToolCall('call-ungated', 'TextGenerationLoopCountingTool', [], 'call-ungated');
    $gateway = new TextGenerationLoopFakeGateway([
        new StepResponse('done', [], FinishReason::Stop, new TextUsage(), new Meta('fake', 'model')),
    ]);

    $response = (new TextGenerationLoop($gateway))->generate(
        textGenerationLoopProvider(),
        'model',
        null,
        [
            new AssistantMessage('', collect([$ungatedCall, $gatedCall])),
            new ToolResultMessage(collect([
                new ToolResultData('call-ungated', 'TextGenerationLoopCountingTool', [], 'counted', 'call-ungated'),
            ])),
        ],
        [$gated, $ungated],
        null,
        new TextGenerationOptions(maxSteps: 2),
        null,
        ['call-gated' => Decision::approve()],
    );

    $toolResultMessages = $response->messages->filter(fn($message): bool => $message instanceof ToolResultMessage);

    expect($gated->calls)->toBe(1)
        ->and($ungated->calls)->toBe(0)
        ->and($toolResultMessages)->toHaveCount(1)
        ->and($toolResultMessages->first()->toolResults)->toHaveCount(2)
        ->and($response->text)->toBe('done');
});

test('a plain generation settles abandoned pauses before calling the model, each keeping its own placeholder', function (): void {
    $tool = new TextGenerationLoopApprovableTool();
    $firstCall = new ToolCall('call-1', 'TextGenerationLoopApprovableTool', ['value' => 'danger'], 'call-1');
    $secondCall = new ToolCall('call-2', 'TextGenerationLoopApprovableTool', ['value' => 'also danger'], 'call-2');
    $gateway = new TextGenerationLoopFakeGateway([
        new StepResponse('Sure, moving on.', [], FinishReason::Stop, new TextUsage(), new Meta('fake', 'model')),
    ]);

    $response = (new TextGenerationLoop($gateway))->generate(
        textGenerationLoopProvider(),
        'model',
        null,
        [
            new AssistantMessage('', collect([$firstCall])),
            new Message('user', 'Never mind, do something else.'),
            new AssistantMessage('', collect([$secondCall])),
            new Message('user', 'Never mind that either, just say hi.'),
        ],
        [$tool],
        null,
        new TextGenerationOptions(maxSteps: 2),
    );

    $settled = $gateway->messages[0];

    expect($tool->calls)->toBe(0)
        ->and($settled)->toHaveCount(6)
        ->and($settled[1])->toBeInstanceOf(ToolResultMessage::class)
        ->and($settled[1]->toolResults->first()->id)->toBe('call-1')
        ->and($settled[1]->toolResults->first()->result)->toContain('not approved')
        ->and($settled[2]->content)->toBe('Never mind, do something else.')
        ->and($settled[4])->toBeInstanceOf(ToolResultMessage::class)
        ->and($settled[4]->toolResults->first()->id)->toBe('call-2')
        ->and($settled[4]->toolResults->first()->result)->toContain('not approved')
        ->and($settled[5]->content)->toBe('Never mind that either, just say hi.')
        ->and($response->text)->toBe('Sure, moving on.');
});

test('a default decision approves every gated call while an explicit decision overrides it', function (): void {
    $gated = new TextGenerationLoopApprovableTool();
    $ungated = new TextGenerationLoopCountingTool();
    $approvedCall = new ToolCall('call-1', 'TextGenerationLoopApprovableTool', ['value' => 'approved'], 'call-1');
    $rejectedCall = new ToolCall('call-2', 'TextGenerationLoopApprovableTool', ['value' => 'blocked'], 'call-2');
    $ungatedCall = new ToolCall('call-ungated', 'TextGenerationLoopCountingTool', [], 'call-ungated');
    $gateway = new TextGenerationLoopFakeGateway([
        new StepResponse('done', [], FinishReason::Stop, new TextUsage(), new Meta('fake', 'model')),
    ]);

    $response = (new TextGenerationLoop($gateway))->generate(
        textGenerationLoopProvider(),
        'model',
        null,
        [new AssistantMessage('', collect([$approvedCall, $rejectedCall, $ungatedCall]))],
        [$gated, $ungated],
        null,
        new TextGenerationOptions(maxSteps: 2),
        null,
        ['call-2' => Decision::reject('Wrong file'), '*' => Decision::approve()],
    );

    expect($gated->calls)->toBe(1)
        ->and($gated->handledArguments)->toBe([['value' => 'approved']])
        ->and($ungated->calls)->toBe(0)
        ->and($response->hasPendingApprovals())->toBeFalse()
        ->and($response->toolResults)->toHaveCount(3)
        ->and($response->toolResults->filter(fn($r): bool => $r->id === 'call-2')->first()->result)->toBe('Wrong file')
        ->and($response->toolResults->filter(fn($r): bool => $r->id === 'call-ungated')->first()->result)->toBe('This tool call was not executed because it was not pending approval.')
        ->and($response->text)->toBe('done');
});

test('a default decision does not excuse decisions for unknown tool calls', function (): void {
    $tool = new TextGenerationLoopApprovableTool();
    $toolCall = new ToolCall('call-1', 'TextGenerationLoopApprovableTool', ['value' => 'pending'], 'call-1');

    expect(fn(): TextResponse => (new TextGenerationLoop(new TextGenerationLoopFakeGateway()))->generate(
        textGenerationLoopProvider(),
        'model',
        null,
        [new AssistantMessage('', collect([$toolCall]))],
        [$tool],
        null,
        new TextGenerationOptions(maxSteps: 2),
        null,
        ['call-2' => Decision::approve(), '*' => Decision::approve()],
    ))->toThrow(ApprovalMismatchException::class);
});

test('a streamed default rejection marks the tool results as unsuccessful', function (): void {
    $tool = new TextGenerationLoopApprovableTool();
    $toolCall = new ToolCall('call-1', 'TextGenerationLoopApprovableTool', ['value' => 'blocked'], 'call-1');
    $gateway = new TextGenerationLoopFakeGateway(streams: [
        textGenerationLoopStreamStep(
            events: [new TextDelta('text-delta', 'message-1', 'Understood.', time())],
            returns: new StepResponse('Understood.', [], FinishReason::Stop, new TextUsage(), new Meta('fake', 'model')),
        ),
    ]);

    $events = iterator_to_array((new TextGenerationLoop($gateway))->stream(
        'invocation-1',
        textGenerationLoopProvider(),
        'model',
        null,
        [new AssistantMessage('', collect([$toolCall]))],
        [$tool],
        null,
        new TextGenerationOptions(maxSteps: 2),
        null,
        ['*' => Decision::reject('Not now')],
    ));

    $toolResults = collect($events)->filter(fn($item): bool => $item instanceof ToolResultEvent);

    expect($tool->calls)->toBe(0)
        ->and($toolResults)->toHaveCount(1)
        ->and($toolResults->first()->successful)->toBeFalse()
        ->and($toolResults->first()->denied)->toBeTrue()
        ->and($toolResults->first()->error)->toBe('Not now')
        ->and(collect($events)->filter(fn($item): bool => $item instanceof StreamEnd))->toHaveCount(1);
});

test('an approval resume settles an earlier abandoned pause', function (): void {
    $tool = new TextGenerationLoopApprovableTool();
    $abandonedCall = new ToolCall('call-old', 'TextGenerationLoopApprovableTool', ['value' => 'abandoned'], 'call-old');
    $pendingCall = new ToolCall('call-new', 'TextGenerationLoopApprovableTool', ['value' => 'approved'], 'call-new');
    $gateway = new TextGenerationLoopFakeGateway([
        new StepResponse('done', [], FinishReason::Stop, new TextUsage(), new Meta('fake', 'model')),
    ]);

    $response = (new TextGenerationLoop($gateway))->generate(
        textGenerationLoopProvider(),
        'model',
        null,
        [
            new AssistantMessage('', collect([$abandonedCall])),
            new Message('user', 'Never mind, use the other file.'),
            new AssistantMessage('', collect([$pendingCall])),
        ],
        [$tool],
        null,
        new TextGenerationOptions(maxSteps: 2),
        null,
        ['call-new' => Decision::approve()],
    );

    $settled = $gateway->messages[0][1];

    expect($tool->handledArguments)->toBe([['value' => 'approved']])
        ->and($settled)->toBeInstanceOf(ToolResultMessage::class)
        ->and($settled->toolResults->first()->id)->toBe('call-old')
        ->and($settled->toolResults->first()->result)->toContain('not approved')
        ->and($response->text)->toBe('done');
});

test('a gated tool call on the final step pauses instead of being exhausted', function (): void {
    $gated = new TextGenerationLoopApprovableTool();
    $ungated = new TextGenerationLoopCountingTool();
    $gatedCall = new ToolCall('call-gated', 'TextGenerationLoopApprovableTool', ['value' => 'danger'], 'call-gated');
    $ungatedCall = new ToolCall('call-ungated', 'TextGenerationLoopCountingTool', [], 'call-ungated');
    $gateway = new TextGenerationLoopFakeGateway([
        new StepResponse('', [$gatedCall, $ungatedCall], FinishReason::ToolCalls, new TextUsage(), new Meta('fake', 'model')),
    ]);

    $response = (new TextGenerationLoop($gateway))->generate(
        textGenerationLoopProvider(),
        'model',
        null,
        [],
        [$gated, $ungated],
        null,
        new TextGenerationOptions(maxSteps: 1),
    );

    expect($gated->calls)->toBe(0)
        ->and($ungated->calls)->toBe(0)
        ->and($response->hasPendingApprovals())->toBeTrue()
        ->and($response->pendingApprovals)->toHaveCount(1)
        ->and($response->pendingApprovals->first()->id)->toBe('call-gated')
        ->and($response->toolResults)->toHaveCount(1)
        ->and($response->toolResults->first()->id)->toBe('call-ungated')
        ->and($response->toolResults->first()->result)->toContain('maximum number of steps');
});

test('a pre-validated streamed resume executes the approved tool exactly once', function (): void {
    $tool = new TextGenerationLoopApprovableTool();
    $toolCall = new ToolCall('call-1', 'TextGenerationLoopApprovableTool', ['value' => 'approved'], 'call-1');
    $gateway = new TextGenerationLoopFakeGateway(streams: [
        textGenerationLoopStreamStep(
            events: [new TextDelta('text-delta', 'message-1', 'done', time())],
            returns: new StepResponse('done', [], FinishReason::Stop, new TextUsage(), new Meta('fake', 'model')),
        ),
    ]);

    $loop = new TextGenerationLoop($gateway);
    $messages = [new AssistantMessage('', collect([$toolCall]))];
    $decision = ['call-1' => Decision::approve()];

    $loop->validateApproval($decision, $messages, [$tool]);

    iterator_to_array($loop->stream(
        'invocation-1',
        textGenerationLoopProvider(),
        'model',
        null,
        $messages,
        [$tool],
        null,
        new TextGenerationOptions(maxSteps: 2),
        null,
        $decision,
    ));

    expect($tool->calls)->toBe(1);
});

test('a gate that has relaxed since the pause can still be resumed', function (): void {
    $tool = (new TextGenerationLoopApprovableTool())->withoutApproval();
    $toolCall = new ToolCall('call-1', 'TextGenerationLoopApprovableTool', ['value' => 'approved'], 'call-1');
    $gateway = new TextGenerationLoopFakeGateway([
        new StepResponse('done', [], FinishReason::Stop, new TextUsage(), new Meta('fake', 'model')),
    ]);

    $response = (new TextGenerationLoop($gateway))->generate(
        textGenerationLoopProvider(),
        'model',
        null,
        [new AssistantMessage('', collection([$toolCall]))],
        [$tool],
        null,
        new TextGenerationOptions(maxSteps: 2),
        null,
        ['call-1' => Decision::approve()],
    );

    expect($tool->calls)->toBe(1)
        ->and($response->hasPendingApprovals())->toBeFalse()
        ->and($response->text)->toBe('done');
});

test('it repairs missing generation tool calls for agents with the repair attribute', function (): void {
    $tool = new TextGenerationLoopCountingTool();
    $gateway = new TextGenerationLoopFakeGateway([
        new StepResponse('', [new ToolCall('call-1', 'MissingTool', [], 'call-1')], FinishReason::ToolCalls, new TextUsage(), new Meta('fake', 'model')),
        new StepResponse('Done', [], FinishReason::Stop, new TextUsage(), new Meta('fake', 'model')),
    ]);

    $response = (new TextGenerationLoop($gateway))->generate(
        textGenerationLoopProvider(),
        'model',
        null,
        [],
        [$tool],
        null,
        new TextGenerationOptions(maxSteps: 2, agent: textGenerationLoopRepairingAgent()),
    );

    expect($gateway->generateCalls)->toBe(2)
        ->and($response->text)->toBe('Done')
        ->and($response->toolResults)->toHaveCount(1)
        ->and($response->toolResults->first()->result)->toBe("Tool 'MissingTool' does not exist. Available tools: TextGenerationLoopCountingTool.");
});

test('it budgets an implicit step for a repaired tool call', function (): void {
    $tool = new TextGenerationLoopCountingTool();
    $toolCall = new ToolCall('call-2', 'TextGenerationLoopCountingTool', [], 'call-2');
    $gateway = new TextGenerationLoopFakeGateway([
        new StepResponse('', [new ToolCall('call-1', 'MissingTool', [], 'call-1')], FinishReason::ToolCalls, new TextUsage(), new Meta('fake', 'model')),
        new StepResponse('', [$toolCall], FinishReason::ToolCalls, new TextUsage(), new Meta('fake', 'model')),
        new StepResponse('Done', [], FinishReason::Stop, new TextUsage(), new Meta('fake', 'model')),
    ]);

    $response = (new TextGenerationLoop($gateway))->generate(
        textGenerationLoopProvider(),
        'model',
        null,
        [],
        [$tool],
        null,
        new TextGenerationOptions(agent: textGenerationLoopRepairingAgent()),
    );

    expect($gateway->generateCalls)->toBe(3)
        ->and($gateway->contexts[1]->isFinalStep)->toBeFalse()
        ->and($gateway->contexts[2]->isFinalStep)->toBeTrue()
        ->and($tool->calls)->toBe(1)
        ->and($response->text)->toBe('Done');
});

test('it reports no available tools while repairing missing tool calls', function (): void {
    $gateway = new TextGenerationLoopFakeGateway([
        new StepResponse('', [new ToolCall('call-1', 'MissingTool', [], 'call-1')], FinishReason::ToolCalls, new TextUsage(), new Meta('fake', 'model')),
        new StepResponse('Done', [], FinishReason::Stop, new TextUsage(), new Meta('fake', 'model')),
    ]);

    $response = (new TextGenerationLoop($gateway))->generate(
        textGenerationLoopProvider(),
        'model',
        null,
        [],
        [],
        null,
        new TextGenerationOptions(maxSteps: 2, agent: textGenerationLoopRepairingAgent()),
    );

    expect($response->toolResults->first()->result)->toBe("Tool 'MissingTool' does not exist. Available tools: none.");
});

test('it preserves the exhausted result for unknown tools without the repair attribute', function (): void {
    $gateway = new TextGenerationLoopFakeGateway([
        new StepResponse('', [new ToolCall('call-1', 'MissingTool', [], 'call-1')], FinishReason::ToolCalls, new TextUsage(), new Meta('fake', 'model')),
    ]);

    $response = (new TextGenerationLoop($gateway))->generate(
        textGenerationLoopProvider(),
        'model',
        null,
        [],
        [new TextGenerationLoopCountingTool()],
        null,
        new TextGenerationOptions(maxSteps: 1),
    );

    expect($gateway->generateCalls)->toBe(1)
        ->and($gateway->contexts[0]->isFinalStep)->toBeTrue()
        ->and($response->toolResults)->toHaveCount(1)
        ->and($response->toolResults->first()->result)->toBe('The agent reached its maximum number of steps without running this tool call.');
});

test('it throws when an approved tool is unavailable despite the repair attribute', function (): void {
    $toolCall = new ToolCall('call-1', 'MissingTool', [], 'call-1');

    expect(fn(): TextResponse => (new TextGenerationLoop(new TextGenerationLoopFakeGateway()))->generate(
        textGenerationLoopProvider(),
        'model',
        null,
        [new AssistantMessage('', collect([$toolCall]))],
        [],
        null,
        new TextGenerationOptions(agent: textGenerationLoopRepairingAgent()),
        null,
        ['call-1' => Decision::approve()],
    ))->toThrow(NoSuchToolException::class);
});

test('it sends the deferred tools as regular tools when the provider does not support tool search', function (): void {
    $gateway = new TextGenerationLoopFakeGateway([
        new StepResponse('done', [], FinishReason::Stop, new TextUsage(), new Meta('fake', 'model')),
    ]);
    $regular = new TextGenerationLoopCountingTool();
    $deferred = new TextGenerationLoopCountingTool();

    (new TextGenerationLoop($gateway))->generate(
        textGenerationLoopProvider(),
        'model',
        null,
        [],
        [$regular, new ToolSearch(tools: [$deferred])],
    );

    expect($gateway->tools)->toBe([[$regular, $deferred]]);
});

test('it sends the deferred tools as regular tools on a streamed generation when the provider does not support tool search', function (): void {
    $gateway = new TextGenerationLoopFakeGateway(streams: [
        textGenerationLoopStreamStep(
            events: [],
            returns: new StepResponse('done', [], FinishReason::Stop, new TextUsage(), new Meta('fake', 'model')),
        ),
    ]);
    $regular = new TextGenerationLoopCountingTool();
    $deferred = new TextGenerationLoopCountingTool();

    iterator_to_array((new TextGenerationLoop($gateway))->stream(
        'invocation-1',
        textGenerationLoopProvider(),
        'model',
        null,
        [],
        [$regular, new ToolSearch(tools: [$deferred])],
    ));

    expect($gateway->tools)->toBe([[$regular, $deferred]]);
});

test('it drops provider tools the provider does not support before calling the gateway', function (): void {
    Log::setConfig('text_generation_loop_test', ['className' => ArrayLog::class, 'levels' => ['warning']]);

    try {
        $gateway = new TextGenerationLoopFakeGateway([
            new StepResponse('done', [], FinishReason::Stop, new TextUsage(), new Meta('fake', 'model')),
        ]);
        $regular = new TextGenerationLoopCountingTool();
        $webSearch = new WebSearch();

        $provider = Double::for(TextProvider::class, SupportsWebSearch::class);
        $provider->allows('name')->returns('fake');

        (new TextGenerationLoop($gateway))->generate(
            $provider,
            'model',
            null,
            [],
            [$regular, new WebFetch(), $webSearch, new CodeExecution()],
        );

        expect($gateway->tools)->toBe([[$regular, $webSearch]]);

        /** @var \Cake\Log\Engine\ArrayLog $engine */
        $engine = Log::engine('text_generation_loop_test');

        expect($engine->read())->toBe(['warning: AI provider [fake] skipped provider tools it does not support: [WebFetch, CodeExecution].']);
    } finally {
        Log::drop('text_generation_loop_test');
    }
});

test('it rejects more than one tool search wrapper on a supporting provider', function (): void {
    $gateway = new TextGenerationLoopFakeGateway();
    $tools = [
        new TextGenerationLoopCountingTool(),
        new ToolSearch(tools: [new TextGenerationLoopCountingTool()]),
        new ToolSearch(tools: [new TextGenerationLoopCountingTool()]),
    ];

    expect(fn(): TextResponse => (new TextGenerationLoop($gateway))->generate(
        textGenerationLoopToolSearchProvider(),
        'model',
        null,
        [],
        $tools,
    ))->toThrow(LogicException::class, 'single tool search wrapper');

    expect($gateway->generateCalls)->toBe(0);
});

test('it allows a single tool search wrapper on a supporting provider', function (): void {
    $gateway = new TextGenerationLoopFakeGateway([
        new StepResponse('done', [], FinishReason::Stop, new TextUsage(), new Meta('fake', 'model')),
    ]);

    $response = (new TextGenerationLoop($gateway))->generate(
        textGenerationLoopToolSearchProvider(),
        'model',
        null,
        [],
        [new TextGenerationLoopCountingTool(), new ToolSearch(tools: [new TextGenerationLoopCountingTool()])],
    );

    expect($gateway->generateCalls)->toBe(1)
        ->and($response->text)->toBe('done');
});

test('it enriches an enriching provider once per generation run and forwards the run context', function (): void {
    $enriched = textGenerationLoopProvider();
    $context = new RunContext(
        'invocation-1',
        Double::for(Agent::class),
        textGenerationLoopProvider(),
        'model',
        new EventManager(),
    );
    $provider = Double::for(TextProvider::class, RunProviderEnricher::class);
    $provider->allows('name')->returns('fake');
    $provider->expects('enrichProviderForRun')->with($provider, $context)->returns($enriched);
    $gateway = new TextGenerationLoopFakeGateway([
        new StepResponse('', [new ToolCall('call-1', 'TextGenerationLoopCountingTool', [], 'call-1')], FinishReason::ToolCalls, new TextUsage(), new Meta('fake', 'model')),
        new StepResponse('done', [], FinishReason::Stop, new TextUsage(), new Meta('fake', 'model')),
    ]);

    $response = (new TextGenerationLoop($gateway))->generate(
        $provider,
        'model',
        null,
        [],
        [new TextGenerationLoopCountingTool()],
        null,
        new TextGenerationOptions(maxSteps: 2),
        context: $context,
    );

    expect($gateway->generateCalls)->toBe(2)
        ->and($gateway->providers)->toBe([$enriched, $enriched])
        ->and($response->text)->toBe('done');
});

test('it enriches an enriching provider once per streamed run', function (): void {
    $enriched = textGenerationLoopProvider();
    $provider = Double::for(TextProvider::class, RunProviderEnricher::class);
    $provider->allows('name')->returns('fake');
    $provider->expects('enrichProviderForRun')->returns($enriched);
    $toolCall = new ToolCall('call-1', 'TextGenerationLoopCountingTool', [], 'call-1');
    $gateway = new TextGenerationLoopFakeGateway(streams: [
        textGenerationLoopStreamStep(
            events: [new ToolCallEvent('tool-call-event', $toolCall, time())],
            returns: new StepResponse('', [$toolCall], FinishReason::ToolCalls, new TextUsage(), new Meta('fake', 'model')),
        ),
        textGenerationLoopStreamStep(
            events: [new TextDelta('text-delta', 'message-1', 'Done', time())],
            returns: new StepResponse('Done', [], FinishReason::Stop, new TextUsage(), new Meta('fake', 'model')),
        ),
    ]);

    $events = iterator_to_array((new TextGenerationLoop($gateway))->stream(
        'invocation-1',
        $provider,
        'model',
        null,
        [],
        [new TextGenerationLoopCountingTool()],
        null,
        new TextGenerationOptions(maxSteps: 2),
    ));

    expect($gateway->streamCalls)->toBe(2)
        ->and($gateway->providers)->toBe([$enriched, $enriched])
        ->and(collect($events)->filter(fn($item): bool => $item instanceof StreamEnd))->toHaveCount(1);
});

test('it passes a plain provider to the gateway unchanged', function (): void {
    $provider = textGenerationLoopProvider();
    $gateway = new TextGenerationLoopFakeGateway([
        new StepResponse('hi', [], FinishReason::Stop, new TextUsage(), new Meta('fake', 'model')),
    ]);

    (new TextGenerationLoop($gateway))->generate($provider, 'model', null, [], []);

    expect($gateway->providers)->toBe([$provider]);
});

/** @param  array<int, object>  $events */
function textGenerationLoopStreamStep(array $events = [], ?StepResponse $returns = null): array
{
    return [$events, $returns];
}

function textGenerationLoopToolSearchProvider(): TextProvider
{
    $provider = Double::for(TextProvider::class, SupportsToolSearch::class);
    $provider->allows('name')->returns('fake');

    return $provider;
}

function textGenerationLoopRepairingAgent(): Agent
{
    return new #[RepairToolCalls]
    class implements Agent
    {
        use PromptableTrait;

        public function instructions(): string
        {
            return 'You are a helpful assistant.';
        }
    };
}

function textGenerationLoopAgentTool(Closure|string $text = 'sub-agent result'): AgentTool
{
    $agent = Double::for(Agent::class, CanActAsTool::class);
    $agent->allows('name')->returns('research_agent');
    $agent->expects('prompt')->never();
    $agent->expects('stream')->times(minimum: 1)->resolves(fn(): StreamableAgentResponse => new StreamableAgentResponse(
        'sub-invocation',
        $text instanceof Closure ? $text : fn(): Generator => yield from [
            (new TextDelta('sub-delta', 'sub-message', $text, time()))->withInvocationId('sub-invocation'),
            (new StreamEnd('sub-end', FinishReason::Stop->value, new TextUsage(3, 4), time()))->withInvocationId('sub-invocation'),
        ],
        new Meta('fake', 'sub-model'),
    ));

    return new AgentTool($agent);
}

/**
 * @param array<int, \Crustum\Ai\Contracts\Tool|\Crustum\Ai\Providers\Tools\ProviderTool> $tools Tools
 * @param array<int, \Crustum\Ai\Responses\Data\ToolCall> $toolCalls Tool calls
 * @return array<int, \Crustum\Ai\Streaming\Event\StreamEvent>
 */
function textGenerationLoopSubAgentStream(array $tools, array $toolCalls, int $maxSteps = 2, ?RunContext $context = null): array
{
    $steps = [textGenerationLoopStreamStep(
        events: [],
        returns: new StepResponse('', $toolCalls, FinishReason::ToolCalls, new TextUsage(), new Meta('fake', 'model')),
    )];

    if ($maxSteps > 1) {
        $steps[] = textGenerationLoopStreamStep(
            events: [new TextDelta('text-delta', 'message-2', 'done', time())],
            returns: new StepResponse('done', [], FinishReason::Stop, new TextUsage(), new Meta('fake', 'model')),
        );
    }

    return iterator_to_array((new TextGenerationLoop(new TextGenerationLoopFakeGateway(streams: $steps)))->stream(
        'invocation-1',
        textGenerationLoopProvider(),
        'model',
        null,
        [],
        $tools,
        null,
        new TextGenerationOptions(maxSteps: $maxSteps),
        null,
        context: $context,
    ));
}

/**
 * @param array<int, \Crustum\Ai\Streaming\Event\StreamEvent> $events Events
 * @return array{0: array<int, \Crustum\Ai\Streaming\Event\ToolResult>, 1: array<int, \Crustum\Ai\Streaming\Event\ToolResult>}
 */
function textGenerationLoopPartitionToolResults(array $events): array
{
    $preliminary = [];
    $settled = [];

    foreach ($events as $event) {
        if ($event instanceof ToolResultEvent && $event->preliminary) {
            $preliminary[] = $event;
        } elseif ($event instanceof ToolResultEvent) {
            $settled[] = $event;
        }
    }

    return [$preliminary, $settled];
}

test('a sub-agent reports its output before the tool result it settles on', function (): void {
    $tool = textGenerationLoopAgentTool();
    $toolCall = new ToolCall('call-sub-agent', 'research_agent', ['task' => 'Research'], 'call-sub-agent');

    $events = textGenerationLoopSubAgentStream([$tool], [$toolCall]);

    [$preliminary, $settled] = textGenerationLoopPartitionToolResults($events);

    expect($preliminary)->toHaveCount(1)
        ->and($preliminary[0]->invocationId)->toBe('invocation-1')
        ->and($preliminary[0]->toolResult->id)->toBe('call-sub-agent')
        ->and($preliminary[0]->toolResult->name)->toBe('research_agent')
        ->and($preliminary[0]->toolResult->result)->toBe('sub-agent result')
        ->and(array_search($preliminary[0], $events, true))->toBeLessThan(array_search($settled[0], $events, true))
        ->and($settled[0]->toolResult->result)->toBe('sub-agent result');
});

test('a sub-agent reports its output again once it has written enough of it', function (): void {
    $tool = textGenerationLoopAgentTool(fn(): Generator => yield from array_map(
        fn(int $index): TextDelta => new TextDelta("sub-delta-{$index}", 'sub-message', str_repeat('a', 100), time()),
        range(1, 6),
    ));
    $toolCall = new ToolCall('call-sub-agent', 'research_agent', ['task' => 'Research'], 'call-sub-agent');

    $preliminary = [];

    foreach (textGenerationLoopSubAgentStream([$tool], [$toolCall]) as $event) {
        if ($event instanceof ToolResultEvent && $event->preliminary) {
            $preliminary[] = $event;
        }
    }

    // Six 100 character deltas cross the 240 byte threshold twice, at 300 and at 600.
    expect(array_map(fn(ToolResultEvent $event): int => strlen((string)$event->toolResult->result), $preliminary))->toBe([300, 600]);
});

test('a sub-agent writing a tool input does not report its unchanged output again', function (): void {
    $tool = textGenerationLoopAgentTool(fn(): Generator => yield from [
        new TextDelta('sub-delta', 'sub-message', 'Looking it up.', time()),
        new ToolInputStart('sub-input-start', 'sub-call', 'search', time()),
        ...array_map(
            fn(int $index): ToolInputDelta => new ToolInputDelta("sub-input-{$index}", 'sub-call', '"a",', time()),
            range(1, 20),
        ),
        new StreamEnd('sub-end', FinishReason::Stop->value, new TextUsage(), time()),
    ]);
    $toolCall = new ToolCall('call-sub-agent', 'research_agent', ['task' => 'Research'], 'call-sub-agent');

    $preliminary = collect(textGenerationLoopSubAgentStream([$tool], [$toolCall]))
        ->filter(fn($event): bool => $event instanceof ToolResultEvent && $event->preliminary)
        ->values();

    expect($preliminary)->toHaveCount(1);
});

test('preliminary output joins the text of separate sub-agent steps the way the final result does', function (): void {
    $events = [
        new TextDelta('sub-delta-1', 'sub-message-1', 'First step.', time()),
        new TextDelta('sub-delta-2', 'sub-message-2', 'Second step.', time()),
        new StreamEnd('sub-end', FinishReason::Stop->value, new TextUsage(), time()),
    ];

    $tool = textGenerationLoopAgentTool(fn(): Generator => yield from $events);
    $toolCall = new ToolCall('call-sub-agent', 'research_agent', ['task' => 'Research'], 'call-sub-agent');

    [$preliminary, $settled] = textGenerationLoopPartitionToolResults(textGenerationLoopSubAgentStream([$tool], [$toolCall]));

    expect(end($preliminary)->toolResult->result)
        ->toBe(TextDelta::combine($events))
        ->toBe($settled[0]->toolResult->result);
});

test('a sub-agent runs synchronously through the non-streaming loop', function (): void {
    $agent = Double::for(Agent::class, CanActAsTool::class);
    $agent->allows('name')->returns('research_agent');
    $agent->expects('prompt')->returns(new AgentResponse(
        'sub-invocation',
        'synchronous result',
        new TextUsage(3, 4),
        new Meta('fake', 'sub-model'),
    ));
    $agent->expects('stream')->never();

    $toolCall = new ToolCall('call-sub-agent', 'research_agent', ['task' => 'Research'], 'call-sub-agent');
    $gateway = new TextGenerationLoopFakeGateway([
        new StepResponse('', [$toolCall], FinishReason::ToolCalls, new TextUsage(), new Meta('fake', 'model')),
        new StepResponse('done', [], FinishReason::Stop, new TextUsage(), new Meta('fake', 'model')),
    ]);

    $response = (new TextGenerationLoop($gateway))->generate(
        textGenerationLoopProvider(),
        'model',
        null,
        [],
        [new AgentTool($agent)],
        null,
        new TextGenerationOptions(maxSteps: 2),
    );

    expect($response->text)->toBe('done')
        ->and($response->toolResults->first()->result)->toBe('synchronous result');
});

test('a structured sub-agent answers through a regular prompt in the streamed loop', function (): void {
    $parent = null;

    $agent = Double::for(Agent::class, CanActAsTool::class, HasStructuredOutput::class);
    $agent->allows('name')->returns('research_agent');
    $agent->expects('stream')->never();
    $agent->expects('prompt')->resolves(function () use (&$parent): StructuredAgentResponse {
        $parent = ParentInvocation::current();

        return new StructuredAgentResponse(
            'sub-invocation',
            ['answer' => 42],
            '{"answer":42}',
            new TextUsage(3, 4),
            new Meta('fake', 'sub-model'),
        );
    });

    $invoked = [];

    $dispatcher = new EventManager();

    $dispatcher->on('Ai.toolInvoked', function (ToolInvoked $event) use (&$invoked): void {
        $invoked[] = $event->result;
    });

    $toolCall = new ToolCall('call-sub-agent', 'research_agent', ['task' => 'Research'], 'call-sub-agent');

    textGenerationLoopSubAgentStream([new AgentTool($agent)], [$toolCall], context: new RunContext(
        'invocation-1',
        Double::for(Agent::class),
        textGenerationLoopProvider(),
        'model',
        $dispatcher,
    ));

    expect($parent[0])->toBe('invocation-1')
        ->and($parent[1])->not->toBeNull()
        ->and($invoked)->toBe(['{"answer":42}']);
});

test('a sub-agent is not executed on the final streamed step', function (): void {
    $agent = Double::for(Agent::class, CanActAsTool::class);
    $agent->allows('name')->returns('research_agent');
    $agent->expects('prompt')->never();
    $agent->expects('stream')->never();

    $toolCall = new ToolCall('call-sub-agent', 'research_agent', ['task' => 'Research'], 'call-sub-agent');

    $events = textGenerationLoopSubAgentStream([new AgentTool($agent)], [$toolCall], maxSteps: 1);
    $toolResults = [];

    foreach ($events as $event) {
        if ($event instanceof ToolResultEvent) {
            $toolResults[] = $event;
        }
    }

    $preliminary = array_filter($toolResults, fn(ToolResultEvent $event): bool => $event->preliminary);

    expect($preliminary)->toHaveCount(0)
        ->and($toolResults[0]->toolResult->result)->toContain('maximum number of steps');
});

test('multiple sub-agent calls report their output under their own tool call ids', function (): void {
    $tool = textGenerationLoopAgentTool();
    $firstCall = new ToolCall('call-first', 'research_agent', ['task' => 'First'], 'call-first');
    $secondCall = new ToolCall('call-second', 'research_agent', ['task' => 'Second'], 'call-second');

    $preliminary = [];

    foreach (textGenerationLoopSubAgentStream([$tool], [$firstCall, $secondCall]) as $event) {
        if ($event instanceof ToolResultEvent && $event->preliminary) {
            $preliminary[] = $event;
        }
    }

    expect(array_map(fn(ToolResultEvent $event): string => $event->toolResult->id, $preliminary))->toBe(['call-first', 'call-second']);
});

test('tool invocation events fire around a sub-agent in the streamed loop', function (): void {
    $tool = textGenerationLoopAgentTool();
    $toolCall = new ToolCall('call-sub-agent', 'research_agent', ['task' => 'Research'], 'call-sub-agent');

    $invoking = [];
    $invoked = [];

    $dispatcher = new EventManager();
    $dispatcher->on('Ai.invokingTool', function (InvokingTool $event) use (&$invoking): void {
        $invoking[] = $event->tool::class;
    });
    $dispatcher->on('Ai.toolInvoked', function (ToolInvoked $event) use (&$invoked): void {
        $invoked[] = $event->result;
    });

    $provider = textGenerationLoopProvider();

    textGenerationLoopSubAgentStream([$tool], [$toolCall], context: new RunContext(
        'invocation-1',
        Double::for(Agent::class),
        $provider,
        'model',
        $dispatcher,
    ));

    expect($invoking)->toBe([AgentTool::class])
        ->and($invoked)->toBe(['sub-agent result']);
});

test('a sub-agent names the tool call it was delegated from for the whole of its run', function (): void {
    $parents = [];

    $tool = textGenerationLoopAgentTool(function () use (&$parents): Generator {
        foreach (range(1, 3) as $index) {
            $parents[] = ParentInvocation::current();

            yield new TextDelta("sub-delta-{$index}", 'sub-message', 'chunk', time());
        }
    });
    $toolCall = new ToolCall('call-sub-agent', 'research_agent', ['task' => 'Research'], 'call-sub-agent');

    $provider = textGenerationLoopProvider();

    textGenerationLoopSubAgentStream([$tool], [$toolCall], context: new RunContext(
        'invocation-1',
        Double::for(Agent::class),
        $provider,
        'model',
        new EventManager(),
    ));

    $invocations = array_map(fn(array $pair): ?string => $pair[0], $parents);
    $toolInvocations = array_map(fn(array $pair): ?string => $pair[1], $parents);

    expect($parents)->toHaveCount(3)
        ->and(array_values(array_unique($invocations)))->toBe(['invocation-1'])
        ->and(array_values(array_unique($toolInvocations)))->toHaveCount(1);
});

test('a gated tool pauses the streamed loop while a sub-agent still reports its output', function (): void {
    $gated = new TextGenerationLoopApprovableTool();
    $gatedCall = new ToolCall('call-gated', 'TextGenerationLoopApprovableTool', ['value' => 'danger'], 'call-gated');
    $subAgentCall = new ToolCall('call-sub-agent', 'research_agent', ['task' => 'Research'], 'call-sub-agent');

    $events = textGenerationLoopSubAgentStream(
        [$gated, textGenerationLoopAgentTool()],
        [$gatedCall, $subAgentCall],
    );

    $approvalRequests = [];

    foreach ($events as $event) {
        if ($event instanceof ToolApprovalRequest) {
            $approvalRequests[] = $event;
        }
    }

    $preliminaryCount = 0;

    foreach ($events as $event) {
        if ($event instanceof ToolResultEvent && $event->preliminary) {
            $preliminaryCount++;
        }
    }

    expect($gated->calls)->toBe(0)
        ->and($preliminaryCount)->toBe(1)
        ->and($approvalRequests)->toHaveCount(1)
        ->and($approvalRequests[0]->pendingApprovals->first()->id)->toBe('call-gated');
});
