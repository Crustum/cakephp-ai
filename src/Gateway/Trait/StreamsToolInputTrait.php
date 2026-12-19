<?php
declare(strict_types=1);

namespace Crustum\Ai\Gateway\Trait;

use Crustum\Ai\Responses\Data\FinishReason;
use Crustum\Ai\Streaming\Event\ToolInputDelta;
use Crustum\Ai\Streaming\Event\ToolInputStart;
use Crustum\Ai\Utility\Value;
use Generator;

/**
 * Streams a tool call's input as it arrives.
 */
trait StreamsToolInputTrait
{
    /**
     * Get the event that starts streaming a tool call's input, once its ID and name are known.
     *
     * @param string $invocationId Invocation identifier
     * @param string|null $toolId Tool call identifier
     * @param string|null $toolName Tool name
     * @return \Generator<int, \Crustum\Ai\Streaming\Event\ToolInputStart>
     */
    protected function toolInputStart(string $invocationId, ?string $toolId, ?string $toolName): Generator
    {
        if (Value::filled($toolId) && Value::filled($toolName)) {
            yield (new ToolInputStart($this->generateEventId(), $toolId, $toolName, time()))->withInvocationId($invocationId);
        }
    }

    /**
     * Get the event that carries a fragment of a tool call's input.
     *
     * @param string $invocationId Invocation identifier
     * @param string|null $toolId Tool call identifier
     * @param string|null $toolName Tool name
     * @param string $delta Input fragment
     * @return \Generator<int, \Crustum\Ai\Streaming\Event\ToolInputDelta>
     */
    protected function toolInputDelta(string $invocationId, ?string $toolId, ?string $toolName, string $delta): Generator
    {
        if ($delta !== '' && Value::filled($toolId) && Value::filled($toolName)) {
            yield (new ToolInputDelta($this->generateEventId(), $toolId, $delta, time()))->withInvocationId($invocationId);
        }
    }

    /**
     * Determine if a streamed tool input arrived whole rather than cut off partway.
     *
     * @param string $input Streamed tool input
     * @return bool
     */
    protected function isCompleteToolInput(string $input): bool
    {
        return $input === '' || json_validate($input);
    }

    /**
     * Determine if the length limit cut off a tool call's input, leaving the call for the loop to report as failed.
     *
     * @param string $input Streamed tool input
     * @param \Crustum\Ai\Responses\Data\FinishReason $finishReason Finish reason
     * @return bool
     */
    protected function wasCutOff(string $input, FinishReason $finishReason): bool
    {
        return $finishReason === FinishReason::Length && !$this->isCompleteToolInput($input);
    }

    /**
     * Generate a unique ID for a stream event.
     *
     * @return string
     */
    abstract protected function generateEventId(): string;
}
