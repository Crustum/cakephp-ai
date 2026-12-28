<?php
declare(strict_types=1);

use Crustum\Ai\Tools\Request;

test('filled reports non-empty values per key', function (): void {
    $request = new Request([
        'name' => 'skill',
        'blank' => '',
        'spaces' => '   ',
        'zero' => '0',
        'flag' => false,
        'items' => [],
    ]);

    expect($request->filled('name'))->toBeTrue()
        ->and($request->filled('missing'))->toBeFalse()
        ->and($request->filled('blank'))->toBeFalse()
        ->and($request->filled('spaces'))->toBeFalse()
        ->and($request->filled('zero'))->toBeTrue()
        ->and($request->filled('flag'))->toBeTrue()
        ->and($request->filled('items'))->toBeTrue()
        ->and($request->filled('name', 'zero'))->toBeTrue()
        ->and($request->filled('name', 'blank'))->toBeFalse()
        ->and($request->filled(['name', 'zero']))->toBeTrue()
        ->and($request->filled(['name', 'missing']))->toBeFalse();
});

test('array returns all, single key, and subset data as arrays', function (): void {
    $request = new Request([
        'name' => 'skill',
        'tags' => ['a', 'b'],
    ]);

    expect($request->array())->toBe(['name' => 'skill', 'tags' => ['a', 'b']])
        ->and($request->array('tags'))->toBe(['a', 'b'])
        ->and($request->array('missing'))->toBe([])
        ->and($request->array('name'))->toBe(['skill'])
        ->and($request->array(['name', 'missing']))->toBe(['name' => 'skill']);
});
