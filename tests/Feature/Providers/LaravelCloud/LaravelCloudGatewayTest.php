<?php
declare(strict_types=1);

use Cake\Core\Configure;
use Cake\Http\Client\Exception\ClientException;
use Crustum\Ai\Ai;
use Crustum\Ai\Approvals\Decisions;
use Crustum\Ai\Classification;
use Crustum\Ai\Classification\Boolean;
use Crustum\Ai\Classification\Choice;
use Crustum\Ai\Classification\Score;
use Crustum\Ai\Embeddings;
use Crustum\Ai\Enums\Lab;
use Crustum\Ai\Exception\InsufficientCreditsException;
use Crustum\Ai\Exception\InvalidApiKeyException;
use Crustum\Ai\Exception\ProviderOverloadedException;
use Crustum\Ai\Exception\RateLimitedException;
use Crustum\Ai\Files\Document;
use Crustum\Ai\Files\Image;
use Crustum\Ai\Messages\AssistantMessage;
use Crustum\Ai\Messages\UserMessage;
use Crustum\Ai\Providers\LaravelCloudProvider;
use Crustum\Ai\Responses\AgentResponse;
use Crustum\Ai\Storage\DatabaseConversationStore;
use Crustum\Ai\Streaming\Event\StreamEnd;
use Crustum\Ai\Streaming\Event\StreamStart;
use Crustum\Ai\Test\Fixtures\Agents\LabProviderOptionsAgent;
use Crustum\Ai\Test\Fixtures\Agents\MultiStepToolAgent;
use Crustum\Ai\Test\Fixtures\Agents\RememberingApprovableAgent;
use Crustum\Ai\Test\Support\Database\ConversationFixtures;
use Crustum\Ai\Test\Support\Http\AiHttpRequest;

beforeEach(function (): void {
    Configure::write('Ai.providers.laravel-cloud', [
        'className' => LaravelCloudProvider::class,
        'driver' => 'laravel-cloud',
        'key' => 'cloud-key',
        'url' => 'https://gateway.laravel.cloud',
    ]);
    Configure::write('Ai.conversations.generate_title', false);
    Configure::write('Ai.conversations.connection', 'test');
    Configure::write('Ai.conversations.tables.conversations', 'agent_conversations');
    Configure::write('Ai.conversations.tables.messages', 'agent_conversation_messages');

    Ai::manager()->setConversationStore(new DatabaseConversationStore());
});

function cloudAnthropicResponse(string $text = 'Hello from Claude', string $model = 'arn:aws:bedrock:us-east-1::inference-profile/claude'): array
{
    return [
        'id' => 'msg_1',
        'type' => 'message',
        'role' => 'assistant',
        'model' => $model,
        'content' => [['type' => 'text', 'text' => $text]],
        'stop_reason' => 'end_turn',
        'usage' => ['input_tokens' => 4, 'output_tokens' => 2],
    ];
}

function cloudResponsesResponse(string $text = 'Hello from GPT', string $model = 'openai/gpt-5-4'): array
{
    return [
        'id' => 'resp_1',
        'status' => 'completed',
        'model' => $model,
        'output' => [[
            'type' => 'message',
            'id' => 'msg_1',
            'role' => 'assistant',
            'status' => 'completed',
            'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]],
        ]],
        'usage' => ['input_tokens' => 4, 'output_tokens' => 2],
    ];
}

function cloudSse(array $events): string
{
    return implode('', array_map(fn(array $event): string => 'data: ' . json_encode($event) . "\n\n", $events));
}

function cloudBody(AiHttpRequest $request): array
{
    return json_decode($request->body(), true);
}

test('the laravel-cloud provider is configured with Claude defaults', function (): void {
    $config = require __DIR__ . '/../../../../config/ai.php';

    expect($config['Ai']['providers']['laravel-cloud'])->toMatchArray(['className' => LaravelCloudProvider::class]);

    $provider = Ai::manager()->textProvider('laravel-cloud');

    expect($provider)->toBeInstanceOf(LaravelCloudProvider::class)
        ->and($provider->defaultTextModel())->toBe('anthropic/claude-sonnet-5-5')
        ->and($provider->cheapestTextModel())->toBe('anthropic/claude-haiku-5-5')
        ->and($provider->smartestTextModel())->toBe('anthropic/claude-opus-5-5');
});

test('the default models can be overridden', function (): void {
    Configure::write('Ai.providers.laravel-cloud.models.text', ['default' => 'openai/gpt-5-4', 'cheapest' => 'openai/gpt-oss-120b']);

    $provider = Ai::manager()->textProvider('laravel-cloud');

    expect($provider->defaultTextModel())->toBe('openai/gpt-5-4')
        ->and($provider->cheapestTextModel())->toBe('openai/gpt-oss-120b')
        ->and($provider->smartestTextModel())->toBe('anthropic/claude-opus-5-5');
});

test('Claude models are sent unprefixed to the Anthropic endpoint with bearer auth', function (string $model): void {
    aiHttpFake(['*' => aiHttpResponse(cloudAnthropicResponse())]);

    $response = agent()->prompt('Hello', provider: 'laravel-cloud', model: $model);

    expect($response->text)->toBe('Hello from Claude')
        ->and($response->meta->provider)->toBe('laravel-cloud')
        ->and($response->meta->model)->toBe($model);

    aiAssertHttpSent(fn(AiHttpRequest $request): bool => $request->url() === 'https://gateway.laravel.cloud/v1/anthropic/v1/messages'
        && $request->hasHeader('Authorization', 'Bearer cloud-key')
        && $request->hasHeader('anthropic-version', '2023-06-01')
        && !$request->hasHeader('anthropic-beta')
        && !$request->hasHeader('x-api-key')
        && cloudBody($request)['model'] === 'claude-opus-5-5');
})->with(['anthropic/claude-opus-5-5', 'claude-opus-5-5']);

test('the anthropic version and beta headers can be configured', function (): void {
    Configure::write('Ai.providers.laravel-cloud.version', '2024-01-01');
    Configure::write('Ai.providers.laravel-cloud.anthropic_beta', 'web-fetch-2025-09-10');

    aiHttpFake(['*' => aiHttpResponse(cloudAnthropicResponse())]);

    agent()->prompt('Hello', provider: 'laravel-cloud', model: 'anthropic/claude-haiku-4-5');

    aiAssertHttpSent(fn(AiHttpRequest $request): bool => $request->hasHeader('anthropic-version', '2024-01-01')
        && $request->hasHeader('anthropic-beta', 'web-fetch-2025-09-10'));
});

test('every other model is sent statelessly to the Open Responses endpoint', function (string $model): void {
    aiHttpFake(['*' => aiHttpResponse(cloudResponsesResponse(model: $model))]);

    $response = agent()->prompt('Hello', provider: 'laravel-cloud', model: $model);

    expect($response->text)->toBe('Hello from GPT')
        ->and($response->meta->model)->toBe($model);

    aiAssertHttpSent(fn(AiHttpRequest $request): bool => $request->url() === 'https://gateway.laravel.cloud/v1/openai/v1/responses'
        && $request->hasHeader('Authorization', 'Bearer cloud-key')
        && cloudBody($request)['model'] === $model
        && cloudBody($request)['store'] === false
        && !isset(cloudBody($request)['include']));
})->with(['openai/gpt-5-4', 'openai/gpt-oss-120b', 'deepseek/deepseek-v3-2', 'mistral/mistral-large-3']);

test('the store option cannot make the Open Responses route stateful', function (): void {
    Configure::write('Ai.providers.laravel-cloud.store', true);

    aiHttpFake(['*' => aiHttpSequence([
        aiHttpResponse([...cloudResponsesResponse(), 'id' => 'resp_tool', 'output' => [[
            'type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'FixedNumberGenerator', 'arguments' => '{}', 'status' => 'completed',
        ]]]),
        aiHttpResponse(cloudResponsesResponse('The number is 42')),
    ])]);

    $response = (new MultiStepToolAgent())->prompt('Number?', provider: 'laravel-cloud', model: 'openai/gpt-5-4');

    expect($response->text)->toBe('The number is 42');

    $requests = collect(aiHttpRecorded())->map(fn(array $pair): array => cloudBody($pair[0]))->toList();

    expect($requests)->toHaveCount(2)
        ->and($requests[1])->not->toHaveKey('previous_response_id')
        ->and($requests[1]['store'])->toBeFalse()
        ->and(collect($requests[1]['input'])->map(fn($item) => $item['type'] ?? null)->filter()->values()->toList())
        ->toBe(['message', 'message', 'function_call', 'function_call_output']);
});

test('the configured url is normalized to the gateway root', function (string $url): void {
    Configure::write('Ai.providers.laravel-cloud.url', $url);

    aiHttpFake([
        '*/v1/anthropic/v1/messages' => aiHttpResponse(cloudAnthropicResponse()),
        '*/v1/openai/v1/responses' => aiHttpResponse(cloudResponsesResponse()),
    ]);

    agent()->prompt('Hello', provider: 'laravel-cloud', model: 'anthropic/claude-sonnet-5');
    agent()->prompt('Hello', provider: 'laravel-cloud', model: 'openai/gpt-5-4');

    $urls = collect(aiHttpRecorded())->map(fn(array $pair): string => $pair[0]->url())->toList();

    expect($urls)->toBe([
        'https://gw.example.test/v1/anthropic/v1/messages',
        'https://gw.example.test/v1/openai/v1/responses',
    ]);
})->with([
    'root' => ['https://gw.example.test'],
    'trailing slash' => ['https://gw.example.test/'],
    'anthropic v1' => ['https://gw.example.test/v1/anthropic/v1'],
    'anthropic' => ['https://gw.example.test/v1/anthropic/'],
    'openai v1' => ['https://gw.example.test/v1/openai/v1/'],
    'openai' => ['https://gw.example.test/v1/openai'],
]);

test('each route merges its own lab options with the laravel-cloud options', function (): void {
    aiHttpFake([
        '*/v1/anthropic/v1/messages' => aiHttpResponse(cloudAnthropicResponse()),
        '*/v1/openai/v1/responses' => aiHttpResponse(cloudResponsesResponse()),
    ]);

    $agent = new LabProviderOptionsAgent([
        'anthropic' => ['top_k' => 5, 'metadata' => ['user_id' => 'anthropic']],
        'open-responses' => ['top_logprobs' => 2, 'metadata' => ['user_id' => 'open-responses']],
        'laravel-cloud' => ['metadata' => ['user_id' => 'laravel-cloud']],
    ]);

    $agent->prompt('Hello', provider: 'laravel-cloud', model: 'anthropic/claude-sonnet-5');
    $agent->prompt('Hello', provider: 'laravel-cloud', model: 'openai/gpt-5-4');

    [$anthropic, $responses] = collect(aiHttpRecorded())->map(fn(array $pair): array => cloudBody($pair[0]))->toList();

    expect($anthropic['top_k'])->toBe(5)
        ->and($anthropic)->not->toHaveKey('top_logprobs')
        ->and($anthropic['metadata'])->toBe(['user_id' => 'laravel-cloud'])
        ->and($responses['top_logprobs'])->toBe(2)
        ->and($responses)->not->toHaveKey('top_k')
        ->and($responses['metadata'])->toBe(['user_id' => 'laravel-cloud']);
});

test('provider file IDs are rejected on both routes', function (string $model, object $attachment): void {
    aiHttpFake([]);

    expect(fn(): AgentResponse => agent()->prompt('Read this', [$attachment], provider: 'laravel-cloud', model: $model))
        ->toThrow(InvalidArgumentException::class, 'does not support provider file IDs');

    aiAssertHttpNothingSent();
})->with([
    'anthropic image' => fn(): array => ['anthropic/claude-sonnet-5', Image::fromId('file_1')],
    'anthropic document' => fn(): array => ['anthropic/claude-sonnet-5', Document::fromId('file_1')],
    'responses image' => fn(): array => ['openai/gpt-5-4', Image::fromId('file_1')],
    'responses document' => fn(): array => ['openai/gpt-5-4', Document::fromId('file_1')],
]);

test('remote file URLs are rejected on both routes', function (string $model, object $attachment): void {
    aiHttpFake([]);

    expect(fn(): AgentResponse => agent()->prompt('Read this', [$attachment], provider: 'laravel-cloud', model: $model))
        ->toThrow(InvalidArgumentException::class, 'does not support remote file URLs');

    aiAssertHttpNothingSent();
})->with([
    'anthropic image' => fn(): array => ['anthropic/claude-sonnet-5', Image::fromUrl('https://files.example.com/logo.png')],
    'anthropic document' => fn(): array => ['anthropic/claude-sonnet-5', Document::fromUrl('https://files.example.com/report.pdf')],
    'responses image' => fn(): array => ['openai/gpt-5-4', Image::fromUrl('https://files.example.com/logo.png')],
    'responses document' => fn(): array => ['openai/gpt-5-4', Document::fromUrl('https://files.example.com/report.pdf')],
]);

test('a Claude turn paused for approval is replayed generically when resumed on the Open Responses route', function (): void {
    aiHttpFake([
        '*/v1/anthropic/v1/messages' => aiHttpResponse([
            'id' => 'msg_1',
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-sonnet-5',
            'content' => [
                ['type' => 'thinking', 'thinking' => 'Hmm', 'signature' => 'sig'],
                ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'ApprovableNumberGenerator', 'input' => (object)[]],
            ],
            'stop_reason' => 'tool_use',
            'usage' => ['input_tokens' => 4, 'output_tokens' => 2],
        ]),
        '*/v1/openai/v1/responses' => aiHttpResponse(cloudResponsesResponse('The number is 72019.')),
    ]);

    $user = (object)['id' => ConversationFixtures::PARTICIPANT];

    $paused = (new RememberingApprovableAgent())->forUser($user)
        ->prompt('Generate a number', provider: 'laravel-cloud', model: 'anthropic/claude-sonnet-5');

    expect($paused->hasPendingApprovals())->toBeTrue();

    $resumed = (new RememberingApprovableAgent())->continue($paused->conversationId, $user)
        ->prompt(Decisions::from([$paused->pendingApprovals->first()->id => true]), provider: 'laravel-cloud', model: 'openai/gpt-5-4');

    expect($resumed->text)->toBe('The number is 72019.');

    aiAssertHttpSent(function (AiHttpRequest $request): bool {
        if (!str_ends_with($request->url(), '/v1/openai/v1/responses')) {
            return false;
        }

        $types = array_column(cloudBody($request)['input'], 'type');

        return in_array('function_call', $types, true)
            && in_array('function_call_output', $types, true)
            && !in_array('thinking', $types, true)
            && !in_array('tool_use', $types, true);
    });
});

test('an Open Responses turn paused for approval is replayed generically when resumed on the Anthropic route', function (): void {
    aiHttpFake([
        '*/v1/openai/v1/responses' => aiHttpResponse([
            'id' => 'resp_1',
            'status' => 'completed',
            'model' => 'openai/gpt-5-4',
            'output' => [
                ['type' => 'reasoning', 'id' => 'rs_1', 'summary' => []],
                ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'ApprovableNumberGenerator', 'arguments' => '{}', 'status' => 'completed'],
            ],
            'usage' => ['input_tokens' => 4, 'output_tokens' => 2],
        ]),
        '*/v1/anthropic/v1/messages' => aiHttpResponse(cloudAnthropicResponse('The number is 72019.')),
    ]);

    $user = (object)['id' => ConversationFixtures::PARTICIPANT];

    $paused = (new RememberingApprovableAgent())->forUser($user)
        ->prompt('Generate a number', provider: 'laravel-cloud', model: 'openai/gpt-5-4');

    expect($paused->hasPendingApprovals())->toBeTrue();

    $resumed = (new RememberingApprovableAgent())->continue($paused->conversationId, $user)
        ->prompt(Decisions::from([$paused->pendingApprovals->first()->id => true]), provider: 'laravel-cloud', model: 'anthropic/claude-sonnet-5');

    expect($resumed->text)->toBe('The number is 72019.');

    aiAssertHttpSent(function (AiHttpRequest $request): bool {
        if (!str_ends_with($request->url(), '/v1/anthropic/v1/messages')) {
            return false;
        }

        $types = collect(cloudBody($request)['messages'])
            ->unfold(fn(array $message): array => is_array($message['content'] ?? null) ? array_column($message['content'], 'type') : [])
            ->toList();

        return in_array('tool_use', $types, true)
            && in_array('tool_result', $types, true)
            && !in_array('reasoning', $types, true)
            && !in_array('function_call', $types, true);
    });
});

test('matching history is replayed verbatim on each route', function (): void {
    aiHttpFake([
        '*/v1/anthropic/v1/messages' => aiHttpResponse(cloudAnthropicResponse()),
        '*/v1/openai/v1/responses' => aiHttpResponse(cloudResponsesResponse()),
    ]);

    $thinking = ['type' => 'thinking', 'thinking' => 'Hmm', 'signature' => 'sig'];
    $reasoning = ['type' => 'reasoning', 'id' => 'rs_1', 'summary' => [], 'encrypted_content' => 'enc'];

    agent(messages: [new UserMessage('Hi'), new AssistantMessage('A', replayBlocks: [$thinking, ['type' => 'text', 'text' => 'A']])])
        ->prompt('Again', provider: 'laravel-cloud', model: 'anthropic/claude-sonnet-5');
    agent(messages: [new UserMessage('Hi'), new AssistantMessage('B', replayBlocks: [$reasoning, ['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'B']]]])])
        ->prompt('Again', provider: 'laravel-cloud', model: 'openai/gpt-5-4');

    [$anthropic, $responses] = collect(aiHttpRecorded())->map(fn(array $pair): array => cloudBody($pair[0]))->toList();

    expect($anthropic['messages'][1]['content'][0])->toBe($thinking)
        ->and($responses['input'][1])->toBe($reasoning);
});

test('streamed Claude responses report the requested catalog model', function (): void {
    aiHttpFake(['*' => aiHttpResponse(
        cloudSse([
            ['type' => 'message_start', 'message' => ['id' => 'msg_1', 'model' => 'us.anthropic.claude-opus-5-5-v1:0', 'role' => 'assistant', 'content' => [], 'usage' => ['input_tokens' => 3, 'output_tokens' => 0]]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Streamed']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 1]],
            ['type' => 'message_stop'],
        ]),
        200,
        ['Content-Type' => 'text/event-stream'],
    )]);

    $stream = agent()->stream('Hello', provider: 'laravel-cloud', model: 'anthropic/claude-opus-5-5');

    foreach ($stream as $event) {
    }

    expect($stream->text)->toBe('Streamed')
        ->and(collect($stream->events)->filter(fn($event): bool => $event instanceof StreamStart)->first()?->model)->toBe('anthropic/claude-opus-5-5')
        ->and(collect($stream->events)->filter(fn($event): bool => $event instanceof StreamEnd)->last()?->steps->last()?->meta->model)->toBe('anthropic/claude-opus-5-5');

    aiAssertHttpSent(fn(AiHttpRequest $request): bool => str_ends_with($request->url(), '/v1/anthropic/v1/messages'));
});

test('gateway errors map to typed exceptions', function (int $status, array $body, array $headers, string $exception, int $requests): void {
    aiHttpFake(['*' => aiHttpResponse($body, $status, $headers)]);

    expect(fn(): AgentResponse => agent()->prompt('Hello', provider: 'laravel-cloud', model: 'anthropic/claude-sonnet-5'))
        ->toThrow($exception);

    aiAssertHttpSentCount($requests);
})->with([
    'unauthorized' => [401, ['error' => ['code' => 'unauthorized']], [], InvalidApiKeyException::class, 1],
    'organization disabled' => [403, ['error' => ['code' => 'organization_disabled']], [], InvalidApiKeyException::class, 1],
    'network not allowed' => [403, ['error' => ['code' => 'network_not_allowed']], [], InvalidApiKeyException::class, 1],
    'failed auth lockout' => [429, ['error' => ['code' => 'rate_limited']], [], InvalidApiKeyException::class, 1],
    'key rate limited' => [429, ['error' => ['code' => 'rate_limited']], ['Retry-After' => '60'], RateLimitedException::class, 1],
    'upstream throttled' => [429, ['error' => ['code' => 'throttled']], ['Retry-After' => '1'], RateLimitedException::class, 2],
    'internal error' => [500, ['error' => ['code' => 'upstream_error']], ['Retry-After' => '1'], ProviderOverloadedException::class, 2],
    'overloaded' => [529, ['error' => ['code' => 'overloaded']], ['Retry-After' => '1'], ProviderOverloadedException::class, 2],
]);

test('the Open Responses route uses the same error handling', function (): void {
    aiHttpFake(['*' => aiHttpResponse(['error' => ['code' => 'rate_limited']], 429)]);

    expect(fn(): AgentResponse => agent()->prompt('Hello', provider: 'laravel-cloud', model: 'openai/gpt-5-4'))
        ->toThrow(InvalidApiKeyException::class);

    aiAssertHttpSentCount(1);
});

test('streamed error responses report the failure status and provider message on both routes', function (string $model, int $status): void {
    aiHttpFake(['*' => aiHttpResponse(['error' => ['message' => 'Gateway refused the request.']], $status)]);

    try {
        iterator_to_array(agent()->stream('Hello', provider: 'laravel-cloud', model: $model), false);
        $this->fail('Expected ClientException to be thrown.');
    } catch (ClientException $exception) {
        expect($exception->getCode())->toBe($status)
            ->and($exception->getMessage())->toBe('Gateway refused the request.');
    }
})->with([
    'anthropic route' => ['claude-nonexistent-9', 404],
    'responses route' => ['mistral/magistral-small-2509', 400],
]);

test('embeddings are sent to the gateway embeddings endpoint with Nova at 1024 dimensions by default and returned in input order', function (): void {
    aiHttpFake(['*' => aiHttpResponse([
        'object' => 'list',
        'model' => 'amazon/nova-2-multimodal-embeddings',
        'data' => [
            ['object' => 'embedding', 'index' => 1, 'embedding' => [0.3, 0.4]],
            ['object' => 'embedding', 'index' => 0, 'embedding' => [0.1, 0.2]],
        ],
        'usage' => ['prompt_tokens' => 4, 'total_tokens' => 4],
    ])]);

    $response = Embeddings::for(['Hello', 'World'])->generate(provider: 'laravel-cloud');

    aiAssertHttpSent(fn(AiHttpRequest $request): bool => $request->url() === 'https://gateway.laravel.cloud/v1/openai/v1/embeddings'
        && $request->hasHeader('Authorization', 'Bearer cloud-key')
        && cloudBody($request) === ['model' => 'amazon/nova-2-multimodal-embeddings', 'input' => ['Hello', 'World'], 'dimensions' => 1024]);

    expect($response->embeddings)->toBe([[0.1, 0.2], [0.3, 0.4]])
        ->and($response->usage->inputTokens)->toBe(4)
        ->and($response->meta->provider)->toBe('laravel-cloud');
});

test('classification is sent to the Clef endpoint at the gateway root in the Cloudflare wire format', function (): void {
    Configure::write('Ai.providers.laravel-cloud.url', 'https://gateway.laravel.cloud/v1/openai/v1');

    aiHttpFake(['*' => aiHttpResponse([
        'model' => 'cloudflare/clef-2',
        'answers' => [
            'urgent' => ['type' => 'noul', 'noul' => 0.9943],
            'team' => ['type' => 'choice', 'choice' => 'technical', 'probabilities' => ['billing' => 0.0346, 'technical' => 0.9654], 'confidence' => 0.8664],
            'severity' => ['type' => 'score', 'score' => 2.9464, 'legend' => ['0' => 'None', '1' => 'Minor', '2' => 'Major', '3' => 'Critical'], 'probabilities' => ['0' => 0.0011, '1' => 0.0014, '2' => 0.0475, '3' => 0.95], 'confidence' => 0.873],
        ],
        'usage' => ['input_tokens' => 303, 'output_tokens' => 0],
    ])]);

    $response = Classification::of('Checkout failing for everyone for an hour.')
        ->questions([
            'urgent' => new Boolean('Is this urgent?'),
            'team' => new Choice('Which team?', ['billing' => 'Payments', 'technical' => 'Outages']),
            'severity' => new Score('How severe?', ['None', 'Minor', 'Major', 'Critical']),
        ])->classify(provider: 'laravel-cloud');

    aiAssertHttpSent(fn(AiHttpRequest $request): bool => $request->url() === 'https://gateway.laravel.cloud/v1/cloudflare/v1/evaluate'
        && $request->hasHeader('Authorization', 'Bearer cloud-key')
        && cloudBody($request) === [
            'model' => 'cloudflare/clef-2',
            'state' => 'Checkout failing for everyone for an hour.',
            'questions' => [
                'urgent' => ['type' => 'noul', 'instructions' => 'Is this urgent?'],
                'team' => ['type' => 'choice', 'instructions' => 'Which team?', 'criteria' => ['billing' => 'Payments', 'technical' => 'Outages']],
                'severity' => ['type' => 'score', 'instructions' => 'How severe?', 'criteria' => ['None', 'Minor', 'Major', 'Critical']],
            ],
        ]);

    expect($response['urgent']->probability)->toBe(0.9943)
        ->and($response['team']->choice)->toBe('technical')
        ->and($response['severity']->score)->toBe(2.9464)
        ->and($response['severity']->probabilities[3])->toBe(0.95)
        ->and($response->usage->inputTokens)->toBe(303)
        ->and($response->meta->model)->toBe('cloudflare/clef-2');
});

test('classification images are sent inline with their options and named images are labelled by position in the state', function (string|array $state, array $expected): void {
    aiHttpFake(['*' => aiHttpResponse(['model' => 'cloudflare/clef-2', 'answers' => [], 'usage' => ['input_tokens' => 1, 'output_tokens' => 0]])]);

    $red = file_get_contents(__DIR__ . '/../../../Fixtures/Images/red.png');
    $blue = file_get_contents(__DIR__ . '/../../../Fixtures/Images/blue.jpg');

    Classification::of($state, [
        Image::fromPath(__DIR__ . '/../../../Fixtures/Images/red.png')->withProviderOptions(fn(Lab|string $provider): array => $provider === Lab::LaravelCloud ? ['detail' => 'high'] : []),
        'back' => Image::fromPath(__DIR__ . '/../../../Fixtures/Images/blue.jpg'),
    ])->question('color', new Boolean('Is the back blue?'))->classify(provider: 'laravel-cloud');

    aiAssertHttpSent(fn(AiHttpRequest $request): bool => cloudBody($request)['state'] === $expected
        && cloudBody($request)['images'] === [
            ['detail' => 'high', 'content_type' => 'image/png', 'base64' => base64_encode($red)],
            ['content_type' => 'image/jpeg', 'base64' => base64_encode($blue)],
        ]);
})->with([
    'text state' => ['Product photos.', ['Product photos.', 'Image 2: back']],
    'list state' => [['Product photos.', 'Uploaded today.'], ['Product photos.', 'Uploaded today.', 'Image 2: back']],
    'structured state' => [['order' => 42], [['order' => 42], 'Image 2: back']],
]);

test('embeddings and classification use the gateway error handling', function (string $operation, int $status, array $body, array $headers, string $exception, int $requests): void {
    aiHttpFake(['*' => aiHttpResponse($body, $status, $headers)]);

    expect(fn(): mixed => $operation === 'embeddings'
        ? Embeddings::for(['Hi'])->generate(provider: 'laravel-cloud')
        : Classification::of('Hi')->question('a', new Boolean('Is it?'))->classify(provider: 'laravel-cloud'))
        ->toThrow($exception);

    aiAssertHttpSentCount($requests);
})->with(['embeddings', 'classification'])->with([
    'failed auth lockout' => [429, ['error' => ['code' => 'rate_limited']], [], InvalidApiKeyException::class, 1],
    'internal error' => [500, ['error' => ['code' => 'upstream_error']], ['Retry-After' => '1'], ProviderOverloadedException::class, 2],
    'out of credits' => [402, ['error' => ['code' => 'payment_required']], [], InsufficientCreditsException::class, 1],
]);
