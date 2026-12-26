<?php
declare(strict_types=1);

namespace Crustum\Ai\Gateway\OpenAiCompatible\Trait;

use Crustum\Ai\Contracts\Providers\Provider;
use Crustum\Ai\Gateway\StepResponse;
use Crustum\Ai\Gateway\Trait\StreamsToolInputTrait;
use Crustum\Ai\Responses\Data\FinishReason;
use Crustum\Ai\Responses\Data\Meta;
use Crustum\Ai\Responses\Data\TextUsage;
use Crustum\Ai\Responses\Data\ToolCall;
use Crustum\Ai\Streaming\Event\Error;
use Crustum\Ai\Streaming\Event\ProviderToolEvent;
use Crustum\Ai\Streaming\Event\ReasoningDelta;
use Crustum\Ai\Streaming\Event\ReasoningEnd;
use Crustum\Ai\Streaming\Event\ReasoningStart;
use Crustum\Ai\Streaming\Event\StreamStart;
use Crustum\Ai\Streaming\Event\TextDelta;
use Crustum\Ai\Streaming\Event\TextEnd;
use Crustum\Ai\Streaming\Event\TextStart;
use Crustum\Ai\Streaming\Event\ToolCall as ToolCallEvent;
use Crustum\Ai\Utility\Uuid;
use Crustum\Ai\Utility\Value;
use Generator;

/**
 * Handles OpenAI-compatible Chat Completions text streaming.
 */
trait HandlesTextStreamingTrait
{
    use StreamsToolInputTrait;

    /**
     * Process a Chat Completions streaming response for a single turn.
     *
     * Some servers finish a tool turn with stop rather than tool_calls,
     * so pending tool calls are emitted for both finish reasons.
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
        $messageId = $this->generateEventId();
        $reasoningId = null;
        $streamStartEmitted = false;
        $textStartEmitted = false;
        $currentText = '';
        $currentReasoning = '';
        $reasoningField = 'reasoning';
        $toolCalls = [];
        $pendingToolCalls = [];
        $usage = null;
        $finishReason = null;
        $responseModel = $model;

        foreach ($this->parseServerSentEvents($streamBody) as $data) {
            if (isset($data['error'])) {
                yield (new Error(
                    $this->generateEventId(),
                    $data['error']['code'] ?? 'unknown_error',
                    $data['error']['message'] ?? 'Unknown error',
                    false,
                    time(),
                ))->withInvocationId($invocationId);

                return null;
            }

            $choice = $data['choices'][0] ?? null;

            if ($choice === null) {
                if (isset($data['usage'])) {
                    $usage = $this->extractUsage($data);
                }

                continue;
            }

            $delta = $choice['delta'] ?? [];

            if (!$streamStartEmitted) {
                $streamStartEmitted = true;
                $responseModel = $data['model'] ?? $model;

                yield (new StreamStart(
                    $this->generateEventId(),
                    $provider->name(),
                    $data['model'] ?? $model,
                    time(),
                ))->withInvocationId($invocationId);
            }

            $reasoning = $delta['reasoning_content'] ?? $delta['reasoning'] ?? '';

            if ($reasoning !== '') {
                $reasoningField = isset($delta['reasoning_content']) ? 'reasoning_content' : 'reasoning';
                $currentReasoning .= $reasoning;

                if ($reasoningId === null) {
                    $reasoningId = $this->generateEventId();

                    yield (new ReasoningStart(
                        $this->generateEventId(),
                        $reasoningId,
                        time(),
                    ))->withInvocationId($invocationId);
                }

                yield (new ReasoningDelta(
                    $this->generateEventId(),
                    $reasoningId,
                    $reasoning,
                    time(),
                ))->withInvocationId($invocationId);
            }

            if ($reasoningId !== null && ((isset($delta['content']) && $delta['content'] !== '') || isset($delta['tool_calls']) || isset($delta['executed_tools']))) {
                yield (new ReasoningEnd(
                    $this->generateEventId(),
                    $reasoningId,
                    time(),
                ))->withInvocationId($invocationId);

                $reasoningId = null;
            }

            if (isset($delta['content']) && $delta['content'] !== '') {
                if (!$textStartEmitted) {
                    $textStartEmitted = true;

                    yield (new TextStart(
                        $this->generateEventId(),
                        $messageId,
                        time(),
                    ))->withInvocationId($invocationId);
                }

                $currentText .= $delta['content'];

                yield (new TextDelta(
                    $this->generateEventId(),
                    $messageId,
                    $delta['content'],
                    time(),
                ))->withInvocationId($invocationId);
            }

            foreach ($delta['executed_tools'] ?? [] as $executedTool) {
                yield (new ProviderToolEvent(
                    $this->generateEventId(),
                    (string)($executedTool['index'] ?? ''),
                    (string)($executedTool['name'] ?? $executedTool['type'] ?? ''),
                    $executedTool,
                    isset($executedTool['output']) ? 'completed' : 'in_progress',
                    time(),
                    provider: $provider->name(),
                ))->withInvocationId($invocationId);
            }

            if (isset($delta['tool_calls'])) {
                foreach ($delta['tool_calls'] as $tcDelta) {
                    $idx = $tcDelta['index'] ?? $this->inferToolCallIndex($pendingToolCalls, $tcDelta);

                    if (!isset($pendingToolCalls[$idx])) {
                        $pendingToolCalls[$idx] = [
                            'id' => $tcDelta['id'] ?? '',
                            'name' => $tcDelta['function']['name'] ?? '',
                            'arguments' => '',
                        ];

                        yield from $this->toolInputStart($invocationId, $pendingToolCalls[$idx]['id'], $pendingToolCalls[$idx]['name']);
                    }

                    if (isset($tcDelta['function']['arguments'])) {
                        $pendingToolCalls[$idx]['arguments'] .= $tcDelta['function']['arguments'];

                        yield from $this->toolInputDelta($invocationId, $pendingToolCalls[$idx]['id'], $pendingToolCalls[$idx]['name'], $tcDelta['function']['arguments']);
                    }
                }
            }

            if (isset($choice['finish_reason'])) {
                $finishReason = $choice['finish_reason'];
            }

            if (isset($data['usage'])) {
                $usage = $this->extractUsage($data);
            }
        }

        if ($finishReason === null) {
            return null;
        }

        if ($reasoningId !== null) {
            yield (new ReasoningEnd(
                $this->generateEventId(),
                $reasoningId,
                time(),
            ))->withInvocationId($invocationId);
        }

        if ($textStartEmitted) {
            yield (new TextEnd(
                $this->generateEventId(),
                $messageId,
                time(),
            ))->withInvocationId($invocationId);
        }

        if (Value::filled($pendingToolCalls) && in_array($finishReason, ['tool_calls', 'stop'], true)) {
            $toolCalls = $this->mapStreamToolCalls($pendingToolCalls);

            foreach ($toolCalls as $toolCall) {
                yield (new ToolCallEvent(
                    $this->generateEventId(),
                    $toolCall,
                    time(),
                ))->withInvocationId($invocationId);
            }
        }

        return new StepResponse(
            text: $currentText,
            toolCalls: $toolCalls,
            finishReason: $toolCalls !== []
                ? FinishReason::ToolCalls
                : $this->extractFinishReason(['finish_reason' => $finishReason]),
            usage: $usage ?? new TextUsage(0, 0),
            meta: new Meta($provider->name(), $responseModel),
            replayBlocks: $this->streamReasoningReplayBlocks($reasoningField, $currentReasoning),
        );
    }

    /**
     * Replay blocks for streamed reasoning.
     *
     * OpenAI-compatible servers accept the reasoning field replayed on
     * later turns; providers whose API rejects replayed reasoning fields
     * override this to return an empty list.
     *
     * @param string $reasoningField Reasoning delta field name
     * @param string $reasoning Accumulated reasoning text
     * @return array<int, array<string, mixed>>
     */
    protected function streamReasoningReplayBlocks(string $reasoningField, string $reasoning): array
    {
        return $reasoning === '' ? [] : [['type' => 'reasoning', $reasoningField => $reasoning]];
    }

    /**
     * Infer a tool call delta's index for servers that omit it: a new id, or a second name, starts a new call.
     *
     * @param array<int, array<string, mixed>> $pendingToolCalls Pending tool calls
     * @param array<string, mixed> $tcDelta Tool call delta
     * @return int
     */
    protected function inferToolCallIndex(array $pendingToolCalls, array $tcDelta): int
    {
        $last = end($pendingToolCalls);

        $startsNewCall = $last === false
            || (isset($tcDelta['id']) && $tcDelta['id'] !== $last['id'])
            || (!isset($tcDelta['id']) && isset($tcDelta['function']['name']) && $last['name'] !== '');

        return $startsNewCall ? count($pendingToolCalls) : (int)array_key_last($pendingToolCalls);
    }

    /**
     * Map raw streaming tool call data to ToolCall DTOs.
     *
     * @param array<int, array<string, mixed>> $toolCalls Raw tool calls
     * @return array<int, \Crustum\Ai\Responses\Data\ToolCall>
     */
    protected function mapStreamToolCalls(array $toolCalls): array
    {
        return array_map(
            fn(array $toolCall): ToolCall => new ToolCall(
                $toolCall['id'] ?? '',
                $toolCall['name'] ?? '',
                json_decode($toolCall['arguments'] ?? '{}', true) ?? [],
                $toolCall['id'] ?? null,
            ),
            array_values($toolCalls),
        );
    }

    /**
     * Generate a stream event identifier.
     *
     * @return string
     */
    protected function generateEventId(): string
    {
        return strtolower(Uuid::v7());
    }
}
