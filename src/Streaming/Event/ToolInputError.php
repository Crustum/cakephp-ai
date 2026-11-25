<?php
declare(strict_types=1);

namespace Crustum\Ai\Streaming\Event;

/**
 * Tool input error event.
 *
 * Fired for a tool call whose input started streaming but never completed,
 * such as one cut off by the token limit.
 */
class ToolInputError extends StreamEvent
{
    /**
     * Constructor.
     *
     * @param string $id Event ID
     * @param string $toolId Tool call identifier
     * @param string $toolName Tool name
     * @param string $input Partial input received before the cutoff
     * @param string $error Error message
     * @param int $timestamp Unix timestamp
     */
    public function __construct(
        public string $id,
        public string $toolId,
        public string $toolName,
        public string $input,
        public string $error,
        public int $timestamp,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'invocation_id' => $this->invocationId,
            'type' => 'tool_input_error',
            'tool_id' => $this->toolId,
            'tool_name' => $this->toolName,
            'input' => $this->input,
            'error' => $this->error,
            'timestamp' => $this->timestamp,
        ];
    }
}
