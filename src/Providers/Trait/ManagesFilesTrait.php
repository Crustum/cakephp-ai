<?php
declare(strict_types=1);

namespace Crustum\Ai\Providers\Trait;

use Crustum\Ai\Ai;
use Crustum\Ai\Contracts\Files\StorableFile;
use Crustum\Ai\Event\FileDeleted;
use Crustum\Ai\Event\FileStored;
use Crustum\Ai\Event\StoringFile;
use Crustum\Ai\Event\StoringFileFailed;
use Crustum\Ai\Responses\FileResponse;
use Crustum\Ai\Responses\StoredFileResponse;
use Crustum\Ai\Utility\Uuid;
use Throwable;

/**
 * Manages provider file operations.
 */
trait ManagesFilesTrait
{
    /**
     * Get a file by its ID.
     *
     * @param string $fileId File ID
     * @return \Crustum\Ai\Responses\FileResponse
     */
    public function getFile(string $fileId): FileResponse
    {
        return $this->fileGateway()->getFile($this, $fileId);
    }

    /**
     * Store the given file.
     *
     * @param \Crustum\Ai\Contracts\Files\StorableFile $file File to store
     * @return \Crustum\Ai\Responses\StoredFileResponse
     */
    public function putFile(StorableFile $file): StoredFileResponse
    {
        $invocationId = Uuid::v7();

        if (Ai::manager()->filesAreFaked()) {
            Ai::manager()->recordFileUpload($file);
        }

        $this->events->dispatch(new StoringFile(
            $invocationId,
            $this,
            $file,
        ));

        $response = $this->dispatchingFailure(
            fn(): StoredFileResponse => $this->fileGateway()->putFile($this, $file),
            fn(Throwable $exception): StoringFileFailed => new StoringFileFailed($invocationId, $this, $file, $exception),
        );

        $this->events->dispatch(new FileStored(
            $invocationId,
            $this,
            $file,
            $response,
        ));

        return $response;
    }

    /**
     * Delete a file by its ID.
     *
     * @param string $fileId File ID
     * @return void
     */
    public function deleteFile(string $fileId): void
    {
        $invocationId = Uuid::v7();

        if (Ai::manager()->filesAreFaked()) {
            Ai::manager()->recordFileDeletion($fileId);
        }

        $this->fileGateway()->deleteFile($this, $fileId);

        $this->events->dispatch(new FileDeleted(
            $invocationId,
            $this,
            $fileId,
        ));
    }
}
