<?php
declare(strict_types=1);

namespace Crustum\Ai\Gateway\LaravelCloud;

use Cake\Collection\CollectionInterface;
use Crustum\Ai\Contracts\Providers\Provider;
use Crustum\Ai\Contracts\Providers\TextProvider;
use Crustum\Ai\Enums\Lab;
use Crustum\Ai\Files\ProviderDocument;
use Crustum\Ai\Files\ProviderImage;
use Crustum\Ai\Files\RemoteDocument;
use Crustum\Ai\Files\RemoteImage;
use Crustum\Ai\Gateway\Anthropic\AnthropicGateway;
use Crustum\Ai\Gateway\LaravelCloud\Trait\HandlesLaravelCloudErrorsTrait;
use Crustum\Ai\Gateway\LaravelCloud\Trait\ResolvesLaravelCloudUrlTrait;
use Crustum\Ai\Gateway\StepContext;
use Crustum\Ai\Gateway\StepResponse;
use Crustum\Ai\Gateway\TextGenerationOptions;
use Crustum\Ai\Messages\AssistantMessage;
use Crustum\Ai\Messages\Message;
use Crustum\Ai\Streaming\Event\StreamStart;
use Crustum\Ai\Utility\Value;
use Generator;
use InvalidArgumentException;

/**
 * Laravel Cloud AI gateway for the Anthropic Messages endpoint.
 */
class LaravelCloudAnthropicGateway extends AnthropicGateway
{
    use HandlesLaravelCloudErrorsTrait;
    use ResolvesLaravelCloudUrlTrait;

    /**
     * Generate text for a single Anthropic Messages API step.
     *
     * The gateway answers with the provider's own model ID, such as a
     * Bedrock ARN, rather than the catalog ID that was requested, so the
     * response metadata model is restored to the requested catalog ID.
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
        $response = parent::generateTextStep($provider, $this->catalogModel($model), $instructions, $messages, $tools, $schema, $options, $timeout, $stepContext);

        $response->meta->model = $model;

        return $response;
    }

    /**
     * Stream text for a single Anthropic Messages API step.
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
        $stream = parent::generateStreamStep($invocationId, $provider, $this->catalogModel($model), $instructions, $messages, $tools, $schema, $options, $timeout, $stepContext);

        foreach ($stream as $event) {
            if ($event instanceof StreamStart) {
                $event->model = $model;
            }

            yield $event;
        }

        $response = $stream->getReturn();

        if ($response instanceof StepResponse) {
            $response->meta->model = $model;
        }

        return $response;
    }

    /**
     * Get the Anthropic-format model ID the Messages endpoint expects, such as "claude-opus-5-5" for "anthropic/claude-opus-5-5".
     *
     * @param string $model Model name
     * @return string
     */
    protected function catalogModel(string $model): string
    {
        return str_starts_with($model, 'anthropic/') ? substr($model, strlen('anthropic/')) : $model;
    }

    /**
     * Get authorization headers for the gateway's Anthropic Messages endpoint.
     *
     * @param \Crustum\Ai\Contracts\Providers\Provider $provider Provider instance
     * @return array<string, string>
     */
    protected function authHeaders(Provider $provider): array
    {
        $config = $provider->additionalConfiguration();

        $key = $provider->providerCredentials()['key'] ?? null;

        $headers = array_filter([
            'Authorization' => Value::filled($key) ? 'Bearer ' . $key : null,
            'anthropic-version' => $config['version'] ?? '2023-06-01',
            'anthropic-beta' => $config['anthropic_beta'] ?? null,
        ]);

        return $this->mergeConfiguredHeaders($headers, $config['headers'] ?? []);
    }

    /**
     * Get the base URL for the gateway's Anthropic Messages endpoint.
     *
     * @param \Crustum\Ai\Contracts\Providers\Provider $provider Provider instance
     * @return string
     */
    protected function baseUrl(Provider $provider): string
    {
        return $this->gatewayUrl($provider) . '/v1/anthropic/v1';
    }

    /**
     * Resolve the Anthropic options, overridden by the options set for the Laravel provider itself.
     *
     * @param \Crustum\Ai\Gateway\TextGenerationOptions|null $options Generation options
     * @param \Crustum\Ai\Contracts\Providers\Provider $provider Provider instance
     * @return array<string, mixed>|null
     */
    protected function resolveProviderOptions(?TextGenerationOptions $options, Provider $provider): ?array
    {
        if (!$options instanceof TextGenerationOptions) {
            return null;
        }

        return [
            ...($options->providerOptions(Lab::Anthropic) ?? []),
            ...($options->providerOptions(Lab::LaravelCloud) ?? []),
        ];
    }

    /**
     * Map the given attachments, rejecting provider files and remote URLs.
     *
     * @param \Cake\Collection\CollectionInterface<int, mixed> $attachments Attachments
     * @return array<int, array<string, mixed>>
     */
    protected function mapAttachments(CollectionInterface $attachments): array
    {
        foreach ($attachments as $attachment) {
            if ($attachment instanceof ProviderImage || $attachment instanceof ProviderDocument) {
                throw new InvalidArgumentException('The Laravel Cloud AI gateway does not support provider file IDs. Attach the file contents instead.');
            }

            if ($attachment instanceof RemoteImage || $attachment instanceof RemoteDocument) {
                throw new InvalidArgumentException('The Laravel Cloud AI gateway does not support remote file URLs. Attach the file contents instead.');
            }
        }

        return parent::mapAttachments($attachments);
    }

    /**
     * Map an assistant message, replaying only the state an Anthropic model produced.
     *
     * @param \Crustum\Ai\Messages\AssistantMessage|\Crustum\Ai\Messages\Message $message Assistant message
     * @param array<int, mixed> $mapped Mapped messages
     * @return void
     */
    protected function mapAssistantMessage(AssistantMessage|Message $message, array &$mapped): void
    {
        if ($message instanceof AssistantMessage && LaravelCloudGateway::hasOpenResponsesItems($message->replayBlocks)) {
            $message = new AssistantMessage($message->content, $message->toolCalls);
        }

        parent::mapAssistantMessage($message, $mapped);
    }

    /**
     * Get the content of the paused steps, ignoring steps an Open Responses model produced.
     *
     * @param array<int, \Crustum\Ai\Messages\Message> $messages Conversation messages
     * @return array<int, array<string, mixed>>
     */
    protected function pausedContent(array $messages): array
    {
        $content = parent::pausedContent($messages);

        return LaravelCloudGateway::hasOpenResponsesItems($content) ? [] : $content;
    }
}
