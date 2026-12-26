<?php
declare(strict_types=1);

use Cake\Core\Configure;
use Crustum\Ai\TestSuite\AiFlowTrait;

test('AiFlowTrait teardown restores the queue sync setting from before the test', function (): void {
    $host = new class {
        use AiFlowTrait;
    };

    try {
        Configure::write('CrustumQueue.sync', true);
        $host->setupAiFlowCapture();
        Configure::write('CrustumQueue.sync', false);

        $host->cleanupAiFlowCapture();

        expect(Configure::read('CrustumQueue.sync'))->toBeTrue();

        Configure::delete('CrustumQueue.sync');
        $host->setupAiFlowCapture();
        Configure::write('CrustumQueue.sync', true);

        $host->cleanupAiFlowCapture();

        expect(Configure::check('CrustumQueue.sync'))->toBeFalse();
    } finally {
        Configure::delete('CrustumQueue.sync');
    }
});
