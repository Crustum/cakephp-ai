<?php
declare(strict_types=1);

use Cake\Core\Configure;
use Crustum\Ai\Files\Base64Audio;
use Crustum\Ai\Files\LocalImage;
use Crustum\Ai\Files\RemoteImage;
use Crustum\Ai\Files\StoredVideo;
use Crustum\Ai\Filesystem\FilesystemRegistry;
use Crustum\Ai\Filesystem\LocalFlysystem;
use Crustum\Ai\Test\Support\Storage\LocalDisk;
use Crustum\Ai\Test\Support\Storage\TmpCleanup;
use League\Flysystem\FilesystemOperator;

test('stored video reads content through league flysystem', function (): void {
    LocalDisk::fake('clips');
    LocalDisk::put('clips', 'demo.mp4', 'video-bytes');

    try {
        $video = new StoredVideo('demo.mp4', 'clips');

        expect($video->content())->toBe('video-bytes');
    } finally {
        LocalDisk::cleanup('clips');
    }
});

test('stored video can use a registered flysystem operator', function (): void {
    $root = TMP . 'ai_test_registered_fs';

    if (is_dir($root)) {
        TmpCleanup::removeDirectory($root);
    }

    $filesystem = LocalFlysystem::create($root);
    $filesystem->write('remote.mp4', 'from-operator');
    FilesystemRegistry::register('custom', $filesystem);

    try {
        expect((new StoredVideo('remote.mp4', 'custom'))->content())->toBe('from-operator');
    } finally {
        FilesystemRegistry::forget('custom');
        TmpCleanup::removeDirectory($root);
    }
});

test('file constructors accept the string zero as path, url and base64 payload', function (): void {
    expect(new LocalImage('0')->path)->toBe('0')
        ->and(new Base64Audio('0')->base64)->toBe('0')
        ->and(new RemoteImage('0')->url)->toBe('0')
        ->and(new StoredVideo('0', 'local')->path)->toBe('0');
});

test('filesystem registry throws for an unconfigured default name', function (): void {
    $previous = Configure::read('Ai.filesystem.default');
    Configure::write('Ai.filesystem.default', 'missing-default-xyz');
    FilesystemRegistry::forget('missing-default-xyz');

    try {
        FilesystemRegistry::get('missing-default-xyz');
        $this->fail('Expected InvalidArgumentException for unconfigured default filesystem.');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toBe('Filesystem [missing-default-xyz] is not configured.');
    } finally {
        Configure::write('Ai.filesystem.default', $previous);
        FilesystemRegistry::forget('missing-default-xyz');
    }
});

test('filesystem registry resolves the local name from config root', function (): void {
    FilesystemRegistry::forget('local');

    try {
        expect(FilesystemRegistry::get('local'))->toBeInstanceOf(FilesystemOperator::class);
    } finally {
        FilesystemRegistry::forget('local');
    }
});

test('stored video throws when file is missing on flysystem', function (): void {
    LocalDisk::fake('clips');

    try {
        (new StoredVideo('missing.mp4', 'clips'))->content();
    } finally {
        LocalDisk::cleanup('clips');
    }
})->throws(RuntimeException::class, 'File [missing.mp4] does not exist on filesystem [clips].');
