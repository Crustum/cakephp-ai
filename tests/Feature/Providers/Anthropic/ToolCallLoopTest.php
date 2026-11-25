<?php
declare(strict_types=1);

use Crustum\Ai\Contracts\Agent;
use Crustum\Ai\Contracts\HasProviderOptions;
use Crustum\Ai\Contracts\HasTools;
use Crustum\Ai\Enums\Lab;
use Crustum\Ai\Test\Fixtures\Agents\ToolUsingAgent;
use Crustum\Ai\Test\Fixtures\Tools\FixedNumberGenerator;
use Crustum\Ai\Trait\PromptableTrait;

test('tool calls trigger follow up request', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => aiHttpSequence([
            $this->fakeUniqueToolCallResponse(),
            $this->fakeTextResponse('The number is 72019'),
        ]),
    ]);

    (new ToolUsingAgent(fixed: true))->prompt(
        'Generate a random number',
        provider: 'anthropic',
    );

    $recorded = aiHttpRecorded();

    expect($recorded)->toHaveCount(2);

    $followUpBody = $recorded[1][0]->data();

    $hasAssistantWithToolUse = false;
    $hasToolResult = false;

    foreach ($followUpBody['messages'] as $message) {
        if ($message['role'] === 'assistant') {
            foreach ($message['content'] as $block) {
                if (($block['type'] ?? '') === 'tool_use') {
                    $hasAssistantWithToolUse = true;
                }
            }
        }

        if ($message['role'] === 'user') {
            foreach ($message['content'] ?? [] as $block) {
                if (($block['type'] ?? '') === 'tool_result') {
                    $hasToolResult = true;
                }
            }
        }
    }

    expect($hasAssistantWithToolUse)->toBeTrue('Follow-up request should include assistant message with tool_use block')
        ->and($hasToolResult)->toBeTrue('Follow-up request should include user message with tool_result block');
});

test('tool calls run when the message ends with end_turn', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => aiHttpSequence([
            aiHttpResponse([
                'id' => 'msg_tool_123',
                'type' => 'message',
                'role' => 'assistant',
                'model' => 'claude-sonnet-4-6',
                'content' => [
                    ['type' => 'text', 'text' => 'Let me generate a number.'],
                    ['type' => 'tool_use', 'id' => 'toolu_123', 'name' => 'FixedNumberGenerator', 'input' => (object)[]],
                ],
                'stop_reason' => 'end_turn',
                'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
            ]),
            $this->fakeTextResponse('The number is 72019'),
        ]),
    ]);

    $response = (new ToolUsingAgent(fixed: true))->prompt(
        'Generate a random number',
        provider: 'anthropic',
    );

    expect(aiHttpRecorded())->toHaveCount(2)
        ->and($response->text)->toBe('The number is 72019');
});

test('tool calls do not run when the message ends with max_tokens', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => aiHttpResponse([
            'id' => 'msg_tool_123',
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-sonnet-4-6',
            'content' => [
                ['type' => 'text', 'text' => 'Let me generate a number.'],
                ['type' => 'tool_use', 'id' => 'toolu_123', 'name' => 'FixedNumberGenerator', 'input' => (object)[]],
            ],
            'stop_reason' => 'max_tokens',
            'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
        ]),
    ]);

    (new ToolUsingAgent(fixed: true))->prompt('Generate a random number', provider: 'anthropic');

    expect(aiHttpRecorded())->toHaveCount(1);
});

test('server_tool_use input is serialized as object on follow-up replay', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => aiHttpSequence([
            aiHttpResponse([
                'id' => 'msg_tool_123',
                'type' => 'message',
                'role' => 'assistant',
                'model' => 'claude-sonnet-4-6',
                'content' => [
                    ['type' => 'server_tool_use', 'id' => 'srvtoolu_123', 'name' => 'advisor', 'input' => (object)[]],
                    ['type' => 'tool_use', 'id' => 'toolu_123', 'name' => 'FixedNumberGenerator', 'input' => (object)[]],
                ],
                'stop_reason' => 'tool_use',
                'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
            ]),
            $this->fakeTextResponse('done'),
        ]),
    ]);

    (new ToolUsingAgent(fixed: true))->prompt('Generate a random number', provider: 'anthropic');

    $followUpBody = aiHttpRecorded()[1][0]->body();

    expect($followUpBody)
        ->toContain('"type":"server_tool_use"')
        ->not->toContain('"input":[]');
});

test('pause_turn resumes when last block is text following a web_search_tool_result', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => aiHttpSequence([
            aiHttpResponse([
                'id' => 'msg_pause',
                'type' => 'message',
                'role' => 'assistant',
                'model' => 'claude-sonnet-4-6',
                'content' => [
                    [
                        'type' => 'server_tool_use',
                        'id' => 'srvtoolu_1',
                        'name' => 'web_search',
                        'input' => (object)['query' => 'q'],
                    ],
                    [
                        'type' => 'web_search_tool_result',
                        'tool_use_id' => 'srvtoolu_1',
                        'content' => [],
                    ],
                    ['type' => 'text', 'text' => 'Paused mid-summary.'],
                ],
                'stop_reason' => 'pause_turn',
                'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
            ]),
            $this->fakeTextResponse('Done'),
        ]),
    ]);

    (new ToolUsingAgent(fixed: true))->prompt(
        'Ask',
        provider: 'anthropic',
    );

    expect(aiHttpRecorded())->toHaveCount(2);
});

test('full compose: pause_turn + server_tool_use replay with input cast and block order preserved', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => aiHttpSequence([
            aiHttpResponse([
                'id' => 'msg_compose',
                'type' => 'message',
                'role' => 'assistant',
                'model' => 'claude-sonnet-4-6',
                'content' => [
                    [
                        'type' => 'server_tool_use',
                        'id' => 'srvtoolu_1',
                        'name' => 'advisor',
                        'input' => (object)[],
                    ],
                    [
                        'type' => 'advisor_tool_result',
                        'tool_use_id' => 'srvtoolu_1',
                        'content' => ['type' => 'advisor_result', 'text' => 'Plan.'],
                    ],
                    ['type' => 'text', 'text' => 'Consulting again.'],
                    [
                        'type' => 'server_tool_use',
                        'id' => 'srvtoolu_2',
                        'name' => 'advisor',
                        'input' => (object)[],
                    ],
                ],
                'stop_reason' => 'pause_turn',
                'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
            ]),
            $this->fakeTextResponse('Done'),
        ]),
    ]);

    (new ToolUsingAgent(fixed: true))->prompt(
        'Compose test',
        provider: 'anthropic',
    );

    $recorded = aiHttpRecorded();
    expect($recorded)->toHaveCount(2);

    $payload = json_decode((string)$recorded[1][0]->body(), false, 512, JSON_THROW_ON_ERROR);
    $assistant = collect($payload->messages)->filter(fn($m): bool => $m->role === 'assistant')->first();

    expect(array_column((array)$assistant->content, 'type'))->toBe([
        'server_tool_use',
        'advisor_tool_result',
        'text',
        'server_tool_use',
    ]);

    $serverBlocks = collect($assistant->content)->filter(fn($b): bool => $b->type === 'server_tool_use')->values();
    $serverBlocks = $serverBlocks->toList();
    expect($serverBlocks)->toHaveCount(2)
        ->and($serverBlocks[0]->input)->toBeInstanceOf(stdClass::class)
        ->and($serverBlocks[1]->input)->toBeInstanceOf(stdClass::class);
});

test('max steps limits tool call depth', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => aiHttpSequence([
            $this->fakeUniqueToolCallResponse(),
            $this->fakeUniqueToolCallResponse(),
            $this->fakeUniqueToolCallResponse(),
            $this->fakeTextResponse('Done'),
        ]),
    ]);

    (new ToolUsingAgent(fixed: true))->prompt(
        'Generate numbers',
        provider: 'anthropic',
    );

    $recorded = aiHttpRecorded();

    expect(count($recorded))->toBeLessThanOrEqual(3);
});

test('the code execution container is reused by the follow up request', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => aiHttpSequence([
            aiHttpResponse([
                'id' => 'msg_tool_123',
                'type' => 'message',
                'role' => 'assistant',
                'model' => 'claude-sonnet-4-6',
                'content' => [
                    ['type' => 'tool_use', 'id' => 'toolu_123', 'name' => 'FixedNumberGenerator', 'input' => (object)[]],
                ],
                'container' => ['id' => 'container_123', 'expires_at' => '2026-11-08T11:00:00Z'],
                'stop_reason' => 'tool_use',
                'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
            ]),
            $this->fakeTextResponse('The number is 72019'),
        ]),
    ]);

    (new ToolUsingAgent(fixed: true))->prompt(
        'Generate a random number',
        provider: 'anthropic',
    );

    $recorded = aiHttpRecorded();

    expect($recorded)->toHaveCount(2)
        ->and($recorded[0][0]->data())->not->toHaveKey('container')
        ->and($recorded[1][0]->data()['container'])->toBe('container_123');
});

test('the code execution container is reused when a paused turn resumes', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => aiHttpSequence([
            aiHttpResponse([
                'id' => 'msg_pause',
                'type' => 'message',
                'role' => 'assistant',
                'model' => 'claude-sonnet-4-6',
                'content' => [
                    ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'bash_code_execution', 'input' => (object)['command' => 'ls']],
                ],
                'container' => ['id' => 'container_123', 'expires_at' => '2026-11-08T11:00:00Z'],
                'stop_reason' => 'pause_turn',
                'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
            ]),
            $this->fakeTextResponse('Done'),
        ]),
    ]);

    (new ToolUsingAgent(fixed: true))->prompt('Ask', provider: 'anthropic');

    $recorded = aiHttpRecorded();

    expect($recorded)->toHaveCount(2)
        ->and($recorded[1][0]->data()['container'])->toBe('container_123');
});

test('a container set with provider options carries over to the follow up request', function (array|string $container, array|string $followUp): void {
    aiHttpFake([
        'api.anthropic.com/*' => aiHttpSequence([
            aiHttpResponse([
                'id' => 'msg_tool_123',
                'type' => 'message',
                'role' => 'assistant',
                'model' => 'claude-sonnet-4-6',
                'content' => [
                    ['type' => 'tool_use', 'id' => 'toolu_123', 'name' => 'FixedNumberGenerator', 'input' => (object)[]],
                ],
                'container' => ['id' => 'container_123', 'expires_at' => '2026-11-08T11:00:00Z'],
                'stop_reason' => 'tool_use',
                'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
            ]),
            $this->fakeTextResponse('The number is 72019'),
        ]),
    ]);

    $agent = new class ($container) implements Agent, HasProviderOptions, HasTools {
        use PromptableTrait;

        public function __construct(protected array|string $container)
        {
        }

        public function instructions(): string
        {
            return 'You are a helpful assistant.';
        }

        public function tools(): iterable
        {
            return [new FixedNumberGenerator()];
        }

        public function providerOptions(Lab|string $provider): array
        {
            return ['container' => $this->container];
        }
    };

    $agent->prompt('Generate a random number', provider: 'anthropic');

    $recorded = aiHttpRecorded();

    expect($recorded)->toHaveCount(2)
        ->and($recorded[0][0]->data()['container'])->toBe($container)
        ->and($recorded[1][0]->data()['container'])->toBe($followUp);
})->with([
    'skills' => [
        ['skills' => [['type' => 'anthropic', 'skill_id' => 'xlsx', 'version' => 'latest']]],
        ['skills' => [['type' => 'anthropic', 'skill_id' => 'xlsx', 'version' => 'latest']], 'id' => 'container_123'],
    ],
    'container id' => ['container_user', 'container_user'],
]);
