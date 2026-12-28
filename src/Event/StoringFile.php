<?php
declare(strict_types=1);

namespace Crustum\Ai\Event;

use Crustum\Ai\Contracts\Files\StorableFile;
use Crustum\Ai\Providers\Provider;

/**
 * Dispatched before a file is stored.
 *
 * @extends \Crustum\Ai\Event\AiEvent<\Crustum\Ai\Providers\Provider>
 */
class StoringFile extends AiEvent
{
    /**
     * Event name.
     */
    protected const NAME = 'Ai.storingFile';

    /**
     * Constructor.
     *
     * @param string $invocationId Invocation identifier
     * @param \Crustum\Ai\Providers\Provider $provider Provider instance
     * @param \Crustum\Ai\Contracts\Files\StorableFile $file File being stored
     */
    public function __construct(
        public string $invocationId,
        public Provider $provider,
        public StorableFile $file,
    ) {
        parent::__construct([
            'invocationId' => $invocationId,
            'provider' => $provider,
            'file' => $file,
        ], $provider);
    }
}
