<?php
declare(strict_types=1);

use Crustum\Ai\Http\Contract\HttpResponseInterface;
use Crustum\Ai\Http\HttpClientFactory;
use Crustum\Ai\TestSuite\Capture\HttpCapture;
use GuzzleHttp\Exception\GuzzleException;

afterEach(function (): void {
    HttpCapture::reset();
});

test('url patterns are anchored to the whole url', function (): void {
    expect(HttpCapture::patternMatches('api.openai.com/*', 'GET', 'https://api.openai.com/v1/models'))->toBeTrue()
        ->and(HttpCapture::patternMatches('POST api.openai.com/*', 'POST', 'https://api.openai.com/v1/chat'))->toBeTrue()
        ->and(HttpCapture::patternMatches('api.openai.com/*', 'GET', 'https://evil.example/api.openai.com/v1/models'))->toBeFalse()
        ->and(HttpCapture::patternMatches('*', 'GET', 'https://anything.example/x'))->toBeTrue()
        ->and(HttpCapture::patternMatches('api.openai.com/v1/files', 'GET', 'https://api.openai.com/v1/files?limit=100'))->toBeTrue()
        ->and(HttpCapture::patternMatches('api.openai.com/v1/files?limit=100', 'GET', 'https://api.openai.com/v1/files?limit=100'))->toBeTrue();
});

test('unmatched requests fail fast instead of reaching the real handler', function (): void {
    HttpCapture::fake(['POST api.openai.com/*' => HttpCapture::response(['ok' => true])]);

    expect(fn(): HttpResponseInterface => HttpClientFactory::create()->post('https://127.0.0.1:9/unmatched', '{}'))
        ->toThrow(RuntimeException::class, 'Stray HTTP request');
});

test('path-only fake patterns register and match by suffix', function (): void {
    expect(HttpCapture::patternMatches('/v1/*', 'GET', 'https://api.openai.com/v1/models'))->toBeTrue();

    HttpCapture::fake(['/v1/*' => HttpCapture::response(['ok' => true])]);

    $response = HttpClientFactory::create()->get('https://api.openai.com/v1/models');

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getJson())->toBe(['ok' => true]);
});

test('matching requests still resolve through the fake', function (): void {
    HttpCapture::fake(['POST api.openai.com/*' => HttpCapture::response(['ok' => true])]);

    $response = HttpClientFactory::create()->post('https://api.openai.com/v1/chat', '{}');

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getJson())->toBe(['ok' => true]);
});

test('real requests pass through only when explicitly allowed', function (): void {
    HttpCapture::fake(['POST api.openai.com/*' => HttpCapture::response(['ok' => true])]);
    HttpCapture::allowRealRequests();

    expect(fn(): HttpResponseInterface => HttpClientFactory::create(1)->post('https://127.0.0.1:9/unmatched', '{}'))
        ->toThrow(GuzzleException::class);
});
