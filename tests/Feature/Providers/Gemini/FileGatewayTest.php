<?php
declare(strict_types=1);

use Cake\Core\Configure;
use Crustum\Ai\Ai;
use Crustum\Ai\Exception\InvalidApiKeyException;
use Crustum\Ai\Files;
use Crustum\Ai\Files\Document;

beforeEach(function (): void {
    Configure::write('Ai.providers.gemini', [

        ...(array)Configure::read('Ai.providers.gemini'),
        'key' => 'test-gemini-key',
    ]);
});

test('get file sends correct request', function (): void {
    aiHttpFake([
        'generativelanguage.googleapis.com/*' => aiHttpResponse([
            'name' => 'files/abc123',
            'mimeType' => 'text/plain',
        ]),
    ]);

    $response = Files::get('abc123', provider: 'gemini');

    expect($response->id)->toBe('files/abc123')
        ->and($response->raw)->not->toBeNull();
    expect($response->mime)->toBe('text/plain');

    aiAssertHttpSent(fn($request): bool => $request->method() === 'GET'
        && str_contains((string)$request->url(), 'v1beta/files/abc123')
        && $request->hasHeader('x-goog-api-key', 'test-gemini-key'));
});

test('file operations run without a timeout', function (): void {
    aiHttpFake([
        'generativelanguage.googleapis.com/*' => aiHttpResponse([
            'name' => 'files/abc123',
            'mimeType' => 'text/plain',
        ]),
    ]);

    $provider = Ai::getManager()->provider('gemini');
    $gateway = $provider->fileGateway();
    $gateway->getFile($provider, 'abc123');

    $timeout = new ReflectionProperty($gateway, 'geminiHttpTimeout');

    expect($timeout->getValue($gateway))->toBe(0);
});

test('get file normalizes id with prefix', function (): void {
    aiHttpFake([
        'generativelanguage.googleapis.com/*' => aiHttpResponse([
            'name' => 'files/abc123',
            'mimeType' => 'application/pdf',
        ]),
    ]);

    Files::get('files/abc123', provider: 'gemini');

    aiAssertHttpSent(fn($request): bool => str_contains((string)$request->url(), 'v1beta/files/abc123')
        && ! str_contains((string)$request->url(), 'files/files/'));
});

test('put file sends multipart upload', function (): void {
    aiHttpFake([
        'generativelanguage.googleapis.com/*' => aiHttpResponse([
            'file' => [
                'name' => 'files/uploaded123',
            ],
        ]),
    ]);

    $response = Document::fromString('Hello, World!', 'text/plain')->as('hello.txt')->put(
        provider: 'gemini',
    );

    expect($response->id)->toBe('files/uploaded123')
        ->and($response->raw)->not->toBeNull();

    aiAssertHttpSent(fn($request): bool => $request->method() === 'POST'
        && str_contains((string)$request->url(), '/upload/v1beta/files')
        && $request->hasHeader('x-goog-api-key', 'test-gemini-key'));
});

test('put file merges flat provider options into the upload body', function (): void {
    aiHttpFake([
        'generativelanguage.googleapis.com/*' => aiHttpResponse(['file' => ['name' => 'files/uploaded123']]),
    ]);

    Document::fromString('Hello, World!', 'text/plain')->as('hello.txt')
        ->withProviderOptions(['mime_type' => 'image/png'])
        ->put(provider: 'gemini');

    $request = sentRequest();

    expect(multipartField($request, 'mime_type'))->toBe('image/png')
        ->and(multipartNestedField($request, 'file'))->toBe(['hello.txt']);
});

test('put file provider options override only the file metadata keys they specify', function (): void {
    aiHttpFake([
        'generativelanguage.googleapis.com/*' => aiHttpResponse(['file' => ['name' => 'files/uploaded123']]),
    ]);

    Document::fromString('Hello, World!', 'text/plain')->as('hello.txt')
        ->withProviderOptions(['file' => ['display_name' => 'override.txt']])
        ->put(provider: 'gemini');

    expect(multipartNestedField(sentRequest(), 'file'))->toBe(['override.txt']);
});

test('put file provider options deep-merge into the file metadata without wiping the display name', function (): void {
    aiHttpFake([
        'generativelanguage.googleapis.com/*' => aiHttpResponse(['file' => ['name' => 'files/uploaded123']]),
    ]);

    Document::fromString('Hello, World!', 'text/plain')->as('hello.txt')
        ->withProviderOptions(['file' => ['mime_type' => 'image/png']])
        ->put(provider: 'gemini');

    expect(multipartNestedField(sentRequest(), 'file'))->toBe(['hello.txt', 'image/png']);
});

test('delete file sends correct request', function (): void {
    aiHttpFake([
        'generativelanguage.googleapis.com/*' => aiHttpResponse([], 200),
    ]);

    Files::delete('abc123', provider: 'gemini');

    aiAssertHttpSent(fn($request): bool => $request->method() === 'DELETE'
        && str_contains((string)$request->url(), 'v1beta/files/abc123')
        && $request->hasHeader('x-goog-api-key', 'test-gemini-key'));
});

test('delete file normalizes id with prefix', function (): void {
    aiHttpFake([
        'generativelanguage.googleapis.com/*' => aiHttpResponse([], 200),
    ]);

    Files::delete('files/abc123', provider: 'gemini');

    aiAssertHttpSent(fn($request): bool => str_contains((string)$request->url(), 'v1beta/files/abc123')
        && ! str_contains((string)$request->url(), 'files/files/'));
});

test('delete file encodes the id as a single path segment', function (): void {
    aiHttpFake([
        'generativelanguage.googleapis.com/*' => aiHttpResponse([], 200),
    ]);

    Files::delete('files/../fileSearchStores/store123?force=true', provider: 'gemini');

    aiAssertHttpSent(fn($request): bool => $request->method() === 'DELETE'
        && (string)$request->url() === 'https://generativelanguage.googleapis.com/v1beta/files/..%2FfileSearchStores%2Fstore123%3Fforce%3Dtrue');
});

test('delete file rejects a prefixed dot segment id', function (): void {
    aiHttpFake();

    expect(fn() => Files::delete('files/..', provider: 'gemini'))->toThrow(InvalidArgumentException::class);

    aiAssertHttpNothingSent();
});
test('file gateway uses custom base url', function (): void {
    Configure::write('Ai.providers.gemini', [

        ...(array)Configure::read('Ai.providers.gemini'),
        'key' => 'test-gemini-key',
        'url' => 'https://custom.api.example.com/v1beta',
    ]);

    aiHttpFake([
        'custom.api.example.com/*' => aiHttpResponse([
            'name' => 'files/abc123',
            'mimeType' => 'text/plain',
        ]),
    ]);

    Files::get('abc123', provider: 'gemini');

    aiAssertHttpSent(fn($request): bool => str_contains((string)$request->url(), 'custom.api.example.com/v1beta/files/abc123'));
});

test('a rejected API key hints at the key', function (): void {
    aiHttpFake([
        'generativelanguage.googleapis.com/*' => aiHttpResponse(['error' => [
            'code' => 400,
            'message' => 'API key not valid. Please pass a valid API key.',
            'status' => 'INVALID_ARGUMENT',
            'details' => [['@type' => 'type.googleapis.com/google.rpc.ErrorInfo', 'reason' => 'API_KEY_INVALID']],
        ]], 400),
    ]);

    Files::get('abc123', provider: 'gemini');
})->throws(InvalidApiKeyException::class, 'Missing or invalid API key for AI provider [gemini].');
