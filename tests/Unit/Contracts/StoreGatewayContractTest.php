<?php
declare(strict_types=1);

use Cake\Collection\CollectionInterface;
use Cake\Event\EventManager;
use Cake\Event\EventManagerInterface;
use Crustum\Ai\Contracts\Gateway\StoreGateway;
use Crustum\Ai\Contracts\Providers\StoreProvider;
use Crustum\Ai\Providers\Provider;
use Crustum\Ai\Providers\Trait\HasStoreGatewayTrait;
use Crustum\Ai\Providers\Trait\ManagesStoresTrait;
use JMac\Testing\Double;

test('store listing is not a required interface method', function (): void {
    expect(method_exists(StoreGateway::class, 'listFiles'))->toBeFalse()
        ->and(method_exists(StoreProvider::class, 'listStoreFiles'))->toBeFalse();
});

test('listing through a gateway without listing support throws a logic exception', function (): void {
    $provider = new class (['name' => 'custom', 'driver' => 'custom']) extends Provider {
        use HasStoreGatewayTrait;
        use ManagesStoresTrait;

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

    $provider->useStoreGateway(Double::for(StoreGateway::class));

    expect(fn(): CollectionInterface => $provider->listStoreFiles('store-1'))
        ->toThrow(LogicException::class, 'does not support listing store files');
});
