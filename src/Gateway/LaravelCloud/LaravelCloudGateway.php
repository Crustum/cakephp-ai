<?php
declare(strict_types=1);

namespace Crustum\Ai\Gateway\LaravelCloud;

use Cake\Event\EventManagerInterface;
use Crustum\Ai\Contracts\Gateway\StepTextGateway;
use Crustum\Ai\Contracts\Providers\TextProvider;
use Crustum\Ai\Gateway\StepContext;
use Crustum\Ai\Gateway\StepResponse;
use Crustum\Ai\Gateway\TextGenerationOptions;
use Generator;

/**
 * Laravel Cloud AI gateway router.
 *
 * Routes Claude models to the Anthropic Messages endpoint and every other model to Open Responses.
 */
class LaravelCloudGateway implements StepTextGateway
{
    protected ?LaravelCloudAnthropicGateway $anthropicGateway = null;

    protected ?LaravelCloudOpenResponsesGateway $openResponsesGateway = null;

    /**
     * Constructor.
     *
     * @param \Cake\Event\EventManagerInterface $events Event manager instance
     */
    public function __construct(protected EventManagerInterface $events)
    {
    }

    /**
     * Generate text for a single step.
     *
     * @param \Crustum\Ai\Contracts\Providers\TextProvider $provider Text provider
     * @param string $model Model name
     * @param string|null $instructions System instructions
     * @param array<int, mixed> $messages Conversation messages
     * @param array<int, mixed> $tools Available tools
     * @param array<string, mixed>|null $schema Structured output schema
     * @param \Crustum\Ai\Gateway\TextGenerationOptions|null $options Generation options
     * @param int|null $timeout Timeout in seconds
     * @param \Crustum\Ai\Gateway\StepContext $stepContext Step context
     * @return \Crustum\Ai\Gateway\StepResponse
     */
    public function generateTextStep(
        TextProvider $provider,
        string $model,
        ?string $instructions,
        array $messages,
        array $tools,
        ?array $schema,
        ?TextGenerationOptions $options,
        ?int $timeout,
        StepContext $stepContext,
    ): StepResponse {
        return $this->gatewayFor($model)->generateTextStep(
            $provider,
            $model,
            $instructions,
            $messages,
            $tools,
            $schema,
            $options,
            $timeout,
            $stepContext,
        );
    }

    /**
     * Stream text for a single step.
     *
     * @param string $invocationId Invocation identifier
     * @param \Crustum\Ai\Contracts\Providers\TextProvider $provider Text provider
     * @param string $model Model name
     * @param string|null $instructions System instructions
     * @param array<int, mixed> $messages Conversation messages
     * @param array<int, mixed> $tools Available tools
     * @param array<string, mixed>|null $schema Structured output schema
     * @param \Crustum\Ai\Gateway\TextGenerationOptions|null $options Generation options
     * @param int|null $timeout Timeout in seconds
     * @param \Crustum\Ai\Gateway\StepContext $stepContext Step context
     * @return \Generator<int, \Crustum\Ai\Streaming\Event\StreamEvent, mixed, \Crustum\Ai\Gateway\StepResponse|null>
     */
    public function generateStreamStep(
        string $invocationId,
        TextProvider $provider,
        string $model,
        ?string $instructions,
        array $messages,
        array $tools,
        ?array $schema,
        ?TextGenerationOptions $options,
        ?int $timeout,
        StepContext $stepContext,
    ): Generator {
        return yield from $this->gatewayFor($model)->generateStreamStep(
            $invocationId,
            $provider,
            $model,
            $instructions,
            $messages,
            $tools,
            $schema,
            $options,
            $timeout,
            $stepContext,
        );
    }

    /**
     * Get the gateway that serves the given model: Claude models use the Messages endpoint and every other model uses Open Responses.
     *
     * @param string $model Model name
     * @return \Crustum\Ai\Contracts\Gateway\StepTextGateway
     */
    public function gatewayFor(string $model): StepTextGateway
    {
        if (str_starts_with($model, 'anthropic/') || str_starts_with($model, 'claude-')) {
            return $this->anthropicGateway ??= new LaravelCloudAnthropicGateway($this->events);
        }

        return $this->openResponsesGateway ??= new LaravelCloudOpenResponsesGateway($this->events);
    }

    /**
     * Determine if any of the given replay blocks is a Responses output item rather than an Anthropic content block.
     *
     * @param array<array-key, mixed> $blocks Replay blocks
     * @return bool
     */
    public static function hasOpenResponsesItems(array $blocks): bool
    {
        return array_any($blocks, fn(mixed $block): bool => is_array($block) && static::isOpenResponsesItem($block));
    }

    /**
     * Determine if every one of the given replay blocks is a Responses output item.
     *
     * @param array<array-key, mixed> $blocks Replay blocks
     * @return bool
     */
    public static function hasOnlyOpenResponsesItems(array $blocks): bool
    {
        return array_all($blocks, fn(mixed $block): bool => is_array($block) && static::isOpenResponsesItem($block));
    }

    /**
     * Determine if the given replay block is a Responses output item.
     *
     * @param array<string, mixed> $block Replay block
     * @return bool
     */
    protected static function isOpenResponsesItem(array $block): bool
    {
        $type = (string)($block['type'] ?? '');

        return isset($block['role'])
            || in_array($type, ['message', 'reasoning', 'function_call', 'function_call_output'], true)
            || str_ends_with($type, '_call')
            || str_contains($type, ':');
    }
}
