<?php
declare(strict_types=1);

namespace Crustum\Ai\Gateway\OpenAiCompatible\Trait;

use Cake\Collection\CollectionInterface;
use Crustum\Ai\Contracts\Files\StorableFile;
use Crustum\Ai\Files\Audio;
use Crustum\Ai\Files\Base64Image;
use Crustum\Ai\Files\File;
use Crustum\Ai\Files\LocalImage;
use Crustum\Ai\Files\RemoteImage;
use Crustum\Ai\Files\StoredImage;
use Crustum\Ai\Gateway\Trait\ReadsUploadStreamsTrait;
use Crustum\Ai\Utility\Reflection;
use finfo;
use InvalidArgumentException;
use Laminas\Diactoros\UploadedFile;

/**
 * Maps file attachments to OpenAI-compatible Chat Completions content parts.
 */
trait MapsAttachmentsTrait
{
    use ReadsUploadStreamsTrait;

    /**
     * Map the given attachments to Chat Completions content parts.
     *
     * @param \Cake\Collection\CollectionInterface<int, mixed> $attachments Attachments
     * @return array<int, array<string, mixed>>
     */
    protected function mapAttachments(CollectionInterface $attachments): array
    {
        return $attachments->map(function ($attachment): array {
            if (!$attachment instanceof File && !$attachment instanceof UploadedFile) {
                throw new InvalidArgumentException(
                    'Unsupported attachment type [' . $attachment::class . ']',
                );
            }

            return match (true) {
                $attachment instanceof Base64Image => [
                    'type' => 'image_url',
                    'image_url' => ['url' => 'data:' . $attachment->mime . ';base64,' . $attachment->base64],
                ],
                $attachment instanceof RemoteImage => [
                    'type' => 'image_url',
                    'image_url' => ['url' => $attachment->url],
                ],
                $attachment instanceof LocalImage => [
                    'type' => 'image_url',
                    'image_url' => [
                        'url' => 'data:' . ($attachment->mimeType() ?? 'image/png') . ';base64,' . base64_encode(
                            (string)file_get_contents($attachment->path),
                        ),
                    ],
                ],
                $attachment instanceof StoredImage => [
                    'type' => 'image_url',
                    'image_url' => [
                        'url' => 'data:' . ($attachment->mimeType() ?? 'image/png') . ';base64,' . base64_encode(
                            $attachment->content(),
                        ),
                    ],
                ],
                $attachment instanceof UploadedFile && $this->isImage($attachment) => [
                    'type' => 'image_url',
                    'image_url' => [
                        'url' => 'data:' . $attachment->getClientMediaType() . ';base64,' . base64_encode(
                            $this->uploadStreamContents($attachment),
                        ),
                    ],
                ],
                $attachment instanceof Audio && $attachment instanceof StorableFile && $this->supportsAudioAttachments() => $this->mapAudio(
                    $attachment->content(),
                    $attachment->mimeType(),
                ),
                $attachment instanceof UploadedFile && $this->isAudio($attachment) && $this->supportsAudioAttachments() => $this->mapAudio(
                    $this->uploadStreamContents($attachment),
                    $attachment->getClientMediaType(),
                ),
                default => throw new InvalidArgumentException(
                    preg_replace(
                        '/Gateway$/',
                        '',
                        Reflection::classBasename(static::class),
                    ) . ' does not support document attachments. ' . ($this->supportsAudioAttachments()
                        ? 'Only image and audio attachments are supported.'
                        : 'Only image attachments are supported.'),
                ),
            };
        })->toList();
    }

    /**
     * Determine if the provider accepts audio attachments as input_audio content parts.
     *
     * @return bool
     */
    protected function supportsAudioAttachments(): bool
    {
        return true;
    }

    /**
     * Map raw audio content to a Chat Completions input_audio content part.
     *
     * @param string $content Raw audio content
     * @param string|null $mimeType Audio MIME type
     * @return array<string, mixed>
     */
    protected function mapAudio(string $content, ?string $mimeType): array
    {
        $mimeType = strtolower(trim(explode(';', (string)$mimeType, 2)[0]));

        if (!str_starts_with($mimeType, 'audio/')) {
            $mimeType = (string)(new finfo(FILEINFO_MIME_TYPE))->buffer($content);
        }

        return [
            'type' => 'input_audio',
            'input_audio' => [
                'data' => base64_encode($content),
                'format' => $this->audioFormat($mimeType),
            ],
        ];
    }

    /**
     * Map an audio MIME type to a Chat Completions input_audio format.
     *
     * @param string $mimeType Audio MIME type
     * @return string
     * @throws \InvalidArgumentException if the MIME type is not an audio type.
     */
    protected function audioFormat(string $mimeType): string
    {
        return match ($mimeType) {
            'audio/mpeg', 'audio/mp3' => 'mp3',
            'audio/wav', 'audio/x-wav', 'audio/wave', 'audio/vnd.wave' => 'wav',
            'audio/mp4', 'audio/m4a', 'audio/x-m4a' => 'm4a',
            'audio/flac', 'audio/x-flac' => 'flac',
            'audio/aiff', 'audio/x-aiff' => 'aiff',
            default => str_starts_with($mimeType, 'audio/')
                ? substr($mimeType, strlen('audio/'))
                : throw new InvalidArgumentException("Unable to determine the audio format of [{$mimeType}] content."),
        };
    }

    /**
     * Determine if the given uploaded file is an image.
     *
     * @param \Laminas\Diactoros\UploadedFile $attachment Uploaded file
     * @return bool
     */
    protected function isImage(UploadedFile $attachment): bool
    {
        return in_array($attachment->getClientMediaType(), [
            'image/jpeg',
            'image/png',
            'image/gif',
            'image/webp',
        ], true);
    }

    /**
     * Determine if the given uploaded file is an audio file.
     *
     * @param \Laminas\Diactoros\UploadedFile $attachment Uploaded file
     * @return bool
     */
    protected function isAudio(UploadedFile $attachment): bool
    {
        return str_starts_with($attachment->getClientMediaType(), 'audio/');
    }
}
