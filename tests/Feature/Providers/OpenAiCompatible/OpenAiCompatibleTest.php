<?php
declare(strict_types=1);

use Cake\Core\Configure;
use Cake\Utility\Hash;
use Crustum\Ai\Contracts\Agent;
use Crustum\Ai\Contracts\HasProviderOptions;
use Crustum\Ai\Enums\Lab;
use Crustum\Ai\Exception\StreamErrorException;
use Crustum\Ai\Providers\OpenAiCompatibleProvider;
use Crustum\Ai\Responses\AgentResponse;
use Crustum\Ai\Streaming\Event\ToolCall as ToolCallEvent;
use Crustum\Ai\Streaming\Event\ToolInputError;
use Crustum\Ai\Streaming\Event\ToolResult as ToolResultEvent;
use Crustum\Ai\Test\Fixtures\Agents\AttributeAgent;
use Crustum\Ai\Test\Fixtures\Agents\AttributeToolChoiceAgent;
use Crustum\Ai\Test\Fixtures\Agents\MultiStepToolAgent;
use Crustum\Ai\Test\Fixtures\Agents\NestedStructuredAgent;
use Crustum\Ai\Test\Fixtures\Agents\StructuredAgent;
use Crustum\Ai\Test\Fixtures\Agents\ToolChoiceAgent;
use Crustum\Ai\Test\Support\Http\AiHttpRequest;
use Crustum\Ai\Test\Support\Http\AiHttpResponseDefinition;
use Crustum\Ai\Trait\PromptableTrait;

beforeEach(function (): void {
    configureOpenAiCompatible();
});

test('throws when no url is configured', function (): void {
    Configure::write('Ai.providers.openai-compatible', [
        'className' => OpenAiCompatibleProvider::class,
        'driver' => 'openai-compatible',
        'key' => 'test-key',
        'models' => ['text' => ['default' => 'local-model']],
    ]);

    expect(fn(): AgentResponse => agent()->prompt('Hello', provider: 'openai-compatible'))
        ->toThrow(InvalidArgumentException::class, "requires a 'url'");
});

test('throws when no default model is configured and none is passed', function (): void {
    Configure::write('Ai.providers.openai-compatible', [
        'className' => OpenAiCompatibleProvider::class,
        'driver' => 'openai-compatible',
        'url' => 'http://localhost:1234/v1',
        'key' => 'test-key',
    ]);

    expect(fn(): AgentResponse => agent()->prompt('Hello', provider: 'openai-compatible'))
        ->toThrow(InvalidArgumentException::class, 'requires a default text model');
});

test('text requests use the configured base url and path', function (): void {
    aiHttpFake(['*' => fakeOpenAiCompatibleResponse('Hello from local model')]);

    $response = agent()->prompt('Hello', provider: 'openai-compatible');

    expect($response->text)->toBe('Hello from local model')
        ->and($response->meta->provider)->toBe('openai-compatible');

    aiAssertHttpSent(fn(AiHttpRequest $request): bool => $request->method() === 'POST'
        && $request->url() === 'http://localhost:1234/v1/chat/completions');
});

test('request sends bearer token authorization', function (): void {
    aiHttpFake(['*' => fakeOpenAiCompatibleResponse('Hello')]);

    agent()->prompt('Hello', provider: 'openai-compatible');

    aiAssertHttpSent(fn(AiHttpRequest $request): bool => $request->hasHeader('Authorization', 'Bearer test-key'));
});

test('request omits authorization header when no key is configured', function (): void {
    Configure::write('Ai.providers.openai-compatible.key');

    aiHttpFake(['*' => fakeOpenAiCompatibleResponse('Hello')]);

    agent()->prompt('Hello', provider: 'openai-compatible');

    aiAssertHttpSent(fn(AiHttpRequest $request): bool => ! $request->hasHeader('Authorization'));
});

test('request works when the key is absent from the config entirely', function (): void {
    Configure::write('Ai.providers.openai-compatible', [
        'className' => OpenAiCompatibleProvider::class,
        'driver' => 'openai-compatible',
        'url' => 'http://localhost:1234/v1',
        'models' => ['text' => ['default' => 'local-model']],
    ]);

    aiHttpFake(['*' => fakeOpenAiCompatibleResponse('Hello')]);

    agent()->prompt('Hello', provider: 'openai-compatible');

    aiAssertHttpSent(fn(AiHttpRequest $request): bool => ! $request->hasHeader('Authorization'));
});

test('structured output defaults to json schema response format', function (): void {
    aiHttpFake(['*' => fakeOpenAiCompatibleResponse('{"symbol": "Au"}')]);

    (new StructuredAgent())->prompt('What is the symbol for Gold?', provider: 'openai-compatible');

    aiAssertHttpSent(function (AiHttpRequest $request): bool {
        $format = Hash::get(json_decode($request->body(), true), 'response_format');

        return $format['type'] === 'json_schema'
            && $format['json_schema']['strict'] === true;
    });
});

test('structured output without Strict attribute sends strict false in response format', function (): void {
    aiHttpFake(['*' => fakeOpenAiCompatibleResponse('{"elements": []}')]);

    (new NestedStructuredAgent())->prompt('List elements.', provider: 'openai-compatible');

    aiAssertHttpSent(function (AiHttpRequest $request): bool {
        $format = Hash::get(json_decode($request->body(), true), 'response_format');

        return $format['type'] === 'json_schema'
            && $format['json_schema']['strict'] === false;
    });
});

test('structured response is correctly parsed', function (): void {
    aiHttpFake(['*' => fakeOpenAiCompatibleResponse('{"symbol": "Au"}')]);

    $response = (new StructuredAgent())->prompt('What is the symbol for Gold?', provider: 'openai-compatible');

    expect($response->structured['symbol'])->toBe('Au');
});

test('structured response tolerates a markdown code fence', function (): void {
    aiHttpFake(['*' => fakeOpenAiCompatibleResponse("```json\n" . '{"symbol": "Au"}' . "\n```")]);

    $response = (new StructuredAgent())->prompt('What is the symbol for Gold?', provider: 'openai-compatible');

    expect($response->structured['symbol'])->toBe('Au');
});

test('required tool choice forces the model to call a tool', function (): void {
    aiHttpFake(['*' => fakeOpenAiCompatibleResponse('42')]);

    (new ToolChoiceAgent('required'))->prompt('Give me a number', provider: 'openai-compatible');

    aiAssertHttpSent(fn(AiHttpRequest $request): bool => json_decode($request->body(), true)['tool_choice'] === 'required');
});

test('required tool choice can be set via attribute', function (): void {
    aiHttpFake(['*' => fakeOpenAiCompatibleResponse('42')]);

    (new AttributeToolChoiceAgent())->prompt('Give me a number', provider: 'openai-compatible');

    aiAssertHttpSent(fn(AiHttpRequest $request): bool => json_decode($request->body(), true)['tool_choice'] === 'required');
});

test('named tool choice forces a specific function', function (): void {
    aiHttpFake(['*' => fakeOpenAiCompatibleResponse('42')]);

    (new ToolChoiceAgent(['tool' => 'custom_named_tool']))->prompt('Give me a number', provider: 'openai-compatible');

    aiAssertHttpSent(fn(AiHttpRequest $request): bool => json_decode($request->body(), true)['tool_choice'] === [
        'type' => 'function',
        'function' => ['name' => 'custom_named_tool'],
    ]);
});

test('none tool choice prevents tool calls', function (): void {
    aiHttpFake(['*' => fakeOpenAiCompatibleResponse('Sure')]);

    (new ToolChoiceAgent('none'))->prompt('Just talk', provider: 'openai-compatible');

    aiAssertHttpSent(fn(AiHttpRequest $request): bool => json_decode($request->body(), true)['tool_choice'] === 'none');
});

test('max tokens uses the max_tokens field by default', function (): void {
    aiHttpFake(['*' => fakeOpenAiCompatibleResponse('Hello')]);

    (new AttributeAgent())->prompt('Hello', provider: 'openai-compatible');

    aiAssertHttpSent(function (AiHttpRequest $request): bool {
        $body = json_decode($request->body(), true);

        return Hash::get($body, 'max_tokens') === 4096
            && ! array_key_exists('max_completion_tokens', $body);
    });
});

test('response usage is parsed using the openai standard shape', function (): void {
    aiHttpFake(['*' => aiHttpResponse([
        'id' => 'chatcmpl-1',
        'object' => 'chat.completion',
        'model' => 'local-model',
        'choices' => [[
            'index' => 0,
            'message' => ['role' => 'assistant', 'content' => 'Hello'],
            'finish_reason' => 'stop',
        ]],
        'usage' => [
            'prompt_tokens' => 100,
            'completion_tokens' => 50,
            'prompt_tokens_details' => ['cached_tokens' => 40],
            'completion_tokens_details' => ['reasoning_tokens' => 10],
        ],
    ])]);

    $response = agent()->prompt('Hello', provider: 'openai-compatible');

    expect($response->usage->inputTokens)->toBe(100)
        ->and($response->usage->outputTokens)->toBe(50)
        ->and($response->usage->cacheReadInputTokens)->toBe(40)
        ->and($response->usage->reasoningTokens)->toBe(10);
});

test('streaming sends include_usage stream option by default', function (): void {
    aiHttpFake(['*' => fakeOpenAiCompatibleStream()]);

    foreach (agent()->stream('Hello', provider: 'openai-compatible') as $event) {
        // drain the stream
    }

    aiAssertHttpSent(function (AiHttpRequest $request): bool {
        $body = json_decode($request->body(), true);

        return $body['stream'] === true
            && Hash::get($body, 'stream_options.include_usage') === true;
    });
});

test('streaming sends stream_options when configured on the instance', function (): void {
    Configure::write('Ai.providers.openai-compatible.stream_options', ['include_usage' => true]);

    aiHttpFake(['*' => fakeOpenAiCompatibleStream()]);

    foreach (agent()->stream('Hello', provider: 'openai-compatible') as $event) {
        // drain the stream
    }

    aiAssertHttpSent(fn(AiHttpRequest $request): bool => Hash::get(json_decode($request->body(), true), 'stream_options.include_usage') === true);
});

test('streaming sends stream_options supplied via provider options', function (): void {
    aiHttpFake(['*' => fakeOpenAiCompatibleStream()]);

    $agent = new class implements Agent, HasProviderOptions
    {
        use PromptableTrait;

        public function instructions(): string
        {
            return 'You are a helpful assistant.';
        }

        public function providerOptions(Lab|string $provider): array
        {
            return ['stream_options' => ['include_usage' => true]];
        }
    };

    foreach ($agent->stream('Hello', provider: 'openai-compatible') as $event) {
        // drain the stream
    }

    aiAssertHttpSent(fn(AiHttpRequest $request): bool => Hash::get(json_decode($request->body(), true), 'stream_options.include_usage') === true);
});

test('custom named instances use their own configured base url and model', function (): void {
    Configure::write('Ai.providers.lm-studio', [
        'className' => OpenAiCompatibleProvider::class,
        'driver' => 'openai-compatible',
        'url' => 'http://localhost:4321/v1',
        'key' => 'lm-studio-key',
        'models' => ['text' => ['default' => 'lm-studio-model']],
    ]);

    aiHttpFake(['*' => fakeOpenAiCompatibleResponse('Hello from LM Studio')]);

    $response = agent()->prompt('Hello', provider: 'lm-studio');

    expect($response->text)->toBe('Hello from LM Studio')
        ->and($response->meta->provider)->toBe('lm-studio');

    aiAssertHttpSent(fn(AiHttpRequest $request): bool => $request->url() === 'http://localhost:4321/v1/chat/completions'
        && $request->hasHeader('Authorization', 'Bearer lm-studio-key')
        && Hash::get(json_decode($request->body(), true), 'model') === 'lm-studio-model');
});

test('named instances resolve provider options by their instance name', function (): void {
    Configure::write('Ai.providers.lm-studio', [
        'className' => OpenAiCompatibleProvider::class,
        'driver' => 'openai-compatible',
        'url' => 'http://localhost:4321/v1',
        'key' => 'lm-studio-key',
        'models' => ['text' => ['default' => 'lm-studio-model']],
    ]);

    Configure::write('Ai.providers.vllm', [
        'className' => OpenAiCompatibleProvider::class,
        'driver' => 'openai-compatible',
        'url' => 'http://localhost:8000/v1',
        'key' => 'vllm-key',
        'models' => ['text' => ['default' => 'vllm-model']],
    ]);

    aiHttpFake(['*' => fakeOpenAiCompatibleResponse('Hello')]);

    $agent = new class implements Agent, HasProviderOptions
    {
        use PromptableTrait;

        public function instructions(): string
        {
            return 'You are a helpful assistant.';
        }

        public function providerOptions(Lab|string $provider): array
        {
            return match ($provider) {
                'lm-studio' => ['top_k' => 40],
                'vllm' => ['top_k' => 10],
                default => [],
            };
        }
    };

    $agent->prompt('Hello', provider: 'lm-studio');
    $agent->prompt('Hello', provider: 'vllm');

    aiAssertHttpSent(fn(AiHttpRequest $request): bool => $request->url() === 'http://localhost:4321/v1/chat/completions'
        && Hash::get(json_decode($request->body(), true), 'top_k') === 40);

    aiAssertHttpSent(fn(AiHttpRequest $request): bool => $request->url() === 'http://localhost:8000/v1/chat/completions'
        && Hash::get(json_decode($request->body(), true), 'top_k') === 10);
});

test('prompting runs a tool call that finishes with stop', function (): void {
    aiHttpFake(['*' => aiHttpSequence([
        aiHttpResponse([
            'id' => 'chatcmpl-123',
            'object' => 'chat.completion',
            'model' => 'local-model',
            'choices' => [[
                'index' => 0,
                'message' => ['role' => 'assistant', 'content' => null, 'tool_calls' => [fakeOpenAiCompatibleToolCall('call_123', '{}')]],
                'finish_reason' => 'stop',
            ]],
        ]),
        fakeOpenAiCompatibleResponse('Done'),
    ])]);

    $response = (new MultiStepToolAgent())->prompt('Generate', provider: 'openai-compatible');

    expect($response->toolResults)->toHaveCount(1)
        ->and($response->text)->toBe('Done');
});

test('streaming runs a tool call that arrives without an index', function (): void {
    aiHttpFake(['*' => aiHttpSequence([
        fakeOpenAiCompatibleToolCallStream([
            [fakeOpenAiCompatibleToolCall('call_123', '')],
            [['function' => ['arguments' => '{}']]],
        ], 'tool_calls'),
        fakeOpenAiCompatibleStream(),
    ])]);

    $events = [];

    foreach ((new MultiStepToolAgent())->stream('Generate', provider: 'openai-compatible') as $event) {
        $events[] = $event;
    }

    expect(array_filter($events, fn($event): bool => $event instanceof ToolCallEvent))->toHaveCount(1)
        ->and(array_filter($events, fn($event): bool => $event instanceof ToolResultEvent))->toHaveCount(1);
});

test('streaming runs a tool call that finishes with stop', function (): void {
    aiHttpFake(['*' => aiHttpSequence([
        fakeOpenAiCompatibleToolCallStream([
            [['index' => 0] + fakeOpenAiCompatibleToolCall('call_123', '{}')],
        ], 'stop'),
        fakeOpenAiCompatibleStream(),
    ])]);

    $events = [];

    foreach ((new MultiStepToolAgent())->stream('Generate', provider: 'openai-compatible') as $event) {
        $events[] = $event;
    }

    expect(array_filter($events, fn($event): bool => $event instanceof ToolCallEvent))->toHaveCount(1)
        ->and(array_filter($events, fn($event): bool => $event instanceof ToolResultEvent))->toHaveCount(1);
});

test('streaming runs two whole tool calls that arrive without an index', function (): void {
    aiHttpFake(['*' => aiHttpSequence([
        fakeOpenAiCompatibleToolCallStream([
            [fakeOpenAiCompatibleToolCall('call_1', '{}')],
            [fakeOpenAiCompatibleToolCall('call_2', '{}')],
        ], 'tool_calls'),
        fakeOpenAiCompatibleStream(),
    ])]);

    $events = [];

    foreach ((new MultiStepToolAgent())->stream('Generate', provider: 'openai-compatible') as $event) {
        $events[] = $event;
    }

    expect(array_filter($events, fn($event): bool => $event instanceof ToolCallEvent))->toHaveCount(2)
        ->and(array_filter($events, fn($event): bool => $event instanceof ToolResultEvent))->toHaveCount(2);
});

test('streaming emits the tool input as it arrives, before the tool call', function (): void {
    aiHttpFake(['*' => aiHttpSequence([
        fakeOpenAiCompatibleToolCallStream([
            [fakeOpenAiCompatibleToolCall('call_123', '')],
            [['function' => ['arguments' => '{"sta']]],
            [['function' => ['arguments' => 'rt":1}']]],
        ], 'tool_calls'),
        fakeOpenAiCompatibleStream(),
    ])]);

    $events = (new MultiStepToolAgent())->stream('Generate', provider: 'openai-compatible');

    expect(toolInputEvents($events))->toBe([
        ['start', 'call_123', 'FixedNumberGenerator'],
        ['delta', 'call_123', '{"sta'],
        ['delta', 'call_123', 'rt":1}'],
        ['call', 'call_123', ['start' => 1]],
    ]);
});

test('streaming emits no tool input for a call whose id arrives after it starts', function (): void {
    aiHttpFake(['*' => aiHttpSequence([
        fakeOpenAiCompatibleToolCallStream([
            [['index' => 0, 'function' => ['name' => 'FixedNumberGenerator', 'arguments' => '{"sta']]],
            [['index' => 0, 'id' => 'call_123', 'function' => ['arguments' => 'rt":1}']]],
        ], 'tool_calls'),
        fakeOpenAiCompatibleStream(),
    ])]);

    $events = toolInputEvents((new MultiStepToolAgent())->stream('Generate', provider: 'openai-compatible'));

    expect(array_column($events, 0))->toBe(['call'])
        ->and($events[0][2])->toBe(['start' => 1]);
});

test('streaming fails tool calls cut off by the length limit instead of running them', function (): void {
    aiHttpFake(['*' => fakeOpenAiCompatibleToolCallStream([
        [['index' => 0] + fakeOpenAiCompatibleToolCall('call_123', '{"min":')],
    ], 'length')]);

    $events = [];

    foreach ((new MultiStepToolAgent())->stream('Generate', provider: 'openai-compatible') as $event) {
        $events[] = $event;
    }

    $errors = array_values(array_filter($events, fn($event): bool => $event instanceof ToolInputError));

    expect(array_filter($events, fn($event): bool => $event instanceof ToolCallEvent))->toBeEmpty()
        ->and(array_filter($events, fn($event): bool => $event instanceof ToolResultEvent))->toBeEmpty()
        ->and($errors)->toHaveCount(1)
        ->and($errors[0])->toolId->toBe('call_123')->input->toBe('{"min":');
});

function fakeOpenAiCompatibleToolCall(string $id, string $arguments): array
{
    return [
        'id' => $id,
        'type' => 'function',
        'function' => ['name' => 'FixedNumberGenerator', 'arguments' => $arguments],
    ];
}

/**
 * @param array<int, array<int, array>> $toolCallDeltas
 */
function fakeOpenAiCompatibleToolCallStream(array $toolCallDeltas, string $finish): AiHttpResponseDefinition
{
    $chunk = fn(array $delta, ?string $finish = null): string => 'data: ' . json_encode([
        'id' => 'chatcmpl-123',
        'object' => 'chat.completion.chunk',
        'model' => 'local-model',
        'choices' => [['index' => 0, 'delta' => $delta, 'finish_reason' => $finish]],
    ]);

    $body = implode("\n\n", [
        ...array_map(fn(array $toolCalls): string => $chunk(['tool_calls' => $toolCalls]), $toolCallDeltas),
        $chunk([], $finish),
        'data: [DONE]',
    ]) . "\n\n";

    return aiHttpResponse($body, 200, ['Content-Type' => 'text/event-stream']);
}

function fakeOpenAiCompatibleStream(): AiHttpResponseDefinition
{
    $chunk = fn(array $delta, ?string $finish = null): string => 'data: ' . json_encode([
        'id' => 'chatcmpl-123',
        'object' => 'chat.completion.chunk',
        'model' => 'local-model',
        'choices' => [['index' => 0, 'delta' => $delta, 'finish_reason' => $finish]],
    ]);

    $body = implode("\n\n", [
        $chunk(['role' => 'assistant', 'content' => 'Hello']),
        $chunk([], 'stop'),
        'data: [DONE]',
    ]) . "\n\n";

    return aiHttpResponse($body, 200, ['Content-Type' => 'text/event-stream']);
}

test('streaming without a finish reason throws', function (): void {
    aiHttpFake(['*' => aiHttpResponse('data: ' . json_encode([
        'id' => 'chatcmpl-123',
        'object' => 'chat.completion.chunk',
        'model' => 'local-model',
        'choices' => [['index' => 0, 'delta' => ['role' => 'assistant', 'content' => 'Partial'], 'finish_reason' => null]],
    ]) . "\n\n", 200, ['Content-Type' => 'text/event-stream'])]);

    iterator_to_array(agent()->stream('Hi', provider: 'openai-compatible'));
})->throws(StreamErrorException::class, 'The provider ended the stream without completing the step.');
