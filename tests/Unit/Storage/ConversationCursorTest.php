<?php
declare(strict_types=1);

use Crustum\Ai\Storage\ConversationCursor;

test('cursor encoding is url-safe and round-trips', function (): void {
    $cursor = new ConversationCursor('>>>???');
    $encoded = $cursor->encode();

    expect($encoded)->toMatch('/^[A-Za-z0-9_-]+$/')
        ->and(ConversationCursor::decode($encoded)?->lastId)->toBe('>>>???');
});

test('cursor decoding still accepts legacy standard base64 tokens', function (): void {
    $legacy = base64_encode((string)json_encode(['last_id' => '>>>???']));

    expect(ConversationCursor::decode($legacy)?->lastId)->toBe('>>>???');
});

test('an empty cursor decodes to null (first page)', function (): void {
    expect(ConversationCursor::decode(''))->toBeNull();
});

test('a malformed non-empty cursor is rejected', function (string $encoded): void {
    expect(fn(): ?ConversationCursor => ConversationCursor::decode($encoded))
        ->toThrow(InvalidArgumentException::class, 'Invalid conversation cursor.');
})->with([
    'not base64' => ['!!!not-base64!!!'],
    'base64 of non-json' => [base64_encode('not json')],
    'json without last_id' => [base64_encode('{"other":1}')],
    'empty last_id' => [base64_encode('{"last_id":""}')],
    'non-string last_id' => [base64_encode('{"last_id":42}')],
]);
