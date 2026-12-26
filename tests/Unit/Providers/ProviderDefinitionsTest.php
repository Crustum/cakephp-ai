<?php
declare(strict_types=1);

use Crustum\Ai\Ai;
use Crustum\Ai\Providers\AnthropicProvider;
use Crustum\Ai\Providers\AzureOpenAiProvider;
use Crustum\Ai\Providers\BedrockProvider;
use Crustum\Ai\Providers\CohereProvider;
use Crustum\Ai\Providers\DeepSeekProvider;
use Crustum\Ai\Providers\ElevenLabsProvider;
use Crustum\Ai\Providers\GeminiProvider;
use Crustum\Ai\Providers\GroqProvider;
use Crustum\Ai\Providers\JinaProvider;
use Crustum\Ai\Providers\LaravelCloudProvider;
use Crustum\Ai\Providers\MistralProvider;
use Crustum\Ai\Providers\OllamaProvider;
use Crustum\Ai\Providers\OpenAiCompatibleProvider;
use Crustum\Ai\Providers\OpenAiProvider;
use Crustum\Ai\Providers\OpenResponsesProvider;
use Crustum\Ai\Providers\OpenRouterProvider;
use Crustum\Ai\Providers\TypeSafeProvider;
use Crustum\Ai\Providers\VoyageAiProvider;
use Crustum\Ai\Providers\XaiProvider;

dataset('provider-definitions', [
    'anthropic' => ['anthropic', AnthropicProvider::class, ['FileProvider', 'SupportsCodeExecution', 'SupportsToolSearch', 'SupportsWebFetch', 'SupportsWebSearch', 'TextProvider']],
    'azure' => ['azure', AzureOpenAiProvider::class, ['EmbeddingProvider', 'FileProvider', 'ImageProvider', 'StoreProvider', 'SupportsCodeExecution', 'SupportsFileSearch', 'SupportsToolSearch', 'SupportsWebSearch', 'TextProvider']],
    'bedrock' => ['bedrock', BedrockProvider::class, ['EmbeddingProvider', 'ImageProvider', 'RerankingProvider', 'TextProvider']],
    'cohere' => ['cohere', CohereProvider::class, ['EmbeddingProvider', 'RerankingProvider', 'TextProvider']],
    'deepseek' => ['deepseek', DeepSeekProvider::class, ['TextProvider']],
    'eleven' => ['eleven', ElevenLabsProvider::class, ['AudioProvider', 'TranscriptionProvider']],
    'gemini' => ['gemini', GeminiProvider::class, ['AudioProvider', 'ClassificationProvider', 'EmbeddingProvider', 'FileProvider', 'ImageProvider', 'StoreProvider', 'SupportsCodeExecution', 'SupportsFileSearch', 'SupportsWebFetch', 'SupportsWebSearch', 'TextProvider', 'TranscriptionProvider']],
    'groq' => ['groq', GroqProvider::class, ['SupportsCodeExecution', 'SupportsWebSearch', 'TextProvider', 'TranscriptionProvider']],
    'jina' => ['jina', JinaProvider::class, ['EmbeddingProvider', 'RerankingProvider']],
    'laravel-cloud' => ['laravel-cloud', LaravelCloudProvider::class, ['ClassificationProvider', 'EmbeddingProvider', 'TextProvider']],
    'mistral' => ['mistral', MistralProvider::class, ['AudioProvider', 'EmbeddingProvider', 'TextProvider', 'TranscriptionProvider']],
    'ollama' => ['ollama', OllamaProvider::class, ['EmbeddingProvider', 'TextProvider']],
    'open-responses' => ['open-responses', OpenResponsesProvider::class, ['TextProvider']],
    'openai' => ['openai', OpenAiProvider::class, ['AudioProvider', 'ClassificationProvider', 'EmbeddingProvider', 'FileProvider', 'ImageProvider', 'StoreProvider', 'SupportsCodeExecution', 'SupportsFileSearch', 'SupportsToolSearch', 'SupportsWebSearch', 'TextProvider', 'TranscriptionProvider']],
    'openai-compatible' => ['openai-compatible', OpenAiCompatibleProvider::class, ['ClassificationProvider', 'EmbeddingProvider', 'TextProvider', 'TranscriptionProvider']],
    'openrouter' => ['openrouter', OpenRouterProvider::class, ['AudioProvider', 'ClassificationProvider', 'EmbeddingProvider', 'FileProvider', 'ImageProvider', 'RerankingProvider', 'SupportsWebFetch', 'SupportsWebSearch', 'TextProvider', 'TranscriptionProvider']],
    'typesafe' => ['typesafe', TypeSafeProvider::class, ['ClassificationProvider']],
    'voyageai' => ['voyageai', VoyageAiProvider::class, ['EmbeddingProvider', 'RerankingProvider']],
    'xai' => ['xai', XaiProvider::class, ['ImageProvider', 'SupportsCodeExecution', 'SupportsFileSearch', 'SupportsWebSearch', 'TextProvider']],
]);

test('shipped config resolves the expected provider class and capabilities', function (string $name, string $class, array $capabilities): void {
    $provider = Ai::manager()->provider($name);

    expect($provider)->toBeInstanceOf($class)
        ->and($provider->name())->toBe($name)
        ->and($provider->providerCredentials())->toBeArray();

    $actual = [];

    foreach (class_implements($provider) as $interface) {
        $shortName = substr($interface, strrpos($interface, '\\') + 1);

        if ($shortName !== 'Provider' && (str_ends_with($shortName, 'Provider') || str_starts_with($shortName, 'Supports'))) {
            $actual[] = $shortName;
        }
    }

    sort($actual);
    sort($capabilities);

    expect($actual)->toBe($capabilities);
})->with('provider-definitions');

test('provider credentials expose key values from key and apiKey config', function (string $name, string $class, array $capabilities): void {
    $withKey = new $class(['name' => $name, 'driver' => $name, 'key' => 'secret-key']);
    $withApiKey = new $class(['name' => $name, 'driver' => $name, 'apiKey' => 'legacy-key']);
    $missing = new $class(['name' => $name, 'driver' => $name]);

    expect($withKey->providerCredentials()['key'] ?? null)->toBe('secret-key')
        ->and($withApiKey->providerCredentials()['key'] ?? null)->toBe('legacy-key');

    if ($name === 'bedrock') {
        expect($missing->providerCredentials())->toBe([]);
    } elseif ($name === 'ollama') {
        expect($missing->providerCredentials())->toBe(['key' => '']);
    } else {
        expect($missing->providerCredentials())->toBe(['key' => null]);
    }
})->with('provider-definitions');

test('azure additional configuration defaults and normalization', function (): void {
    $empty = new AzureOpenAiProvider(['name' => 'azure', 'driver' => 'azure']);
    $custom = new AzureOpenAiProvider([
        'name' => 'azure',
        'driver' => 'azure',
        'url' => 'https://example.openai.azure.com/',
        'api_version' => '2024-10-21',
        'store' => false,
        'headers' => ['x-test' => '1'],
    ]);

    expect($empty->additionalConfiguration())->toBe([
        'url' => '',
        'api_version' => '2025-04-01-preview',
        'store' => true,
        'headers' => [],
    ])->and($custom->additionalConfiguration())->toBe([
        'url' => 'https://example.openai.azure.com',
        'api_version' => '2024-10-21',
        'store' => false,
        'headers' => ['x-test' => '1'],
    ]);
});

test('shipped model defaults match provider fallbacks', function (string $name, string $class, array $capabilities): void {
    $shipped = Ai::manager()->provider($name);
    $empty = new $class(['name' => $name, 'driver' => $name]);

    $methods = [
        'defaultTextModel', 'cheapestTextModel', 'smartestTextModel',
        'defaultImageModel', 'defaultAudioModel', 'defaultTranscriptionModel',
        'defaultEmbeddingsModel', 'defaultEmbeddingsDimensions',
        'defaultClassificationModel', 'defaultRerankingModel',
    ];

    $outcome = function (object $provider, string $method): mixed {
        try {
            return $provider->{$method}();
        } catch (Throwable $throwable) {
            return $throwable::class . ': ' . $throwable->getMessage();
        }
    };

    foreach ($methods as $method) {
        if (!method_exists($shipped, $method)) {
            continue;
        }

        if ($name === 'azure' && in_array($method, ['cheapestTextModel', 'smartestTextModel'], true)) {
            continue;
        }

        expect($outcome($shipped, $method))->toBe($outcome($empty, $method), $method);
    }
})->with('provider-definitions');
