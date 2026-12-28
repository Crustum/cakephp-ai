<?php
declare(strict_types=1);

namespace Crustum\Ai\Providers\Trait;

use Cake\Collection\CollectionInterface;
use Crustum\Ai\Ai;
use Crustum\Ai\Contracts\Files\HasProviderId;
use Crustum\Ai\Event\AddingFileToStore;
use Crustum\Ai\Event\AddingFileToStoreFailed;
use Crustum\Ai\Event\CreatingStore;
use Crustum\Ai\Event\CreatingStoreFailed;
use Crustum\Ai\Event\FileAddedToStore;
use Crustum\Ai\Event\FileRemovedFromStore;
use Crustum\Ai\Event\RemovingFileFromStore;
use Crustum\Ai\Event\RemovingFileFromStoreFailed;
use Crustum\Ai\Event\StoreCreated;
use Crustum\Ai\Event\StoreDeleted;
use Crustum\Ai\Store;
use Crustum\Ai\Utility\Uuid;
use DateInterval;
use LogicException;
use Throwable;

/**
 * Manages provider vector store operations.
 */
trait ManagesStoresTrait
{
    /**
     * Get a vector store by its ID.
     *
     * @param string $storeId Store ID
     * @return \Crustum\Ai\Store
     */
    public function getStore(string $storeId): Store
    {
        return $this->storeGateway()->getStore($this, $storeId);
    }

    /**
     * Create a new vector store.
     *
     * @param string $name Store name
     * @param string|null $description Store description
     * @param \Cake\Collection\CollectionInterface<int, string>|null $fileIds Initial file IDs
     * @param \DateInterval|null $expiresWhenIdleFor Idle expiration interval
     * @return \Crustum\Ai\Store
     */
    public function createStore(
        string $name,
        ?string $description = null,
        ?CollectionInterface $fileIds = null,
        ?DateInterval $expiresWhenIdleFor = null,
    ): Store {
        $invocationId = Uuid::v7();

        $fileIds ??= collection([]);

        if (Ai::manager()->storesAreFaked()) {
            Ai::manager()->recordStoreCreation($name, $description, $fileIds, $expiresWhenIdleFor);
        }

        $this->events->dispatch(new CreatingStore(
            $invocationId,
            $this,
            $name,
            $description,
            $fileIds,
            $expiresWhenIdleFor,
        ));

        $store = $this->dispatchingFailure(
            fn(): Store => $this->storeGateway()->createStore($this, $name, $description, $fileIds, $expiresWhenIdleFor),
            fn(Throwable $exception): CreatingStoreFailed => new CreatingStoreFailed($invocationId, $this, $name, $description, $fileIds, $expiresWhenIdleFor, $exception),
        );

        $this->events->dispatch(new StoreCreated(
            $invocationId,
            $this,
            $name,
            $description,
            $fileIds,
            $expiresWhenIdleFor,
            $store,
        ));

        return $store;
    }

    /**
     * Add a file to a vector store.
     *
     * @param string $storeId Store ID
     * @param \Crustum\Ai\Contracts\Files\HasProviderId $file File to add
     * @param array<string, mixed> $metadata File metadata
     * @return string Document ID
     */
    public function addFileToStore(string $storeId, HasProviderId $file, array $metadata = []): string
    {
        $invocationId = Uuid::v7();

        $this->events->dispatch(new AddingFileToStore(
            $invocationId,
            $this,
            $storeId,
            $file->id(),
        ));

        $documentId = $this->dispatchingFailure(
            fn(): string => $this->storeGateway()->addFile($this, $storeId, $file->id(), $metadata),
            fn(Throwable $exception): AddingFileToStoreFailed => new AddingFileToStoreFailed($invocationId, $this, $storeId, $file->id(), $exception),
        );

        $this->events->dispatch(new FileAddedToStore(
            $invocationId,
            $this,
            $storeId,
            $file->id(),
            $documentId,
        ));

        return $documentId;
    }

    /**
     * Remove a file from a vector store.
     *
     * @param string $storeId Store ID
     * @param \Crustum\Ai\Contracts\Files\HasProviderId|string $documentId Document or file ID
     * @return bool
     */
    public function removeFileFromStore(string $storeId, HasProviderId|string $documentId): bool
    {
        $invocationId = Uuid::v7();

        $documentId = $documentId instanceof HasProviderId ? $documentId->id() : $documentId;

        if (Ai::manager()->storesAreFaked()) {
            Ai::manager()->recordFileRemoval($storeId, $documentId);
        }

        $this->events->dispatch(new RemovingFileFromStore(
            $invocationId,
            $this,
            $storeId,
            $documentId,
        ));

        $result = $this->dispatchingFailure(
            fn(): bool => $this->storeGateway()->removeFile($this, $storeId, $documentId),
            fn(Throwable $exception): RemovingFileFromStoreFailed => new RemovingFileFromStoreFailed($invocationId, $this, $storeId, $documentId, $exception),
        );

        $this->events->dispatch(new FileRemovedFromStore(
            $invocationId,
            $this,
            $storeId,
            $documentId,
        ));

        return $result;
    }

    /**
     * Delete a vector store by its ID.
     *
     * @param string $storeId Store ID
     * @return bool
     */
    public function deleteStore(string $storeId): bool
    {
        $invocationId = Uuid::v7();

        if (Ai::manager()->storesAreFaked()) {
            Ai::manager()->recordStoreDeletion($storeId);
        }

        $result = $this->storeGateway()->deleteStore($this, $storeId);

        $this->events->dispatch(new StoreDeleted(
            $invocationId,
            $this,
            $storeId,
        ));

        return $result;
    }

    /**
     * List the documents in a vector store, fetching further pages as the collection is iterated.
     *
     * @param string $storeId Store ID
     * @return \Cake\Collection\CollectionInterface<int, \Crustum\Ai\Responses\Data\StoreDocument>
     */
    public function listStoreFiles(string $storeId): CollectionInterface
    {
        $gateway = $this->storeGateway();

        if (!method_exists($gateway, 'listFiles')) {
            throw new LogicException("Provider [{$this->name()}] does not support listing store files.");
        }

        return $gateway->listFiles($this, $storeId);
    }
}
