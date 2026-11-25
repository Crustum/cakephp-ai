<?php
declare(strict_types=1);

use Crustum\Ai\Classification;
use Crustum\Ai\Classification\Boolean;
use Crustum\Ai\Classification\Choice;
use Crustum\Ai\Classification\Score;
use Crustum\Ai\Event\Classified;
use Crustum\Ai\Event\Classifying;
use Crustum\Ai\Files\Image;
use Crustum\Ai\Test\Support\Event\EventRecorder;
use Crustum\Ai\Test\Support\Skips\ApiKey;

test('states can be classified', function (string $provider, string $apiKey): void {
    ApiKey::required($apiKey);

    $recorder = EventRecorder::start([Classifying::class, Classified::class]);

    $response = Classification::of("I've been trying to connect my Stripe account for 3 days and it keeps failing. I'm losing sales. Please help ASAP.")
        ->questions([
            'is_urgent' => new Boolean('Does this message convey urgency?'),
            'department' => new Choice('Which team should handle this?', [
                'billing' => 'Payments, invoicing, refunds',
                'technical' => 'Bugs, outages, integrations',
                'sales' => 'Pricing, plans, upgrades',
            ]),
            'frustration' => new Score('How frustrated is the customer?', [
                'Calm, stating facts', 'Frustrated but civil', 'Very angry',
            ]),
        ])->classify(provider: $provider);

    expect($response['is_urgent']->isTrue())->toBeTrue()
        ->and($response['department']->choice)->toBe('technical')
        ->and(round(array_sum($response['department']->probabilities), 1))->toBe(1.0)
        ->and($response['frustration']->score)->toBeGreaterThan(0.5)
        ->and($response->usage->inputTokens)->toBeGreaterThan(0)
        ->and($response->meta->provider)->toBe($provider);

    $recorder->assertDispatched(Classifying::class);
    $recorder->assertDispatched(Classified::class);
})->with('classification-providers');

test('boolean criteria may be given as arrays', function (string $provider, string $apiKey, string $state, bool $urgent): void {
    ApiKey::required($apiKey);

    $response = Classification::of($state)
        ->question('is_urgent', new Boolean('Is this urgent?', [
            'true' => ['Money was lost.', 'The customer is blocked.'],
            'false' => ['A question only.', 'Nothing is broken.'],
        ]))->classify(provider: $provider);

    expect($response['is_urgent']->isTrue())->toBe($urgent);
})->with('classification-providers')->with([
    'urgent' => ['I was charged twice for my order and now I cannot check out at all.', true],
    'not urgent' => ['Out of curiosity, do you offer gift wrapping?', false],
]);

test('images can be classified alongside the state', function (string $provider, string $apiKey, string $file, string $color): void {
    ApiKey::required($apiKey);

    $response = Classification::of('A product photo uploaded by a customer.', [Image::fromPath(__DIR__ . '/../Fixtures/Images/' . $file)])
        ->questions([
            'is_red' => new Boolean('Is the background of the image red?'),
            'color' => new Choice('What color is the background of the image?', [
                'red' => null,
                'green' => null,
                'blue' => null,
            ]),
        ])->classify(provider: $provider);

    expect($response['is_red']->isTrue())->toBe($color === 'red')
        ->and($response['color']->choice)->toBe($color);
})->with('classification-image-providers')->with([
    'png' => ['red.png', 'red'],
    'jpeg' => ['blue.jpg', 'blue'],
]);

test('named images can be referred to by name', function (string $provider, string $apiKey): void {
    ApiKey::required($apiKey);

    $response = Classification::of('Two product photos uploaded by a customer.', [
        'front' => Image::fromPath(__DIR__ . '/../Fixtures/Images/red.png'),
        'back' => Image::fromPath(__DIR__ . '/../Fixtures/Images/blue.jpg'),
    ])
        ->questions([
            'front_color' => new Choice('What color is the background of `front`?', ['red' => null, 'green' => null, 'blue' => null]),
            'back_color' => new Choice('What color is the background of `back`?', ['red' => null, 'green' => null, 'blue' => null]),
        ])->classify(provider: $provider);

    expect($response['front_color']->choice)->toBe('red')
        ->and($response['back_color']->choice)->toBe('blue');
})->with('classification-image-providers');
