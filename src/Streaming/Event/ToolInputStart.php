<?php
declare(strict_types=1);

namespace Crustum\Ai\Streaming\Event;

/**
 * Tool input start event.
 *
 * Fired when a tool call's input starts streaming during a streaming response.
 */
class ToolInputStart extends StreamEvent
{
    /**
     * Constructor.
     *
     * @param string $id Event ID
     * @param string $toolId Tool call identifier
     * @param string $toolName Tool name
     * @param int $timestamp Unix timestamp
     */
    public function __construct(
        public string $id,
        public string $toolId,
        public string $toolName,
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
            'type' => 'tool_input_start',
            'tool_id' => $this->toolId,
            'tool_name' => $this->toolName,
            'timestamp' => $this->timestamp,
        ];
    }
}
