<?php
declare(strict_types=1);

use Cake\Collection\CollectionInterface;
use Crustum\Ai\Responses\Data\GeneratedImage;
use Crustum\Ai\Responses\Data\ImageUsage;
use Crustum\Ai\Responses\Data\Meta;
use Crustum\Ai\Responses\ImageResponse;

test('mime falls back to image/png when no mime type is set', function (): void {
    expect((new GeneratedImage('aGVsbG8='))->mime())->toBe('image/png');
    expect((new GeneratedImage('aGVsbG8=', 'image/webp'))->mime())->toBe('image/webp');
});

test('toHtml renders an img tag with the image mime type', function (): void {
    $response = new ImageResponse(
        collection([new GeneratedImage('aGVsbG8=', 'image/jpeg')]),
        new ImageUsage(),
        new Meta('openai', 'gpt-image-1'),
    );

    expect($response->toHtml())->toBe(
        '<img src="data:image/jpeg;base64,aGVsbG8=" alt="" />',
    );
});

test('toHtml falls back to image/png when the image has no mime type', function (): void {
    $response = new ImageResponse(
        collection([new GeneratedImage('aGVsbG8=')]),
        new ImageUsage(),
        new Meta('openai', 'gpt-image-1'),
    );

    expect($response->toHtml())->toBe(
        '<img src="data:image/png;base64,aGVsbG8=" alt="" />',
    );
});

test('toHtml escapes the image attributes', function (): void {
    $response = new ImageResponse(
        collection([new GeneratedImage('aGVsbG8=" onload="alert(2)', 'image/png" onerror="alert(1)')]),
        new ImageUsage(),
        new Meta('openai', 'gpt-image-1'),
    );

    expect($response->toHtml('"><script>alert(1)</script>'))->toBe(
        '<img src="data:image/png&quot; onerror=&quot;alert(1);base64,aGVsbG8=&quot; onload=&quot;alert(2)" alt="&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;" />',
    );
});

test('images are a collection with null first and last on empty', function (): void {
    $empty = new ImageResponse(
        collection([]),
        new ImageUsage(),
        new Meta('openai', 'gpt-image-1'),
    );

    expect($empty->images)->toBeInstanceOf(CollectionInterface::class)
        ->and($empty->images->first())->toBeNull()
        ->and($empty->images->last())->toBeNull();

    $response = new ImageResponse(
        [new GeneratedImage('AA=='), new GeneratedImage('BB==')],
        new ImageUsage(),
        new Meta('openai', 'gpt-image-1'),
    );

    expect($response->images->map(fn(GeneratedImage $image): string => $image->image)->toList())
        ->toBe(['AA==', 'BB=='])
        ->and($response->images[0]->image)->toBe('AA==');
});

test('firstImage throws when the response contains no images', function (): void {
    $response = new ImageResponse(
        collection([]),
        new ImageUsage(),
        new Meta('openai', 'gpt-image-1'),
    );

    expect(fn(): GeneratedImage => $response->firstImage())
        ->toThrow(RuntimeException::class, 'The image response does not contain any images.');
});
