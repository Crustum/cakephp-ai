<?php
declare(strict_types=1);

namespace Crustum\Ai\Streaming\Event;

use Crustum\Ai\Responses\Data\TextUsage;

/**
 * Error event.
 *
 * Represents an error that occurred during streaming.
 */
class Error extends StreamEvent
{
    /**
     *  Error type
     *
     * @var string
     */
    public string $type;

    /**
     * Constructor.
     *
     * @param string $id Event ID
     * @param string|int $type Error type
     * @param string $message Error message
     * @param bool $recoverable Whether the error is recoverable
     * @param int $timestamp Unix timestamp
     * @param array<string, mixed>|null $metadata Optional metadata
     * @param \Crustum\Ai\Responses\Data\TextUsage|null $usage The usage the provider reported before the stream failed, if any
     */
    public function __construct(
        public string $id,
        string|int $type,
        public string $message,
        public bool $recoverable,
        public int $timestamp,
        public ?array $metadata = null,
        public ?TextUsage $usage = null,
    ) {
        $this->type = (string)$type;
    }

    /**
     * Get the name the event is broadcast under.
     *
     * @return string
     */
    public function broadcastAs(): string
    {
        return $this->type === 'stream_failed' ? $this->type : 'error';
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'invocation_id' => $this->invocationId,
            'type' => $this->type,
            'message' => $this->message,
            'recoverable' => $this->recoverable,
            'timestamp' => $this->timestamp,
            'metadata' => $this->metadata,
            'usage' => $this->usage?->toArray(),
        ];
    }
}
