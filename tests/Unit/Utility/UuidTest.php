<?php
declare(strict_types=1);

use Crustum\Ai\Utility\Uuid;

test('v7 generates lowercase version 7 variant uuids', function (): void {
    $id = Uuid::v7();

    expect($id)->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/');
});

test('v7 embeds the current millisecond timestamp', function (): void {
    $before = intval(microtime(true) * 1000);
    $id = Uuid::v7();
    $after = intval(microtime(true) * 1000);

    $timestamp = hexdec(substr(str_replace('-', '', $id), 0, 12));

    expect($timestamp)->toBeGreaterThanOrEqual($before - 1)
        ->and($timestamp)->toBeLessThanOrEqual($after + 1);
});

test('v7 values are strictly increasing in generation order', function (): void {
    $ids = [];

    for ($i = 0; $i < 5000; $i++) {
        $ids[] = Uuid::v7();
    }

    $sorted = $ids;
    sort($sorted);

    expect($sorted)->toBe($ids)
        ->and(array_unique($ids))->toHaveCount(5000);
});
