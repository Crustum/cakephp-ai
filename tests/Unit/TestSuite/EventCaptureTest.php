<?php
declare(strict_types=1);

use Cake\Event\EventManager;
use Crustum\Ai\Ai;
use Crustum\Ai\Event\AudioFailed;
use Crustum\Ai\Prompts\AudioPrompt;
use Crustum\Ai\TestSuite\Capture\EventCapture;

test('default captured events include every concrete AI event class', function (): void {
    $missing = [];

    foreach (glob(dirname(__DIR__, 3) . DS . 'src' . DS . 'Event' . DS . '*.php') ?: [] as $file) {
        $shortName = basename($file, '.php');

        if ($shortName === 'AiEvent') {
            continue;
        }

        $class = 'Crustum\\Ai\\Event\\' . $shortName;

        if (!in_array($class, EventCapture::DEFAULT_EVENTS, true)) {
            $missing[] = $shortName;
        }
    }

    expect($missing)->toBeEmpty();
});

test('failure events are recorded by default capture', function (): void {
    $provider = Ai::manager()->provider('openai');
    $event = new AudioFailed(
        'invocation-1',
        $provider,
        'gpt-audio',
        new AudioPrompt('hi', 'voice', null, $provider, 'gpt-audio'),
        new RuntimeException('boom'),
    );

    EventCapture::start();

    try {
        EventManager::instance()->dispatch($event);

        expect(EventCapture::eventsOf(AudioFailed::class))->toHaveCount(1);
    } finally {
        EventCapture::reset();
    }
});
