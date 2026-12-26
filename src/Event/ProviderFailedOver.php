<?php
declare(strict_types=1);

namespace Crustum\Ai\Event;

use Crustum\Ai\Contracts\Providers\Provider;
use Crustum\Ai\Exception\FailoverableException;

/**
 * Provider Failed Over Event
 *
 * Dispatched when an AI provider fails and the system fails over to another provider.
 *
 * @extends \Crustum\Ai\Event\AiEvent<object>
 */
class ProviderFailedOver extends AiEvent
{
    /**
     * Event name.
     */
    protected const NAME = 'Ai.providerFailedOver';

    /**
     * Constructor.
     *
     * @param \Crustum\Ai\Contracts\Providers\Provider $provider Provider that failed
     * @param string $model Model that failed
     * @param \Crustum\Ai\Exception\FailoverableException $exception The exception that caused the failover
     */
    public function __construct(
        public Provider $provider,
        public string $model,
        public FailoverableException $exception,
    ) {
        parent::__construct([
            'from' => $provider->name(),
            'to' => $model,
            'exception' => $exception,
            'provider' => $provider,
            'model' => $model,
        ], $provider);
    }
}
