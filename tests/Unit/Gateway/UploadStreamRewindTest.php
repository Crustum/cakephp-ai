<?php
declare(strict_types=1);

use Cake\Collection\Collection;
use Cake\Http\UploadedFile;
use Crustum\Ai\Gateway\Ollama\Trait\MapsAttachmentsTrait as OllamaMapsAttachmentsTrait;
use GuzzleHttp\Psr7\Utils;

test('attachment mapping reads a partially-read upload stream from the beginning', function (): void {
    $stream = Utils::streamFor('fake-image-bytes');
    $stream->read(4);

    $upload = new UploadedFile($stream, $stream->getSize(), UPLOAD_ERR_OK, 'photo.jpg', 'image/jpeg');

    $mapper = new class {
        use OllamaMapsAttachmentsTrait;

        /** @param array<int, mixed> $attachments */
        public function map(array $attachments): array
        {
            return $this->mapAttachments(new Collection($attachments));
        }
    };

    expect($mapper->map([$upload]))->toBe([base64_encode('fake-image-bytes')]);
});
