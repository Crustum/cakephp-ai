<?php
declare(strict_types=1);

namespace Crustum\Ai\Providers\Trait;

use Crustum\Ai\Contracts\Gateway\RerankingGateway;
use LogicException;

/**
 * Provides reranking gateway access for AI providers.
 */
trait HasRerankingGatewayTrait
{
    protected ?RerankingGateway $rerankingGateway = null;

    /**
     * Get the provider's reranking gateway.
     *
     * @return \Crustum\Ai\Contracts\Gateway\RerankingGateway
     */
    public function rerankingGateway(): RerankingGateway
    {
        return $this->rerankingGateway
            ?? throw new LogicException(sprintf('No reranking gateway configured on [%s].', static::class));
    }

    /**
     * Set the provider's reranking gateway.
     *
     * @param \Crustum\Ai\Contracts\Gateway\RerankingGateway $gateway Reranking gateway
     * @return $this
     */
    public function useRerankingGateway(RerankingGateway $gateway): static
    {
        $this->rerankingGateway = $gateway;

        return $this;
    }
}
