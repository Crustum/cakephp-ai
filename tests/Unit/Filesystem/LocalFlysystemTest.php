<?php
declare(strict_types=1);

use Crustum\Ai\Filesystem\LocalFlysystem;
use Crustum\Ai\Tools\Filesystem\FilesystemTool;
use Crustum\Ai\Tools\Request;
use Crustum\JsonSchema\Contracts\JsonSchema;

function localFlysystemTempRoot(): string
{
    return sys_get_temp_dir() . DS . 'ai-local-flysystem-' . uniqid();
}

test('local flysystem creates nested roots and tolerates existing directories', function (): void {
    $root = localFlysystemTempRoot() . DS . 'nested' . DS . 'root';

    try {
        $first = LocalFlysystem::create($root);
        $second = LocalFlysystem::create($root);

        expect(is_dir($root))->toBeTrue()
            ->and($first->fileExists('missing.txt'))->toBeFalse()
            ->and($second->directoryExists('nested'))->toBeFalse();
    } finally {
        rmdir($root);
        rmdir(dirname($root));
        rmdir(dirname($root, 2));
    }
});

test('local flysystem creates roots with restrictive permissions', function (): void {
    if (PHP_OS_FAMILY === 'Windows') {
        test()->markTestSkipped('POSIX permission bits are not applicable on Windows.');
    }

    $root = localFlysystemTempRoot();

    try {
        LocalFlysystem::create($root);

        expect(fileperms($root) & 0777)->toBe(0755);
    } finally {
        rmdir($root);
    }
});

test('filesystem tool resolves its operator once per instance', function (): void {
    $root = localFlysystemTempRoot();
    $tool = new class ($root) extends FilesystemTool {
        public function description(): Stringable|string
        {
            return 'test tool';
        }

        public function handle(Request $request): Stringable|string
        {
            return '';
        }

        public function schema(JsonSchema $schema): array
        {
            return [];
        }

        public function exposedFilesystem(): mixed
        {
            return $this->filesystem();
        }
    };

    try {
        expect($tool->exposedFilesystem())->toBe($tool->exposedFilesystem());
    } finally {
        if (is_dir($root)) {
            rmdir($root);
        }
    }
});
