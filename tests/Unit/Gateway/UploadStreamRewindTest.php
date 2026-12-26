<?php
declare(strict_types=1);

use Cake\Collection\Collection;
use Crustum\Ai\Gateway\Ollama\Trait\MapsAttachmentsTrait as OllamaMapsAttachmentsTrait;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;

test('attachment mapping reads a partially-read upload stream from the beginning', function (): void {
    $stream = (new StreamFactory())->createStream('fake-image-bytes');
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
