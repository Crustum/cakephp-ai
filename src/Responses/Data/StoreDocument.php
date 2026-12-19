<?php
declare(strict_types=1);

namespace Crustum\Ai\Responses\Data;

use Crustum\Ai\Contracts\Files\HasProviderId;
use Crustum\Ai\Enums\StoreDocumentStatus;
use JsonSerializable;

/**
 * Store document data.
 *
 * Represents a document within a vector store.
 */
class StoreDocument implements HasProviderId, JsonSerializable
{
    /**
     * Constructor.
     *
     * @param string $id Document ID within the vector store
     * @param string|null $fileId File ID the document was created from, if the provider returns it
     * @param \Crustum\Ai\Enums\StoreDocumentStatus|null $status Processing status
     * @param array<string, mixed> $metadata Document metadata
     */
    public function __construct(
        public readonly string $id,
        public readonly ?string $fileId = null,
        public readonly ?StoreDocumentStatus $status = null,
        public readonly array $metadata = [],
    ) {
    }

    /**
     * Get the provider ID of the document within the vector store.
     */
    public function id(): string
    {
        return $this->id;
    }

    /**
     * Get the provider ID of the file the document was created from, if the provider returns it.
     */
    public function fileId(): ?string
    {
        return $this->fileId;
    }

    /**
     * Determine if the provider has finished processing the document.
     */
    public function completed(): bool
    {
        return $this->status === StoreDocumentStatus::Completed;
    }

    /**
     * Get the instance as an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'file_id' => $this->fileId,
            'status' => $this->status?->value,
            'metadata' => $this->metadata,
        ];
    }

    /**
     * Get the JSON serializable representation.
     */
    public function jsonSerialize(): mixed
    {
        return $this->toArray();
    }
}
