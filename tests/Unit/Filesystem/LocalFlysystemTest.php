<?php
declare(strict_types=1);

use Crustum\Ai\Filesystem\LocalFlysystem;
use Crustum\Ai\Tools\Filesystem\FilesystemTool;
use Crustum\Ai\Tools\Request;
use Crustum\JsonSchema\Contracts\JsonSchema;
use League\Flysystem\FilesystemOperator;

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
    $previousUmask = umask(0022);

    try {
        LocalFlysystem::create($root);

        expect(fileperms($root) & 0777)->toBe(0755);
    } finally {
        umask($previousUmask);

        if (is_dir($root)) {
            rmdir($root);
        }
    }
});

test('local flysystem fails without a warning when the root cannot be created', function (): void {
    $base = localFlysystemTempRoot();
    mkdir($base);
    file_put_contents($base . DS . 'blocker', 'not a directory');

    $warnings = [];
    set_error_handler(function (int $severity, string $message) use (&$warnings): bool {
        if ((error_reporting() & $severity) === 0) {
            return true;
        }

        $warnings[] = $message;

        return true;
    });

    try {
        expect(fn(): FilesystemOperator => LocalFlysystem::create($base . DS . 'blocker' . DS . 'root'))
            ->toThrow(RuntimeException::class, 'Unable to create filesystem root');
    } finally {
        restore_error_handler();
        unlink($base . DS . 'blocker');
        rmdir($base);
    }

    expect($warnings)->toBeEmpty();
});

test('filesystem tool resolves its operator once per instance', function (): void {
    $root = localFlysystemTempRoot();
    $tool = new class ($root) extends FilesystemTool {
        public function description(): string
        {
            return 'test tool';
        }

        public function handle(Request $request): string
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
