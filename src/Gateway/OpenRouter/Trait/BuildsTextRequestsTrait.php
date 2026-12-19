<?php
declare(strict_types=1);

namespace Crustum\Ai\Gateway\OpenRouter\Trait;

use Cake\Utility\Hash;
use Crustum\Ai\Attributes\CacheInstructions;
use Crustum\Ai\Attributes\CacheMessages;
use Crustum\Ai\Attributes\Strict;
use Crustum\Ai\Contracts\Providers\Provider;
use Crustum\Ai\Gateway\StepContext;
use Crustum\Ai\Gateway\TextGenerationOptions;
use Crustum\Ai\Support\ObjectSchema;
use Crustum\Ai\Support\ToolChoice;
use Crustum\Ai\Utility\Value;
use InvalidArgumentException;

/**
 * Builds OpenRouter text generation request bodies.
 */
trait BuildsTextRequestsTrait
{
    /**
     * Build the request body for the current text generation step.
     *
     * @param \Crustum\Ai\Contracts\Providers\Provider $provider Provider instance
     * @param string $model Model name
     * @param string|null $instructions System instructions
     * @param array<int, mixed> $messages Conversation messages
     * @param array<int, mixed> $tools Available tools
     * @param array<string, mixed>|null $schema Structured output schema
     * @param \Crustum\Ai\Gateway\TextGenerationOptions|null $options Generation options
     * @param \Crustum\Ai\Gateway\StepContext $stepContext Step context
     * @return array<string, mixed>
     */
    protected function buildStepBody(
        Provider $provider,
        string $model,
        ?string $instructions,
        array $messages,
        array $tools,
        ?array $schema,
        ?TextGenerationOptions $options,
        StepContext $stepContext,
    ): array {
        return $this->buildTextRequestBody($provider, $model, $instructions, $messages, $tools, $schema, $options);
    }

    /**
     * Build the request body for the Chat Completions API.
     *
     * @param \Crustum\Ai\Contracts\Providers\Provider $provider Provider instance
     * @param string $model Model name
     * @param string|null $instructions System instructions
     * @param array<int, mixed> $messages Conversation messages
     * @param array<int, mixed> $tools Available tools
     * @param array<string, mixed>|null $schema Structured output schema
     * @param \Crustum\Ai\Gateway\TextGenerationOptions|null $options Generation options
     * @return array<string, mixed>
     */
    protected function buildTextRequestBody(
        Provider $provider,
        string $model,
        ?string $instructions,
        array $messages,
        array $tools,
        ?array $schema,
        ?TextGenerationOptions $options,
    ): array {
        $body = [
            'model' => $model,
            'messages' => $this->mapMessagesToChat($messages, $instructions),
        ];

        if (Value::filled($tools)) {
            $mappedTools = $this->mapTools($tools, $provider);

            if (Value::filled($mappedTools)) {
                $body['tool_choice'] = $options?->toolChoice instanceof ToolChoice
                    ? $this->mapToolChoice($options->toolChoice)
                    : 'auto';
                $body['tools'] = $mappedTools;
            }
        }

        if (Value::filled($schema)) {
            $body['response_format'] = $this->buildResponseFormat($schema, Strict::isAppliedTo($options?->agent));
        }

        if ($options?->maxTokens !== null) {
            $body['max_tokens'] = $options->maxTokens;
        }

        $body = array_merge($body, array_filter([
            'temperature' => $options?->temperature,
            'top_p' => $options?->topP,
        ], static fn(mixed $value): bool => $value !== null));

        $providerOptions = $options?->providerOptions($provider->driver());

        if (Value::filled($providerOptions)) {
            $body = array_merge($body, $providerOptions);
        }

        return $this->applyPromptCacheBreakpoints($body, $options);
    }

    /**
     * Stamp the requested cache breakpoints onto the final request body.
     *
     * @param array<string, mixed> $body Request body
     * @param \Crustum\Ai\Gateway\TextGenerationOptions|null $options Generation options
     * @return array<string, mixed>
     */
    protected function applyPromptCacheBreakpoints(array $body, ?TextGenerationOptions $options): array
    {
        $this->ensureValidPromptCacheOrder($body, $options);

        $cacheMessages = $this->messagesCache($body, $options);

        if ($cacheMessages instanceof CacheMessages) {
            $body['cache_control'] = $this->cacheControl($cacheMessages->ttl);
        }

        if (
            !$options?->cacheInstructions instanceof CacheInstructions
            || ($body['messages'][0]['role'] ?? null) !== 'system'
        ) {
            return $body;
        }

        $content = $body['messages'][0]['content'];

        $content = is_string($content)
            ? [['type' => 'text', 'text' => $content]]
            : $content;

        $content[array_key_last($content)]['cache_control'] = $this->cacheControl($options->cacheInstructions->ttl);

        $body['messages'][0]['content'] = $content;

        return $body;
    }

    /**
     * Ensure longer-lived cache breakpoints precede shorter-lived breakpoints.
     *
     * @param array<string, mixed> $body Request body
     * @param \Crustum\Ai\Gateway\TextGenerationOptions|null $options Generation options
     * @return void
     * @throws \InvalidArgumentException When cache TTL ordering is invalid
     */
    protected function ensureValidPromptCacheOrder(array $body, ?TextGenerationOptions $options): void
    {
        if (
            $this->messagesCache($body, $options)?->ttl === '1h'
            && $options->cacheInstructions instanceof CacheInstructions
            && $options->cacheInstructions->ttl !== '1h'
        ) {
            throw new InvalidArgumentException('A one-hour messages cache requires the instructions cache to also use a one-hour TTL.');
        }
    }

    /**
     * Get the messages cache, unless a top-level cache control from provider options replaces it.
     *
     * @param array<string, mixed> $body Request body
     * @param \Crustum\Ai\Gateway\TextGenerationOptions|null $options Generation options
     * @return \Crustum\Ai\Attributes\CacheMessages|null
     */
    protected function messagesCache(array $body, ?TextGenerationOptions $options): ?CacheMessages
    {
        return isset($body['cache_control']) ? null : $options?->cacheMessages;
    }

    /**
     * Build the cache control block for the given TTL.
     *
     * @param string|null $ttl Cache TTL
     * @return array<string, string>
     */
    protected function cacheControl(?string $ttl): array
    {
        return array_filter(['type' => 'ephemeral', 'ttl' => $ttl]);
    }

    /**
     * Build the response format options for structured output.
     *
     * @param array<string, mixed> $schema Structured output schema
     * @return array<string, mixed>
     */
    protected function buildResponseFormat(array $schema, bool $strict): array
    {
        $objectSchema = new ObjectSchema($schema, strict: $strict);

        $schemaArray = $objectSchema->toSchema();

        return [
            'type' => 'json_schema',
            'json_schema' => [
                'name' => $schemaArray['name'] ?? 'schema_definition',
                'schema' => Hash::remove($schemaArray, 'name'),
                'strict' => $strict,
            ],
        ];
    }
}
