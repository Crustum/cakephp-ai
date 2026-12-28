<?php
declare(strict_types=1);

namespace Crustum\Ai\Event;

use Cake\Collection\Collection;
use Crustum\Ai\Providers\Provider;
use DateInterval;

/**
 * Dispatched before a store is created.
 *
 * @extends \Crustum\Ai\Event\AiEvent<\Crustum\Ai\Providers\Provider>
 */
class CreatingStore extends AiEvent
{
    /**
     * Event name.
     */
    protected const NAME = 'Ai.creatingStore';

    /**
     * Constructor.
     *
     * @param string $invocationId Invocation identifier
     * @param \Crustum\Ai\Providers\Provider $provider Provider instance
     * @param string $storeName Store name
     * @param string|null $description Store description
     * @param \Cake\Collection\Collection<int, string> $fileIds File identifiers
     * @param \DateInterval|null $expiresWhenIdleFor Idle expiration interval
     */
    public function __construct(
        public string $invocationId,
        public Provider $provider,
        public string $storeName,
        public ?string $description,
        public Collection $fileIds,
        public ?DateInterval $expiresWhenIdleFor,
    ) {
        parent::__construct([
            'invocationId' => $invocationId,
            'provider' => $provider,
            'storeName' => $storeName,
            'name' => $storeName,
            'description' => $description,
            'fileIds' => $fileIds,
            'expiresWhenIdleFor' => $expiresWhenIdleFor,
        ], $provider);
    }
}
