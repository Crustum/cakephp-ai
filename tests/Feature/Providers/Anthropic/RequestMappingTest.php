<?php
declare(strict_types=1);

use Cake\Core\Configure;
use Crustum\Ai\Attributes\TopP;
use Crustum\Ai\Contracts\Agent;
use Crustum\Ai\Contracts\HasStructuredOutput;
use Crustum\Ai\Responses\AgentResponse;
use Crustum\Ai\Test\Fixtures\Agents\AssistantAgent;
use Crustum\Ai\Test\Fixtures\Agents\AttributeAgent;
use Crustum\Ai\Test\Fixtures\Agents\AttributeToolChoiceAgent;
use Crustum\Ai\Test\Fixtures\Agents\ConstrainedStructuredAgent;
use Crustum\Ai\Test\Fixtures\Agents\StructuredAgent;
use Crustum\Ai\Test\Fixtures\Agents\StructuredWithThinkingAgent;
use Crustum\Ai\Test\Fixtures\Agents\ThinkingToolChoiceAgent;
use Crustum\Ai\Test\Fixtures\Agents\ToolChoiceAgent;
use Crustum\Ai\Test\Fixtures\Agents\ToolUsingAgent;
use Crustum\Ai\Test\Support\IntegrationPrompts;
use Crustum\Ai\Trait\PromptableTrait;
use Crustum\JsonSchema\Contracts\JsonSchema;

describe('request structure', function (): void {
    test('request includes model and messages', function (): void {
        aiHttpFake([
            'api.anthropic.com/*' => $this->fakeTextResponse('CakePHP is great'),
        ]);

        (new AssistantAgent())->prompt(
            IntegrationPrompts::question('knowledge'),
            provider: 'anthropic',
            model: 'claude-sonnet-4-6',
        );

        aiAssertHttpSent(function ($request): bool {
            $body = $request->data();

            return $request->url() === 'https://api.anthropic.com/v1/messages'
                && $body['model'] === 'claude-sonnet-4-6'
                && $body['messages'][0]['role'] === 'user'
                && $body['messages'][0]['content'][0]['text'] === IntegrationPrompts::question('knowledge');
        });
    });

    test('system instructions are sent as top level system field', function (): void {
        aiHttpFake([
            'api.anthropic.com/*' => $this->fakeTextResponse(),
        ]);

        (new AssistantAgent())->prompt(
            'Hi',
            provider: 'anthropic',
        );

        aiAssertHttpSent(function ($request): bool {
            $body = $request->data();

            return isset($body['system'])
                && is_string($body['system'])
                && str_contains($body['system'], 'helpful');
        });
    });

    test('max tokens defaults to 64000', function (): void {
        aiHttpFake([
            'api.anthropic.com/*' => $this->fakeTextResponse(),
        ]);

        (new AssistantAgent())->prompt(
            'Hi',
            provider: 'anthropic',
        );

        aiAssertHttpSent(fn($request): bool => $request->data()['max_tokens'] === 64000);
    });

    test('only temperature is sent when temperature and top_p are both set', function (string $model): void {
        aiHttpFake([
            'api.anthropic.com/*' => $this->fakeTextResponse(),
        ]);

        (new AttributeAgent())->prompt(
            'Hi',
            provider: 'anthropic',
            model: $model,
        );

        aiAssertHttpSent(function ($request): bool {
            $body = $request->data();

            return $body['temperature'] === 0.7
                && ! array_key_exists('top_p', $body);
        });
    })->with(['claude-sonnet-4-6', 'claude-haiku-4-5-20251001']);

    test('top_p is sent when temperature is not set', function (): void {
        aiHttpFake([
            'api.anthropic.com/*' => $this->fakeTextResponse(),
        ]);

        $agent = new #[TopP(0.8)] class implements Agent
        {
            use PromptableTrait;

            public function instructions(): string
            {
                return 'You are a helpful assistant.';
            }
        };

        $agent->prompt('Hi', provider: 'anthropic', model: 'claude-sonnet-4-6');

        aiAssertHttpSent(function ($request): bool {
            $body = $request->data();

            return $body['top_p'] === 0.8
                && ! array_key_exists('temperature', $body);
        });
    });

    test('temperature and top_p are dropped for models that reject sampling parameters', function (string $model): void {
        aiHttpFake([
            'api.anthropic.com/*' => $this->fakeTextResponse(),
        ]);

        (new AttributeAgent())->prompt(
            'Hi',
            provider: 'anthropic',
            model: $model,
        );

        aiAssertHttpSent(function ($request): bool {
            $body = $request->data();

            return ! array_key_exists('temperature', $body)
                && ! array_key_exists('top_p', $body);
        });
    })->with(['claude-haiku-5-5', 'claude-sonnet-5-5', 'claude-opus-4-7', 'claude-fable-5-1']);

    test('temperature and top_p are excluded when not set', function (): void {
        aiHttpFake([
            'api.anthropic.com/*' => $this->fakeTextResponse(),
        ]);

        (new AssistantAgent())->prompt(
            'Hi',
            provider: 'anthropic',
        );

        aiAssertHttpSent(function ($request): bool {
            $body = $request->data();

            return ! array_key_exists('temperature', $body)
                && ! array_key_exists('top_p', $body);
        });
    });

    test('tools with structured output use tool choice any when native structured output is disabled', function (): void {
        Configure::write('Ai.providers.anthropic', [

            ...(array)Configure::read('Ai.providers.anthropic'),
            'use_native_structured_output' => false,
        ]);

        aiHttpFake([
            'api.anthropic.com/*' => $this->fakeTextResponse('The number is 42'),
        ]);

        (new ToolUsingAgent(fixed: true))->prompt(
            'Generate a number',
            provider: 'anthropic',
        );

        aiAssertHttpSent(function ($request): bool {
            $body = $request->data();

            return isset($body['tools'])
                && count($body['tools']) > 0
                && $body['tool_choice']['type'] === 'any';
        });
    });

    test('request without tools excludes tool fields', function (): void {
        aiHttpFake([
            'api.anthropic.com/*' => $this->fakeTextResponse(),
        ]);

        (new AssistantAgent())->prompt(
            'Hi',
            provider: 'anthropic',
        );

        aiAssertHttpSent(function ($request): bool {
            $body = $request->data();

            return ! isset($body['tools'])
                && ! isset($body['tool_choice']);
        });
    });

    test('request sends correct authentication headers', function (): void {
        Configure::write('Ai.providers.anthropic', [

            ...(array)Configure::read('Ai.providers.anthropic'),
            'key' => 'test-key',
        ]);

        aiHttpFake([
            'api.anthropic.com/*' => $this->fakeTextResponse(),
        ]);

        (new AssistantAgent())->prompt(
            'Hi',
            provider: 'anthropic',
        );

        aiAssertHttpSent(fn($request): bool => $request->hasHeader('x-api-key', 'test-key')
            && $request->hasHeader('anthropic-version', '2023-06-01'));
    });

    test('request omits the api key header when no key is configured', function (): void {
        Configure::write('Ai.providers.anthropic', [

            ...(array)Configure::read('Ai.providers.anthropic'),
            'key' => null,
        ]);

        aiHttpFake([
            'api.anthropic.com/*' => $this->fakeTextResponse(),
        ]);

        (new AssistantAgent())->prompt(
            'Hi',
            provider: 'anthropic',
        );

        aiAssertHttpSent(fn($request): bool => ! $request->hasHeader('x-api-key')
            && $request->hasHeader('anthropic-version', '2023-06-01'));
    });
});

describe('structured output', function (): void {
    test('structured output uses native output_config by default', function (): void {
        aiHttpFake([
            'api.anthropic.com/*' => $this->fakeStructuredResponse(['name' => 'Larry', 'age' => 30]),
        ]);

        (new StructuredAgent())->prompt(
            'Tell me about Larry',
            provider: 'anthropic',
        );

        aiAssertHttpSent(function ($request): bool {
            $body = $request->data();

            $hasStructuredTool = false;

            foreach ($body['tools'] ?? [] as $tool) {
                if ($tool['name'] === 'output_structured_data') {
                    $hasStructuredTool = true;
                }
            }

            return $body['output_config']['format']['type'] === 'json_schema'
                && ! $hasStructuredTool;
        });
    });

    test('native structured output keeps its format when provider options set output_config', function (): void {
        aiHttpFake([
            'api.anthropic.com/*' => $this->fakeStructuredResponse(['name' => 'Larry', 'age' => 30]),
        ]);

        (new StructuredWithThinkingAgent())->prompt(
            'Tell me about Larry',
            provider: 'anthropic',
        );

        aiAssertHttpSent(function ($request): bool {
            $body = $request->data();

            return $body['output_config']['format']['type'] === 'json_schema'
                && $body['output_config']['effort'] === 'low'
                && $body['thinking']['type'] === 'enabled';
        });
    });

    test('native structured output strips unsupported constraints and folds them into descriptions', function (): void {
        aiHttpFake([
            'api.anthropic.com/*' => $this->fakeStructuredResponse(['score' => 5, 'tags' => ['a']]),
        ]);

        (new ConstrainedStructuredAgent())->prompt(
            'Score this',
            provider: 'anthropic',
        );

        aiAssertHttpSent(function ($request): bool {
            $properties = $request->data()['output_config']['format']['schema']['properties'];

            expect($properties['score'])->not->toHaveKeys(['minimum', 'maximum'])
                ->and($properties['score']['description'])->toBe('Must be at least 1. Must be at most 10.')
                ->and($properties['summary'])->not->toHaveKeys(['minLength', 'maxLength'])
                ->and($properties['summary']['description'])->toBe('Must be at least 1 character. Must be at most 280 characters.')
                ->and($properties['tags'])->not->toHaveKey('maxItems')
                ->and($properties['tags']['minItems'])->toBe(1)
                ->and($properties['tags']['description'])->toBe('Must contain at most 5 items.')
                ->and($properties['tags']['items'])->not->toHaveKey('maxLength')
                ->and($properties['tags']['items']['description'])->toBe('Must be at most 20 characters.');

            return true;
        });
    });

    test('structured output falls back to the synthetic tool when native structured output is disabled', function (): void {
        Configure::write('Ai.providers.anthropic', [

            ...(array)Configure::read('Ai.providers.anthropic'),
            'use_native_structured_output' => false,
        ]);

        aiHttpFake([
            'api.anthropic.com/*' => $this->fakeTextResponse(),
        ]);

        (new StructuredAgent())->prompt(
            'Tell me about Larry',
            provider: 'anthropic',
        );

        aiAssertHttpSent(function ($request): bool {
            $body = $request->data();

            $hasStructuredTool = false;

            foreach ($body['tools'] ?? [] as $tool) {
                if ($tool['name'] === 'output_structured_data') {
                    $hasStructuredTool = true;
                }
            }

            return $hasStructuredTool
                && $body['tool_choice']['type'] === 'tool'
                && $body['tool_choice']['name'] === 'output_structured_data';
        });
    });

    test('structured output with thinking uses auto tool choice when native structured output is disabled', function (): void {
        Configure::write('Ai.providers.anthropic', [

            ...(array)Configure::read('Ai.providers.anthropic'),
            'use_native_structured_output' => false,
        ]);

        aiHttpFake([
            'api.anthropic.com/*' => $this->fakeTextResponse(),
        ]);

        (new StructuredWithThinkingAgent())->prompt(
            'Tell me about Larry',
            provider: 'anthropic',
        );

        aiAssertHttpSent(function ($request): bool {
            $body = $request->data();

            $hasStructuredTool = false;

            foreach ($body['tools'] ?? [] as $tool) {
                if ($tool['name'] === 'output_structured_data') {
                    $hasStructuredTool = true;
                }
            }

            return $hasStructuredTool
                && $body['tool_choice']['type'] === 'auto'
                && $body['thinking']['type'] === 'enabled';
        });
    });

    test('native structured response is correctly parsed', function (): void {
        aiHttpFake([
            'api.anthropic.com/*' => $this->fakeStructuredResponse(['name' => 'Larry', 'age' => 30]),
        ]);

        $response = (new StructuredAgent())->prompt(
            'Tell me about Larry',
            provider: 'anthropic',
        );
        expect($response->structured)->toMatchArray(['name' => 'Larry', 'age' => 30]);
    });

    test('synthetic tool structured response is correctly parsed when native structured output is disabled', function (): void {
        Configure::write('Ai.providers.anthropic', [

            ...(array)Configure::read('Ai.providers.anthropic'),
            'use_native_structured_output' => false,
        ]);

        aiHttpFake([
            'api.anthropic.com/*' => $this->fakeSyntheticStructuredResponse(['name' => 'Larry', 'age' => 30]),
        ]);

        $response = (new StructuredAgent())->prompt(
            'Tell me about Larry',
            provider: 'anthropic',
        );
        expect($response->structured)->toMatchArray(['name' => 'Larry', 'age' => 30]);
    });
});

describe('response parsing', function (): void {
    test('response text is correctly parsed', function (): void {
        aiHttpFake([
            'api.anthropic.com/*' => $this->fakeTextResponse('CakePHP is a PHP framework'),
        ]);

        $response = (new AssistantAgent())->prompt(
            IntegrationPrompts::question('knowledge'),
            provider: 'anthropic',
        );

        expect(IntegrationPrompts::matches('knowledge', $response->text))->toBeTrue();
    });

    test('response usage is correctly parsed', function (): void {
        aiHttpFake([
            'api.anthropic.com/*' => aiHttpResponse([
                'id' => 'msg_123',
                'type' => 'message',
                'role' => 'assistant',
                'model' => 'claude-sonnet-4-6',
                'content' => [['type' => 'text', 'text' => 'Hello']],
                'stop_reason' => 'end_turn',
                'usage' => [
                    'input_tokens' => 25,
                    'output_tokens' => 15,
                    'cache_creation_input_tokens' => 5,
                    'cache_read_input_tokens' => 3,
                    'output_tokens_details' => ['thinking_tokens' => 9],
                ],
            ]),
        ]);

        $response = (new AssistantAgent())->prompt(
            'Hi',
            provider: 'anthropic',
        );

        expect($response->usage)
            ->inputTokens->toBe(33)
            ->uncachedInputTokens()->toBe(25)
            ->outputTokens->toBe(15)
            ->cacheWriteInputTokens->toBe(5)
            ->cacheReadInputTokens->toBe(3)
            ->reasoningTokens->toBe(9);
    });

    test('reports no reasoning tokens when the response omits the breakdown', function (): void {
        aiHttpFake([
            'api.anthropic.com/*' => aiHttpResponse([
                'id' => 'msg_123',
                'type' => 'message',
                'role' => 'assistant',
                'model' => 'claude-sonnet-4-6',
                'content' => [['type' => 'text', 'text' => 'Hello']],
                'stop_reason' => 'end_turn',
                'usage' => [
                    'input_tokens' => 25,
                    'output_tokens' => 15,
                ],
            ]),
        ]);

        $response = (new AssistantAgent())->prompt(
            'Hi',
            provider: 'anthropic',
        );

        expect($response->usage)
            ->outputTokens->toBe(15)
            ->reasoningTokens->toBeNull();
    });
});

describe('tool choice', function (): void {
    test('required tool choice maps to any', function (): void {
        aiHttpFake([
            'api.anthropic.com/*' => $this->fakeTextResponse('The number is 42'),
        ]);

        (new ToolChoiceAgent('required'))->prompt('Generate a number', provider: 'anthropic');

        aiAssertHttpSent(fn($request): bool => $request->data()['tool_choice'] === ['type' => 'any']);
    });

    test('required tool choice can be set via attribute', function (): void {
        aiHttpFake([
            'api.anthropic.com/*' => $this->fakeTextResponse('The number is 42'),
        ]);

        (new AttributeToolChoiceAgent())->prompt('Generate a number', provider: 'anthropic');

        aiAssertHttpSent(fn($request): bool => $request->data()['tool_choice'] === ['type' => 'any']);
    });

    test('named tool choice maps to a specific tool', function (): void {
        aiHttpFake([
            'api.anthropic.com/*' => $this->fakeTextResponse('The number is 42'),
        ]);

        (new ToolChoiceAgent(['tool' => 'custom_named_tool']))->prompt('Generate a number', provider: 'anthropic');

        aiAssertHttpSent(fn($request): bool => $request->data()['tool_choice'] === ['type' => 'tool', 'name' => 'custom_named_tool']);
    });

    test('none tool choice prevents tool calls', function (): void {
        aiHttpFake([
            'api.anthropic.com/*' => $this->fakeTextResponse('Sure'),
        ]);

        (new ToolChoiceAgent('none'))->prompt('Just talk', provider: 'anthropic');

        aiAssertHttpSent(fn($request): bool => $request->data()['tool_choice'] === ['type' => 'none']);
    });

    test('native structured output honors the tool choice', function (string|array|null $toolChoice, array $expected): void {
        aiHttpFake([
            'api.anthropic.com/*' => $this->fakeStructuredResponse(['number' => 42]),
        ]);

        (new class ($toolChoice) extends ToolChoiceAgent implements HasStructuredOutput
        {
            public function schema(JsonSchema $schema): array
            {
                return ['number' => $schema->integer()->required()];
            }
        })->prompt('Generate a number', provider: 'anthropic');

        aiAssertHttpSent(fn($request): bool => isset($request->data()['output_config'])
            && $request->data()['tool_choice'] === $expected);
    })->with([
        'default' => [null, ['type' => 'auto']],
        'required' => ['required', ['type' => 'any']],
        'named tool' => [['tool' => 'custom_named_tool'], ['type' => 'tool', 'name' => 'custom_named_tool']],
        'none' => ['none', ['type' => 'none']],
    ]);

    test('forcing a tool while thinking is enabled throws', function (): void {
        aiHttpFake([
            'api.anthropic.com/*' => $this->fakeTextResponse('The number is 42'),
        ]);

        expect(fn(): AgentResponse => (new ThinkingToolChoiceAgent())->prompt('Generate a number', provider: 'anthropic'))
            ->toThrow(
                InvalidArgumentException::class,
                'Anthropic cannot force tool use while extended thinking is enabled.',
            );
    });
});
