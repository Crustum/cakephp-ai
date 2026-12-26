<?php
declare(strict_types=1);

namespace Crustum\Ai\Gateway\Trait;

use Psr\Http\Message\UploadedFileInterface;

/**
 * Reads PSR-7 upload streams from the beginning.
 */
trait ReadsUploadStreamsTrait
{
    /**
     * Read the full contents of an uploaded file's stream.
     *
     * Laminas/Guzzle uploaded files return the same stream instance on
     * every call, so a stream that was already (partially) read yields
     * only the remainder. Rewind seekable streams first, matching the
     * read-from-the-start semantics of Symfony's `File::getContent()`
     * that upstream relies on.
     *
     * @param \Psr\Http\Message\UploadedFileInterface $uploadedFile Uploaded file
     * @return string
     */
    protected function uploadStreamContents(UploadedFileInterface $uploadedFile): string
    {
        $stream = $uploadedFile->getStream();

        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        return $stream->getContents();
    }
}
