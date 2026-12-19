<?php
declare(strict_types=1);

use Crustum\Ai\Files\Audio;
use Crustum\Ai\Files\Document;
use Crustum\Ai\Test\Support\Http\AiHttpRequest;
use Crustum\Ai\Test\Support\Storage\LocalDisk;
use Laminas\Diactoros\UploadedFile;

beforeEach(function (): void {
    configureOpenAiCompatible();
});

/**
 * @return array<string, mixed>|null
 */
function openAiCompatibleAudioPart(): ?array
{
    $recorded = aiHttpRecorded(fn(AiHttpRequest $r): bool => str_starts_with($r->url(), 'http://localhost:1234'));
    $request = $recorded[0][0];
    $body = json_decode($request->body(), true);
    $userMsg = collect($body['messages'])->filter(fn($item): bool => is_array($item) && array_key_exists('role', $item) && $item['role'] === 'user')->first();

    return collect($userMsg['content'])->filter(fn($item): bool => is_array($item) && array_key_exists('type', $item) && $item['type'] === 'input_audio')->first();
}

function wavBytes(): string
{
    return 'RIFF' . pack('V', 36) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 8000, 8000, 1, 8) . 'data' . pack('V', 0);
}

test('base64 audio attachment maps to input_audio with format from mime type', function (): void {
    aiHttpFake(['*' => fakeOpenAiCompatibleResponse('Heard it')]);

    agent()->prompt(
        'Transcribe this.',
        attachments: [Audio::fromBase64(base64_encode('fake-audio'), 'audio/mpeg')],
        provider: 'openai-compatible',
    );

    expect(openAiCompatibleAudioPart())->toBe([
        'type' => 'input_audio',
        'input_audio' => ['data' => base64_encode('fake-audio'), 'format' => 'mp3'],
    ]);
});

test('stored audio attachment is read from the disk and sent as base64', function (): void {
    LocalDisk::put('recordings', 'call.wav', 'wav-bytes');

    aiHttpFake(['*' => fakeOpenAiCompatibleResponse('Heard it')]);

    agent()->prompt(
        'Transcribe this call.',
        attachments: [Audio::fromStorage('call.wav', 'recordings')],
        provider: 'openai-compatible',
    );

    expect(openAiCompatibleAudioPart()['input_audio'])->toBe(['data' => base64_encode('wav-bytes'), 'format' => 'wav']);

    LocalDisk::cleanup('recordings');
});

test('remote audio attachment is downloaded and sent as base64', function (): void {
    aiHttpFake([
        'example.com/*' => aiHttpResponse('wav-bytes', 200, ['Content-Type' => 'audio/wav']),
        'http://localhost:1234/*' => fakeOpenAiCompatibleResponse('Heard it'),
    ]);

    agent()->prompt(
        'Transcribe this.',
        attachments: [Audio::fromUrl('https://example.com/note.wav')],
        provider: 'openai-compatible',
    );

    expect(openAiCompatibleAudioPart()['input_audio'])->toBe(['data' => base64_encode('wav-bytes'), 'format' => 'wav']);
});

test('uploaded audio file maps to input_audio', function (): void {
    aiHttpFake(['*' => fakeOpenAiCompatibleResponse('Heard it')]);

    $resource = fopen('php://temp', 'r+');
    fwrite($resource, 'mp3-bytes');
    rewind($resource);

    agent()->prompt(
        'Transcribe this.',
        attachments: [new UploadedFile($resource, 9, UPLOAD_ERR_OK, 'note.mp3', 'audio/mpeg')],
        provider: 'openai-compatible',
    );

    expect(openAiCompatibleAudioPart()['input_audio'])->toBe(['data' => base64_encode('mp3-bytes'), 'format' => 'mp3']);
});

test('audio format is derived from the mime type', function (string $mimeType, string $format): void {
    aiHttpFake(['*' => fakeOpenAiCompatibleResponse('Heard it')]);

    agent()->prompt(
        'Transcribe this.',
        attachments: [Audio::fromBase64(base64_encode('fake-audio'), $mimeType)],
        provider: 'openai-compatible',
    );

    expect(openAiCompatibleAudioPart()['input_audio']['format'])->toBe($format);
})->with([
    ['audio/x-wav', 'wav'],
    ['audio/mp4', 'm4a'],
    ['audio/x-flac', 'flac'],
    ['audio/ogg; codecs=opus', 'ogg'],
    ['audio/webm', 'webm'],
]);

test('audio format is detected from the content when the mime type is missing', function (): void {
    aiHttpFake(['*' => fakeOpenAiCompatibleResponse('Heard it')]);

    agent()->prompt(
        'Transcribe this.',
        attachments: [Audio::fromBase64(base64_encode(wavBytes()))],
        provider: 'openai-compatible',
    );

    expect(openAiCompatibleAudioPart()['input_audio'])->toBe(['data' => base64_encode(wavBytes()), 'format' => 'wav']);
});

test('audio format is detected from the content when the remote mime type is not audio', function (): void {
    aiHttpFake([
        'example.com/*' => aiHttpResponse(wavBytes(), 200, ['Content-Type' => 'application/octet-stream']),
        'http://localhost:1234/*' => fakeOpenAiCompatibleResponse('Heard it'),
    ]);

    agent()->prompt(
        'Transcribe this.',
        attachments: [Audio::fromUrl('https://example.com/note')],
        provider: 'openai-compatible',
    );

    expect(openAiCompatibleAudioPart()['input_audio']['format'])->toBe('wav');
});

test('audio attachments whose content is not audio throw', function (): void {
    aiHttpFake(['*' => fakeOpenAiCompatibleResponse('Heard it')]);

    expect(fn(): mixed => agent()->prompt(
        'Transcribe this.',
        attachments: [Audio::fromBase64(base64_encode('not audio'))],
        provider: 'openai-compatible',
    ))->toThrow(InvalidArgumentException::class, 'Unable to determine the audio format of [text/plain] content.');

    aiAssertHttpNothingSent();
});

test('document attachments throw', function (): void {
    aiHttpFake(['*' => fakeOpenAiCompatibleResponse('Hello')]);

    expect(fn(): mixed => agent()->prompt(
        'What is in this document?',
        attachments: [Document::fromString('contents', 'text/plain')],
        provider: 'openai-compatible',
    ))->toThrow(
        InvalidArgumentException::class,
        'OpenAiCompatible does not support document attachments. Only image and audio attachments are supported.',
    );

    aiAssertHttpNothingSent();
});
