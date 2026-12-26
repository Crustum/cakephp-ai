<?php
declare(strict_types=1);

namespace Crustum\Ai\Responses\Data;

use Cake\Collection\CollectionInterface;
use JsonSerializable;

/**
 * Meta
 *
 * Metadata about an AI response including provider information and citations.
 */
class Meta implements JsonSerializable
{
    /**
     * @var \Cake\Collection\CollectionInterface<int, \Crustum\Ai\Responses\Data\Citation> Citations.
     */
    public CollectionInterface $citations;

    /**
     * Constructor
     *
     * @param string|null $provider The provider name.
     * @param string|null $model The model name.
     * @param \Cake\Collection\CollectionInterface<int, \Crustum\Ai\Responses\Data\Citation>|array<int, \Crustum\Ai\Responses\Data\Citation>|null $citations Citations.
     */
    public function __construct(
        public ?string $provider = null,
        public ?string $model = null,
        CollectionInterface|array|null $citations = null,
    ) {
        $this->citations = match (true) {
            $citations instanceof CitationCollection => $citations,
            $citations instanceof CollectionInterface => new CitationCollection($citations->toList()),
            default => new CitationCollection($citations ?? []),
        };
    }

    /**
     * Get the instance as an array.
     *
     * @return array<string, mixed> The array representation.
     */
    public function toArray(): array
    {
        return [
            'provider' => $this->provider,
            'model' => $this->model,
            'citations' => $this->citations
                ->map(static fn(Citation $citation): array => $citation->toArray())
                ->toList(),
        ];
    }

    /**
     * Get the JSON serializable representation of the instance.
     *
     * @return array<string, mixed> The JSON serializable data.
     */
    public function jsonSerialize(): mixed
    {
        return $this->toArray();
    }
}
