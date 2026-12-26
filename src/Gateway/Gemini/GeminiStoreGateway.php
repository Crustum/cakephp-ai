<?php
declare(strict_types=1);

namespace Crustum\Ai\Gateway\Gemini;

use Cake\Collection\Collection;
use Cake\Collection\CollectionInterface;
use Cake\Event\EventManagerInterface;
use Cake\Utility\Hash;
use Crustum\Ai\Contracts\Gateway\StoreGateway;
use Crustum\Ai\Contracts\Providers\StoreProvider;
use Crustum\Ai\Enums\StoreDocumentStatus;
use Crustum\Ai\Exception\AiException;
use Crustum\Ai\Gateway\Gemini\Trait\CreatesGeminiClientTrait;
use Crustum\Ai\Gateway\Gemini\Trait\HandlesGeminiErrorsTrait;
use Crustum\Ai\Gateway\Trait\EncodesResourceIdsTrait;
use Crustum\Ai\Http\Contract\HttpResponseInterface;
use Crustum\Ai\Responses\Data\StoreDocument;
use Crustum\Ai\Responses\Data\StoreFileCounts;
use Crustum\Ai\Store;
use Crustum\Ai\Support\Sleeper;
use Crustum\Ai\Utility\Value;
use DateInterval;

/**
 * Gemini file search store gateway.
 */
class GeminiStoreGateway implements StoreGateway
{
    use CreatesGeminiClientTrait;
    use EncodesResourceIdsTrait;
    use HandlesGeminiErrorsTrait;

    /**
     * Store operations run without a timeout, like the upstream endpoint client.
     *
     * @return int
     */
    protected function defaultTimeout(): int
    {
        return 0;
    }

    /**
     * Constructor.
     *
     * @param \Cake\Event\EventManagerInterface $events Event manager instance
     */
    public function __construct(protected EventManagerInterface $events)
    {
    }

    /**
     * Get a vector store by its ID.
     *
     * @param \Crustum\Ai\Contracts\Providers\StoreProvider $provider Store provider
     * @param string $storeId Store identifier
     * @return \Crustum\Ai\Store
     */
    public function getStore(StoreProvider $provider, string $storeId): Store
    {
        $storeId = $this->normalizeStoreId($storeId);

        $response = $this->withErrorHandling(
            $provider->name(),
            fn(): HttpResponseInterface => $this->client($provider)->get($storeId),
        );

        $data = $response->getJson() ?? [];

        /** @var \Crustum\Ai\Contracts\Providers\FileProvider&\Crustum\Ai\Contracts\Providers\StoreProvider $provider */
        return new Store(
            provider: $provider,
            id: $data['name'],
            name: $data['displayName'] ?? null,
            fileCounts: new StoreFileCounts(
                completed: $data['activeDocumentsCount'] ?? 0,
                pending: $data['pendingDocumentsCount'] ?? 0,
                failed: $data['failedDocumentsCount'] ?? 0,
            ),
            ready: true,
        );
    }

    /**
     * Create a new vector store.
     *
     * @param \Crustum\Ai\Contracts\Providers\StoreProvider $provider Store provider
     * @param string $name Store name
     * @param string|null $description Optional description
     * @param \Cake\Collection\CollectionInterface<int, string>|null $fileIds Initial file IDs
     * @param \DateInterval|null $expiresWhenIdleFor Expiration time when idle
     * @return \Crustum\Ai\Store
     */
    public function createStore(
        StoreProvider $provider,
        string $name,
        ?string $description = null,
        ?CollectionInterface $fileIds = null,
        ?DateInterval $expiresWhenIdleFor = null,
    ): Store {
        $fileIds ??= new Collection([]);

        $response = $this->withErrorHandling(
            $provider->name(),
            fn(): HttpResponseInterface => $this->client($provider)->post('fileSearchStores', [
                'displayName' => $name,
            ]),
        );

        $data = $response->getJson() ?? [];

        $store = $this->getStore($provider, $data['name']);

        if (!$fileIds->isEmpty()) {
            foreach ($fileIds as $fileId) {
                $this->addFile($provider, $store->id, $fileId);
            }
        }

        return $store;
    }

    /**
     * Add a file to a vector store.
     *
     * @param \Crustum\Ai\Contracts\Providers\StoreProvider $provider Store provider
     * @param string $storeId Store identifier
     * @param string $fileId File identifier
     * @param array<string, mixed> $metadata File metadata
     * @return string
     */
    public function addFile(StoreProvider $provider, string $storeId, string $fileId, array $metadata = []): string
    {
        $storeId = $this->normalizeStoreId($storeId);
        $fileId = $this->normalizeFileId($fileId);

        $response = $this->withErrorHandling(
            $provider->name(),
            fn(): HttpResponseInterface => $this->client($provider)->post("{$storeId}:importFile", array_filter([
                'fileName' => $fileId,
                'customMetadata' => $metadata === [] ? null : $this->formatMetadata($metadata),
            ])),
        );

        $operation = $this->waitForImportOperation($provider, $response);

        $data = $operation->getJson() ?? [];

        if (($data['error'] ?? null) !== null) {
            throw new AiException(sprintf(
                'Gemini Error: [%s] %s',
                Hash::get($data, 'error.code', 'unknown'),
                Hash::get($data, 'error.message', 'Unknown Gemini error.'),
            ));
        }

        $documentName = Hash::get($data, 'response.documentName');

        if (!is_string($documentName) || $documentName === '') {
            throw new AiException('Gemini Error: [invalid_response] File import completed without a document name.');
        }

        return basename($documentName);
    }

    /**
     * Wait for a Gemini file import operation to complete.
     *
     * @param \Crustum\Ai\Contracts\Providers\StoreProvider $provider Store provider
     * @param \Crustum\Ai\Http\Contract\HttpResponseInterface $operation Import operation response
     * @return \Crustum\Ai\Http\Contract\HttpResponseInterface
     */
    protected function waitForImportOperation(StoreProvider $provider, HttpResponseInterface $operation): HttpResponseInterface
    {
        $data = $operation->getJson() ?? [];
        $operationName = (string)($data['name'] ?? '');
        $done = (bool)($data['done'] ?? false);

        for ($attempt = 0; !$done; $attempt++) {
            if ($attempt >= 60) {
                throw new AiException('Gemini Error: [timeout] File import operation did not complete.');
            }

            Sleeper::for(5)->seconds();

            $operation = $this->withErrorHandling(
                $provider->name(),
                fn(): HttpResponseInterface => $this->client($provider)->get($operationName),
            );

            $done = (bool)(($operation->getJson() ?? [])['done'] ?? false);
        }

        return $operation;
    }

    /**
     * Format metadata for Gemini's custom_metadata format.
     *
     * @param array<string, mixed> $metadata File metadata
     * @return array<int, array<string, mixed>>
     */
    protected function formatMetadata(array $metadata): array
    {
        return (new Collection($metadata))->map(fn(mixed $value, mixed $key): array => match (true) {
            is_numeric($value) => ['key' => $key, 'numericValue' => $value],
            is_array($value) => ['key' => $key, 'stringListValue' => ['values' => $value]],
            default => ['key' => $key, 'stringValue' => (string)$value],
        })->values()->toList();
    }

    /**
     * List the documents in a vector store, without file IDs, which Gemini does not return.
     *
     * @param \Crustum\Ai\Contracts\Providers\StoreProvider $provider Store provider
     * @param string $storeId Store identifier
     * @return \Cake\Collection\CollectionInterface<int, \Crustum\Ai\Responses\Data\StoreDocument>
     */
    public function listFiles(
        StoreProvider $provider,
        string $storeId,
    ): CollectionInterface {
        return new Collection((function () use ($provider, $storeId): iterable {
            $storeId = $this->normalizeStoreId($storeId);
            $pageToken = null;

            do {
                $query = http_build_query(array_filter([
                    'pageSize' => 20,
                    'pageToken' => $pageToken,
                ]));

                $response = $this->withErrorHandling(
                    $provider->name(),
                    fn(): HttpResponseInterface => $this->client($provider)
                        ->get("{$storeId}/documents" . ($query === '' ? '' : '?' . $query)),
                );

                $data = $response->getJson() ?? [];

                foreach ($data['documents'] ?? [] as $document) {
                    yield new StoreDocument(
                        id: basename((string)($document['name'] ?? '')),
                        status: $this->documentStatus($document['state'] ?? null),
                        metadata: $this->parseMetadata(is_array($document['customMetadata'] ?? null) ? $document['customMetadata'] : []),
                    );
                }

                $pageToken = $data['nextPageToken'] ?? null;
            } while (Value::filled($pageToken));
        })())->buffered();
    }

    /**
     * Map a Gemini document state to a document status.
     */
    protected function documentStatus(?string $state): ?StoreDocumentStatus
    {
        return match ($state) {
            'STATE_ACTIVE' => StoreDocumentStatus::Completed,
            'STATE_PENDING' => StoreDocumentStatus::Pending,
            'STATE_FAILED' => StoreDocumentStatus::Failed,
            default => null,
        };
    }

    /**
     * Parse metadata from the custom metadata format of Gemini.
     *
     * @param array<int, mixed> $metadata Custom metadata entries
     * @return array<string, mixed>
     */
    protected function parseMetadata(array $metadata): array
    {
        $parsed = [];

        foreach ($metadata as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $key = $entry['key'] ?? null;

            if (!is_string($key) && !is_int($key)) {
                continue;
            }

            $parsed[$key] = match (true) {
                isset($entry['numericValue']) => $entry['numericValue'],
                isset($entry['stringListValue']) && is_array($entry['stringListValue']) => $entry['stringListValue']['values'] ?? [],
                default => $entry['stringValue'] ?? null,
            };
        }

        return $parsed;
    }

    /**
     * Remove a file from a vector store.
     *
     * Gemini only accepts force as a query parameter, and refuses to
     * delete a document that still has chunks without it.
     *
     * @param \Crustum\Ai\Contracts\Providers\StoreProvider $provider Store provider
     * @param string $storeId Store identifier
     * @param string $documentId Document identifier
     * @return bool
     */
    public function removeFile(StoreProvider $provider, string $storeId, string $documentId): bool
    {
        $storeId = $this->normalizeStoreId($storeId);
        $documentId = $this->normalizeDocumentId($storeId, $documentId);

        $this->withErrorHandling(
            $provider->name(),
            fn(): HttpResponseInterface => $this->client($provider)->delete("{$documentId}?force=true"),
        );

        return true;
    }

    /**
     * Delete a vector store by its ID.
     *
     * @param \Crustum\Ai\Contracts\Providers\StoreProvider $provider Store provider
     * @param string $storeId Store identifier
     * @return bool
     */
    public function deleteStore(StoreProvider $provider, string $storeId): bool
    {
        $storeId = $this->normalizeStoreId($storeId);

        $this->withErrorHandling(
            $provider->name(),
            fn(): HttpResponseInterface => $this->client($provider)->delete("{$storeId}?force=true"),
        );

        return true;
    }

    /**
     * Normalize the store ID to include the resource prefix.
     *
     * @param string $storeId Store identifier
     * @return string
     */
    protected function normalizeStoreId(string $storeId): string
    {
        return 'fileSearchStores/' . $this->resourceId($this->chopPrefix($storeId, 'fileSearchStores/'));
    }

    /**
     * Normalize the file ID to include the resource prefix.
     *
     * @param string $fileId File identifier
     * @return string
     */
    protected function normalizeFileId(string $fileId): string
    {
        return 'files/' . $this->resourceId($this->chopPrefix($fileId, 'files/'));
    }

    /**
     * Normalize the document ID to include the full resource path.
     *
     * @param string $storeId Store identifier
     * @param string $documentId Document identifier
     * @return string
     */
    protected function normalizeDocumentId(string $storeId, string $documentId): string
    {
        return "{$storeId}/documents/" . $this->resourceId($this->chopPrefix($documentId, ["{$storeId}/documents/", 'documents/', 'files/']));
    }

    /**
     * Remove the first matching prefix from the given value.
     *
     * @param string $value Value to strip
     * @param list<string>|string $prefixes Prefix or ordered prefixes to remove
     * @return string
     */
    protected function chopPrefix(string $value, string|array $prefixes): string
    {
        foreach ((array)$prefixes as $prefix) {
            if ($prefix !== '' && str_starts_with($value, $prefix)) {
                return substr($value, strlen($prefix));
            }
        }

        return $value;
    }
}
