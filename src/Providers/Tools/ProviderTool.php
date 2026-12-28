<?php
declare(strict_types=1);

namespace Crustum\Ai\Providers\Tools;

use Closure;
use Crustum\Ai\Contracts\HasProviderOptions;
use Crustum\Ai\Enums\Lab;
use Laravel\SerializableClosure\SerializableClosure;

/**
 * Base class for provider-specific tools.
 *
 * Provides functionality for attaching provider-specific options
 * to tool payloads, supporting both static arrays and dynamic closures.
 */
abstract class ProviderTool implements HasProviderOptions
{
    /**
     * Provider-specific options.
     *
     * @var \Laravel\SerializableClosure\SerializableClosure|array<string, mixed>
     */
    protected array|SerializableClosure $providerOptions = [];

    /**
     * Attach provider-specific options to the tool payload.
     *
     * Closures may only capture serializable values.
     *
     * @param \Closure(\Crustum\Ai\Enums\Lab|string): ?array<string, mixed>|array<string, mixed> $options Provider options
     */
    public function withProviderOptions(array|Closure $options): static
    {
        $this->providerOptions = $options instanceof Closure
            ? new SerializableClosure($options)
            : $options;

        return $this;
    }

    /**
     * Get the provider-specific options for the given provider.
     *
     * @param \Crustum\Ai\Enums\Lab|string $provider The provider
     * @return array<string, mixed>
     */
    public function providerOptions(Lab|string $provider): array
    {
        return $this->providerOptions instanceof SerializableClosure
            ? ($this->providerOptions)($provider) ?: []
            : $this->providerOptions;
    }
}
