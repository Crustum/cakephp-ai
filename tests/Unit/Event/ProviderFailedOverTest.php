<?php
declare(strict_types=1);

use Cake\Event\EventManager;
use Crustum\Ai\Ai;
use Crustum\Ai\Event\AgentFailedOver;
use Crustum\Ai\Event\ProviderFailedOver;
use Crustum\Ai\Exception\RateLimitedException;
use Crustum\Ai\Test\Fixtures\Agents\AssistantAgent;
use Crustum\Ai\TestSuite\AiFlow;
use Crustum\Ai\TestSuite\Capture\EventCapture;

test('provider failed over event exposes provider model and exception', function (): void {
    $provider = Ai::manager()->provider('anthropic');
    $exception = RateLimitedException::forProvider('anthropic');
    $event = new ProviderFailedOver($provider, 'claude-test', $exception);

    expect($event->getName())->toBe('Ai.providerFailedOver')
        ->and($event->provider)->toBe($provider)
        ->and($event->model)->toBe('claude-test')
        ->and($event->exception)->toBe($exception)
        ->and($event->getSubject())->toBe($provider)
        ->and($event->getData('from'))->toBe($provider->name())
        ->and($event->getData('to'))->toBe('claude-test');
});

test('agent failed over event extends provider failed over', function (): void {
    $provider = Ai::manager()->provider('anthropic');
    $agent = new AssistantAgent();
    $exception = RateLimitedException::forProvider('anthropic');
    $event = new AgentFailedOver('invocation-1', $agent, $provider, 'claude-test', $exception);

    expect($event)->toBeInstanceOf(ProviderFailedOver::class)
        ->and($event->getName())->toBe('Ai.agentFailedOver')
        ->and($event->invocationId)->toBe('invocation-1')
        ->and($event->agent)->toBe($agent)
        ->and($event->provider)->toBe($provider)
        ->and($event->model)->toBe('claude-test')
        ->and($event->exception)->toBe($exception)
        ->and($event->getSubject())->toBe($agent)
        ->and($event->getData('agent'))->toBe($agent);
});

test('provider failed over assertion also matches agent failed over events', function (): void {
    $provider = Ai::manager()->provider('anthropic');
    $event = new AgentFailedOver(
        'invocation-1',
        new AssistantAgent(),
        $provider,
        'claude-test',
        RateLimitedException::forProvider('anthropic'),
    );

    EventCapture::start();

    try {
        EventManager::instance()->dispatch($event);

        AiFlow::assertProviderFailedOver($provider->name(), 'claude-test');

        expect(true)->toBeTrue();
    } finally {
        EventCapture::reset();
    }
});
