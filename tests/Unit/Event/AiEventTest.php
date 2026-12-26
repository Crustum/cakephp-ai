<?php
declare(strict_types=1);

use Crustum\Ai\Event\AgentPrompted;
use Crustum\Ai\Event\AiEvent;

test('every concrete event declares its name as a class constant', function (): void {
    $missing = [];

    foreach (glob(dirname(__DIR__, 3) . DS . 'src' . DS . 'Event' . DS . '*.php') ?: [] as $file) {
        $shortName = basename($file, '.php');

        if ($shortName === 'AiEvent') {
            continue;
        }

        $class = 'Crustum\\Ai\\Event\\' . $shortName;
        $constant = (new ReflectionClass($class))->getConstant('NAME');

        if (!is_string($constant) || $constant === '') {
            $missing[] = $shortName;
        }
    }

    expect($missing)->toBeEmpty();
});

test('event names keep their established values', function (): void {
    expect(AgentPrompted::eventName())->toBe('Ai.agentPrompted');
});

test('a custom event subclass without a name constant still derives its name', function (): void {
    $event = new class extends AiEvent {
        public function __construct()
        {
            parent::__construct();
        }
    };

    expect($event->getName())->toStartWith('Ai.');
});
