<?php
declare(strict_types=1);

use Crustum\Ai\Enums\Lab;
use Crustum\Ai\Providers\Tools\WebSearch;

test('provider tool closure options survive serialization for queued tools', function (): void {
    $tool = (new WebSearch())->withProviderOptions(
        fn(Lab $provider): ?array => $provider === Lab::Anthropic ? ['cache_control' => ['type' => 'ephemeral']] : null,
    );

    $restored = unserialize(serialize($tool));

    expect($restored)->toBeInstanceOf(WebSearch::class)
        ->and($restored->providerOptions(Lab::Anthropic))->toBe(['cache_control' => ['type' => 'ephemeral']])
        ->and($restored->providerOptions(Lab::OpenAI))->toBe([]);
});
