<?php
declare(strict_types=1);

namespace Crustum\Ai\Gateway\LaravelCloud;

use Cake\Collection\Collection;
use Cake\Collection\CollectionInterface;
use Crustum\Ai\Contracts\Gateway\EmbeddingGateway;
use Crustum\Ai\Contracts\Providers\EmbeddingProvider;
use Crustum\Ai\Contracts\Providers\Provider;
use Crustum\Ai\Enums\Lab;
use Crustum\Ai\Files\ProviderDocument;
use Crustum\Ai\Files\ProviderImage;
use Crustum\Ai\Files\RemoteDocument;
use Crustum\Ai\Files\RemoteImage;
use Crustum\Ai\Gateway\LaravelCloud\Trait\HandlesLaravelCloudErrorsTrait;
use Crustum\Ai\Gateway\LaravelCloud\Trait\ResolvesLaravelCloudUrlTrait;
use Crustum\Ai\Gateway\OpenResponses\OpenResponsesGateway;
use Crustum\Ai\Gateway\TextGenerationOptions;
use Crustum\Ai\Http\Contract\HttpResponseInterface;
use Crustum\Ai\Messages\AssistantMessage;
use Crustum\Ai\Messages\Message;
use Crustum\Ai\Responses\Data\Meta;
use Crustum\Ai\Responses\Data\Usage;
use Crustum\Ai\Responses\EmbeddingsResponse;
use InvalidArgumentException;

/**
 * Laravel Cloud AI gateway for the Open Responses endpoint.
 */
class LaravelCloudOpenResponsesGateway extends OpenResponsesGateway implements EmbeddingGateway
{
    use HandlesLaravelCloudErrorsTrait;
    use ResolvesLaravelCloudUrlTrait;

    /**
     * Generate embedding vectors representing the given inputs.
     *
     * @param \Crustum\Ai\Contracts\Providers\EmbeddingProvider $provider Embedding provider
     * @param string $model Model name
     * @param array<int, string|\Crustum\Ai\Files\Audio|\Crustum\Ai\Files\Document|\Crustum\Ai\Files\Image|\Crustum\Ai\Files\Video> $inputs Inputs to embed
     * @param int $dimensions Number of dimensions for embeddings
     * @param int $timeout Timeout in seconds
     * @param array<string, mixed> $providerOptions Provider-specific options
     * @return \Crustum\Ai\Responses\EmbeddingsResponse
     */
    public function generateEmbeddings(
        EmbeddingProvider $provider,
        string $model,
        array $inputs,
        int $dimensions,
        int $timeout = 30,
        array $providerOptions = [],
    ): EmbeddingsResponse {
        $response = $this->withErrorHandling(
            $provider->name(),
            fn(): HttpResponseInterface => $this->client($provider, $timeout)->post('embeddings', array_merge($providerOptions, [
                'model' => $model,
                'input' => $inputs,
                'dimensions' => $dimensions,
            ])),
        );

        $data = $response->getJson() ?? [];

        return (new EmbeddingsResponse(
            (new Collection($data['data'] ?? []))
                ->sortBy('index', SORT_ASC)
                ->extract('embedding')
                ->toList(),
            new Usage($data['usage']['prompt_tokens'] ?? 0),
            new Meta($provider->name(), $model),
        ))->withRawResponse($response);
    }

    /**
     * Get the base URL for the gateway's Open Responses endpoint.
     *
     * @param \Crustum\Ai\Contracts\Providers\Provider $provider Provider instance
     * @return string
     */
    protected function baseUrl(Provider $provider): string
    {
        return $this->gatewayUrl($provider) . '/v1/openai/v1';
    }

    /**
     * Determine if the gateway should receive full conversation history, which it always does since it does not store responses.
     *
     * @param \Crustum\Ai\Contracts\Providers\Provider $provider Provider instance
     * @return bool
     */
    protected function isStateless(Provider $provider): bool
    {
        return true;
    }

    /**
     * Resolve the Open Responses options, overridden by the options set for the Laravel provider itself.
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
            ...($options->providerOptions(Lab::OpenResponses) ?? []),
            ...($options->providerOptions(Lab::LaravelCloud) ?? []),
        ];
    }

    /**
     * Map the given attachments, rejecting provider files and remote URLs.
     *
     * @param \Cake\Collection\CollectionInterface<int, mixed> $attachments Attachments
     * @param \Crustum\Ai\Contracts\Providers\Provider $provider Provider instance
     * @return array<int, array<string, mixed>>
     */
    protected function mapAttachments(CollectionInterface $attachments, Provider $provider): array
    {
        foreach ($attachments as $attachment) {
            if ($attachment instanceof ProviderImage || $attachment instanceof ProviderDocument) {
                throw new InvalidArgumentException('The Laravel Cloud AI gateway does not support provider file IDs. Attach the file contents instead.');
            }

            if ($attachment instanceof RemoteImage || $attachment instanceof RemoteDocument) {
                throw new InvalidArgumentException('The Laravel Cloud AI gateway does not support remote file URLs. Attach the file contents instead.');
            }
        }

        return parent::mapAttachments($attachments, $provider);
    }

    /**
     * Map an assistant message, replaying only the state an Open Responses model produced.
     *
     * @param \Crustum\Ai\Messages\AssistantMessage|\Crustum\Ai\Messages\Message $message Assistant message
     * @param array<int, mixed> $input Input messages
     * @param \Crustum\Ai\Contracts\Providers\Provider $provider Provider instance
     * @return void
     */
    protected function mapAssistantMessage(AssistantMessage|Message $message, array &$input, Provider $provider): void
    {
        if (
            $message instanceof AssistantMessage
            && $message->replayBlocks !== []
            && !LaravelCloudGateway::hasOnlyOpenResponsesItems($message->replayBlocks)
        ) {
            $message = new AssistantMessage($message->content, $message->toolCalls);
        }

        parent::mapAssistantMessage($message, $input, $provider);
    }
}
