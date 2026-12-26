<?php
declare(strict_types=1);

use Cake\Collection\CollectionInterface;
use Crustum\Ai\Responses\Data\Citation;
use Crustum\Ai\Responses\Data\Meta;
use Crustum\Ai\Responses\Data\UrlCitation;

test('meta extracts provider and model from response', function (): void {
    $meta = new Meta('openai', 'gpt-4o');

    expect($meta->provider)->toBe('openai')
        ->and($meta->model)->toBe('gpt-4o');
});

test('meta accepts null provider and model', function (): void {
    $meta = new Meta();

    expect($meta->provider)->toBeNull()
        ->and($meta->model)->toBeNull();
});

test('meta returns empty citations when not provided', function (): void {
    $meta = new Meta('openai', 'gpt-4o');

    expect($meta->citations)->toBeEmpty();
});

test('meta to array includes provider model and citations', function (): void {
    $meta = new Meta('openai', 'gpt-4o');

    $array = $meta->toArray();

    expect($array['provider'])->toBe('openai')
        ->and($array['model'])->toBe('gpt-4o')
        ->and($array['citations'])->toBe([]);
});

test('citations are backed by a collection', function (): void {
    $meta = new Meta('openai', 'gpt-4o', [new UrlCitation('https://example.com', 'Example')]);

    expect($meta->citations)->toBeInstanceOf(CollectionInterface::class)
        ->and($meta->citations->first()?->url)->toBe('https://example.com')
        ->and($meta->citations->map(fn(UrlCitation $citation): string => $citation->url)->toList())
        ->toBe(['https://example.com'])
        ->and((new Meta())->citations->first())->toBeNull()
        ->and($meta->toArray()['citations'])->toBe([
            ['url' => 'https://example.com', 'title' => 'Example', 'start_index' => null, 'end_index' => null],
        ]);
});

test('upstream-shaped citation subclasses need no toArray override', function (): void {
    $citation = new class ('Custom title') extends Citation {
    };

    $meta = new Meta('openai', 'gpt-4o', [$citation]);

    expect($citation->toArray())->toBe(['title' => 'Custom title'])
        ->and($meta->toArray()['citations'])->toBe([['title' => 'Custom title']]);
});

test('meta json serialize returns to array', function (): void {
    $meta = new Meta('anthropic', 'claude-3-opus');

    $json = $meta->jsonSerialize();

    expect($json['provider'])->toBe('anthropic')
        ->and($json['model'])->toBe('claude-3-opus');
});
