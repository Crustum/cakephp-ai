<?php
declare(strict_types=1);

function loadAiConfigWithEnv(array $env): array
{
    $keys = array_keys($env);
    $previous = [];

    foreach ($keys as $key) {
        $previous[$key] = $_ENV[$key] ?? null;
        unset($_ENV[$key]);
        putenv($key);
    }

    foreach ($env as $key => $value) {
        $_ENV[$key] = $value;
        putenv("{$key}={$value}");
    }

    try {
        $loaded = require dirname(__DIR__, 2) . DS . 'config' . DS . 'ai.php';

        return $loaded['Ai'] ?? $loaded;
    } finally {
        foreach ($keys as $key) {
            if ($previous[$key] === null) {
                unset($_ENV[$key]);
                putenv($key);
            } else {
                $_ENV[$key] = $previous[$key];
                putenv("{$key}={$previous[$key]}");
            }
        }
    }
}

test('voyage key reads the upstream env name', function (): void {
    $config = loadAiConfigWithEnv([
        'VOYAGEAI_API_KEY' => 'upstream-key',
        'VOYAGE_AI_API_KEY' => '',
    ]);

    // Blank Cake-name value must not shadow the upstream name.
    expect($config['providers']['voyageai']['key'])->toBe('upstream-key');
});

test('azure store env is exposed in shipped config', function (): void {
    $config = loadAiConfigWithEnv(['AZURE_OPENAI_STORE' => 'false']);

    expect($config['providers']['azure']['store'] ?? null)->toBeFalse();
});

test('embeddings cache store falls back to CACHE_STORE', function (): void {
    $config = loadAiConfigWithEnv([
        'AI_EMBEDDINGS_CACHE_STORE' => '',
        'CACHE_STORE' => 'my-pool',
    ]);

    expect($config['caching']['embeddings']['store'])->toBe('my-pool');
});

test('shipped config carries no dead provider timeout keys', function (): void {
    $config = loadAiConfigWithEnv([]);

    expect($config['providers']['openrouter'])->not->toHaveKey('timeout')
        ->and($config['providers']['openai'])->not->toHaveKey('timeout');
});

test('env example defaults match shipped config defaults', function (): void {
    $contents = (string)file_get_contents(dirname(__DIR__, 2) . DS . 'config' . DS . '.env.example');

    expect($contents)->toMatch('/^AI_QUEUE_CONNECTION=ai$/m')
        ->and($contents)->toMatch('/^OPENROUTER_TEXT_MODEL=anthropic\/claude-sonnet-5\.5$/m')
        ->and($contents)->not->toMatch('/^OPENROUTER_TIMEOUT=/m');
});
