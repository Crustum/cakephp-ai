<?php
declare(strict_types=1);

use Cake\Core\Configure;
use Crustum\Ai\Classification;
use Crustum\Ai\Classification\Boolean;
use Crustum\Ai\Classification\Choice;
use Crustum\Ai\Classification\Score;
use Crustum\Ai\Enums\Lab;
use Crustum\Ai\Exception\ProviderOverloadedException;
use Crustum\Ai\Files\Image;
use Crustum\Ai\Responses\Data\BooleanAnswer;
use Crustum\Ai\Responses\Data\ChoiceAnswer;
use Crustum\Ai\Responses\Data\ScoreAnswer;
use Crustum\Ai\Test\Support\Http\AiHttpRequest;
use Laminas\Diactoros\UploadedFile;

beforeEach(function (): void {
    Configure::write('Ai.providers.gemini', [
        ...(array)Configure::read('Ai.providers.gemini'),
        'key' => 'test-key',
    ]);
});

function fakeGeminiDecisionsResponse(): array
{
    return [
        'answers' => [
            'is_urgent' => ['type' => 'noul', 'noul' => 0.96, 'confidence' => 0.96],
            'department' => [
                'type' => 'choice',
                'choice' => 'payments',
                'probabilities' => ['account' => 0.0, 'frontend' => 0.16, 'payments' => 0.84],
                'confidence' => 0.84,
            ],
            'urgency' => [
                'type' => 'score',
                'score' => 1.99,
                'probabilities' => ['0' => 0.0, '1' => 0.01, '2' => 0.99],
                'legend' => ['0' => 'Next release', '1' => 'This week', '2' => '{"label":"Blocking revenue"}'],
                'confidence' => 0.99,
            ],
        ],
        'usage' => ['total_input_tokens' => 312, 'total_cached_tokens' => 256, 'total_output_tokens' => 3, 'total_tokens' => 315],
    ];
}

function geminiUpload(string $name, string $content, string $mime): UploadedFile
{
    $resource = fopen('php://temp', 'r+');
    fwrite($resource, $content);
    rewind($resource);

    return new UploadedFile($resource, strlen($content), UPLOAD_ERR_OK, $name, $mime);
}

test('classification posts to the gemini decisions endpoint', function (): void {
    aiHttpFake(['*' => aiHttpResponse(fakeGeminiDecisionsResponse())]);

    Classification::of('Stripe connect keeps failing, losing sales, help ASAP')
        ->questions([
            'is_urgent' => new Boolean('Does this message convey urgency?', [
                'true' => 'The customer is blocked.',
                'false' => ['note' => 'Anything else.'],
            ]),
            'department' => new Choice('Which team should own this ticket?', [
                'account' => 'Login, permissions, or profile issues.',
                'frontend' => ['scope' => 'Rendering'],
                'payments' => null,
            ]),
            'urgency' => new Score('How urgent is this ticket?', [
                'Next release', 'This week', ['label' => 'Blocking revenue'],
            ]),
        ])
        ->classify(provider: 'gemini', model: 'gemini-decision-1');

    aiAssertHttpSent(function (AiHttpRequest $request): bool {
        $body = json_decode($request->body(), true);

        return $request->url() === 'https://generativelanguage.googleapis.com/v1beta/decisions'
            && $request->hasHeader('x-goog-api-key', 'test-key')
            && $body['model'] === 'gemini-decision-1'
            && $body['input'] === 'Stripe connect keeps failing, losing sales, help ASAP'
            && !array_key_exists('state', $body)
            && $body['questions'] === [
                'is_urgent' => [
                    'type' => 'noul',
                    'instructions' => 'Does this message convey urgency?',
                    'criteria' => ['true_description' => 'The customer is blocked.', 'false_description' => '{"note":"Anything else."}'],
                ],
                'department' => [
                    'type' => 'choice',
                    'instructions' => 'Which team should own this ticket?',
                    'criteria' => ['account' => 'Login, permissions, or profile issues.', 'frontend' => '{"scope":"Rendering"}', 'payments' => null],
                ],
                'urgency' => [
                    'type' => 'score',
                    'instructions' => 'How urgent is this ticket?',
                    'criteria' => ['Next release', 'This week', '{"label":"Blocking revenue"}'],
                ],
            ];
    });
});

test('boolean questions without criteria or with one case send only what was given', function (): void {
    aiHttpFake(['*' => aiHttpResponse(fakeGeminiDecisionsResponse())]);

    Classification::of('text')
        ->questions([
            'plain' => new Boolean('Urgent?'),
            'one_case' => new Boolean('Urgent?', ['true' => 'Blocked.']),
        ])
        ->classify(provider: 'gemini');

    aiAssertHttpSent(fn(AiHttpRequest $request): bool => json_decode($request->body(), true)['questions'] === [
        'plain' => ['type' => 'noul', 'instructions' => 'Urgent?'],
        'one_case' => ['type' => 'noul', 'instructions' => 'Urgent?', 'criteria' => ['true_description' => 'Blocked.']],
    ]);
});

test('structured state is sent as json text', function (): void {
    aiHttpFake(['*' => aiHttpResponse(fakeGeminiDecisionsResponse())]);

    Classification::of(['subject' => 'Broken lamp', 'body' => 'It arrived cracked.'])
        ->question('is_urgent', new Boolean(['rule' => 'Urgent?']))
        ->classify(provider: 'gemini');

    aiAssertHttpSent(function (AiHttpRequest $request): bool {
        $body = json_decode($request->body(), true);

        return $body['input'] === '{"subject":"Broken lamp","body":"It arrived cracked."}'
            && $body['questions']['is_urgent']['instructions'] === '{"rule":"Urgent?"}';
    });
});

test('decisions response is parsed into typed answers', function (): void {
    aiHttpFake(['*' => aiHttpResponse(fakeGeminiDecisionsResponse())]);

    $response = Classification::of('text')
        ->questions([
            'is_urgent' => new Boolean('Urgent?'),
            'department' => new Choice('Team?', ['account' => null, 'frontend' => null, 'payments' => null]),
            'urgency' => new Score('How urgent?', ['Next release', 'This week', ['label' => 'Blocking revenue']]),
        ])
        ->classify(provider: 'gemini');

    expect($response)->toHaveCount(3)
        ->and($response['is_urgent'])->toBeInstanceOf(BooleanAnswer::class)
        ->and($response['is_urgent']->probability)->toBe(0.96)
        ->and($response['department'])->toBeInstanceOf(ChoiceAnswer::class)
        ->and($response['department']->choice)->toBe('payments')
        ->and($response['department']->probabilityOf('frontend'))->toBe(0.16)
        ->and($response['department']->confidence)->toBe(0.84)
        ->and($response['urgency'])->toBeInstanceOf(ScoreAnswer::class)
        ->and($response['urgency']->score)->toBe(1.99)
        ->and($response['urgency']->level())->toBe(2)
        ->and($response['urgency']->label())->toBe(['label' => 'Blocking revenue'])
        ->and($response->usage->inputTokens)->toBe(312)
        ->and($response->usage->cacheReadInputTokens)->toBe(256)
        ->and($response->usage->outputTokens)->toBe(3)
        ->and($response->meta->provider)->toBe('gemini')
        ->and($response->meta->model)->toBe('gemini-decision-1');
});

test('answers of unknown types are skipped', function (): void {
    aiHttpFake(['*' => aiHttpResponse([
        'answers' => [
            'is_urgent' => ['type' => 'noul', 'noul' => 0.2],
            'future' => ['type' => 'ranking', 'ranking' => ['a', 'b']],
        ],
        'usage' => ['total_input_tokens' => 10, 'total_output_tokens' => 1],
    ])]);

    $response = Classification::of('text')->question('is_urgent', new Boolean('Urgent?'))->classify(provider: 'gemini');

    expect($response)->toHaveCount(1)
        ->and($response['is_urgent']->probability)->toBe(0.2);
});

test('the raw decisions response is exposed on the classification response', function (): void {
    aiHttpFake(['*' => aiHttpResponse(fakeGeminiDecisionsResponse())]);

    $response = Classification::of('text')->question('is_urgent', new Boolean('Urgent?'))->classify(provider: 'gemini');

    expect($response->raw->getJson()['usage']['total_tokens'])->toBe(315);
});

test('classification uses the default decisions model when none is specified', function (): void {
    aiHttpFake(['*' => aiHttpResponse(fakeGeminiDecisionsResponse())]);

    Classification::of('text')->question('is_urgent', new Boolean('Urgent?'))->classify(provider: 'gemini');

    aiAssertHttpSent(fn(AiHttpRequest $request): bool => json_decode($request->body(), true)['model'] === 'gemini-decision-1');
});

test('the default decisions model can be configured', function (): void {
    Configure::write('Ai.providers.gemini.models.classification.default', 'gemini-decision-2');

    aiHttpFake(['*' => aiHttpResponse(fakeGeminiDecisionsResponse())]);

    Classification::of('text')->question('is_urgent', new Boolean('Urgent?'))->classify(provider: 'gemini');

    aiAssertHttpSent(fn(AiHttpRequest $request): bool => json_decode($request->body(), true)['model'] === 'gemini-decision-2');
});

test('decisions requests use the configured base url', function (): void {
    Configure::write('Ai.providers.gemini', [
        ...(array)Configure::read('Ai.providers.gemini'),
        'url' => 'http://localhost:8080/v1beta/',
    ]);

    aiHttpFake(['*' => aiHttpResponse(fakeGeminiDecisionsResponse())]);

    Classification::of('text')->question('is_urgent', new Boolean('Urgent?'))->classify(provider: 'gemini');

    aiAssertHttpSent(fn(AiHttpRequest $request): bool => $request->url() === 'http://localhost:8080/v1beta/decisions');
});

test('image attachments are sent as inline image blocks labelled by name', function (): void {
    aiHttpFake(['*' => aiHttpResponse(fakeGeminiDecisionsResponse())]);

    $jpeg = file_get_contents(__DIR__ . '/../../../Fixtures/Images/blue.jpg');

    Classification::of('A product photo uploaded by a customer.', [
        'front' => Image::fromPath(__DIR__ . '/../../../Fixtures/Images/blue.jpg')->withProviderOptions(fn($provider): ?array => $provider === Lab::Gemini ? ['resolution' => 'high'] : null),
        'back' => geminiUpload('back.heic', 'upload-bytes', 'image/heic'),
    ])
        ->question('damaged', new Boolean('Is the product damaged?'))
        ->classify(provider: 'gemini');

    aiAssertHttpSent(fn(AiHttpRequest $request): bool => json_decode($request->body(), true)['input'] === [
        ['type' => 'text', 'text' => 'A product photo uploaded by a customer.'],
        ['type' => 'text', 'text' => 'front:'],
        ['resolution' => 'high', 'type' => 'image', 'data' => base64_encode($jpeg), 'mime_type' => 'image/jpeg'],
        ['type' => 'text', 'text' => 'back:'],
        ['type' => 'image', 'data' => base64_encode('upload-bytes'), 'mime_type' => 'image/heic'],
    ]);
});

test('uploaded gemini files are sent as image blocks by uri', function (): void {
    aiHttpFake(['*' => aiHttpResponse(fakeGeminiDecisionsResponse())]);

    Classification::of('A product photo uploaded by a customer.', [Image::fromId('files/abc123')])
        ->question('damaged', new Boolean('Is the product damaged?'))
        ->classify(provider: 'gemini');

    aiAssertHttpSent(fn(AiHttpRequest $request): bool => json_decode($request->body(), true)['input'] === [
        ['type' => 'text', 'text' => 'A product photo uploaded by a customer.'],
        ['type' => 'image', 'uri' => 'files/abc123'],
    ]);
});

test('images in unsupported formats are rejected before any request', function (): void {
    aiHttpFake();

    expect(fn(): mixed => Classification::of('Inspect this.', [geminiUpload('photo.svg', '<svg/>', 'image/svg+xml')])
        ->question('damaged', new Boolean('Damaged?'))
        ->classify(provider: 'gemini'))->toThrow(InvalidArgumentException::class, 'Gemini decisions only accept JPEG, PNG, GIF, WebP, HEIC, HEIF, BMP, or TIFF images; [image/svg+xml] given.');

    aiAssertHttpNothingSent();
});

test('a rejected decisions request throws a request exception', function (): void {
    aiHttpFake(['*' => aiHttpResponse(['error' => ['code' => 400, 'message' => 'Invalid value at questions', 'status' => 'INVALID_ARGUMENT']], 400)]);

    expect(fn(): mixed => Classification::of('text')->question('is_urgent', new Boolean('Urgent?'))->classify(provider: 'gemini'))
        ->toThrow(RequestException::class);
});

test('an overloaded decisions endpoint raises a failover exception', function (): void {
    aiHttpFake(['*' => aiHttpResponse(['error' => ['code' => 503, 'message' => 'The model is overloaded.', 'status' => 'UNAVAILABLE']], 503)]);

    expect(fn(): mixed => Classification::of('text')->question('is_urgent', new Boolean('Urgent?'))->classify(provider: 'gemini'))
        ->toThrow(ProviderOverloadedException::class);
});
