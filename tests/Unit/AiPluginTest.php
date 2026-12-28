<?php
declare(strict_types=1);

namespace Crustum\Ai\Test\Unit;

use Cake\Core\Configure;
use Cake\Core\Plugin;
use Crustum\Ai\AiPlugin;

/**
 * AiPlugin Test
 */
test('plugin loads correctly', function (): void {
    $plugin = new AiPlugin();

    expect($plugin->getName())->toBe('Ai');
});

test('configuration loads', function (): void {
    $plugin = Plugin::getCollection()->get('Ai');

    expect($plugin)->toBeInstanceOf(AiPlugin::class);
    expect(Configure::check('Ai'))->toBeTrue();
    expect(Configure::read('Ai.defaultProvider'))->toBe('openrouter');
});
