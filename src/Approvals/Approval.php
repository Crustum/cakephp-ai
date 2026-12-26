<?php
declare(strict_types=1);

namespace Crustum\Ai\Approvals;

/**
 * Value object representing a required tool approval.
 */
class Approval
{
    /**
     * @param string|null $reason Optional reason the tool requires approval
     * @param array<string, mixed>|null $inputSchema Input schema the pause waits on
     * @param array<string, mixed>|null $data Optional payload for the client to render
     */
    public function __construct(
        public readonly ?string $reason = null,
        public readonly ?array $inputSchema = null,
        public readonly ?array $data = null,
    ) {
    }

    /**
     * Create a required approval, optionally carrying a payload for the client to render.
     *
     * @param string|null $reason Optional reason the tool requires approval
     * @param array<string, mixed>|null $data Optional payload for the client to render
     */
    public static function required(?string $reason = null, ?array $data = null): self
    {
        return new self($reason, data: $data);
    }
}
