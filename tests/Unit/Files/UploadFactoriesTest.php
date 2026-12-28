<?php
declare(strict_types=1);

use Crustum\Ai\Files\Base64Audio;
use Crustum\Ai\Files\Base64Document;
use Crustum\Ai\Files\Base64Image;
use Crustum\Ai\Files\Image;
use Crustum\Ai\Test\Support\TestFile;

test('image from upload creates a named base64 image', function (): void {
    $image = Image::fromUpload(TestFile::upload(
        dirname(__DIR__, 2) . DS . 'Fixtures' . DS . 'report.txt',
        'pic.png',
        'image/png',
    ));

    expect($image)->toBeInstanceOf(Base64Image::class)
        ->and($image->mimeType())->toBe('image/png')
        ->and($image->name())->toBe('pic.png')
        ->and($image->content())->toContain('report');
});

test('image from upload rewinds a partially read stream', function (): void {
    $upload = TestFile::upload(
        dirname(__DIR__, 2) . DS . 'Fixtures' . DS . 'report.txt',
        'pic.png',
        'image/png',
    );
    $upload->getStream()->read(2);

    $image = Image::fromUpload($upload);

    expect($image->content())->toBe((string)file_get_contents(dirname(__DIR__, 2) . DS . 'Fixtures' . DS . 'report.txt'));
});

test('base64 document from upload creates a base64 document', function (): void {
    $document = Base64Document::fromUpload(TestFile::upload(
        dirname(__DIR__, 2) . DS . 'Fixtures' . DS . 'report.txt',
        'report.txt',
    ));

    expect($document)->toBeInstanceOf(Base64Document::class)
        ->and($document->content())->toContain('report');
});

test('base64 audio from upload rewinds a partially read stream', function (): void {
    $upload = TestFile::upload(
        dirname(__DIR__, 2) . DS . 'Fixtures' . DS . 'report.txt',
        'audio.mp3',
        'audio/mpeg',
    );
    $upload->getStream()->read(2);

    $audio = Base64Audio::fromUpload($upload);

    expect($audio->content())->toBe((string)file_get_contents(dirname(__DIR__, 2) . DS . 'Fixtures' . DS . 'report.txt'))
        ->and($audio->mimeType())->toBe('audio/mpeg');
});
