<?php
declare(strict_types=1);

use Cake\Core\Configure;
use Crustum\Ai\AgentUserInteraction\AgentUserInteraction;
use Crustum\Ai\Ai;
use Crustum\Ai\Approvals\ApprovalMismatchException;
use Crustum\Ai\Approvals\Decision;
use Crustum\Ai\Approvals\Decisions;
use Crustum\Ai\Approvals\InvalidToolInputException;
use Crustum\Ai\Approvals\PendingApproval;
use Crustum\Ai\Exception\ValidationException;
use Crustum\Ai\Responses\AgentResponse;
use Crustum\Ai\Responses\Data\ToolCall;
use Crustum\Ai\Storage\DatabaseConversationStore;
use Crustum\Ai\Streaming\Event\ToolResult as ToolResultEvent;
use Crustum\Ai\Test\Fixtures\Agents\AskingAgent;
use Crustum\Ai\Test\Fixtures\Agents\RememberingAskingAgent;
use Crustum\Ai\Test\Fixtures\Agents\TripPlanner;
use Crustum\Ai\Test\Fixtures\Tools\ChoiceTool;
use Crustum\Ai\Test\Support\Http\AiHttpResponseDefinition;

function requiresInputToolCall(string $tool, array $input, string $id = 'toolu_1'): AiHttpResponseDefinition
{
    return aiHttpResponse([
        'id' => 'msg_1',
        'type' => 'message',
        'role' => 'assistant',
        'model' => 'claude-sonnet-4-6',
        'content' => [['type' => 'tool_use', 'id' => $id, 'name' => $tool, 'input' => $input]],
        'stop_reason' => 'tool_use',
        'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
    ]);
}

function requiresInputText(string $text): AiHttpResponseDefinition
{
    return aiHttpResponse([
        'id' => 'msg_2',
        'type' => 'message',
        'role' => 'assistant',
        'model' => 'claude-sonnet-4-6',
        'content' => [['type' => 'text', 'text' => $text]],
        'stop_reason' => 'end_turn',
        'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
    ]);
}

function askUserCall(): AiHttpResponseDefinition
{
    return aiHttpResponse([
        'id' => 'msg_1',
        'type' => 'message',
        'role' => 'assistant',
        'model' => 'claude-sonnet-4-6',
        'content' => [['type' => 'tool_use', 'id' => 'toolu_ask', 'name' => 'AskUser', 'input' => [
            'question' => 'What do you want to do in Lisbon?',
            'options' => ['Food tours', 'Museums', 'Beaches', 'Nightlife'],
            'multiple' => true,
        ]]],
        'stop_reason' => 'tool_use',
        'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
    ]);
}

function askUserReply(): AiHttpResponseDefinition
{
    return aiHttpResponse([
        'id' => 'msg_2',
        'type' => 'message',
        'role' => 'assistant',
        'model' => 'claude-sonnet-4-6',
        'content' => [['type' => 'text', 'text' => 'Here is a 3-day plan...']],
        'stop_reason' => 'end_turn',
        'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
    ]);
}

beforeEach(function (): void {
    Configure::write('Ai.conversations.generate_title', false);
    Configure::write('Ai.conversations.connection', 'test');
    Configure::write('Ai.conversations.tables.conversations', 'agent_conversations');
    Configure::write('Ai.conversations.tables.messages', 'agent_conversation_messages');

    Ai::manager()->setConversationStore(new DatabaseConversationStore());
});

test('a call missing the values a tool needs pauses carrying its schema', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => requiresInputToolCall('ChoiceTool', [
            'question' => 'Which plan?',
            'options' => ['Basic', 'Pro'],
        ]),
    ]);

    $paused = (new RememberingAskingAgent())->forUser((object)['id' => '00000000-0000-0000-0000-000000000001'])->prompt('Ask me something.', provider: 'anthropic');

    $pending = $paused->pendingApprovals->first();

    expect($paused->pendingApprovals->count())->toBe(1)
        ->and($pending->requiresInput())->toBeTrue()
        ->and($pending->inputSchema['properties']['answer']['enum'])->toBe(['Basic', 'Pro'])
        ->and($pending->arguments)->toBe(['question' => 'Which plan?', 'options' => ['Basic', 'Pro']]);
});

test('a call already carrying the values runs without a round-trip', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => aiHttpSequence([
            requiresInputToolCall('SilentGeolocationTool', ['latitude' => '48.85']),
            requiresInputText('Got it.'),
        ]),
    ]);

    $response = (new AskingAgent())->prompt('Where am I?', provider: 'anthropic');

    expect($response->hasPendingApprovals())->toBeFalse()
        ->and($response->toolResults->first()->result)->toBe('at: 48.85');
});

test('a value the model sets for a key only the caller may supply never reaches the tool', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => aiHttpSequence([
            requiresInputToolCall('ChoiceTool', ['question' => 'Which plan?', 'options' => ['Basic', 'Pro'], 'answer' => 'Pro']),
            requiresInputText('Good choice.'),
        ]),
    ]);

    $paused = (new RememberingAskingAgent())->forUser((object)['id' => '00000000-0000-0000-0000-000000000001'])->prompt('Ask me something.', provider: 'anthropic');

    $storePending = Ai::manager()->conversationStore()->pendingApprovalsFor($paused->conversationId);

    expect($paused->toolResults)->toBeEmpty()
        ->and($paused->pendingApprovals->first()->requiresInput())->toBeTrue()
        ->and($paused->pendingApprovals->first()->arguments)->toBe(['question' => 'Which plan?', 'options' => ['Basic', 'Pro']])
        ->and($storePending[0]->arguments)->toBe(['question' => 'Which plan?', 'options' => ['Basic', 'Pro']]);

    $resumed = (new RememberingAskingAgent())
        ->continue($paused->conversationId, (object)['id' => '00000000-0000-0000-0000-000000000001'])
        ->prompt(Decisions::from(['toolu_1' => Decision::submit(['answer' => 'Basic'])]), provider: 'anthropic');

    $result = $resumed->toolResults->filter(fn($r): bool => $r->id === 'toolu_1')->first();

    expect($result->result)->toBe('chose: Basic');
});

test('an invalid submission carries the errors and every pause to answer again', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => requiresInputToolCall('ChoiceTool', [
            'question' => 'Which plan?',
            'options' => ['Basic', 'Pro'],
        ]),
    ]);

    $paused = (new RememberingAskingAgent())->forUser((object)['id' => '00000000-0000-0000-0000-000000000001'])->prompt('Ask me something.', provider: 'anthropic');

    try {
        (new RememberingAskingAgent())
            ->continue($paused->conversationId, (object)['id' => '00000000-0000-0000-0000-000000000001'])
            ->prompt(Decisions::from(['toolu_1' => Decision::submit(['answer' => 'Gold'])]), provider: 'anthropic');

        $this->fail('The submission should have been refused.');
    } catch (InvalidToolInputException $exception) {
        $rendered = $exception->render();
        $payload = json_decode((string)$rendered->getBody(), true);

        expect($exception->errors())->toBe(['toolu_1.answer' => ['The provided value must be one of: `Basic, Pro`']])
            ->and($exception->messages())->toBe(['The provided value must be one of: `Basic, Pro`'])
            ->and($exception->getMessage())->toBe('The provided value must be one of: `Basic, Pro`')
            ->and($exception->getCode())->toBe(422)
            ->and($exception->pendingApprovals->count())->toBe(1)
            ->and($exception->pendingApprovals->first()->inputSchema['properties']['answer']['enum'])->toBe(['Basic', 'Pro'])
            ->and($rendered->getStatusCode())->toBe(422)
            ->and($payload['message'])->toBe('The provided value must be one of: `Basic, Pro`')
            ->and($payload['errors'])->toBe(['toolu_1.answer' => ['The provided value must be one of: `Basic, Pro`']])
            ->and(count($payload['approvals']))->toBe(1);
    }
});

test('an invalid submission in a batch renders every pause the retry must answer', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => aiHttpResponse([
            'id' => 'msg_1',
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-sonnet-4-6',
            'content' => [
                ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'ChoiceTool', 'input' => ['question' => 'Which plan?', 'options' => ['Basic', 'Pro']]],
                ['type' => 'tool_use', 'id' => 'toolu_2', 'name' => 'ChoiceTool', 'input' => ['question' => 'Which color?', 'options' => ['Red', 'Blue']]],
            ],
            'stop_reason' => 'tool_use',
            'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
        ]),
    ]);

    $paused = (new RememberingAskingAgent())->forUser((object)['id' => '00000000-0000-0000-0000-000000000001'])->prompt('Ask me two things.', provider: 'anthropic');

    try {
        (new RememberingAskingAgent())
            ->continue($paused->conversationId, (object)['id' => '00000000-0000-0000-0000-000000000001'])
            ->prompt(Decisions::from([
                'toolu_1' => Decision::submit(['answer' => 'Pro']),
                'toolu_2' => Decision::submit(['answer' => 'Green']),
            ]), provider: 'anthropic');

        $this->fail('The submission should have been refused.');
    } catch (InvalidToolInputException $exception) {
        expect(array_keys($exception->errors()))->toBe(['toolu_2.answer'])
            ->and($exception->pendingApprovals->map(fn(PendingApproval $approval): string => $approval->id)->toList())->toBe(['toolu_1', 'toolu_2']);
    }
});

test('a null value counts as missing', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => requiresInputToolCall('SilentGeolocationTool', ['latitude' => null]),
    ]);

    $paused = (new RememberingAskingAgent())->forUser((object)['id' => '00000000-0000-0000-0000-000000000001'])->prompt('Where am I?', provider: 'anthropic');

    expect($paused->pendingApprovals->first()->requiresInput())->toBeTrue();
});

test('a submission changes only the keys it names, leaving the rest of the call intact', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => aiHttpSequence([
            requiresInputToolCall('ChoiceTool', ['question' => 'Which plan?', 'options' => ['Basic', 'Pro']]),
            requiresInputText('Good choice.'),
        ]),
    ]);

    $paused = (new RememberingAskingAgent())->forUser((object)['id' => '00000000-0000-0000-0000-000000000001'])->prompt('Ask me something.', provider: 'anthropic');

    $resumed = (new RememberingAskingAgent())
        ->continue($paused->conversationId, (object)['id' => '00000000-0000-0000-0000-000000000001'])
        ->prompt(Decisions::from([
            'toolu_1' => Decision::submit(['answer' => 'Pro']),
        ]), provider: 'anthropic');

    $result = $resumed->toolResults->filter(fn($r): bool => $r->id === 'toolu_1')->first();

    expect($result->result)->toBe('chose: Pro')
        ->and($result->arguments)->toBe([
            'question' => 'Which plan?',
            'options' => ['Basic', 'Pro'],
            'answer' => 'Pro',
        ]);
});

test('a submission ignores keys the tool did not ask for', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => aiHttpSequence([
            requiresInputToolCall('ChoiceTool', ['question' => 'Which plan?', 'options' => ['Basic', 'Pro']]),
            requiresInputText('Good choice.'),
        ]),
    ]);

    $paused = (new RememberingAskingAgent())->forUser((object)['id' => '00000000-0000-0000-0000-000000000001'])->prompt('Ask me something.', provider: 'anthropic');

    $resumed = (new RememberingAskingAgent())
        ->continue($paused->conversationId, (object)['id' => '00000000-0000-0000-0000-000000000001'])
        ->prompt(Decisions::from([
            'toolu_1' => Decision::submit(['answer' => 'Pro', 'question' => 'Injected']),
        ]), provider: 'anthropic');

    $result = $resumed->toolResults->filter(fn($r): bool => $r->id === 'toolu_1')->first();

    expect($result->arguments['question'])->toBe('Which plan?');
});

test('the data a tool returns reaches the client but never the model', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => aiHttpSequence([
            requiresInputToolCall('ReceiptTool', ['total' => '$41.00']),
            requiresInputText('Thanks.'),
        ]),
    ]);

    $response = (new AskingAgent())->prompt('Show my receipt.', provider: 'anthropic');

    expect($response->toolResults->first()->data)->toBe(['total' => '$41.00']);

    $recorded = aiHttpRecorded();
    $sent = $recorded[array_key_last($recorded)][0]->data();

    $toolResult = null;

    foreach ($sent['messages'] ?? [] as $message) {
        foreach ((array)($message['content'] ?? []) as $block) {
            if (($block['type'] ?? null) === 'tool_result') {
                $toolResult = $block;

                break 2;
            }
        }
    }

    expect(json_encode($toolResult))->toContain('Total: $41.00')
        ->and(json_encode($toolResult))->not->toContain('"total"');
});

test('a pause waiting on values refuses a bare approval', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => requiresInputToolCall('ChoiceTool', [
            'question' => 'Which plan?',
            'options' => ['Basic', 'Pro'],
        ]),
    ]);

    $paused = (new RememberingAskingAgent())->forUser((object)['id' => '00000000-0000-0000-0000-000000000001'])->prompt('Ask me something.', provider: 'anthropic');

    (new RememberingAskingAgent())
        ->continue($paused->conversationId, (object)['id' => '00000000-0000-0000-0000-000000000001'])
        ->prompt(Decisions::from(['toolu_1' => true]), provider: 'anthropic');
})->throws(ValidationException::class, 'This field is required');

test('a pause waiting on values refuses a wildcard approval', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => requiresInputToolCall('ChoiceTool', [
            'question' => 'Which plan?',
            'options' => ['Basic', 'Pro'],
        ]),
    ]);

    $paused = (new RememberingAskingAgent())->forUser((object)['id' => '00000000-0000-0000-0000-000000000001'])->prompt('Ask me something.', provider: 'anthropic');

    (new RememberingAskingAgent())
        ->continue($paused->conversationId, (object)['id' => '00000000-0000-0000-0000-000000000001'])
        ->prompt(Decision::approveAll(), provider: 'anthropic');
})->throws(ValidationException::class, 'This field is required');

test('a pause waiting on values refuses a submission that skips one', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => requiresInputToolCall('ChoiceTool', [
            'question' => 'Which plan?',
            'options' => ['Basic', 'Pro'],
        ]),
    ]);

    $paused = (new RememberingAskingAgent())->forUser((object)['id' => '00000000-0000-0000-0000-000000000001'])->prompt('Ask me something.', provider: 'anthropic');

    (new RememberingAskingAgent())
        ->continue($paused->conversationId, (object)['id' => '00000000-0000-0000-0000-000000000001'])
        ->prompt(Decisions::from(['toolu_1' => Decision::submit(['note' => 'later'])]), provider: 'anthropic');
})->throws(ValidationException::class, 'This field is required');

test('a submission outside the schema is refused before the tool runs and the pause stays open', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => aiHttpSequence([
            requiresInputToolCall('ChoiceTool', ['question' => 'Which plan?', 'options' => ['Basic', 'Pro']]),
            requiresInputText('Good choice.'),
        ]),
    ]);

    $paused = (new RememberingAskingAgent())->forUser((object)['id' => '00000000-0000-0000-0000-000000000001'])->prompt('Ask me something.', provider: 'anthropic');

    expect(fn(): AgentResponse => (new RememberingAskingAgent())
        ->continue($paused->conversationId, (object)['id' => '00000000-0000-0000-0000-000000000001'])
        ->prompt(Decisions::from(['toolu_1' => Decision::submit(['answer' => 'Gold'])]), provider: 'anthropic'))
        ->toThrow(ValidationException::class);

    aiAssertHttpSentCount(1);

    $resumed = (new RememberingAskingAgent())
        ->continue($paused->conversationId, (object)['id' => '00000000-0000-0000-0000-000000000001'])
        ->prompt(Decisions::from(['toolu_1' => Decision::submit(['answer' => 'Pro'])]), provider: 'anthropic');

    $result = $resumed->toolResults->filter(fn($r): bool => $r->id === 'toolu_1')->first();

    expect($result->result)->toBe('chose: Pro');
});

test('a submitted null counts as missing', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => requiresInputToolCall('ChoiceTool', [
            'question' => 'Which plan?',
            'options' => ['Basic', 'Pro'],
        ]),
    ]);

    $paused = (new RememberingAskingAgent())->forUser((object)['id' => '00000000-0000-0000-0000-000000000001'])->prompt('Ask me something.', provider: 'anthropic');

    (new RememberingAskingAgent())
        ->continue($paused->conversationId, (object)['id' => '00000000-0000-0000-0000-000000000001'])
        ->prompt(Decisions::from(['toolu_1' => Decision::submit(['answer' => null])]), provider: 'anthropic');
})->throws(ValidationException::class, 'This field cannot be left empty');

test('an edit is held to the same input schema as a submission', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => requiresInputToolCall('ChoiceTool', [
            'question' => 'Which plan?',
            'options' => ['Basic', 'Pro'],
        ]),
    ]);

    $paused = (new RememberingAskingAgent())->forUser((object)['id' => '00000000-0000-0000-0000-000000000001'])->prompt('Ask me something.', provider: 'anthropic');

    (new RememberingAskingAgent())
        ->continue($paused->conversationId, (object)['id' => '00000000-0000-0000-0000-000000000001'])
        ->prompt(Decisions::from(['toolu_1' => Decision::edit([
            'question' => 'Which plan?',
            'options' => ['Basic', 'Pro'],
            'answer' => 'Gold',
        ])]), provider: 'anthropic');
})->throws(ValidationException::class, 'The provided value must be one of: `Basic, Pro`');

test('a streamed resume refuses an invalid submission before the stream starts', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => requiresInputToolCall('ChoiceTool', [
            'question' => 'Which plan?',
            'options' => ['Basic', 'Pro'],
        ]),
    ]);

    $paused = (new RememberingAskingAgent())->forUser((object)['id' => '00000000-0000-0000-0000-000000000001'])->prompt('Ask me something.', provider: 'anthropic');

    (new RememberingAskingAgent())
        ->continue($paused->conversationId, (object)['id' => '00000000-0000-0000-0000-000000000001'])
        ->stream(Decisions::from(['toolu_1' => Decision::submit(['answer' => 'Gold'])]), provider: 'anthropic');
})->throws(ValidationException::class, 'The provided value must be one of: `Basic, Pro`');

test('a pause waiting on values may still be rejected', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => aiHttpSequence([
            requiresInputToolCall('ChoiceTool', ['question' => 'Which plan?', 'options' => ['Basic', 'Pro']]),
            requiresInputText('No problem.'),
        ]),
    ]);

    $paused = (new RememberingAskingAgent())->forUser((object)['id' => '00000000-0000-0000-0000-000000000001'])->prompt('Ask me something.', provider: 'anthropic');

    $resumed = (new RememberingAskingAgent())
        ->continue($paused->conversationId, (object)['id' => '00000000-0000-0000-0000-000000000001'])
        ->prompt(Decision::rejectAll('Cancelled.'), provider: 'anthropic');

    expect($resumed->toolResults->first()->result)->toBe('Cancelled.');
});

test('an approvable tool may describe its approval with data without waiting on values', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => aiHttpSequence([
            requiresInputToolCall('DescribedApprovalTool', []),
            requiresInputText('Done.'),
        ]),
    ]);

    $paused = (new RememberingAskingAgent())->forUser((object)['id' => '00000000-0000-0000-0000-000000000001'])->prompt('Delete my account.', provider: 'anthropic');

    expect($paused->pendingApprovals->first()->reason)->toBe('Deletes the account.')
        ->and($paused->pendingApprovals->first()->data)->toBe(['scope' => 'account:delete'])
        ->and($paused->pendingApprovals->first()->requiresInput())->toBeFalse();

    $resumed = (new RememberingAskingAgent())
        ->continue($paused->conversationId, (object)['id' => '00000000-0000-0000-0000-000000000001'])
        ->prompt(Decisions::from(['toolu_1' => true]), provider: 'anthropic');

    expect($resumed->toolResults->first()->result)->toBe('deleted');
});

test('a pause waiting only on approval refuses submitted values', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => requiresInputToolCall('DescribedApprovalTool', []),
    ]);

    $paused = (new RememberingAskingAgent())->forUser((object)['id' => '00000000-0000-0000-0000-000000000001'])->prompt('Delete my account.', provider: 'anthropic');

    (new RememberingAskingAgent())
        ->continue($paused->conversationId, (object)['id' => '00000000-0000-0000-0000-000000000001'])
        ->prompt(Decisions::from(['toolu_1' => Decision::submit(['confirm' => true])]), provider: 'anthropic');
})->throws(ApprovalMismatchException::class, 'Values may only be submitted to a pause waiting on input.');

test('an AG-UI rejection carrying a reason rejects a pause waiting only on approval', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => aiHttpSequence([
            requiresInputToolCall('DescribedApprovalTool', []),
            requiresInputText('Okay, I will not.'),
        ]),
    ]);

    $paused = (new RememberingAskingAgent())->forUser((object)['id' => '00000000-0000-0000-0000-000000000001'])->prompt('Delete my account.', provider: 'anthropic');

    $resumed = (new RememberingAskingAgent())
        ->continue($paused->conversationId, (object)['id' => '00000000-0000-0000-0000-000000000001'])
        ->prompt(AgentUserInteraction::decisionsFrom([
            ['interruptId' => 'toolu_1', 'status' => 'resolved', 'payload' => ['approved' => false, 'reason' => 'Not today.']],
        ]), provider: 'anthropic');

    expect($resumed->toolResults->first()->denied)->toBeTrue();
});

test('a tool that needs both values and approval asks for approval once it has them', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => aiHttpSequence([
            requiresInputToolCall('GuardedGeolocationTool', ['latitude' => '48.85']),
            requiresInputText('Got it.'),
        ]),
    ]);

    $paused = (new RememberingAskingAgent())->forUser((object)['id' => '00000000-0000-0000-0000-000000000001'])->prompt('Where am I?', provider: 'anthropic');

    expect($paused->pendingApprovals->first()->requiresInput())->toBeFalse()
        ->and($paused->pendingApprovals->first()->reason)->toBe('Uses your location.');

    $resumed = (new RememberingAskingAgent())
        ->continue($paused->conversationId, (object)['id' => '00000000-0000-0000-0000-000000000001'])
        ->prompt(Decisions::from(['toolu_1' => true]), provider: 'anthropic');

    expect($resumed->toolResults->first()->result)->toBe('at: 48.85');
});

test('a tool that needs both values and approval asks for the values first', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => requiresInputToolCall('GuardedGeolocationTool', []),
    ]);

    $paused = (new RememberingAskingAgent())->forUser((object)['id' => '00000000-0000-0000-0000-000000000001'])->prompt('Where am I?', provider: 'anthropic');

    expect($paused->pendingApprovals->first()->requiresInput())->toBeTrue()
        ->and($paused->pendingApprovals->first()->reason)->toBe('Uses your location.');
});

test('a streamed tool result event carries the data the tool returned', function (): void {
    AskingAgent::fake([
        new ToolCall('call_1', 'ReceiptTool', ['total' => '$41.00']),
        'Thanks.',
    ]);

    $response = (new AskingAgent())->stream('Show my receipt.');

    $events = [];

    foreach ($response as $streamedEvent) {
        $events[] = $streamedEvent;
    }

    $event = collection($events)->filter(fn(mixed $e): bool => $e instanceof ToolResultEvent)->first();

    expect($event->toArray()['data'])->toBe(['total' => '$41.00'])
        ->and($event->toArray()['result'])->toBe('Total: $41.00');
});

test('the model asks, the user picks several options and types one of their own', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => aiHttpSequence([askUserCall(), askUserReply()]),
    ]);

    $paused = (new TripPlanner())->forUser((object)['id' => '00000000-0000-0000-0000-000000000001'])->prompt('Plan 3 days in Lisbon.', provider: 'anthropic');

    $pending = $paused->pendingApprovals->first();

    expect($pending->requiresInput())->toBeTrue();

    $resumed = (new TripPlanner())->continue($paused->conversationId, (object)['id' => '00000000-0000-0000-0000-000000000001'])->prompt(
        Decisions::from([$pending->id => Decision::submit(['answers' => ['Food tours', 'Fado night']])]),
        provider: 'anthropic',
    );

    $result = $resumed->toolResults->filter(fn($r): bool => $r->id === 'toolu_ask')->first();

    expect($result->result)->toBe('The user answered: Food tours, Fado night. Typed by the user: Fado night')
        ->and($result->data['typed'])->toBe(['Fado night']);
});

test('an answer without the answers key is refused before the tool runs', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => askUserCall(),
    ]);

    $paused = (new TripPlanner())->forUser((object)['id' => '00000000-0000-0000-0000-000000000001'])->prompt('Plan 3 days in Lisbon.', provider: 'anthropic');

    (new TripPlanner())->continue($paused->conversationId, (object)['id' => '00000000-0000-0000-0000-000000000001'])->prompt(
        Decisions::from(['toolu_ask' => true]),
        provider: 'anthropic',
    );
})->throws(ValidationException::class, 'This field is required');

test('the user may rewrite the question and options along with the answer', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => aiHttpSequence([askUserCall(), askUserReply()]),
    ]);

    $paused = (new TripPlanner())->forUser((object)['id' => '00000000-0000-0000-0000-000000000001'])->prompt('Plan 3 days in Lisbon.', provider: 'anthropic');

    $resumed = (new TripPlanner())->continue($paused->conversationId, (object)['id' => '00000000-0000-0000-0000-000000000001'])->prompt(
        Decisions::from(['toolu_ask' => Decision::edit([
            'question' => 'What do you want to do in Porto?',
            'options' => ['Wine cellars', 'River cruise'],
            'multiple' => false,
            'answers' => ['Wine cellars'],
        ])]),
        provider: 'anthropic',
    );

    expect($resumed->toolResults->first()->result)->toBe('The user answered: Wine cellars');
});

test('an edit is held to the input schema of its edited arguments', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => askUserCall(),
    ]);

    $paused = (new TripPlanner())->forUser((object)['id' => '00000000-0000-0000-0000-000000000001'])->prompt('Plan 3 days in Lisbon.', provider: 'anthropic');

    (new TripPlanner())->continue($paused->conversationId, (object)['id' => '00000000-0000-0000-0000-000000000001'])->prompt(
        Decisions::from(['toolu_ask' => Decision::edit([
            'question' => 'What do you want to do in Porto?',
            'options' => ['Wine cellars', 'River cruise'],
            'multiple' => false,
            'answers' => ['Wine cellars', 'River cruise'],
        ])]),
        provider: 'anthropic',
    );
})->throws(ValidationException::class, 'This field must contain at most 1 items.');

test('a resume asks the tool for its input only while validating the submission', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => aiHttpSequence([
            requiresInputToolCall('ChoiceTool', ['question' => 'Which plan?', 'options' => ['Basic', 'Pro']]),
            requiresInputText('Good choice.'),
        ]),
    ]);

    $paused = (new RememberingAskingAgent())->forUser((object)['id' => '00000000-0000-0000-0000-000000000001'])->prompt('Ask me something.', provider: 'anthropic');

    ChoiceTool::$inputRequests = 0;

    (new RememberingAskingAgent())
        ->continue($paused->conversationId, (object)['id' => '00000000-0000-0000-0000-000000000001'])
        ->prompt(Decisions::from(['toolu_1' => Decision::submit(['answer' => 'Pro'])]), provider: 'anthropic');

    expect(ChoiceTool::$inputRequests)->toBe(3);
});
