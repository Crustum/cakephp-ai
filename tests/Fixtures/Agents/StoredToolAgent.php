<?php
declare(strict_types=1);

namespace Crustum\Ai\Test\Fixtures\Agents;

use Crustum\Ai\Attributes\MaxSteps;
use Crustum\Ai\Contracts\Agent;
use Crustum\Ai\Contracts\HasProviderOptions;
use Crustum\Ai\Contracts\HasTools;
use Crustum\Ai\Enums\Lab;
use Crustum\Ai\Test\Fixtures\Tools\FixedNumberGenerator;
use Crustum\Ai\Trait\PromptableTrait;

#[MaxSteps(10)]
class StoredToolAgent implements Agent, HasProviderOptions, HasTools
{
    use PromptableTrait;

    /**
     * @param array<string, mixed> $options Additional provider options
     */
    public function __construct(protected array $options = [])
    {
    }

    public function instructions(): string
    {
        return 'You are a helpful assistant that generates numbers.';
    }

    public function tools(): iterable
    {
        return [new FixedNumberGenerator()];
    }

    /**
     * @param \Crustum\Ai\Enums\Lab|string $provider Provider identifier
     * @return array<string, mixed>
     */
    public function providerOptions(Lab|string $provider): array
    {
        return ['store' => true, ...$this->options];
    }
}
