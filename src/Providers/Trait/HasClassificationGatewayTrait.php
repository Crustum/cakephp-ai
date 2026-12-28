<?php
declare(strict_types=1);

namespace Crustum\Ai\Providers\Trait;

use Crustum\Ai\Contracts\Gateway\ClassificationGateway;
use LogicException;

/**
 * Provides classification gateway access for AI providers.
 */
trait HasClassificationGatewayTrait
{
    protected ?ClassificationGateway $classificationGateway = null;

    /**
     * Get the provider's classification gateway.
     *
     * @return \Crustum\Ai\Contracts\Gateway\ClassificationGateway
     */
    public function classificationGateway(): ClassificationGateway
    {
        return $this->classificationGateway
            ?? throw new LogicException(sprintf('No classification gateway configured on [%s].', static::class));
    }

    /**
     * Set the provider's classification gateway.
     *
     * @param \Crustum\Ai\Contracts\Gateway\ClassificationGateway $gateway Classification gateway
     * @return $this
     */
    public function useClassificationGateway(ClassificationGateway $gateway): static
    {
        $this->classificationGateway = $gateway;

        return $this;
    }
}
