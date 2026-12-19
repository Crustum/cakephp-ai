<?php
declare(strict_types=1);

namespace Crustum\Ai\Gateway\OpenResponses\Trait;

use Crustum\Ai\Contracts\Providers\Provider;
use Crustum\Ai\Gateway\Trait\MergesHeadersTrait;
use Crustum\Ai\Http\Contract\HttpClientAdapterInterface;
use Crustum\Ai\Http\Contract\HttpResponseInterface;
use Crustum\Ai\Http\HttpClientFactory;
use Crustum\Ai\Utility\Value;
use InvalidArgumentException;
use RuntimeException;

/**
 * Creates HTTP clients for the Open Responses API.
 */
trait CreatesOpenResponsesClientTrait
{
    use MergesHeadersTrait;

    protected ?Provider $openResponsesHttpProvider = null;

    /**
     * Timeout for the pending HTTP request.
     */
    protected int $openResponsesHttpTimeout = 60;

    /**
     * Whether the pending HTTP request should stream.
     */
    protected bool $openResponsesHttpStream = false;

    /**
     * Configure an HTTP client for the Open Responses API.
     *
     * @param \Crustum\Ai\Contracts\Providers\Provider $provider Provider instance
     * @param int|null $timeout Request timeout in seconds
     */
    protected function client(Provider $provider, ?int $timeout = null): static
    {
        $this->openResponsesHttpProvider = $provider;
        $this->openResponsesHttpTimeout = $timeout ?? 60;
        $this->openResponsesHttpStream = false;

        return $this;
    }

    /**
     * Set HTTP client options for the pending request.
     *
     * @param array<string, mixed> $options HTTP options
     */
    protected function withOptions(array $options): static
    {
        $this->openResponsesHttpStream = (bool)($options['stream'] ?? false);

        return $this;
    }

    /**
     * Send a POST request to the Open Responses API.
     *
     * @param string $path API path
     * @param array<string, mixed> $body Request body
     * @return \Crustum\Ai\Http\Contract\HttpResponseInterface
     */
    protected function post(string $path, array $body = []): HttpResponseInterface
    {
        $provider = $this->openResponsesHttpProvider;

        if ($provider === null) {
            throw new RuntimeException('Open Responses HTTP provider is not configured.');
        }

        $url = rtrim($this->baseUrl($provider), '/') . '/' . ltrim($path, '/');

        $headers = array_merge($this->authHeaders($provider), [
            'Content-Type' => 'application/json',
            'Accept' => $this->openResponsesHttpStream ? 'text/event-stream' : 'application/json',
        ]);

        $options = [
            'headers' => $headers,
        ];

        if ($this->openResponsesHttpStream) {
            $options['stream'] = true;
        }

        $http = $this->createHttpClient($this->openResponsesHttpTimeout);

        return $http->post($url, json_encode($body) ?: '{}', $options);
    }

    /**
     * Create an HTTP client for provider requests.
     *
     * @param int $timeout Request timeout in seconds
     * @return \Crustum\Ai\Http\Contract\HttpClientAdapterInterface
     */
    protected function createHttpClient(int $timeout): HttpClientAdapterInterface
    {
        return HttpClientFactory::create($timeout);
    }

    /**
     * Get authorization headers for the Open Responses API.
     *
     * @param \Crustum\Ai\Contracts\Providers\Provider $provider Provider instance
     * @return array<string, string>
     */
    protected function authHeaders(Provider $provider): array
    {
        $key = $provider->providerCredentials()['key'] ?? null;

        if (!Value::filled($key)) {
            return $this->mergeConfiguredHeaders([], $provider->additionalConfiguration()['headers'] ?? []);
        }

        return $this->mergeConfiguredHeaders([
            'Authorization' => 'Bearer ' . $key,
        ], $provider->additionalConfiguration()['headers'] ?? []);
    }

    /**
     * Get the base URL for the Open Responses API.
     *
     * @param \Crustum\Ai\Contracts\Providers\Provider $provider Provider instance
     * @return string
     */
    protected function baseUrl(Provider $provider): string
    {
        $url = $provider->additionalConfiguration()['url'] ?? null;

        if (!Value::filled($url) || !is_string($url) || trim($url) === '') {
            throw new InvalidArgumentException(
                "The [{$provider->name()}] open-responses provider requires a 'url' to be configured.",
            );
        }

        return rtrim($url, '/');
    }
}
