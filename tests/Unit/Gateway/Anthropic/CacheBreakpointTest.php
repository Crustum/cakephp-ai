<?php
declare(strict_types=1);

use Crustum\Ai\Gateway\Anthropic\Trait\BuildsTextRequestsTrait;

function cacheBreakpointStamper(): object
{
    return new class {
        use BuildsTextRequestsTrait;

        /** @param array<int, array<string, mixed>> $messages */
        public function stamp(array &$messages, array $cacheControl): void
        {
            $this->stampConversationCacheBreakpoint($messages, $cacheControl);
        }
    };
}

test('cache breakpoint skips trailing thinking blocks', function (): void {
    $stamper = cacheBreakpointStamper();
    $messages = [[
        'role' => 'assistant',
        'content' => [
            ['type' => 'text', 'text' => 'Working on it'],
            ['type' => 'thinking', 'thinking' => 'hmm', 'signature' => 'sig-1'],
        ],
    ]];

    $stamper->stamp($messages, ['type' => 'ephemeral']);

    expect($messages[0]['content'][0]['cache_control'] ?? null)->toBe(['type' => 'ephemeral'])
        ->and(isset($messages[0]['content'][1]['cache_control']))->toBeFalse();
});

test('cache breakpoint falls back to an earlier message when the last has no cacheable block', function (): void {
    $stamper = cacheBreakpointStamper();
    $messages = [
        ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Hi']]],
        ['role' => 'assistant', 'content' => [['type' => 'thinking', 'thinking' => 'hmm', 'signature' => 'sig-1']]],
    ];

    $stamper->stamp($messages, ['type' => 'ephemeral']);

    expect($messages[0]['content'][0]['cache_control'] ?? null)->toBe(['type' => 'ephemeral'])
        ->and(isset($messages[1]['content'][0]['cache_control']))->toBeFalse();
});

test('cache breakpoint does not overwrite an existing cache_control', function (): void {
    $stamper = cacheBreakpointStamper();
    $existing = ['type' => 'ephemeral', 'ttl' => '1h'];
    $messages = [[
        'role' => 'user',
        'content' => [
            ['type' => 'text', 'text' => 'Earlier'],
            ['type' => 'text', 'text' => 'Latest', 'cache_control' => $existing],
        ],
    ]];

    $stamper->stamp($messages, ['type' => 'ephemeral']);

    expect($messages[0]['content'][1]['cache_control'])->toBe($existing)
        ->and($messages[0]['content'][0]['cache_control'] ?? null)->toBe(['type' => 'ephemeral']);
});

test('cache breakpoint is a no-op when no block can carry it', function (): void {
    $stamper = cacheBreakpointStamper();
    $messages = [[
        'role' => 'assistant',
        'content' => [['type' => 'thinking', 'thinking' => 'hmm', 'signature' => 'sig-1']],
    ]];

    $stamper->stamp($messages, ['type' => 'ephemeral']);

    expect($messages[0]['content'][0])->not->toHaveKey('cache_control');
});
