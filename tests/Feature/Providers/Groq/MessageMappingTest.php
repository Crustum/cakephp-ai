<?php
declare(strict_types=1);

use Cake\Core\Configure;
use Crustum\Ai\AgentUserInteraction\AgentUserInteraction;
use Crustum\Ai\Files\Base64Document;
use Crustum\Ai\Files\Base64Image;
use Crustum\Ai\Files\LocalImage;
use Crustum\Ai\Test\Fixtures\Agents\AssistantAgent;
use Crustum\Ai\Test\Fixtures\Agents\ToolUsingAgent;
use Crustum\Ai\Test\Support\Http\AiHttpRequest;
use Crustum\Ai\Test\Support\IntegrationPrompts;

beforeEach(function (): void {
    Configure::write('Ai.providers.groq', [

        ...(array)Configure::read('Ai.providers.groq'),
        'key' => 'test-key',
    ]);
});

test('user message maps to groq format', function (): void {
    aiHttpFake([
        'api.groq.com/*' => fakeGroqResponse(),
    ]);

    (new AssistantAgent())->prompt(
        IntegrationPrompts::question('knowledge'),
        provider: 'groq',
    );

    aiAssertHttpSent(function (AiHttpRequest $request): bool {
        $body = json_decode($request->body(), true);
        $messages = $body['messages'];
        $userMessage = collect($messages)->filter(fn($m): bool => ($m['role'] ?? null) === 'user')->first();

        return $userMessage !== null
            && $userMessage['content'] === IntegrationPrompts::question('knowledge');
    });
});

test('tool result follow up maps assistant and tool result messages', function (): void {
    aiHttpFake([
        'api.groq.com/*' => aiHttpSequence([
            fakeGroqToolCallResponse(),
            fakeGroqResponse('The number is 72019'),
        ]),
    ]);

    (new ToolUsingAgent(fixed: true))->prompt(
        'Generate a number',
        provider: 'groq',
    );

    $recorded = aiHttpRecorded();

    expect($recorded)->toHaveCount(2);

    $followUpBody = json_decode((string)$recorded[1][0]->body(), true);
    $followUpMessages = $followUpBody['messages'];

    $hasAssistantWithToolCalls = false;
    $hasToolResult = false;

    foreach ($followUpMessages as $msg) {
        if ($msg['role'] === 'assistant' && isset($msg['tool_calls'])) {
            $hasAssistantWithToolCalls = true;
        }

        if ($msg['role'] === 'tool') {
            $hasToolResult = true;
        }
    }

    expect($hasAssistantWithToolCalls)->toBeTrue()
        ->and($hasToolResult)->toBeTrue();

    $assistantMsg = collect($followUpMessages)->filter(fn($m): bool => $m['role'] === 'assistant' && isset($m['tool_calls']))->last();
    $toolMsg = collect($followUpMessages)->filter(fn($m): bool => $m['role'] === 'tool')->last();

    expect($assistantMsg['tool_calls'][0]['function']['name'])->toBe('FixedNumberGenerator')
        ->and($toolMsg['tool_call_id'])->toBe($assistantMsg['tool_calls'][0]['id'])
        ->and($toolMsg['content'])->not->toBeEmpty();
});

test('replaying an openai-issued ag-ui tool result pairs the call and the result', function (): void {
    aiHttpFake([
        'api.groq.com/*' => fakeGroqResponse('Yes, that account is in the list.'),
    ]);

    $chat = AgentUserInteraction::chat([
        'threadId' => 'thread-1',
        'runId' => 'run-1',
        'messages' => [
            ['id' => 'u1', 'role' => 'user', 'content' => 'Which accounts can I see?'],
            ['id' => 'fc_1', 'role' => 'assistant', 'toolCalls' => [
                ['id' => 'fc_1', 'type' => 'function', 'function' => ['name' => 'list_accounts', 'arguments' => '{}']],
            ]],
            ['id' => 'call_1', 'role' => 'tool', 'toolCallId' => 'fc_1', 'content' => 'Carloans365'],
            ['id' => 'u2', 'role' => 'user', 'content' => 'Is Carloans365 one of them?'],
        ],
    ]);

    (new AssistantAgent())->withMessages($chat->history())->prompt($chat, provider: 'groq');

    aiAssertHttpSent(function (AiHttpRequest $request): bool {
        $messages = json_decode($request->body(), true)['messages'] ?? [];
        $assistant = null;
        $tool = null;

        foreach ($messages as $message) {
            if (($message['role'] ?? null) === 'assistant' && isset($message['tool_calls'])) {
                $assistant = $message;
            }

            if (($message['role'] ?? null) === 'tool') {
                $tool = $message;
            }
        }

        return ($assistant['tool_calls'][0]['id'] ?? null) === 'call_1'
            && ($tool['tool_call_id'] ?? null) === 'call_1';
    });
});

test('image attachment maps to image url content block', function (): void {
    aiHttpFake([
        'api.groq.com/*' => fakeGroqResponse('I see an image'),
    ]);

    $image = new Base64Image(base64_encode('fake-image-data'), 'image/png');

    agent('You are helpful.')->prompt(
        'What is in this image?',
        attachments: [$image],
        provider: 'groq',
    );

    aiAssertHttpSent(function (AiHttpRequest $request): bool {
        $body = json_decode($request->body(), true);
        $userMessage = collect($body['messages'])->filter(fn($m): bool => ($m['role'] ?? null) === 'user')->first();
        $content = $userMessage['content'];

        $imageBlock = collect($content)->filter(fn($m): bool => ($m['type'] ?? null) === 'image_url')->first();

        return $imageBlock !== null
            && str_contains((string)$imageBlock['image_url']['url'], 'image/png')
            && str_contains((string)$imageBlock['image_url']['url'], base64_encode('fake-image-data'));
    });
});

test('local image attachment without explicit mime type detects mime from file', function (): void {
    aiHttpFake([
        'api.groq.com/*' => fakeGroqResponse('I see an image'),
    ]);

    agent('You are helpful.')->prompt(
        'What is in this image?',
        attachments: [new LocalImage(__DIR__ . '/../../../Fixtures/Images/red.png')],
        provider: 'groq',
    );

    aiAssertHttpSent(function (AiHttpRequest $request): bool {
        $body = json_decode($request->body(), true);
        $userMessage = collect($body['messages'])->filter(fn($m): bool => ($m['role'] ?? null) === 'user')->first();
        $imageBlock = collect($userMessage['content'])->filter(fn($m): bool => ($m['type'] ?? null) === 'image_url')->first();

        return $imageBlock !== null
            && str_starts_with((string)$imageBlock['image_url']['url'], 'data:image/png;base64,')
            && ! str_contains((string)$imageBlock['image_url']['url'], 'data:;base64,');
    });
});

test('document attachments throw exception', function (): void {
    aiHttpFake([
        'api.groq.com/*' => fakeGroqResponse(),
    ]);

    $pdf = new Base64Document(base64_encode('fake-pdf'), 'application/pdf');

    agent('You are helpful.')->prompt(
        'What is in this PDF?',
        attachments: [$pdf],
        provider: 'groq',
    );
})->throws(InvalidArgumentException::class);
