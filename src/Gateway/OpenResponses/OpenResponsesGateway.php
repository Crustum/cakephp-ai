<?php
declare(strict_types=1);

namespace Crustum\Ai\Gateway\OpenResponses;

use Cake\Collection\CollectionInterface;
use Cake\Event\EventManagerInterface;
use Closure;
use Crustum\Ai\Contracts\Gateway\StepTextGateway;
use Crustum\Ai\Contracts\Providers\Provider;
use Crustum\Ai\Enums\Lab;
use Crustum\Ai\Exception\AiException;
use Crustum\Ai\Files\ProviderDocument;
use Crustum\Ai\Files\ProviderImage;
use Crustum\Ai\Gateway\OpenAi\Trait\BuildsTextRequestsTrait;
use Crustum\Ai\Gateway\OpenAi\Trait\HandlesTextGenerationTrait;
use Crustum\Ai\Gateway\OpenAi\Trait\HandlesTextStepsTrait;
use Crustum\Ai\Gateway\OpenAi\Trait\MapsAttachmentsTrait;
use Crustum\Ai\Gateway\OpenAi\Trait\MapsMessagesTrait;
use Crustum\Ai\Gateway\OpenAi\Trait\MapsToolsTrait;
use Crustum\Ai\Gateway\OpenAi\Trait\ParsesTextResponsesTrait;
use Crustum\Ai\Gateway\OpenResponses\Trait\CreatesOpenResponsesClientTrait;
use Crustum\Ai\Gateway\StepResponse;
use Crustum\Ai\Gateway\TextGenerationOptions;
use Crustum\Ai\Gateway\Trait\HandlesFailoverErrorsTrait;
use Crustum\Ai\Gateway\Trait\ParsesServerSentEventsTrait;
use Crustum\Ai\Responses\Data\FinishReason;
use Crustum\Ai\Streaming\Event\ReasoningDelta;
use Generator;
use InvalidArgumentException;

/**
 * Open Responses API gateway.
 */
class OpenResponsesGateway implements StepTextGateway
{
    use CreatesOpenResponsesClientTrait;
    use HandlesFailoverErrorsTrait;
    use BuildsTextRequestsTrait;
    use HandlesTextGenerationTrait {
        processTextStream as protected processOpenAiTextStream;
    }
    use HandlesTextStepsTrait;
    use MapsAttachmentsTrait {
        mapAttachments as protected mapOpenAiAttachments;
    }
    use MapsMessagesTrait {
        mapMessagesToInput as protected mapOpenAiMessagesToInput;
    }
    use MapsToolsTrait;
    use ParsesTextResponsesTrait {
        extractFinishReason as protected parseFinishReason;
    }
    use ParsesServerSentEventsTrait {
        parseServerSentEvents as protected parseRawServerSentEvents;
    }

    /**
     * Constructor.
     *
     * @param \Cake\Event\EventManagerInterface $events Event manager instance
     */
    public function __construct(protected EventManagerInterface $events)
    {
    }

    /**
     * Determine if the server should receive full conversation history, which is the default unless store is enabled.
     *
     * @param \Crustum\Ai\Contracts\Providers\Provider $provider Provider instance
     * @return bool
     */
    protected function isStateless(Provider $provider): bool
    {
        return filter_var(
            $provider->additionalConfiguration()['store'] ?? false,
            FILTER_VALIDATE_BOOL,
            FILTER_NULL_ON_FAILURE,
        ) !== true;
    }

    /**
     * Resolve the explicit store flag to include on the request body.
     *
     * @param \Crustum\Ai\Contracts\Providers\Provider $provider Provider instance
     * @return bool|null
     */
    protected function storeRequestValue(Provider $provider): ?bool
    {
        return !$this->isStateless($provider);
    }

    /**
     * Determine if the model supports encrypted reasoning content.
     *
     * @param string $model Model name
     * @return bool
     */
    protected function isReasoningModel(string $model): bool
    {
        return false;
    }

    /**
     * Resolve the provider options the agent and prompt set for this provider.
     *
     * @param \Crustum\Ai\Gateway\TextGenerationOptions|null $options Generation options
     * @param \Crustum\Ai\Contracts\Providers\Provider $provider Provider instance
     * @return array<string, mixed>|null
     */
    protected function resolveProviderOptions(?TextGenerationOptions $options, Provider $provider): ?array
    {
        return $options?->providerOptions($provider->name());
    }

    /**
     * Map the given messages to Open Responses input items with required message item types.
     *
     * @param array<int, mixed> $messages Conversation messages
     * @param string|null $instructions System instructions
     * @param \Crustum\Ai\Contracts\Providers\Provider $provider Provider instance
     * @return array<int, array<string, mixed>>
     */
    protected function mapMessagesToInput(array $messages, ?string $instructions, Provider $provider): array
    {
        return array_map(
            fn(array $item): array => !isset($item['type']) && isset($item['role'])
                ? ['type' => 'message', ...$item]
                : $item,
            $this->mapOpenAiMessagesToInput($messages, $instructions, $provider),
        );
    }

    /**
     * Map the given attachments to Open Responses content parts.
     *
     * @param \Cake\Collection\CollectionInterface<int, mixed> $attachments Attachments
     * @param \Crustum\Ai\Contracts\Providers\Provider $provider Provider instance
     * @return array<int, array<string, mixed>>
     */
    protected function mapAttachments(CollectionInterface $attachments, Provider $provider): array
    {
        foreach ($attachments as $attachment) {
            if ($attachment instanceof ProviderImage || $attachment instanceof ProviderDocument) {
                throw new InvalidArgumentException(
                    'Open Responses does not support provider-hosted file IDs [' . $attachment::class . '].',
                );
            }
        }

        return $this->mapOpenAiAttachments($attachments, $provider);
    }

    /**
     * Resolve the provider key passed to attachment provider options callbacks.
     *
     * @param \Crustum\Ai\Contracts\Providers\Provider $provider Provider instance
     * @return \Crustum\Ai\Enums\Lab|string
     */
    protected function attachmentProviderKey(Provider $provider): Lab|string
    {
        return Lab::tryFrom($provider->name()) ?? $provider->name();
    }

    /**
     * Extract the text of every output text part, since Open Responses servers may split a reply across several message items.
     *
     * @param array<int, array<string, mixed>> $output Output items
     * @return string
     */
    protected function extractText(array $output): string
    {
        return (string)collection($output)
            ->filter(fn(mixed $item): bool => is_array($item) && ($item['type'] ?? 'message') === 'message')
            ->unfold(fn(array $item): array => is_array($item['content'] ?? null) ? $item['content'] : [])
            ->filter(fn(mixed $part): bool => is_array($part) && ($part['type'] ?? 'output_text') === 'output_text')
            ->map(fn(array $part): string => (string)($part['text'] ?? ''))
            ->implode('');
    }

    /**
     * Extract and map the finish reason, ignoring trailing extension items such as "acme:trace".
     *
     * @param array<string, mixed> $data Response data
     * @return \Crustum\Ai\Responses\Data\FinishReason
     */
    protected function extractFinishReason(array $data): FinishReason
    {
        $data['output'] = array_values(array_filter(
            $data['output'] ?? [],
            fn(mixed $item): bool => !is_array($item) || !str_contains((string)($item['type'] ?? ''), ':'),
        ));

        return $this->parseFinishReason($data);
    }

    /**
     * Process the Open Responses stream, using the completed response's reasoning only when no reasoning deltas were streamed.
     *
     * @param string $invocationId Invocation identifier
     * @param \Crustum\Ai\Contracts\Providers\Provider $provider Provider instance
     * @param string $model Model name
     * @param object $streamBody Stream body
     * @return \Generator<int, \Crustum\Ai\Streaming\Event\StreamEvent, mixed, \Crustum\Ai\Gateway\StepResponse|null>
     */
    protected function processTextStream(
        string $invocationId,
        Provider $provider,
        string $model,
        object $streamBody,
    ): Generator {
        $streamedReasoning = false;
        $stream = $this->processOpenAiTextStream($invocationId, $provider, $model, $streamBody);

        foreach ($stream as $event) {
            $streamedReasoning = $streamedReasoning || $event instanceof ReasoningDelta;

            yield $event;
        }

        $response = $stream->getReturn();

        if ($response instanceof StepResponse && !$streamedReasoning) {
            $response->reasoning = $this->extractReasoning($response->replayBlocks);
        }

        return $response;
    }

    /**
     * Parse the stream, normalizing Open Responses events to the shapes the OpenAI stream handling expects.
     *
     * @param object $streamBody Stream body
     * @param (\Closure(): bool)|null $shouldStop Stop predicate
     * @return \Generator<int, array<string, mixed>, mixed, void>
     */
    protected function parseServerSentEvents(object $streamBody, ?Closure $shouldStop = null): Generator
    {
        foreach ($this->parseRawServerSentEvents($streamBody, $shouldStop) as $data) {
            $type = $data['type'] ?? '';

            if ($type === 'response.reasoning.delta') {
                $data['type'] = 'response.reasoning_text.delta';
            }

            if ($type === 'error' || $type === 'response.failed') {
                $data = ['type' => $type, 'error' => $this->normalizeStreamError($data)];
            }

            yield $data;
        }
    }

    /**
     * Normalize a stream error event's error object.
     *
     * @param array<string, mixed> $data Event data
     * @return array{code: string, message: string}
     */
    protected function normalizeStreamError(array $data): array
    {
        $error = $data['response']['error'] ?? $data['error'] ?? [];

        if (!is_array($error)) {
            $error = [];
        }

        return [
            'code' => ($error['code'] ?? null) ?: ($error['type'] ?? null) ?: 'unknown_error',
            'message' => ($error['message'] ?? null) ?: 'Unknown error',
        ];
    }

    /**
     * Validate the Open Responses response data.
     *
     * @param mixed $data Response data
     * @return void
     * @throws \Crustum\Ai\Exception\AiException
     */
    protected function validateTextResponse(mixed $data): void
    {
        if (!is_array($data) || !$data || isset($data['error'])) {
            $error = is_array($data) ? ($data['error'] ?? null) : null;

            $code = is_array($error)
                ? ($error['code'] ?? null) ?: ($error['type'] ?? null) ?: 'unknown'
                : 'unknown';

            $message = is_array($error)
                ? ($error['message'] ?? 'Unknown Open Responses error.')
                : 'Unknown Open Responses error.';

            throw new AiException(sprintf('Open Responses Error: [%s] %s', $code, $message));
        }

        if (($data['status'] ?? '') === 'failed') {
            throw new AiException('Open Responses Error: [unknown] The response failed without an error message.');
        }
    }
}
