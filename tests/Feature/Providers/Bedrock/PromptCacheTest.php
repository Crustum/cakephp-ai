<?php
declare(strict_types=1);

use Crustum\Ai\Attributes\CacheInstructions;
use Crustum\Ai\Attributes\CacheMessages;
use Crustum\Ai\Attributes\CacheToolDefinitions;
use Crustum\Ai\Gateway\TextGenerationLoop;
use Crustum\Ai\Gateway\TextGenerationOptions;
use Crustum\Ai\Messages\AssistantMessage;
use Crustum\Ai\Messages\UserMessage;
use Crustum\Ai\Test\Fixtures\Agents\PromptCacheAgent;
use Crustum\Ai\Test\Fixtures\Tools\FixedNumberGenerator;
use Crustum\Ai\Test\Fixtures\Tools\RandomNumberGenerator;

test('prompt cache attribute is ignored for Bedrock (no cache_control in body)', function (): void {
    $client = $this->fakeBedrockConverse([
        'output' => [
            'message' => [
                'role' => 'assistant',
                'content' => [
                    ['text' => 'Hello'],
                ],
            ],
        ],
        'usage' => [
            'inputTokens' => 10,
            'outputTokens' => 5,
        ],
        'stopReason' => 'end_turn',
    ]);

    $gateway = $this->gatewayWithClient($client);

    $response = new TextGenerationLoop($gateway)->generate(
        $this->bedrockProvider(),
        'us.anthropic.claude-sonnet-4-5-20250929-v1:0',
        'Hi',
    );

    expect($response->text)->toBe('Hello');
});

test('cache instructions attribute appends a cache point', function (): void {
    $parameters = $this->capturedConverseParameters(
        TextGenerationOptions::forAgent(new #[CacheInstructions] class extends PromptCacheAgent {
        }),
    );

    expect($parameters['system'])->toBe([
        ['text' => 'You are a helpful assistant.'],
        ['cachePoint' => ['type' => 'default']],
    ]);
});

test('cache tool definitions attribute appends a cache point to the tool config', function (): void {
    $parameters = $this->capturedConverseParameters(
        TextGenerationOptions::forAgent(new #[CacheToolDefinitions] class extends PromptCacheAgent {
        }),
        [new RandomNumberGenerator()],
    );

    expect($parameters['system'])->toBe([['text' => 'You are a helpful assistant.']])
        ->and(end($parameters['toolConfig']['tools']))->toBe(['cachePoint' => ['type' => 'default']]);
});

test('an agent without cache attributes adds no cache points', function (): void {
    $parameters = $this->capturedConverseParameters(
        TextGenerationOptions::forAgent(new PromptCacheAgent()),
        [new RandomNumberGenerator()],
    );

    expect($parameters['system'])->toBe([['text' => 'You are a helpful assistant.']])
        ->and($parameters['toolConfig']['tools'])->each->toHaveKey('toolSpec');
});

test('a requested ttl is added to the bedrock cache point', function (): void {
    $parameters = $this->capturedConverseParameters(
        TextGenerationOptions::forAgent(new #[CacheInstructions('1h')] class extends PromptCacheAgent {
        }),
    );

    expect($parameters['system'])->toBe([
        ['text' => 'You are a helpful assistant.'],
        ['cachePoint' => ['type' => 'default', 'ttl' => '1h']],
    ]);
});

test('a longer instructions ttl requires the tools cache to use the same ttl', function (): void {
    $this->capturedConverseParameters(
        TextGenerationOptions::forAgent(new #[CacheInstructions('1h')]
        #[CacheToolDefinitions('5m')] class extends PromptCacheAgent {
        }),
        [new RandomNumberGenerator()],
    );
})->throws(InvalidArgumentException::class);

test('cache points survive provider options that override the same keys', function (): void {
    $parameters = $this->capturedConverseParameters(
        TextGenerationOptions::forAgent(new #[CacheInstructions] class (options: ['system' => [['text' => 'Overridden instructions.']]]) extends PromptCacheAgent {
        }),
    );

    expect($parameters['system'])->toBe([
        ['text' => 'Overridden instructions.'],
        ['cachePoint' => ['type' => 'default']],
    ]);
});

test('the tools target is a no-op when the request carries no tool config', function (): void {
    $parameters = $this->capturedConverseParameters(
        TextGenerationOptions::forAgent(new #[CacheToolDefinitions] class (withTools: false) extends PromptCacheAgent {
        }),
    );

    expect($parameters)->not->toHaveKey('toolConfig');
});

test('cache messages attribute appends a cache point after the last message', function (): void {
    $parameters = $this->capturedConverseParameters(
        TextGenerationOptions::forAgent(new #[CacheMessages] class extends PromptCacheAgent {
        }),
        messages: [new UserMessage('Hi'), new AssistantMessage('Hello'), new UserMessage('How are you?')],
    );

    expect($parameters['messages'][0]['content'])->toBe([['text' => 'Hi']])
        ->and(end($parameters['messages'])['content'])->toBe([
            ['text' => 'How are you?'],
            ['cachePoint' => ['type' => 'default']],
        ]);
});

test('the messages cache point uses its own ttl', function (): void {
    $parameters = $this->capturedConverseParameters(
        TextGenerationOptions::forAgent(new #[CacheInstructions('1h')]
        #[CacheMessages('5m')] class extends PromptCacheAgent {
        }),
        messages: [new UserMessage('Hi')],
    );

    expect(end($parameters['messages'])['content'])->toBe([
        ['text' => 'Hi'],
        ['cachePoint' => ['type' => 'default', 'ttl' => '5m']],
    ]);
});

test('a one-hour messages cache requires earlier caches to use the same ttl', function (PromptCacheAgent $agent): void {
    $this->capturedConverseParameters(
        TextGenerationOptions::forAgent($agent),
        [new FixedNumberGenerator()],
        messages: [new UserMessage('Hi')],
    );
})->with([
    'instructions' => fn(): PromptCacheAgent => new #[CacheInstructions('5m')]
    #[CacheMessages('1h')] class extends PromptCacheAgent {
    },
    'tool definitions' => fn(): PromptCacheAgent => new #[CacheToolDefinitions('5m')]
    #[CacheMessages('1h')] class extends PromptCacheAgent {
    },
])->throws(InvalidArgumentException::class, 'A one-hour messages cache requires the instructions and tool definitions caches to also use a one-hour TTL.');

test('a one-hour messages cache is not validated when automatic caching replaces it', function (): void {
    $parameters = $this->capturedConverseParameters(
        TextGenerationOptions::forAgent(new #[CacheInstructions('5m')]
        #[CacheMessages('1h')] class (options: ['additionalModelRequestFields' => ['cache_control' => ['type' => 'ephemeral']]]) extends PromptCacheAgent {
        }),
        messages: [new UserMessage('Hi')],
    );

    expect(end($parameters['messages'])['content'])->toBe([['text' => 'Hi']]);
});

test('no cache point is added to a last message without content', function (): void {
    $parameters = $this->capturedConverseParameters(
        TextGenerationOptions::forAgent(new #[CacheMessages] class extends PromptCacheAgent {
        }),
        messages: [new UserMessage('Hi'), new AssistantMessage('')],
    );

    expect(end($parameters['messages'])['content'])->toBe([]);
});

test('an agent without the messages attribute adds no message cache point', function (): void {
    $parameters = $this->capturedConverseParameters(
        TextGenerationOptions::forAgent(new #[CacheInstructions] class extends PromptCacheAgent {
        }),
        messages: [new UserMessage('Hi')],
    );

    expect(end($parameters['messages'])['content'])->toBe([['text' => 'Hi']]);
});

test('the messages cache point moves to the last message on every step', function (): void {
    $requests = [];

    $client = $this->fakeBedrockConverseSequence([
        [
            'output' => ['message' => ['content' => [['toolUse' => ['toolUseId' => 't1', 'name' => 'FixedNumberGenerator', 'input' => []]]]]],
            'usage' => ['inputTokens' => 7, 'outputTokens' => 3],
            'stopReason' => 'tool_use',
        ],
        [
            'output' => ['message' => ['content' => [['text' => 'Done']]]],
            'usage' => ['inputTokens' => 7, 'outputTokens' => 5],
            'stopReason' => 'end_turn',
        ],
    ], $requests);

    new TextGenerationLoop($this->gatewayWithClient($client))->generate(
        $this->bedrockProvider(),
        'anthropic.claude-opus-4-7-v1:0',
        null,
        messages: [new UserMessage('Generate a number')],
        tools: [new FixedNumberGenerator()],
        options: TextGenerationOptions::forAgent(new #[CacheMessages] class extends PromptCacheAgent {
        }),
    );

    $cachedMessages = fn(array $request): array => array_keys(array_filter(
        $request['messages'],
        fn(array $message): bool => collection($message['content'])->filter(fn(array $block): bool => isset($block['cachePoint']))->toList() !== [],
    ));

    expect($requests)->toHaveCount(2)
        ->and($cachedMessages($requests[0]))->toBe([0])
        ->and($cachedMessages($requests[1]))->toBe([2])
        ->and(end($requests[1]['messages'])['content'][0])->toHaveKey('toolResult');
});

test('automatic caching through provider options replaces the messages cache point', function (): void {
    $parameters = $this->capturedConverseParameters(
        TextGenerationOptions::forAgent(new #[CacheMessages] class (options: ['additionalModelRequestFields' => ['cache_control' => ['type' => 'ephemeral']]]) extends PromptCacheAgent {
        }),
        messages: [new UserMessage('Hi')],
    );

    expect(end($parameters['messages'])['content'])->toBe([['text' => 'Hi']])
        ->and($parameters['additionalModelRequestFields']['cache_control'])->toBe(['type' => 'ephemeral']);
});
