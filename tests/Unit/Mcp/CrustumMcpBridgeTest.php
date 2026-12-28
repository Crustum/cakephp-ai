<?php
declare(strict_types=1);

use Crustum\Ai\Contracts\Tool;
use Crustum\Ai\Mcp\CrustumMcpBridge;

test('crustum bridge rejects unsupported values with a domain exception', function (): void {
    $bridge = new CrustumMcpBridge();

    expect($bridge->supports(new stdClass()))->toBeFalse()
        ->and(fn(): Tool => $bridge->wrap(new stdClass()))
        ->toThrow(InvalidArgumentException::class, 'stdClass')
        ->and(fn(): Tool => $bridge->wrap('not-a-tool'))
        ->toThrow(InvalidArgumentException::class, 'string');
});
