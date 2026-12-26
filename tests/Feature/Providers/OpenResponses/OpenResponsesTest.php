<?php
declare(strict_types=1);

use Cake\Core\Configure;
use Cake\Http\Client\Exception\ClientException;
use Cake\Utility\Hash;
use Crustum\Ai\Ai;
use Crustum\Ai\Contracts\Agent;
use Crustum\Ai\Contracts\HasMiddleware;
use Crustum\Ai\Contracts\HasTools;
use Crustum\Ai\Enums\Lab;
use Crustum\Ai\Exception\AiException;
use Crustum\Ai\Exception\InvalidApiKeyException;
use Crustum\Ai\Exception\ProviderOverloadedException;
use Crustum\Ai\Exception\RateLimitedException;
use Crustum\Ai\Exception\StreamErrorException;
use Crustum\Ai\Files\Base64Document;
use Crustum\Ai\Files\Base64Image;
use Crustum\Ai\Files\ProviderDocument;
use Crustum\Ai\Files\ProviderImage;
use Crustum\Ai\Files\RemoteDocument;
use Crustum\Ai\Files\RemoteImage;
use Crustum\Ai\Messages\AssistantMessage;
use Crustum\Ai\Messages\UserMessage;
use Crustum\Ai\PendingStep;
use Crustum\Ai\Providers\OpenResponsesProvider;
use Crustum\Ai\Providers\Tools\ToolSearch;
use Crustum\Ai\Providers\Tools\WebSearch;
use Crustum\Ai\Responses\AgentResponse;
use Crustum\Ai\Streaming\Event\Error;
use Crustum\Ai\Streaming\Event\ReasoningDelta;
use Crustum\Ai\Streaming\Event\ReasoningEnd;
use Crustum\Ai\Streaming\Event\ReasoningStart;
use Crustum\Ai\Streaming\Event\StreamEnd;
use Crustum\Ai\Streaming\Event\ToolCall as ToolCallEvent;
use Crustum\Ai\Streaming\Event\ToolInputDelta;
use Crustum\Ai\Streaming\Event\ToolInputStart;
use Crustum\Ai\Streaming\Event\ToolResult as ToolResultEvent;
use Crustum\Ai\Support\ToolChoice;
use Crustum\Ai\Test\Fixtures\Agents\LabProviderOptionsAgent;
use Crustum\Ai\Test\Fixtures\Agents\NestedStructuredAgent;
use Crustum\Ai\Test\Fixtures\Agents\StructuredAgent;
use Crustum\Ai\Test\Fixtures\Agents\ToolUsingAgent;
use Crustum\Ai\Test\Fixtures\Tools\FixedNumberGenerator;
use Crustum\Ai\Test\Support\Http\AiHttpRequest;
use Crustum\Ai\Trait\PromptableTrait;

beforeEach(function (): void {
    Configure::write('Ai.providers.open-responses', [
        'className' => OpenResponsesProvider::class,
        'driver' => 'open-responses',
        'url' => 'http://localhost:8080/v1/',
        'key' => 'test-key',
        'models' => ['text' => ['default' => 'local-model']],
    ]);
});

function openResponsesBody(array $output, array $overrides = []): array
{
    return [
        'id' => 'resp_1',
        'object' => 'response',
        'status' => 'completed',
        'model' => 'local-model',
        'output' => $output,
        'usage' => ['input_tokens' => 3, 'output_tokens' => 2],
        ...$overrides,
    ];
}

function openResponsesText(string $text): array
{
    return openResponsesBody([[
        'type' => 'message',
        'id' => 'msg_1',
        'status' => 'completed',
        'role' => 'assistant',
        'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]],
    ]]);
}

function openResponsesStream(array $events): string
{
    return implode('', array_map(fn(array $event): string => 'data: ' . json_encode($event) . "\n\n", $events));
}

test('the provider resolves from the open-responses driver', function (): void {
    expect(Lab::OpenResponses->value)->toBe('open-responses')
        ->and(Ai::manager()->textProvider('open-responses'))->toBeInstanceOf(OpenResponsesProvider::class);
});

test('the shipped config registers the provider', function (): void {
    $config = require __DIR__ . '/../../../../config/ai.php';

    expect($config['Ai']['providers']['open-responses'])->toMatchArray(['className' => OpenResponsesProvider::class])
        ->toHaveKeys(['url', 'key']);
});

test('text requests post to the configured responses endpoint with bearer auth', function (): void {
    aiHttpFake(['*' => aiHttpResponse(openResponsesText('Hello there'))]);

    $response = agent()->prompt('Hello', provider: 'open-responses');

    expect($response->text)->toBe('Hello there')
        ->and($response->meta->provider)->toBe('open-responses')
        ->and($response->meta->model)->toBe('local-model');

    aiAssertHttpSent(fn(AiHttpRequest $request): bool => $request->url() === 'http://localhost:8080/v1/responses'
        && $request->hasHeader('Authorization', 'Bearer test-key')
        && $request['model'] === 'local-model'
        && $request['store'] === false
        && !isset($request['include']));
});

test('the authorization header is omitted without a key', function (?string $key): void {
    Configure::write('Ai.providers.open-responses.key', $key);

    aiHttpFake(['*' => aiHttpResponse(openResponsesText('Hi'))]);

    agent()->prompt('Hello', provider: 'open-responses');

    aiAssertHttpSent(fn(AiHttpRequest $request): bool => !$request->hasHeader('Authorization'));
})->with(['null' => [null], 'blank' => ['']]);

test('a url is required', function (?string $url): void {
    Configure::write('Ai.providers.open-responses.url', $url);

    expect(fn(): AgentResponse => agent()->prompt('Hello', provider: 'open-responses'))
        ->toThrow(InvalidArgumentException::class, "requires a 'url'");
})->with(['null' => [null], 'blank' => ['  ']]);

test('a default model is required unless one is passed', function (): void {
    Configure::write('Ai.providers.open-responses.models', []);

    expect(fn(): AgentResponse => agent()->prompt('Hello', provider: 'open-responses'))
        ->toThrow(InvalidArgumentException::class, 'requires a default text model');

    aiHttpFake(['*' => aiHttpResponse(openResponsesText('Hi'))]);

    agent()->prompt('Hello', provider: 'open-responses', model: 'explicit-model');

    aiAssertHttpSent(fn(AiHttpRequest $request): bool => $request['model'] === 'explicit-model');
});

test('the cheapest and smartest models fall back to the default', function (): void {
    $provider = Ai::manager()->textProvider('open-responses');

    expect($provider->cheapestTextModel())->toBe('local-model')
        ->and($provider->smartestTextModel())->toBe('local-model');
});

test('storage is opt in through the store option', function (): void {
    Configure::write('Ai.providers.open-responses.store', true);

    aiHttpFake(['*' => aiHttpResponse(openResponsesText('Hi'))]);

    agent()->prompt('Hello', provider: 'open-responses');

    aiAssertHttpSent(fn(AiHttpRequest $request): bool => $request['store'] === true);
});

test('provider options resolve by the configured provider name', function (): void {
    Configure::write('Ai.providers.my-server', Configure::read('Ai.providers.open-responses'));

    aiHttpFake(['*' => aiHttpResponse(openResponsesText('Hi'))]);

    (new LabProviderOptionsAgent([
        'my-server' => ['top_logprobs' => 2],
        'open-responses' => ['ignored' => true],
    ]))->prompt('Hello', provider: 'my-server');

    aiAssertHttpSent(fn(AiHttpRequest $request): bool => $request['top_logprobs'] === 2 && !isset($request['ignored']));
});

test('encrypted reasoning can be requested through the include provider option', function (): void {
    aiHttpFake(['*' => aiHttpResponse(openResponsesText('Hi'))]);

    (new LabProviderOptionsAgent([
        'open-responses' => ['include' => ['reasoning.encrypted_content']],
    ]))->prompt('Hello', provider: 'open-responses');

    aiAssertHttpSent(fn(AiHttpRequest $request): bool => $request['include'] === ['reasoning.encrypted_content']);
});

test('a failed response throws an Open Responses error', function (): void {
    aiHttpFake(['*' => aiHttpResponse(openResponsesBody([], [
        'status' => 'failed',
        'error' => ['type' => 'server_error', 'message' => 'Model crashed.'],
    ]))]);

    expect(fn(): AgentResponse => agent()->prompt('Hello', provider: 'open-responses'))
        ->toThrow(AiException::class, 'Open Responses Error: [server_error] Model crashed.');
});

test('text across messages and trailing extension items is parsed', function (): void {
    aiHttpFake(['*' => aiHttpResponse(openResponsesBody([
        ['type' => 'message', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => 'One']]],
        ['type' => 'message', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => ' two']]],
        ['type' => 'acme:trace', 'id' => 'tr_1'],
    ]))]);

    $response = agent()->prompt('Hello', provider: 'open-responses');

    expect($response->text)->toBe('One two')
        ->and($response->steps->last()->finishReason->value)->toBe('stop');
});

test('a stream error without a code reports its type', function (): void {
    aiHttpFake(['*' => aiHttpResponse(
        openResponsesStream([
            ['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'local-model']],
            ['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'Bad input.']],
        ]),
        200,
        ['Content-Type' => 'text/event-stream'],
    )]);

    $events = [];

    try {
        foreach (agent()->stream('Hello', provider: 'open-responses') as $event) {
            $events[] = $event;
        }
    } catch (StreamErrorException) {
    }

    $error = collect($events)->filter(fn($event): bool => $event instanceof Error)->first();

    expect($error)->not->toBeNull()
        ->and($error->type)->toBe('invalid_request_error')
        ->and($error->message)->toBe('Bad input.');
});

test('streamed reasoning without deltas is kept from the completed response', function (): void {
    aiHttpFake(['*' => aiHttpResponse(
        openResponsesStream([
            ['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'local-model']],
            ['type' => 'response.output_text.delta', 'delta' => 'Answer'],
            ['type' => 'response.output_text.done', 'text' => 'Answer'],
            ['type' => 'response.completed', 'response' => openResponsesBody([
                ['type' => 'reasoning', 'id' => 'rs_1', 'summary' => [], 'content' => [['type' => 'reasoning_text', 'text' => 'Buffered thought']]],
                ['type' => 'message', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => 'Answer']]],
            ])],
        ]),
        200,
        ['Content-Type' => 'text/event-stream'],
    )]);

    $stream = agent()->stream('Hello', provider: 'open-responses');

    foreach ($stream as $event) {
    }

    $end = collect($stream->events)->filter(fn($event): bool => $event instanceof StreamEnd)->toList();
    $end = $end[count($end) - 1];

    expect($stream->text)->toBe('Answer')
        ->and($end->steps->last()->reasoning)->toBe('Buffered thought');
});

test('streamed reasoning deltas are kept over the completed response reasoning', function (): void {
    aiHttpFake(['*' => aiHttpResponse(
        openResponsesStream([
            ['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'local-model']],
            ['type' => 'response.reasoning.delta', 'delta' => 'Streamed'],
            ['type' => 'response.output_text.delta', 'delta' => 'Answer'],
            ['type' => 'response.output_text.done', 'text' => 'Answer'],
            ['type' => 'response.completed', 'response' => openResponsesBody([
                ['type' => 'reasoning', 'id' => 'rs_1', 'summary' => [], 'content' => [['type' => 'reasoning_text', 'text' => 'Buffered']]],
                ['type' => 'message', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => 'Answer']]],
            ])],
        ]),
        200,
        ['Content-Type' => 'text/event-stream'],
    )]);

    $stream = agent()->stream('Hello', provider: 'open-responses');

    foreach ($stream as $event) {
    }

    $ends = collect($stream->events)->filter(fn($event): bool => $event instanceof StreamEnd)->toList();

    expect($ends[count($ends) - 1]->steps->last()->reasoning)->toBe('Streamed');
});

test('multi-step tool loops are stateless by default and replay reasoning items', function (): void {
    aiHttpFake([
        '*' => aiHttpSequence([
            aiHttpResponse(openResponsesBody([
                ['type' => 'reasoning', 'id' => 'rs_1', 'summary' => [], 'encrypted_content' => 'enc_blob_1'],
                ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'FixedNumberGenerator', 'arguments' => '{}', 'status' => 'completed'],
            ])),
            aiHttpResponse(openResponsesText('The number is 72019')),
        ]),
    ]);

    $response = (new ToolUsingAgent(fixed: true))->prompt('Generate a number', provider: 'open-responses');

    expect($response->text)->toBe('The number is 72019');

    $recorded = aiHttpRecorded();
    expect($recorded)->toHaveCount(2);

    $followUp = json_decode($recorded[1][0]->body(), true);

    expect($followUp)->not->toHaveKey('previous_response_id')
        ->and($followUp['store'] ?? null)->toBeFalse();

    $input = collect($followUp['input']);

    expect($input->filter(fn($item): bool => ($item['type'] ?? null) === 'reasoning'
        && ($item['encrypted_content'] ?? null) === 'enc_blob_1')->toList())->toHaveCount(1)
        ->and($input->filter(fn($item): bool => ($item['type'] ?? null) === 'function_call_output'
            && ($item['call_id'] ?? null) === 'call_1')->toList())->toHaveCount(1);
});

test('opt-in store true uses previous_response_id in multi-step tool loops', function (): void {
    Configure::write('Ai.providers.open-responses.store', true);

    aiHttpFake([
        '*' => aiHttpSequence([
            aiHttpResponse(openResponsesBody([
                ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'FixedNumberGenerator', 'arguments' => '{}', 'status' => 'completed'],
            ])),
            aiHttpResponse(openResponsesText('Done')),
        ]),
    ]);

    (new ToolUsingAgent(fixed: true))->prompt('Generate a number', provider: 'open-responses');

    $first = json_decode(aiHttpRecorded()[0][0]->body(), true);
    $followUp = json_decode(aiHttpRecorded()[1][0]->body(), true);

    expect($first['store'] ?? null)->toBeTrue()
        ->and($followUp['previous_response_id'] ?? null)->toBe('resp_1')
        ->and($followUp['store'] ?? null)->toBeTrue();
});

test('structured output with Strict attribute sends strict true', function (): void {
    aiHttpFake(['*' => aiHttpResponse(openResponsesText('{"symbol":"Au"}'))]);

    (new StructuredAgent())->prompt('Gold?', provider: 'open-responses');

    aiAssertHttpSent(function (AiHttpRequest $request): bool {
        $format = Hash::get(json_decode($request->body(), true), 'text.format');

        return ($format['type'] ?? null) === 'json_schema'
            && ($format['strict'] ?? null) === true;
    });
});

test('structured output without Strict attribute sends strict false', function (): void {
    aiHttpFake(['*' => aiHttpResponse(openResponsesText('{"elements":[]}'))]);

    (new NestedStructuredAgent())->prompt('Elements?', provider: 'open-responses');

    aiAssertHttpSent(function (AiHttpRequest $request): bool {
        $format = Hash::get(json_decode($request->body(), true), 'text.format');

        return ($format['type'] ?? null) === 'json_schema'
            && ($format['strict'] ?? null) === false;
    });
});

test('unsupported provider tools are stripped and tool search is unwrapped to plain functions', function (): void {
    aiHttpFake(['*' => aiHttpResponse(openResponsesText('Done'))]);

    agent(tools: [
        new WebSearch(),
        new ToolSearch([new FixedNumberGenerator()]),
    ])->prompt('Hello', provider: 'open-responses');

    $body = json_decode(aiHttpRecorded()[0][0]->body(), true);

    expect($body['tools'])->toHaveCount(1)
        ->and($body['tools'][0]['type'])->toBe('function')
        ->and($body['tools'][0]['name'])->toBe('FixedNumberGenerator');
});

test('input messages include required message item type', function (): void {
    aiHttpFake(['*' => aiHttpResponse(openResponsesText('Hi'))]);

    agent(
        instructions: 'Be brief.',
        messages: [
            new UserMessage('First'),
            new AssistantMessage('Second'),
        ],
    )->prompt('Third', provider: Lab::OpenResponses);

    $body = json_decode(aiHttpRecorded()[0][0]->body(), true);

    expect(array_column($body['input'], 'type'))->toBe(['message', 'message', 'message', 'message'])
        ->and(array_column($body['input'], 'role'))->toBe(['system', 'user', 'assistant', 'user']);
});

test('streamed open responses reasoning deltas emit reasoning events and populate stream reasoning', function (string $deltaType): void {
    aiHttpFake(['*' => aiHttpResponse(
        openResponsesStream([
            ['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'local-model']],
            ['type' => $deltaType, 'delta' => 'Step 1. '],
            ['type' => $deltaType, 'delta' => 'Step 2.'],
            ['type' => 'response.output_item.done', 'item' => ['type' => 'reasoning', 'id' => 'rs_1', 'summary' => []]],
            ['type' => 'response.output_text.delta', 'delta' => 'Done'],
            ['type' => 'response.output_text.done', 'text' => 'Done'],
            ['type' => 'response.completed', 'response' => openResponsesBody([
                ['type' => 'reasoning', 'id' => 'rs_1', 'summary' => [], 'content' => [['type' => 'reasoning_text', 'text' => 'Step 1. Step 2.']]],
                ['type' => 'message', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => 'Done']]],
            ])],
        ]),
        200,
        ['Content-Type' => 'text/event-stream'],
    )]);

    $stream = agent()->stream('Think', provider: Lab::OpenResponses);
    $events = [];

    foreach ($stream as $event) {
        $events[] = $event;
    }

    $collection = collect($events);

    expect($collection->filter(fn($event): bool => $event instanceof ReasoningStart)->toList())->toHaveCount(1)
        ->and($collection->filter(fn($event): bool => $event instanceof ReasoningDelta)->map(fn($event) => $event->delta)->toList())->toBe(['Step 1. ', 'Step 2.'])
        ->and($collection->filter(fn($event): bool => $event instanceof ReasoningEnd)->toList())->toHaveCount(1)
        ->and($stream->reasoning)->toBe('Step 1. Step 2.')
        ->and($stream->text)->toBe('Done');
})->with([
    'raw reasoning delta' => ['response.reasoning.delta'],
    'summary reasoning delta' => ['response.reasoning_summary_text.delta'],
]);

test('a failed stream response without an error object falls back to unknown_error', function (array $errorEvent, string $expectedMessage, string $expectedType = 'unknown_error'): void {
    aiHttpFake(['*' => aiHttpResponse(
        openResponsesStream([
            ['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'local-model']],
            $errorEvent,
        ]),
        200,
        ['Content-Type' => 'text/event-stream'],
    )]);

    $events = [];

    try {
        foreach (agent()->stream('Hello', provider: Lab::OpenResponses) as $event) {
            $events[] = $event;
        }
    } catch (StreamErrorException) {
    }

    $error = collect($events)->filter(fn($event): bool => $event instanceof Error)->toList()[0] ?? null;

    expect($error)->not->toBeNull()
        ->and($error->type)->toBe($expectedType)
        ->and($error->message)->toBe($expectedMessage);
})->with([
    'response.failed with null error' => [['type' => 'response.failed', 'response' => ['error' => null]], 'Unknown error'],
    'empty code and message fall back to type and generic message' => [
        ['type' => 'response.failed', 'response' => ['error' => ['code' => '', 'type' => 'rate_limit_exceeded', 'message' => '']]],
        'Unknown error',
        'rate_limit_exceeded',
    ],
]);

test('malformed 200 responses and failed status without error object throw AiException', function ($body, string $expectedMessage): void {
    aiHttpFake(['*' => aiHttpResponse($body, 200)]);

    expect(fn(): AgentResponse => agent()->prompt('Hello', provider: Lab::OpenResponses))
        ->toThrow(AiException::class, $expectedMessage);
})->with([
    'non-json body' => ['<html>Bad Gateway</html>', 'Open Responses Error: [unknown] Unknown Open Responses error.'],
    'scalar json body' => ['"ok"', 'Open Responses Error: [unknown] Unknown Open Responses error.'],
    'failed status without error' => [openResponsesBody([], ['status' => 'failed', 'error' => null]), 'The response failed without an error message.'],
    'error with empty code falls back to type' => [json_encode(['error' => ['code' => '', 'type' => 'rate_limit_exceeded', 'message' => 'Slow down']]), 'Open Responses Error: [rate_limit_exceeded] Slow down'],
]);

test('http status errors map to failover exceptions', function (int $status, array $body, string $exceptionClass): void {
    aiHttpFake(['*' => aiHttpResponse($body, $status)]);

    expect(fn(): AgentResponse => agent()->prompt('Hello', provider: Lab::OpenResponses))
        ->toThrow($exceptionClass);
})->with([
    '401 invalid api key' => [401, ['error' => ['message' => 'Unauthorized']], InvalidApiKeyException::class],
    '429 rate limited' => [429, ['error' => ['message' => 'Too many requests']], RateLimitedException::class],
    '503 overloaded' => [503, ['error' => ['message' => 'Service unavailable']], ProviderOverloadedException::class],
    '400 bad request' => [400, ['error' => ['message' => 'Bad request']], ClientException::class],
]);

test('attachments map images and documents and resolve provider options by provider name', function (): void {
    Configure::write('Ai.providers.my-server', Configure::read('Ai.providers.open-responses'));

    aiHttpFake(['*' => aiHttpResponse(openResponsesText('Seen'))]);

    $seenProvider = null;

    $image = (new Base64Image(base64_encode('png-bytes'), 'image/png'))
        ->withProviderOptions(function (Lab|string $provider) use (&$seenProvider): array {
            $seenProvider = $provider;

            return ['detail' => 'high'];
        });

    agent()->prompt(
        'Inspect these.',
        attachments: [
            $image,
            new RemoteImage('https://example.com/photo.png'),
            (new Base64Document(base64_encode('%PDF-1.1'), 'application/pdf'))->as('doc.pdf'),
            (new RemoteDocument('https://example.com/report.pdf'))->as('report.pdf'),
        ],
        provider: 'my-server',
    );

    $content = json_decode(aiHttpRecorded()[0][0]->body(), true)['input'][0]['content'];

    expect($seenProvider)->toBe('my-server')
        ->and($content[1])->toMatchArray(['type' => 'input_image', 'detail' => 'high'])
        ->and($content[2])->toMatchArray(['type' => 'input_image', 'image_url' => 'https://example.com/photo.png'])
        ->and($content[3])->toMatchArray(['type' => 'input_file', 'filename' => 'doc.pdf'])
        ->and($content[4])->toMatchArray(['type' => 'input_file', 'file_url' => 'https://example.com/report.pdf', 'filename' => 'report.pdf']);
});

test('provider-hosted file ID attachments are rejected', function (object $attachment): void {
    aiHttpFake(['*' => aiHttpResponse(openResponsesText('Never'))]);

    expect(fn(): AgentResponse => agent()->prompt('Inspect', attachments: [$attachment], provider: Lab::OpenResponses))
        ->toThrow(InvalidArgumentException::class, 'provider-hosted file IDs');
})->with([
    'ProviderImage' => [new ProviderImage('file_img_1')],
    'ProviderDocument' => [new ProviderDocument('file_doc_1')],
]);

test('streaming multi-step tool calls emit tool input, call, and result events', function (): void {
    aiHttpFake([
        '*' => aiHttpSequence([
            aiHttpResponse(
                openResponsesStream([
                    ['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'local-model']],
                    ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'FixedNumberGenerator']],
                    ['type' => 'response.function_call_arguments.delta', 'output_index' => 0, 'item_id' => 'fc_1', 'delta' => '{}'],
                    ['type' => 'response.function_call_arguments.done', 'output_index' => 0, 'item_id' => 'fc_1', 'arguments' => '{}'],
                    ['type' => 'response.completed', 'response' => openResponsesBody([
                        ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'FixedNumberGenerator', 'arguments' => '{}', 'status' => 'completed'],
                    ])],
                ]),
                200,
                ['Content-Type' => 'text/event-stream'],
            ),
            aiHttpResponse(
                openResponsesStream([
                    ['type' => 'response.created', 'response' => ['id' => 'resp_2', 'model' => 'local-model']],
                    ['type' => 'response.output_text.delta', 'delta' => 'Result is 72019'],
                    ['type' => 'response.output_text.done', 'text' => 'Result is 72019'],
                    ['type' => 'response.completed', 'response' => openResponsesText('Result is 72019')],
                ]),
                200,
                ['Content-Type' => 'text/event-stream'],
            ),
        ]),
    ]);

    $stream = agent(tools: [new FixedNumberGenerator()])->stream('Generate a number', provider: Lab::OpenResponses);
    $events = [];

    foreach ($stream as $event) {
        $events[] = $event;
    }

    $collection = collect($events);

    expect($collection->filter(fn($event): bool => $event instanceof ToolInputStart)->toList())->toHaveCount(1)
        ->and($collection->filter(fn($event): bool => $event instanceof ToolInputDelta)->toList())->toHaveCount(1)
        ->and($collection->filter(fn($event): bool => $event instanceof ToolCallEvent)->toList())->toHaveCount(1)
        ->and($collection->filter(fn($event): bool => $event instanceof ToolResultEvent)->toList())->toHaveCount(1)
        ->and($stream->text)->toBe('Result is 72019');
});

test('streamed tool calls run when reasoning follows them in the completed response', function (): void {
    aiHttpFake([
        '*' => aiHttpSequence([
            aiHttpResponse(openResponsesStream([
                ['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'local-model']],
                ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'FixedNumberGenerator']],
                ['type' => 'response.function_call_arguments.done', 'output_index' => 0, 'item_id' => 'fc_1', 'arguments' => '{}'],
                ['type' => 'response.completed', 'response' => openResponsesBody([
                    ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'FixedNumberGenerator', 'arguments' => '{}', 'status' => 'completed'],
                    ['type' => 'reasoning', 'id' => 'rs_1', 'status' => 'completed', 'summary' => []],
                ])],
            ]), 200, ['Content-Type' => 'text/event-stream']),
            aiHttpResponse(openResponsesStream([
                ['type' => 'response.created', 'response' => ['id' => 'resp_2', 'model' => 'local-model']],
                ['type' => 'response.output_text.delta', 'delta' => 'Result is 72019'],
                ['type' => 'response.completed', 'response' => openResponsesText('Result is 72019')],
            ]), 200, ['Content-Type' => 'text/event-stream']),
        ]),
    ]);

    $stream = agent(tools: [new FixedNumberGenerator()])->stream('Generate a number', provider: Lab::OpenResponses);
    $events = [];

    foreach ($stream as $event) {
        $events[] = $event;
    }

    expect(collect($events)->filter(fn(mixed $event): bool => $event instanceof ToolResultEvent)->toList())->toHaveCount(1)
        ->and($stream->text)->toBe('Result is 72019');

    $this->assertHttpSentCount(2);
});

test('custom headers, tool choice, and on-demand Ai::build work for open-responses', function (): void {
    aiHttpFake([
        '*' => aiHttpSequence([
            aiHttpResponse(openResponsesBody([
                ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'FixedNumberGenerator', 'arguments' => '{}', 'status' => 'completed'],
            ])),
            aiHttpResponse(openResponsesText('72019')),
        ]),
    ]);

    $provider = Ai::manager()->build([
        'driver' => 'open-responses',
        'url' => 'http://localhost:9090/v1',
        'key' => 'secret-key',
        'headers' => ['X-Custom-Header' => 'abc123'],
        'models' => ['text' => ['default' => 'on-demand-model']],
    ]);

    $agent = new class implements Agent, HasTools, HasMiddleware {
        use PromptableTrait;

        public function instructions(): string
        {
            return 'You are a helpful assistant.';
        }

        public function tools(): iterable
        {
            return [new FixedNumberGenerator()];
        }

        public function middleware(): array
        {
            return [fn(PendingStep $step, Closure $next) => $next($step->withToolChoice($step->isFirstStep() ? ToolChoice::tool('FixedNumberGenerator') : new ToolChoice(ToolChoice::NONE)))];
        }
    };

    $response = $agent->prompt('Fetch a number.', provider: $provider);

    $recorded = aiHttpRecorded();
    $first = json_decode($recorded[0][0]->body(), true);
    $second = json_decode($recorded[1][0]->body(), true);

    expect($response->text)->toBe('72019')
        ->and($recorded[0][0]->url())->toBe('http://localhost:9090/v1/responses')
        ->and($recorded[0][0]->hasHeader('X-Custom-Header', 'abc123'))->toBeTrue()
        ->and($first['model'])->toBe('on-demand-model')
        ->and($first['tool_choice'])->toBe(['type' => 'function', 'name' => 'FixedNumberGenerator'])
        ->and($second['tool_choice'])->toBe('none');
});
