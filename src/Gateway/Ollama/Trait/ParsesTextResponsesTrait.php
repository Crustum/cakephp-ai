<?php
declare(strict_types=1);

namespace Crustum\Ai\Gateway\Ollama\Trait;

use Crustum\Ai\Contracts\Providers\Provider;
use Crustum\Ai\Exception\AiException;
use Crustum\Ai\Gateway\StepResponse;
use Crustum\Ai\Gateway\Trait\DecodesStructuredOutputTrait;
use Crustum\Ai\Responses\Data\FinishReason;
use Crustum\Ai\Responses\Data\Meta;
use Crustum\Ai\Responses\Data\TextUsage;
use Crustum\Ai\Responses\Data\ToolCall;
use Crustum\Ai\Utility\Uuid;
use Crustum\Ai\Utility\Value;

/**
 * Parses Ollama Chat API text generation responses.
 */
trait ParsesTextResponsesTrait
{
    use DecodesStructuredOutputTrait;

    /**
     * Validate the Ollama response data.
     *
     * @param array<string, mixed> $data Response data
     * @return void
     * @throws \Crustum\Ai\Exception\AiException
     */
    protected function validateTextResponse(array $data): void
    {
        if (!$data || isset($data['error'])) {
            throw new AiException(sprintf(
                'Ollama Error: %s',
                $data['error'] ?? 'Unknown Ollama error.',
            ));
        }
    }

    /**
     * Parse the Ollama response data into a single step response.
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
        $message = $data['message'] ?? [];
        $model = $data['model'] ?? '';

        $text = $message['content'] ?? '';
        $rawToolCalls = $message['tool_calls'] ?? [];

        $thinking = (string)($message['thinking'] ?? '');

        $mappedToolCalls = array_map($this->mapToolCall(...), $rawToolCalls);

        return new StepResponse(
            text: $text,
            toolCalls: $mappedToolCalls,
            finishReason: Value::filled($mappedToolCalls) ? FinishReason::ToolCalls : $this->extractFinishReason($data),
            usage: $this->extractUsage($data),
            meta: new Meta($provider->name(), $model),
            structured: $structured ? $this->decodeStructuredOutput($text) : null,
            replayBlocks: $this->thinkingReplayBlocks($thinking),
            reasoning: $thinking,
        );
    }

    /**
     * The step's thinking, replayed with its tool calls: thinking models expect it back within the turn.
     *
     * @param string $thinking Thinking text
     * @return array<int, array{type: string, thinking: string}>
     */
    protected function thinkingReplayBlocks(string $thinking): array
    {
        return $thinking === '' ? [] : [['type' => 'reasoning', 'thinking' => $thinking]];
    }

    /**
     * Parse tool call arguments, handling both array and JSON string formats.
     *
     * @param mixed $arguments Tool arguments
     * @return array<string, mixed>
     */
    protected function parseToolArguments(mixed $arguments): array
    {
        if (is_array($arguments)) {
            return $arguments;
        }

        return json_decode($arguments ?? '{}', true) ?? [];
    }

    /**
     * Map an Ollama tool call to a tool call.
     *
     * @param array<string, mixed> $toolCall Raw tool call
     * @return \Crustum\Ai\Responses\Data\ToolCall
     */
    protected function mapToolCall(array $toolCall): ToolCall
    {
        $id = $toolCall['id'] ?? Uuid::v7();

        return new ToolCall(
            id: $id,
            name: $toolCall['function']['name'] ?? '',
            arguments: $this->parseToolArguments($toolCall['function']['arguments'] ?? []),
            resultId: $toolCall['id'] ?? null,
        );
    }

    /**
     * Extract usage data from the Ollama response.
     *
     * @param array<string, mixed> $data Response data
     * @return \Crustum\Ai\Responses\Data\TextUsage
     */
    protected function extractUsage(array $data): TextUsage
    {
        return new TextUsage(
            inputTokens: $data['prompt_eval_count'] ?? 0,
            outputTokens: $data['eval_count'] ?? 0,
            cacheReadInputTokens: $data['prompt_eval_cached_count'] ?? null,
        );
    }

    /**
     * Extract and map the finish reason from the Ollama response.
     *
     * @param array<string, mixed> $data Response data
     * @return \Crustum\Ai\Responses\Data\FinishReason
     */
    protected function extractFinishReason(array $data): FinishReason
    {
        return match ($data['done_reason'] ?? '') {
            'stop' => FinishReason::Stop,
            'tool_calls' => FinishReason::ToolCalls,
            'length' => FinishReason::Length,
            default => FinishReason::Unknown,
        };
    }
}
