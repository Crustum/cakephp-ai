<?php
declare(strict_types=1);

use Cake\Event\EventManager;
use Cake\Event\EventManagerInterface;
use Crustum\Ai\Contracts\Gateway\Gateway;
use Crustum\Ai\Gateway\Anthropic\AnthropicGateway;
use Crustum\Ai\Providers\Provider;
use Crustum\Ai\Providers\Trait\HasAudioGatewayTrait;
use Crustum\Ai\Providers\Trait\HasClassificationGatewayTrait;
use Crustum\Ai\Providers\Trait\HasEmbeddingGatewayTrait;
use Crustum\Ai\Providers\Trait\HasFileGatewayTrait;
use Crustum\Ai\Providers\Trait\HasImageGatewayTrait;
use Crustum\Ai\Providers\Trait\HasRerankingGatewayTrait;
use Crustum\Ai\Providers\Trait\HasStoreGatewayTrait;
use Crustum\Ai\Providers\Trait\HasTextGatewayTrait;
use Crustum\Ai\Providers\Trait\HasTranscriptionGatewayTrait;

test('trait gateway access without a configured gateway throws a logic exception', function (): void {
    $provider = new class (['name' => 'custom', 'driver' => 'custom']) extends Provider {
        use HasAudioGatewayTrait;
        use HasClassificationGatewayTrait;
        use HasEmbeddingGatewayTrait;
        use HasFileGatewayTrait;
        use HasImageGatewayTrait;
        use HasRerankingGatewayTrait;
        use HasStoreGatewayTrait;
        use HasTextGatewayTrait;
        use HasTranscriptionGatewayTrait;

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
        ->and(fn() => $provider->fileGateway())->toThrow(LogicException::class, 'No file gateway configured')
        ->and(fn() => $provider->audioGateway())->toThrow(LogicException::class, 'No audio gateway configured')
        ->and(fn() => $provider->classificationGateway())->toThrow(LogicException::class, 'No classification gateway configured')
        ->and(fn() => $provider->embeddingGateway())->toThrow(LogicException::class, 'No embedding gateway configured')
        ->and(fn() => $provider->imageGateway())->toThrow(LogicException::class, 'No image gateway configured')
        ->and(fn() => $provider->rerankingGateway())->toThrow(LogicException::class, 'No reranking gateway configured')
        ->and(fn() => $provider->storeGateway())->toThrow(LogicException::class, 'No store gateway configured')
        ->and(fn() => $provider->transcriptionGateway())->toThrow(LogicException::class, 'No transcription gateway configured');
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
