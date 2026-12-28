<?php
declare(strict_types=1);

use Crustum\Ai\Contracts\Providers\Provider;
use Crustum\Ai\Gateway\Gemini\Trait\CreatesGeminiClientTrait;
use Crustum\Ai\Http\HttpClientFactory;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use JMac\Testing\Double;

test('failed multipart posts do not leak attachments into the next post', function (): void {
    $history = [];
    $mock = new MockHandler([
        new ConnectException('boom', new Request('POST', 'https://example.com/upload')),
        new GuzzleResponse(200, ['Content-Type' => 'application/json'], '{"ok":true}'),
    ]);
    $stack = HandlerStack::create($mock);
    $stack->push(Middleware::history($history));
    HttpClientFactory::useTestHandler($stack);

    try {
        $client = new class {
            use CreatesGeminiClientTrait;

            public function exposeClient(Provider $provider): static
            {
                return $this->client($provider);
            }

            public function exposeAttach(string $field, string $content): static
            {
                return $this->attach($field, $content, 'file.txt');
            }

            public function exposePost(): mixed
            {
                return $this->post('upload', ['a' => 'b']);
            }
        };

        $client->exposeClient(Double::for(Provider::class))->exposeAttach('file', 'secret-bytes');

        $thrown = null;
        try {
            $client->exposePost();
        } catch (Throwable $exception) {
            $thrown = $exception;
        }

        $client->exposePost();

        expect($thrown)->not->toBeNull();
    } finally {
        HttpClientFactory::resetTestHandler();
    }

    expect($history)->toHaveCount(2)
        ->and((string)$history[1]['request']->getBody())->not->toContain('secret-bytes');
});
