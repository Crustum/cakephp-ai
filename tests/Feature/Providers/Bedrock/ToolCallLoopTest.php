<?php
declare(strict_types=1);

use Crustum\Ai\Approvals\Decision;
use Crustum\Ai\Exception\NoSuchToolException;
use Crustum\Ai\Exception\StoppedException;
use Crustum\Ai\Gateway\TextGenerationLoop;
use Crustum\Ai\Gateway\TextGenerationOptions;
use Crustum\Ai\Messages\UserMessage;
use Crustum\Ai\Responses\StructuredTextResponse;
use Crustum\Ai\Responses\TextResponse;
use Crustum\Ai\Streaming\Event\StreamEnd;
use Crustum\Ai\Streaming\Event\TextDelta;
use Crustum\Ai\Streaming\Event\ToolResult as ToolResultEvent;
use Crustum\Ai\Test\Fixtures\Agents\AssistantAgent;
use Crustum\Ai\Test\Fixtures\Pipeline\DependentStepMiddleware;
use Crustum\Ai\Test\Fixtures\Tools\ApprovableNumberGenerator;
use Crustum\Ai\Test\Fixtures\Tools\FixedNumberGenerator;
use Crustum\JsonSchema\JsonSchemaTypeFactory;

function bedrockToolCallResponse(string $toolUseId): array
{
    return [
        'output' => ['message' => ['content' => [
            ['toolUse' => ['toolUseId' => $toolUseId, 'name' => 'FixedNumberGenerator', 'input' => []]],
        ]]],
        'usage' => ['inputTokens' => 7, 'outputTokens' => 3],
        'stopReason' => 'tool_use',
    ];
}

function bedrockTextResponse(string $text): array
{
    return [
        'output' => ['message' => ['content' => [['text' => $text]]]],
        'usage' => ['inputTokens' => 7, 'outputTokens' => 5],
        'stopReason' => 'end_turn',
    ];
}

describe('tool call loop', function (): void {
    test('multi step tool loop returns accumulated response shape', function (): void {
        $client = $this->fakeBedrockConverseSequence([
            bedrockToolCallResponse('t1'),
            bedrockToolCallResponse('t2'),
            bedrockTextResponse('Done'),
        ]);

        $gateway = $this->gatewayWithClient($client);

        $response = (new TextGenerationLoop($gateway))->generate(
            $this->bedrockProvider(),
            'anthropic.claude-opus-4-7-v1:0',
            null,
            messages: [new UserMessage('Generate numbers')],
            tools: [new FixedNumberGenerator()],
            options: new TextGenerationOptions(maxSteps: 5),
        );

        expect((string)$response)->toBe('Done')
            ->and($response->messages)->toHaveCount(5)
            ->and($response->steps)->toHaveCount(3)
            ->and($response->toolCalls)->toHaveCount(2)
            ->and($response->toolResults)->toHaveCount(2)
            ->and($response->usage->inputTokens)->toBe(21)
            ->and($response->usage->outputTokens)->toBe(11);
    });

    test('max steps limits tool call depth', function (): void {
        $client = $this->fakeBedrockConverseSequence([
            bedrockToolCallResponse('t1'),
            bedrockToolCallResponse('t2'),
            bedrockToolCallResponse('t3'),
            bedrockTextResponse('Done'),
        ]);

        $gateway = $this->gatewayWithClient($client);

        $response = (new TextGenerationLoop($gateway))->generate(
            $this->bedrockProvider(),
            'anthropic.claude-opus-4-7-v1:0',
            null,
            messages: [new UserMessage('Generate numbers')],
            tools: [new FixedNumberGenerator()],
            options: new TextGenerationOptions(maxSteps: 2),
        );

        expect($response->steps)->toHaveCount(2);
    });

    test('unknown tool call throws NoSuchToolException', function (): void {
        $client = $this->fakeBedrockConverse([
            'output' => ['message' => ['content' => [
                ['toolUse' => ['toolUseId' => 't1', 'name' => 'NonExistentTool', 'input' => []]],
            ]]],
            'usage' => ['inputTokens' => 7, 'outputTokens' => 3],
            'stopReason' => 'tool_use',
        ]);

        $gateway = $this->gatewayWithClient($client);

        expect(fn(): TextResponse => (new TextGenerationLoop($gateway))->generate(
            $this->bedrockProvider(),
            'anthropic.claude-opus-4-7-v1:0',
            null,
            tools: [new FixedNumberGenerator()],
        ))->toThrow(NoSuchToolException::class);
    });

    test('structured output is parsed from the synthetic tool call', function (): void {
        $requests = [];

        $client = $this->fakeBedrockConverseSequence([[
            'output' => ['message' => ['content' => [
                ['toolUse' => ['toolUseId' => 's1', 'name' => 'structured_output', 'input' => ['symbol' => 'Fe']]],
            ]]],
            'usage' => ['inputTokens' => 8, 'outputTokens' => 4],
            'stopReason' => 'tool_use',
        ]], $requests);

        $gateway = $this->gatewayWithClient($client);

        $response = (new TextGenerationLoop($gateway))->generate(
            $this->bedrockProvider(),
            'anthropic.claude-opus-4-7-v1:0',
            null,
            schema: ['symbol' => (new JsonSchemaTypeFactory())->string()],
        );

        expect($response)->toBeInstanceOf(StructuredTextResponse::class)
            ->and($response->structured)->toMatchArray(['symbol' => 'Fe'])
            ->and($response->steps)->toHaveCount(1)
            ->and($response->usage->inputTokens)->toBe(8)
            ->and($response->usage->outputTokens)->toBe(4)
            ->and($requests[0]['toolConfig']['toolChoice'])->toBe(['tool' => ['name' => 'structured_output']])
            ->and($requests[0])->not->toHaveKey('system');
    });

    test('structured output is parsed from the json answer of models that reject forced tool choice', function (): void {
        $requests = [];

        $client = $this->fakeBedrockConverseSequence([
            bedrockTextResponse('{"symbol": "Fe"}'),
        ], $requests);

        $response = (new TextGenerationLoop($this->gatewayWithClient($client)))->generate(
            $this->bedrockProvider(),
            'us.anthropic.claude-sonnet-5-5',
            'You are a helpful assistant.',
            schema: ['symbol' => (new JsonSchemaTypeFactory())->string()],
        );

        expect($response)->toBeInstanceOf(StructuredTextResponse::class)
            ->and($response->structured)->toBe(['symbol' => 'Fe'])
            ->and($requests[0])->not->toHaveKey('toolConfig')
            ->and($requests[0]['system'])->toHaveCount(2)
            ->and($requests[0]['system'][0])->toBe(['text' => 'You are a helpful assistant.'])
            ->and($requests[0]['system'][1]['text'])->toContain('"symbol"');
    });

    test('models that reject forced tool choice keep real tools on auto selection before the json answer', function (): void {
        $requests = [];

        $client = $this->fakeBedrockConverseSequence([
            bedrockToolCallResponse('t1'),
            bedrockTextResponse('{"number": 42}'),
        ], $requests);

        $response = (new TextGenerationLoop($this->gatewayWithClient($client)))->generate(
            $this->bedrockProvider(),
            'us.anthropic.claude-opus-5-5',
            null,
            messages: [new UserMessage('Generate a number')],
            tools: [new FixedNumberGenerator()],
            schema: ['number' => (new JsonSchemaTypeFactory())->integer()],
            options: new TextGenerationOptions(maxSteps: 2),
        );

        expect($response->structured)->toBe(['number' => 42])
            ->and($response->toolResults)->toHaveCount(1)
            ->and($requests)->toHaveCount(2);

        foreach ($requests as $request) {
            expect($request['toolConfig'])->not->toHaveKey('toolChoice')
                ->and(array_column(array_column($request['toolConfig']['tools'], 'toolSpec'), 'name'))->toBe(['FixedNumberGenerator']);
        }
    });

    test('structured runs paused for tool approval keep the structured response shape', function (): void {
        $client = $this->fakeBedrockConverseSequence([[
            'output' => ['message' => ['content' => [
                ['toolUse' => ['toolUseId' => 't1', 'name' => 'ApprovableNumberGenerator', 'input' => []]],
            ]]],
            'usage' => ['inputTokens' => 7, 'outputTokens' => 3],
            'stopReason' => 'tool_use',
        ]]);

        $response = (new TextGenerationLoop($this->gatewayWithClient($client)))->generate(
            $this->bedrockProvider(),
            'anthropic.claude-opus-4-7-v1:0',
            null,
            messages: [new UserMessage('Generate a number')],
            tools: [new ApprovableNumberGenerator()],
            schema: ['number' => (new JsonSchemaTypeFactory())->integer()],
            options: new TextGenerationOptions(maxSteps: 2),
        );

        expect($response)->toBeInstanceOf(StructuredTextResponse::class)
            ->and($response->structured)->toBe([])
            ->and($response->pendingApprovals)->toHaveCount(1)
            ->and($response->pendingApprovals->first()->id)->toBe('t1');
    });

    test('structured response resumed from approval includes the approved tool result', function (): void {
        $client = $this->fakeBedrockConverseSequence([
            [
                'output' => ['message' => ['content' => [
                    ['toolUse' => ['toolUseId' => 't1', 'name' => 'ApprovableNumberGenerator', 'input' => []]],
                ]]],
                'usage' => ['inputTokens' => 7, 'outputTokens' => 3],
                'stopReason' => 'tool_use',
            ],
            [
                'output' => ['message' => ['content' => [
                    ['toolUse' => ['toolUseId' => 's1', 'name' => 'structured_output', 'input' => ['number' => 72019]]],
                ]]],
                'usage' => ['inputTokens' => 8, 'outputTokens' => 4],
                'stopReason' => 'tool_use',
            ],
        ]);

        $loop = new TextGenerationLoop($this->gatewayWithClient($client));

        $paused = $loop->generate(
            $this->bedrockProvider(),
            'anthropic.claude-opus-4-7-v1:0',
            null,
            messages: [new UserMessage('Generate a number')],
            tools: [new ApprovableNumberGenerator()],
            schema: ['number' => (new JsonSchemaTypeFactory())->integer()],
            options: new TextGenerationOptions(maxSteps: 2),
        );

        $resumed = $loop->generate(
            $this->bedrockProvider(),
            'anthropic.claude-opus-4-7-v1:0',
            null,
            messages: $paused->messages->toList(),
            tools: [new ApprovableNumberGenerator()],
            schema: ['number' => (new JsonSchemaTypeFactory())->integer()],
            options: new TextGenerationOptions(maxSteps: 2),
            approval: ['t1' => Decision::approve()],
        );

        expect($resumed)->toBeInstanceOf(StructuredTextResponse::class)
            ->and($resumed->structured)->toMatchArray(['number' => 72019])
            ->and($resumed->toolResults)->toHaveCount(1)
            ->and($resumed->toolResults->first()->result)->toBe('72019');
    });

    test('step middleware class strings are resolved with their dependencies', function (): void {
        $client = $this->fakeBedrockConverseSequence([
            bedrockTextResponse('Done'),
        ]);

        DependentStepMiddleware::$invocations = 0;
        $agent = (new AssistantAgent())->withMiddleware([DependentStepMiddleware::class]);

        $response = (new TextGenerationLoop($this->gatewayWithClient($client)))->generate(
            $this->bedrockProvider(),
            'anthropic.claude-opus-4-7-v1:0',
            null,
            messages: [new UserMessage('Hi')],
            options: new TextGenerationOptions(agent: $agent, maxSteps: 1),
        );

        expect((string)$response)->toBe('Done')
            ->and(DependentStepMiddleware::$invocations)->toBeGreaterThan(0);
    });

    test('streaming tool loop emits a single stream end with accumulated usage', function (): void {
        $client = $this->fakeBedrockStreamSequence([
            [
                $this->contentBlockStart(0, ['toolUse' => ['toolUseId' => 't1', 'name' => 'FixedNumberGenerator']]),
                $this->contentBlockDelta(0, ['toolUse' => ['input' => '{}']]),
                $this->contentBlockStop(0),
                $this->messageStop('tool_use'),
                ['metadata' => ['usage' => ['inputTokens' => 5, 'outputTokens' => 2]]],
            ],
            [
                $this->contentBlockStart(0),
                $this->contentBlockDelta(0, ['text' => 'Done']),
                $this->contentBlockStop(0),
                $this->messageStop('end_turn'),
                ['metadata' => ['usage' => ['inputTokens' => 5, 'outputTokens' => 2]]],
            ],
        ]);

        $gateway = $this->gatewayWithClient($client);

        $events = iterator_to_array(
            (new TextGenerationLoop($gateway))->stream(
                'inv-1',
                $this->bedrockProvider(),
                'anthropic.claude-opus-4-7-v1:0',
                null,
                tools: [new FixedNumberGenerator()],
            ),
            preserve_keys: false,
        );

        $streamEnds = array_values(array_filter($events, fn($e): bool => $e instanceof StreamEnd));
        $toolResults = array_values(array_filter($events, fn($e): bool => $e instanceof ToolResultEvent));

        expect($streamEnds)->toHaveCount(1)
            ->and($streamEnds[0]->reason)->toBe('stop')
            ->and($streamEnds[0]->usage->inputTokens)->toBe(10)
            ->and($streamEnds[0]->usage->outputTokens)->toBe(4)
            ->and($toolResults)->toHaveCount(1)
            ->and($events[count($events) - 1])->toBeInstanceOf(StreamEnd::class);
    });

    test('streaming stops mid-stream when the stop check trips', function (): void {
        $client = $this->fakeBedrockStreamSequence([
            [
                $this->contentBlockStart(0),
                $this->contentBlockDelta(0, ['text' => 'One ']),
                $this->contentBlockDelta(0, ['text' => 'Two ']),
                $this->contentBlockDelta(0, ['text' => 'Three']),
                $this->contentBlockStop(0),
                $this->messageStop('end_turn'),
                ['metadata' => ['usage' => ['inputTokens' => 5, 'outputTokens' => 2]]],
            ],
        ]);

        $gateway = $this->gatewayWithClient($client);
        $polls = 0;
        $events = [];

        $stopCheck = function () use (&$polls): bool {
            $polls++;

            return $polls > 3;
        };

        expect(function () use ($gateway, $stopCheck, &$events): void {
            foreach (
                (new TextGenerationLoop($gateway))->stream(
                    'inv-1',
                    $this->bedrockProvider(),
                    'anthropic.claude-opus-4-7-v1:0',
                    null,
                    stopCheck: $stopCheck,
                ) as $event
            ) {
                $events[] = $event;
            }
        })->toThrow(StoppedException::class, 'The stream was stopped.');

        $textDeltas = array_values(array_filter($events, fn($event): bool => $event instanceof TextDelta));

        expect(count($textDeltas))->toBeLessThan(3)
            ->and(array_filter($events, fn($event): bool => $event instanceof StreamEnd))->toBe([]);
    });
});
