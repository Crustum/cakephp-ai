<?php
declare(strict_types=1);

use Cake\Core\Configure;
use Crustum\Ai\Attributes\CacheInstructions;
use Crustum\Ai\Attributes\CacheMessages;
use Crustum\Ai\Test\Fixtures\Agents\PromptCacheAgent;
use Crustum\Ai\Test\Support\Http\AiHttpRequest;

beforeEach(function (): void {
    Configure::write('Ai.providers.openrouter.key', 'test-key');

    aiHttpFake(['*' => fakeOpenRouterResponse('Hello')]);
});

test('cache instructions attribute converts the system message to a cached block', function (): void {
    (new #[CacheInstructions] class (withTools: false) extends PromptCacheAgent {
    })->prompt('Hi', provider: 'openrouter');

    aiAssertHttpSent(function (AiHttpRequest $request): bool {
        $body = json_decode($request->body(), true);

        return $body['messages'][0] === [
            'role' => 'system',
            'content' => [[
                'type' => 'text',
                'text' => 'You are a helpful assistant that generates numbers.',
                'cache_control' => ['type' => 'ephemeral'],
            ]],
        ];
    });
});

test('a requested ttl is added to the cache control', function (): void {
    (new #[CacheInstructions('1h')] class (withTools: false) extends PromptCacheAgent {
    })->prompt('Hi', provider: 'openrouter');

    aiAssertHttpSent(function (AiHttpRequest $request): bool {
        $body = json_decode($request->body(), true);

        return $body['messages'][0]['content'][0]['cache_control'] === ['type' => 'ephemeral', 'ttl' => '1h'];
    });
});

test('an agent without the attribute keeps the plain system message', function (): void {
    new PromptCacheAgent(withTools: false)->prompt('Hi', provider: 'openrouter');

    aiAssertHttpSent(function (AiHttpRequest $request): bool {
        $body = json_decode($request->body(), true);

        return $body['messages'][0] === [
            'role' => 'system',
            'content' => 'You are a helpful assistant that generates numbers.',
        ];
    });
});

test('the breakpoint survives provider options that override the messages', function (): void {
    (new #[CacheInstructions] class (withTools: false, options: ['messages' => [['role' => 'system', 'content' => [['type' => 'text', 'text' => 'Static.'], ['type' => 'text', 'text' => 'Overridden.']]], ['role' => 'user', 'content' => 'Hi']]]) extends PromptCacheAgent {
    })->prompt('Hi', provider: 'openrouter');

    aiAssertHttpSent(function (AiHttpRequest $request): bool {
        $body = json_decode($request->body(), true);
        $system = $body['messages'][0]['content'];

        return !isset($system[0]['cache_control'])
            && $system[1]['cache_control'] === ['type' => 'ephemeral'];
    });
});

test('cache messages attribute enables automatic caching', function (): void {
    (new #[CacheInstructions('1h')]
    #[CacheMessages('5m')] class (withTools: false) extends PromptCacheAgent {
    })->prompt('Hi', provider: 'openrouter');

    aiAssertHttpSent(function (AiHttpRequest $request): bool {
        $body = json_decode($request->body(), true);

        return $body['cache_control'] === ['type' => 'ephemeral', 'ttl' => '5m']
            && $body['messages'][0]['content'][0]['cache_control'] === ['type' => 'ephemeral', 'ttl' => '1h'];
    });
});

test('an automatic cache from provider options takes precedence over the messages attribute', function (): void {
    (new #[CacheInstructions('5m')]
    #[CacheMessages('1h')] class (withTools: false, options: ['cache_control' => ['type' => 'ephemeral']]) extends PromptCacheAgent {
    })->prompt('Hi', provider: 'openrouter');

    aiAssertHttpSent(fn(AiHttpRequest $request): bool => json_decode($request->body(), true)['cache_control'] === ['type' => 'ephemeral']);
});

test('a one-hour messages cache requires the instructions cache to use the same ttl', function (): void {
    (new #[CacheInstructions('5m')]
    #[CacheMessages('1h')] class (withTools: false) extends PromptCacheAgent {
    })->prompt('Hi', provider: 'openrouter');
})->throws(InvalidArgumentException::class, 'A one-hour messages cache requires the instructions cache to also use a one-hour TTL.');
