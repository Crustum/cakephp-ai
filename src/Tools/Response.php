<?php
declare(strict_types=1);

namespace Crustum\Ai\Tools;

use Stringable;

/**
 * Tool Response
 *
 * A tool result carrying text for the model alongside data for the client.
 */
class Response implements Stringable
{
    /**
     * Create a new tool response.
     *
     * @param \Stringable|string $text Text the model reads
     * @param array<string, mixed>|null $data Data returned for the client, never read by the model
     */
    public function __construct(
        public readonly Stringable|string $text,
        public readonly ?array $data = null,
    ) {
    }

    /**
     * Get the text the model reads.
     *
     * @return string
     */
    public function __toString(): string
    {
        return (string)$this->text;
    }
}
