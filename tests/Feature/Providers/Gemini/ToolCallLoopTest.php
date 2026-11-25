<?php
declare(strict_types=1);

use Crustum\Ai\Contracts\Agent;
use Crustum\Ai\Contracts\HasProviderOptions;
use Crustum\Ai\Contracts\HasStructuredOutput;
use Crustum\Ai\Contracts\HasTools;
use Crustum\Ai\Enums\Lab;
use Crustum\Ai\Exception\NoSuchToolException;
use Crustum\Ai\Responses\AgentResponse;
use Crustum\Ai\Test\Fixtures\Agents\MultiStepToolAgent;
use Crustum\Ai\Test\Fixtures\Agents\NamedToolAgent;
use Crustum\Ai\Test\Fixtures\Agents\StoredToolAgent;
use Crustum\Ai\Test\Fixtures\Agents\ToolUsingAgent;
use Crustum\Ai\Test\Fixtures\Tools\FixedNumberGenerator;
use Crustum\Ai\Trait\PromptableTrait;
use Crustum\JsonSchema\Contracts\JsonSchema;

function geminiFollowUpSteps(iterable $recorded, string $type): array
{
    return array_values(array_filter(
        $recorded[1][0]->data()['input'],
        fn(array $step): bool => ($step['type'] ?? null) === $type,
    ));
}

test('tool calls trigger follow up request', function (): void {
    aiHttpFake([
        'generativelanguage.googleapis.com/*' => aiHttpSequence([
            $this->fakeUniqueToolCallResponse(),
            $this->fakeTextResponse('The number is 72019'),
        ]),
    ]);

    (new ToolUsingAgent(fixed: true))->prompt(
        'Generate a random number',
        provider: 'gemini',
    );

    $recorded = aiHttpRecorded();

    expect($recorded)->toHaveCount(2)
        ->and(geminiFollowUpSteps($recorded, 'function_call'))->toHaveCount(1)
        ->and(geminiFollowUpSteps($recorded, 'function_result'))->toHaveCount(1);
});

test('max steps limits tool call depth', function (): void {
    aiHttpFake([
        'generativelanguage.googleapis.com/*' => aiHttpSequence([
            $this->fakeUniqueToolCallResponse(),
            $this->fakeUniqueToolCallResponse(),
            $this->fakeUniqueToolCallResponse(),
            $this->fakeUniqueToolCallResponse(),
            $this->fakeUniqueToolCallResponse(),
            $this->fakeTextResponse('Done'),
        ]),
    ]);

    (new ToolUsingAgent(fixed: true))->prompt(
        'Generate numbers',
        provider: 'gemini',
    );

    expect(count(aiHttpRecorded()))->toBeLessThanOrEqual(3);
});

test('multi step tool loop returns accumulated response shape', function (): void {
    aiHttpFake([
        'generativelanguage.googleapis.com/*' => aiHttpSequence([
            $this->fakeUniqueToolCallResponse(),
            $this->fakeUniqueToolCallResponse(),
            $this->fakeTextResponse('Done'),
        ]),
    ]);

    $response = (new MultiStepToolAgent())->prompt(
        'Generate numbers',
        provider: 'gemini',
    );

    expect((string)$response)->toBe('Done')
        ->and($response->messages)->toHaveCount(5)
        ->and($response->steps)->toHaveCount(3)
        ->and($response->toolCalls)->toHaveCount(2)
        ->and($response->toolResults)->toHaveCount(2)
        ->and($response->usage->inputTokens)->toBe(30)
        ->and($response->usage->outputTokens)->toBe(15);
});

test('unregistered tool call throws', function (): void {
    aiHttpFake([
        'generativelanguage.googleapis.com/*' => aiHttpSequence([
            $this->fakeToolCallResponse('NonExistentTool', 'call_missing'),
            $this->fakeTextResponse('Done'),
        ]),
    ]);

    expect(fn(): AgentResponse => (new ToolUsingAgent(fixed: true))->prompt('Generate', provider: 'gemini'))
        ->toThrow(NoSuchToolException::class);
});

test('function result carries the originating call id', function (): void {
    aiHttpFake([
        'generativelanguage.googleapis.com/*' => aiHttpSequence([
            $this->fakeToolCallResponse('FixedNumberGenerator', 'call_abc123'),
            $this->fakeTextResponse('The number is 72019'),
        ]),
    ]);

    (new ToolUsingAgent(fixed: true))->prompt('Generate', provider: 'gemini');

    $recorded = aiHttpRecorded();

    expect($recorded)->toHaveCount(2);

    $result = geminiFollowUpSteps($recorded, 'function_result')[0] ?? null;

    expect($result)->not->toBeNull('Follow-up should include a function_result step')
        ->and($result['name'])->toBe('FixedNumberGenerator')
        ->and($result['call_id'])->toBe('call_abc123')
        ->and($result['result'][0]['type'])->toBe('text');
});

test('parallel function calls preserve unique ids', function (): void {
    aiHttpFake([
        'generativelanguage.googleapis.com/*' => aiHttpSequence([
            aiHttpResponse($this->fakeInteraction([
                $this->functionCallStep('FixedNumberGenerator', [], 'call_1'),
                $this->functionCallStep('FixedNumberGenerator', [], 'call_2'),
            ])),
            $this->fakeTextResponse('Done'),
        ]),
    ]);

    (new ToolUsingAgent(fixed: true))->prompt('Generate two', provider: 'gemini');

    $recorded = aiHttpRecorded();

    expect($recorded)->toHaveCount(2);

    $ids = array_column(geminiFollowUpSteps($recorded, 'function_result'), 'call_id');

    expect($ids)->toHaveCount(2)
        ->toContain('call_1')
        ->toContain('call_2');
});

test('tool declaring a name() method routes the function call back to itself', function (): void {
    aiHttpFake([
        'generativelanguage.googleapis.com/*' => aiHttpSequence([
            $this->fakeToolCallResponse('aliased_tool', 'call_named_1'),
            $this->fakeTextResponse('done'),
        ]),
    ]);

    (new NamedToolAgent('aliased_tool'))->prompt('Search', provider: 'gemini');

    $recorded = aiHttpRecorded();

    expect($recorded)->toHaveCount(2);

    $result = geminiFollowUpSteps($recorded, 'function_result')[0] ?? null;

    expect($result)->not->toBeNull('Follow-up should include a function_result for the declared tool name')
        ->and($result['name'])->toBe('aliased_tool');
});

test('thought steps are replayed verbatim across the tool call continuation', function (): void {
    $thought = [
        'type' => 'thought',
        'summary' => [['type' => 'text', 'text' => 'Let me generate that...']],
        'signature' => 'sig_abc_123',
    ];

    aiHttpFake([
        'generativelanguage.googleapis.com/*' => aiHttpSequence([
            aiHttpResponse($this->fakeInteraction([
                $thought,
                $this->functionCallStep('FixedNumberGenerator', [], 'call_1'),
            ])),
            $this->fakeTextResponse('The number is 72019'),
        ]),
    ]);

    (new ToolUsingAgent(fixed: true))->prompt('Generate', provider: 'gemini');

    $recorded = aiHttpRecorded();

    expect($recorded)->toHaveCount(2);

    // Gemini rejects tool-call history whose thought steps were altered, so they
    // must survive the round trip byte for byte, signature included.
    expect(geminiFollowUpSteps($recorded, 'thought'))->toBe([$thought]);
});

test('the user input echoed by gemini is not replayed twice', function (): void {
    aiHttpFake([
        'generativelanguage.googleapis.com/*' => aiHttpSequence([
            aiHttpResponse($this->fakeInteraction([
                ['type' => 'user_input', 'content' => [['type' => 'text', 'text' => 'Generate']]],
                $this->functionCallStep('FixedNumberGenerator', [], 'call_1'),
            ])),
            $this->fakeTextResponse('Done'),
        ]),
    ]);

    (new ToolUsingAgent(fixed: true))->prompt('Generate', provider: 'gemini');

    expect(geminiFollowUpSteps(aiHttpRecorded(), 'user_input'))->toHaveCount(1);
});

test('a stored interaction is continued with previous_interaction_id', function (): void {
    aiHttpFake([
        'generativelanguage.googleapis.com/*' => aiHttpSequence([
            $this->fakeUniqueToolCallResponse(),
            $this->fakeTextResponse('The number is 72019'),
        ]),
    ]);

    (new StoredToolAgent())->prompt('Generate a random number', provider: 'gemini');

    $recorded = aiHttpRecorded();

    $followUp = $recorded[1][0]->data();

    expect($recorded[0][0]->data())->not->toHaveKey('previous_interaction_id')
        ->and($followUp['previous_interaction_id'])->toBe('int_123')
        ->and($followUp['input'])->toHaveCount(1)
        ->and($followUp['input'][0])->toMatchArray(['type' => 'function_result', 'name' => 'FixedNumberGenerator'])
        ->and($followUp['system_instruction'])->not->toBeEmpty()
        ->and($followUp['tools'])->not->toBeEmpty();
});

test('each step of a stored tool loop continues from the interaction before it', function (): void {
    aiHttpFake([
        'generativelanguage.googleapis.com/*' => aiHttpSequence([
            aiHttpResponse(array_merge($this->fakeInteraction([$this->functionCallStep('FixedNumberGenerator', [], 'call_1')]), ['id' => 'int_1'])),
            aiHttpResponse(array_merge($this->fakeInteraction([$this->functionCallStep('FixedNumberGenerator', [], 'call_2')]), ['id' => 'int_2'])),
            $this->fakeTextResponse('Done'),
        ]),
    ]);

    (new StoredToolAgent())->prompt('Generate numbers', provider: 'gemini');

    $recorded = aiHttpRecorded();

    expect($recorded)->toHaveCount(3)
        ->and($recorded[1][0]->data()['previous_interaction_id'])->toBe('int_1')
        ->and($recorded[1][0]->data()['input'][0]['call_id'])->toBe('call_1')
        ->and($recorded[2][0]->data()['previous_interaction_id'])->toBe('int_2')
        ->and($recorded[2][0]->data()['input'][0]['call_id'])->toBe('call_2');
});

test('a stored interaction continues from the caller-provided previous interaction on the first step only', function (): void {
    aiHttpFake([
        'generativelanguage.googleapis.com/*' => aiHttpSequence([
            $this->fakeUniqueToolCallResponse(),
            $this->fakeTextResponse('Done'),
        ]),
    ]);

    (new StoredToolAgent(['previous_interaction_id' => 'int_earlier']))->prompt('Generate a random number', provider: 'gemini');

    $recorded = aiHttpRecorded();

    expect($recorded[0][0]->data()['previous_interaction_id'])->toBe('int_earlier')
        ->and($recorded[1][0]->data()['previous_interaction_id'])->toBe('int_123');
});

test('a continuation carries the same schema and generation config as the first request', function (): void {
    aiHttpFake([
        'generativelanguage.googleapis.com/*' => aiHttpSequence([
            $this->fakeUniqueToolCallResponse(),
            $this->fakeStructuredResponse(['number' => 72019]),
        ]),
    ]);

    $agent = new class implements Agent, HasProviderOptions, HasStructuredOutput, HasTools {
        use PromptableTrait;

        public function instructions(): string
        {
            return 'You are a helpful assistant that generates numbers.';
        }

        public function tools(): iterable
        {
            return [new FixedNumberGenerator()];
        }

        public function schema(JsonSchema $schema): array
        {
            return ['number' => $schema->integer()->required()];
        }

        public function providerOptions(Lab|string $provider): array
        {
            return ['store' => true, 'thinking_level' => 'high'];
        }
    };

    $agent->prompt('Generate a random number', provider: 'gemini');

    $bodies = array_map(fn(array $pair): array => $pair[0]->data(), aiHttpRecorded());
    [$first, $followUp] = array_values($bodies);

    expect($followUp['previous_interaction_id'])->toBe('int_123')
        ->and($followUp['response_format'])->toBe($first['response_format'])
        ->and($followUp['response_format']['mime_type'])->toBe('application/json')
        ->and($followUp['generation_config'])->toBe($first['generation_config'])
        ->and($followUp['generation_config']['thinking_level'])->toBe('high');
});
