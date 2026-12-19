<?php
declare(strict_types=1);

namespace Crustum\Ai\Gateway\OpenRouter\Trait;

use Crustum\Ai\Contracts\Providers\Provider;
use Crustum\Ai\Exception\AiException;
use Crustum\Ai\Exception\ProviderOverloadedException;
use Crustum\Ai\Exception\RateLimitedException;
use Crustum\Ai\Gateway\StepResponse;
use Crustum\Ai\Gateway\Trait\DecodesStructuredOutputTrait;
use Crustum\Ai\Responses\Data\FinishReason;
use Crustum\Ai\Responses\Data\Meta;
use Crustum\Ai\Responses\Data\TextUsage;
use Crustum\Ai\Responses\Data\ToolCall;
use Crustum\Ai\Responses\Data\UrlCitation;
use Crustum\Ai\Trait\JoinsReasoningTrait;
use Crustum\Ai\Utility\Value;

/**
 * Parses OpenRouter text generation responses.
 */
trait ParsesTextResponsesTrait
{
    use DecodesStructuredOutputTrait;
    use JoinsReasoningTrait;

    /**
     * Validate the OpenRouter response data.
     *
     * @param array<string, mixed> $data Response data
     * @return void
     * @throws \Crustum\Ai\Exception\AiException
     */
    protected function validateTextResponse(array $data): void
    {
        if (!$data || isset($data['error'])) {
            $message = sprintf(
                'OpenRouter Error: [%s] %s',
                $data['error']['type'] ?? $data['error']['code'] ?? 'unknown',
                $data['error']['message'] ?? 'Unknown OpenRouter error.',
            );

            $code = $data['error']['code'] ?? null;

            if ($code === 429) {
                throw new RateLimitedException($message);
            }

            if (in_array($code, $this->overloadedStatusCodes(), true)) {
                throw new ProviderOverloadedException($message);
            }

            throw new AiException($message);
        }
    }

    /**
     * Parse the OpenRouter response data into a single step response.
     *
     * @param array<string, mixed> $data Response data
     * @param \Crustum\Ai\Contracts\Providers\Provider $provider Provider instance
     * @param bool $structured Whether structured output was requested
     * @return \Crustum\Ai\Gateway\StepResponse
     */
    protected function parseTextResponse(
        array $data,
        Provider $provider,
        bool $structured,
    ): StepResponse {
        $choice = $data['choices'][0] ?? [];
        $message = $choice['message'] ?? [];
        $model = $data['model'] ?? '';

        $text = $message['content'] ?? '';
        $citations = $this->extractCitations($message);

        $toolCalls = array_map(
            fn(array $toolCall): ToolCall => new ToolCall(
                $toolCall['id'] ?? '',
                $toolCall['function']['name'] ?? '',
                json_decode($toolCall['function']['arguments'] ?? '{}', true) ?? [],
                $toolCall['id'] ?? null,
            ),
            $message['tool_calls'] ?? [],
        );

        return new StepResponse(
            text: $text,
            toolCalls: $toolCalls,
            finishReason: $this->extractFinishReason($choice),
            usage: $this->extractUsage($data),
            meta: new Meta($provider->name(), $model, $citations),
            structured: $structured ? $this->decodeStructuredOutput($text) : null,
            replayBlocks: $this->extractReasoningDetails($message),
            reasoning: $this->extractReasoning($message),
        );
    }

    /**
     * Extract the reasoning text from an assistant message.
     *
     * @param array<string, mixed> $message Assistant message
     */
    protected function extractReasoning(array $message): string
    {
        if (Value::filled($message['reasoning'] ?? '')) {
            return (string)$message['reasoning'];
        }

        /** @var array<int, array<string, mixed>> $details */
        $details = $message['reasoning_details'] ?? [];

        /** @var \Cake\Collection\CollectionInterface<int, string> $texts */
        $texts = collection($details)
            ->map(fn(array $detail): string => (string)($detail['text'] ?? $detail['summary'] ?? ''));

        return static::joinReasoning($texts->toList());
    }

    /**
     * Extract the reasoning details to replay with the message's tool calls.
     *
     * @param array<string, mixed> $message Assistant message
     * @return array<int, array<string, mixed>>
     */
    protected function extractReasoningDetails(array $message): array
    {
        return is_array($message['reasoning_details'] ?? null)
            ? array_values($message['reasoning_details'])
            : [];
    }

    /**
     * Extract URL citations from the message annotations array.
     *
     * @param array<string, mixed> $message Message payload
     * @return array<int, \Crustum\Ai\Responses\Data\UrlCitation>
     */
    protected function extractCitations(array $message): array
    {
        $citations = [];

        foreach ($message['annotations'] ?? [] as $annotation) {
            if (($annotation['type'] ?? '') === 'url_citation') {
                $urlCitation = $annotation['url_citation'] ?? [];

                $citations[] = new UrlCitation(
                    $urlCitation['url'] ?? '',
                    $urlCitation['title'] ?? null,
                    isset($urlCitation['start_index']) ? (int)$urlCitation['start_index'] : null,
                    isset($urlCitation['end_index']) ? (int)$urlCitation['end_index'] : null,
                );
            }
        }

        return $citations;
    }

    /**
     * Extract usage data from the response.
     *
     * @param array<string, mixed> $data Response data
     * @return \Crustum\Ai\Responses\Data\TextUsage
     */
    protected function extractUsage(array $data): TextUsage
    {
        $usage = $data['usage'] ?? [];

        return new TextUsage(
            inputTokens: $usage['prompt_tokens'] ?? 0,
            outputTokens: $usage['completion_tokens'] ?? 0,
            cacheReadInputTokens: $usage['prompt_tokens_details']['cached_tokens'] ?? null,
            cacheWriteInputTokens: $usage['prompt_tokens_details']['cache_write_tokens'] ?? null,
            reasoningTokens: $usage['completion_tokens_details']['reasoning_tokens'] ?? null,
        );
    }

    /**
     * Extract and map the finish reason from the response.
     *
     * @param array<string, mixed> $choice Choice payload
     * @return \Crustum\Ai\Responses\Data\FinishReason
     */
    protected function extractFinishReason(array $choice): FinishReason
    {
        return match ($choice['finish_reason'] ?? '') {
            'stop' => FinishReason::Stop,
            'tool_calls' => FinishReason::ToolCalls,
            'length' => FinishReason::Length,
            'content_filter' => FinishReason::ContentFilter,
            default => FinishReason::Unknown,
        };
    }
}
