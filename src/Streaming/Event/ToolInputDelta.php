<?php
declare(strict_types=1);

namespace Crustum\Ai\Streaming\Event;

/**
 * Tool input delta event.
 *
 * Carries a fragment of a tool call's input as it streams in.
 */
class ToolInputDelta extends StreamEvent
{
    /**
     * Constructor.
     *
     * @param string $id Event ID
     * @param string $toolId Tool call identifier
     * @param string $delta Input fragment
     * @param int $timestamp Unix timestamp
     */
    public function __construct(
        public string $id,
        public string $toolId,
        public string $delta,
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
            'type' => 'tool_input_delta',
            'tool_id' => $this->toolId,
            'delta' => $this->delta,
            'timestamp' => $this->timestamp,
        ];
    }
}
