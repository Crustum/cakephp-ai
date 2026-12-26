<?php
declare(strict_types=1);

use Cake\I18n\DateTime;
use Crustum\Ai\Storage\StoredMessage;

test('stored message timestamp survives a toArray round trip', function (): void {
    $message = new StoredMessage('m1', 'user', 'hi', new DateTime('2026-01-02T03:04:05+00:00'));

    $restored = StoredMessage::fromArray($message->toArray());

    expect($restored->createdAt)->not->toBeNull()
        ->and($restored->createdAt?->format(DateTime::ATOM))->toBe('2026-01-02T03:04:05+00:00');
});

test('stored message accepts the persisted created key', function (): void {
    $restored = StoredMessage::fromArray([
        'id' => 'm1',
        'role' => 'user',
        'content' => 'hi',
        'created' => '2026-01-02 03:04:05+00:00',
    ]);

    expect($restored->createdAt?->format(DateTime::ATOM))->toBe('2026-01-02T03:04:05+00:00');
});
