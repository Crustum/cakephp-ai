<?php
declare(strict_types=1);

namespace Crustum\Ai\Test\Fixtures\Agents;

use Crustum\Ai\Contracts\Agent;
use Crustum\Ai\Contracts\HasProviderOptions;
use Crustum\Ai\Enums\Lab;
use Crustum\Ai\Trait\PromptableTrait;

class LabProviderOptionsAgent implements Agent, HasProviderOptions
{
    use PromptableTrait;

    /**
     * @param array<string, array<string, mixed>> $options The options keyed by provider name.
     */
    public function __construct(public array $options = [])
    {
    }

    public function instructions(): string
    {
        return 'You are a helpful assistant.';
    }

    public function providerOptions(Lab|string $provider): array
    {
        return $this->options[$provider instanceof Lab ? $provider->value : $provider] ?? [];
    }
}
