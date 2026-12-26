<?php
declare(strict_types=1);

use Cake\Event\EventManager;
use Cake\Event\EventManagerInterface;
use Crustum\Ai\Contracts\Gateway\Gateway;
use Crustum\Ai\Gateway\Anthropic\AnthropicGateway;
use Crustum\Ai\Providers\Provider;
use Crustum\Ai\Providers\Trait\HasFileGatewayTrait;
use Crustum\Ai\Providers\Trait\HasTextGatewayTrait;

test('trait gateway access without a configured gateway throws a logic exception', function (): void {
    $provider = new class (['name' => 'custom', 'driver' => 'custom']) extends Provider {
        use HasFileGatewayTrait;
        use HasTextGatewayTrait;

        /**
         * @param array<string, mixed> $config Provider configuration
         * @param \Cake\Event\EventManagerInterface|null $events Event manager instance
         */
        public function __construct(array $config, ?EventManagerInterface $events = null)
        {
            $this->config = $config;
            $this->events = $events ?? EventManager::instance();
        }
    };

    expect(fn() => $provider->textGateway())->toThrow(LogicException::class, 'No text gateway configured')
        ->and(fn() => $provider->fileGateway())->toThrow(LogicException::class, 'No file gateway configured');
});

test('gateway injected through the base constructor remains the trait fallback', function (): void {
    $gateway = new AnthropicGateway(EventManager::instance());

    $provider = new class ($gateway, ['name' => 'custom', 'driver' => 'custom'], EventManager::instance()) extends Provider {
        use HasTextGatewayTrait;

        /**
         * @param \Crustum\Ai\Contracts\Gateway\Gateway $gateway Gateway instance
         * @param array<string, mixed> $config Provider configuration
         * @param \Cake\Event\EventManagerInterface $events Event manager instance
         */
        public function __construct(Gateway $gateway, array $config, EventManagerInterface $events)
        {
            parent::__construct($gateway, $config, $events);
        }
    };

    expect($provider->textGateway())->toBe($gateway);
});
