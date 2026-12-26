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
        if ($value !== null) {
            $_ENV[$key] = $value;
            putenv("{$key}={$value}");
        }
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

test('voyage key reads the VOYAGEAI env name', function (): void {
    $config = loadAiConfigWithEnv([
        'VOYAGEAI_API_KEY' => 'voyageai-key',
        'VOYAGE_AI_API_KEY' => '',
    ]);

    // Blank Cake-name value must not shadow the VOYAGEAI name.
    expect($config['providers']['voyageai']['key'])->toBe('voyageai-key');
});

test('azure store env is exposed in shipped config', function (): void {
    $config = loadAiConfigWithEnv(['AZURE_OPENAI_STORE' => 'false']);

    expect($config['providers']['azure']['store'] ?? null)->toBeFalse();
});

test('boolean env keys are coerced from explicit false strings', function (): void {
    $config = loadAiConfigWithEnv([
        'AI_EMBEDDINGS_CACHE' => 'false',
        'AI_EMBEDDINGS_CACHE_INDIVIDUALLY' => 'false',
        'OPENAI_STORE' => 'false',
        'AI_CONVERSATIONS_GENERATE_TITLE' => 'false',
    ]);

    expect($config['caching']['embeddings']['cache'])->toBeFalse()
        ->and($config['caching']['embeddings']['individually'])->toBeFalse()
        ->and($config['providers']['openai']['store'])->toBeFalse()
        ->and($config['conversations']['generate_title'])->toBeFalse();
});

test('boolean env keys keep their defaults when unset', function (): void {
    $config = loadAiConfigWithEnv([
        'AI_EMBEDDINGS_CACHE' => null,
        'AI_EMBEDDINGS_CACHE_INDIVIDUALLY' => null,
        'OPENAI_STORE' => null,
        'AI_CONVERSATIONS_GENERATE_TITLE' => null,
    ]);

    expect($config['caching']['embeddings']['cache'])->toBeFalse()
        ->and($config['caching']['embeddings']['individually'])->toBeTrue()
        ->and($config['providers']['openai']['store'])->toBeTrue()
        ->and($config['conversations']['generate_title'])->toBeTrue();
});

test('bedrock env values reach the shipped config', function (): void {
    $config = loadAiConfigWithEnv([
        'AWS_ACCESS_KEY_ID' => 'AKIAEXAMPLE',
        'AWS_SECRET_ACCESS_KEY' => 'secret-example',
        'AWS_BEARER_TOKEN_BEDROCK' => 'bearer-example',
        'AWS_SESSION_TOKEN' => 'session-example',
        'AWS_REGION' => 'eu-west-1',
        'AWS_USE_DEFAULT_CREDENTIALS' => 'false',
        'AWS_BEDROCK_ASSUME_ROLE_ARN' => 'arn:aws:iam::123456789012:role/example',
        'AWS_BEDROCK_ASSUME_ROLE_SESSION_NAME' => 'ai-session',
        'AWS_BEDROCK_ASSUME_ROLE_DURATION_SECONDS' => '900',
        'AWS_BEDROCK_ASSUME_ROLE_EXTERNAL_ID' => 'external-example',
    ]);

    expect($config['providers']['bedrock']['access_key_id'])->toBe('AKIAEXAMPLE')
        ->and($config['providers']['bedrock']['secret_access_key'])->toBe('secret-example')
        ->and($config['providers']['bedrock']['key'])->toBe('bearer-example')
        ->and($config['providers']['bedrock']['session_token'])->toBe('session-example')
        ->and($config['providers']['bedrock']['region'])->toBe('eu-west-1')
        ->and($config['providers']['bedrock']['use_default_credential_provider'])->toBeFalse()
        ->and($config['providers']['bedrock']['assume_role'])->toBe([
            'arn' => 'arn:aws:iam::123456789012:role/example',
            'session_name' => 'ai-session',
            'duration_seconds' => '900',
            'external_id' => 'external-example',
        ]);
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

test('shipped config carries no dead queue broadcasting or storage keys', function (): void {
    $config = loadAiConfigWithEnv([]);

    expect($config)->not->toHaveKey('broadcasting')
        ->and($config)->not->toHaveKey('storage')
        ->and($config['queue'])->not->toHaveKey('enabled')
        ->and($config['queue']['connection'])->toBe('ai')
        ->and($config['queue']['queue'])->toBe('ai');
});

test('shipped model defaults match provider fallbacks', function (): void {
    $config = loadAiConfigWithEnv([
        'ANTHROPIC_TEXT_MODEL_CHEAPEST' => null,
        'MISTRAL_TEXT_MODEL_CHEAPEST' => null,
        'OLLAMA_EMBEDDINGS_DIMENSIONS' => null,
        'OPENAI_COMPATIBLE_EMBEDDINGS_DIMENSIONS' => null,
    ]);

    expect($config['providers']['anthropic']['models']['text']['cheapest'])->toBe('claude-haiku-5-5')
        ->and($config['providers']['mistral']['models']['text']['cheapest'])->toBe('mistral-small-2603')
        ->and($config['providers']['ollama']['models']['embeddings']['dimensions'])->toBe(0)
        ->and($config['providers']['openai-compatible']['models']['embeddings']['dimensions'])->toBe(0);
});

test('env example defaults match shipped config defaults', function (): void {
    $contents = (string)file_get_contents(dirname(__DIR__, 2) . DS . 'config' . DS . '.env.example');

    expect($contents)->toMatch('/^AI_QUEUE_CONNECTION=ai$/m')
        ->and($contents)->toMatch('/^OPENROUTER_TEXT_MODEL=anthropic\/claude-sonnet-5\.5$/m')
        ->and($contents)->not->toMatch('/^OPENROUTER_TIMEOUT=/m');
});
