<?php
declare(strict_types=1);

namespace Crustum\Ai\Providers\Trait;

use Crustum\Ai\Ai;
use Crustum\Ai\Event\Reranked;
use Crustum\Ai\Event\Reranking;
use Crustum\Ai\Event\RerankingFailed;
use Crustum\Ai\Prompts\RerankingPrompt;
use Crustum\Ai\Responses\RerankingResponse;
use Crustum\Ai\Utility\Uuid;
use Throwable;

/**
 * Reranks documents through the provider's reranking gateway.
 */
trait ReranksTrait
{
    /**
     * Rerank the given documents based on their relevance to the query.
     *
     * @param array<int, string> $documents Documents to rerank
     * @param string $query Query string
     * @param int|null $limit Maximum results
     * @param string|null $model Model name
     * @param int $timeout Timeout in seconds
     * @param array<string, mixed> $providerOptions Provider-specific options
     * @return \Crustum\Ai\Responses\RerankingResponse
     */
    public function rerank(array $documents, string $query, ?int $limit = null, ?string $model = null, int $timeout = 30, array $providerOptions = []): RerankingResponse
    {
        $invocationId = Uuid::v7();

        $model ??= $this->defaultRerankingModel();

        $prompt = new RerankingPrompt($documents, $query, $limit, $this, $model, $timeout, $providerOptions);

        if (Ai::manager()->rerankingIsFaked()) {
            Ai::manager()->recordReranking($prompt);
        }

        $this->events->dispatch(new Reranking(
            $invocationId,
            $this,
            $model,
            $prompt,
        ));

        $response = $this->dispatchingFailure(
            fn(): RerankingResponse => $this->rerankingGateway()->rerank(
                $this,
                $model,
                $documents,
                $query,
                $limit,
                $timeout,
                $providerOptions,
            ),
            fn(Throwable $exception): RerankingFailed => new RerankingFailed($invocationId, $this, $model, $prompt, $exception),
        );

        $this->events->dispatch(new Reranked(
            $invocationId,
            $this,
            $model,
            $prompt,
            $response,
        ));

        return $response;
    }
}
