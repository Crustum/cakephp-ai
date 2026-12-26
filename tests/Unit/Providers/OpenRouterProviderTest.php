<?php
declare(strict_types=1);

use Crustum\Ai\Providers\OpenRouterProvider;

test('default models fall back to literals when configured model arrays have no default', function (): void {
    $provider = new OpenRouterProvider([
        'models' => [
            'text' => ['cheapest' => 'some/cheap-model'],
            'image' => ['dimensions' => 1024],
            'embeddings' => ['dimensions' => 512],
        ],
    ]);

    expect($provider->defaultTextModel())->toBe('anthropic/claude-sonnet-5.5')
        ->and($provider->defaultImageModel())->toBe('google/gemini-3.1-flash-image')
        ->and($provider->defaultAudioModel())->toBe('google/gemini-3.8-flash-lite-tts')
        ->and($provider->defaultTranscriptionModel())->toBe('openai/gpt-transcribe')
        ->and($provider->defaultEmbeddingsModel())->toBe('google/gemini-embedding-001');
});

test('default models accept flat string and nested default config shapes', function (): void {
    $flat = new OpenRouterProvider([
        'models' => [
            'text' => 'flat/text-model',
            'embeddings' => 'flat/embedding-model',
        ],
    ]);

    $nested = new OpenRouterProvider([
        'models' => [
            'text' => ['default' => 'nested/text-model'],
            'embeddings' => ['default' => 'nested/embedding-model'],
        ],
    ]);

    expect($flat->defaultTextModel())->toBe('flat/text-model')
        ->and($flat->defaultEmbeddingsModel())->toBe('flat/embedding-model')
        ->and($nested->defaultTextModel())->toBe('nested/text-model')
        ->and($nested->defaultEmbeddingsModel())->toBe('nested/embedding-model');
});
