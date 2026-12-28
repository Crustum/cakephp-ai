<?php
declare(strict_types=1);

namespace Crustum\Ai\Providers\Trait;

use Crustum\Ai\Contracts\Gateway\StoreGateway;
use LogicException;

/**
 * Provides store gateway access for AI providers.
 */
trait HasStoreGatewayTrait
{
    protected ?StoreGateway $storeGateway = null;

    /**
     * Get the provider's store gateway.
     *
     * @return \Crustum\Ai\Contracts\Gateway\StoreGateway
     */
    public function storeGateway(): StoreGateway
    {
        return $this->storeGateway
            ?? throw new LogicException(sprintf('No store gateway configured on [%s].', static::class));
    }

    /**
     * Set the provider's store gateway.
     *
     * @param \Crustum\Ai\Contracts\Gateway\StoreGateway $gateway Store gateway
     * @return $this
     */
    public function useStoreGateway(StoreGateway $gateway): static
    {
        $this->storeGateway = $gateway;

        return $this;
    }
}
