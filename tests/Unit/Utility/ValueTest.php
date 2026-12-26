<?php
declare(strict_types=1);

use Crustum\Ai\Utility\Value;

test('blank treats a whitespace-only stringable as blank', function (): void {
    $stringable = new class implements Stringable {
        public function __toString(): string
        {
            return '  ';
        }
    };

    expect(Value::blank($stringable))->toBeTrue()
        ->and(Value::filled($stringable))->toBeFalse();
});

test('blank accepts the string zero for plain and stringable values', function (): void {
    $stringable = new class implements Stringable {
        public function __toString(): string
        {
            return '0';
        }
    };

    expect(Value::blank('0'))->toBeFalse()
        ->and(Value::blank($stringable))->toBeFalse()
        ->and(Value::filled('0'))->toBeTrue();
});

test('blank mirrors the common scalar cases', function (): void {
    expect(Value::blank(null))->toBeTrue()
        ->and(Value::blank(''))->toBeTrue()
        ->and(Value::blank('  '))->toBeTrue()
        ->and(Value::blank([]))->toBeTrue()
        ->and(Value::blank(['x']))->toBeFalse()
        ->and(Value::blank(0))->toBeFalse()
        ->and(Value::blank(false))->toBeFalse();
});
