<?php
declare(strict_types=1);

use Cake\Core\Configure;
use Cake\Utility\Hash;
use Crustum\Ai\Test\Fixtures\Tools\FixedNumberGenerator;
use Crustum\Ai\Test\Fixtures\Tools\NamedTool;
use Crustum\Ai\Test\Fixtures\Tools\NonStrictTool;
use Crustum\Ai\Test\Fixtures\Tools\RandomNumberGenerator;
use Crustum\Ai\Test\Support\Http\AiHttpRequest;

beforeEach(function (): void {
    Configure::write('Ai.providers.mistral', [

        ...(array)Configure::read('Ai.providers.mistral'),
        'key' => 'test-key',
    ]);
});

test('tool with parameters includes correct schema', function (): void {
    aiHttpFake(['*' => $this->fakeTextResponse('42')]);

    agent(tools: [new RandomNumberGenerator()])->prompt('Give me a random number', provider: 'mistral');

    aiAssertHttpSent(function (AiHttpRequest $request): bool {
        $body = json_decode($request->body(), true);
        $tool = collect(Hash::get($body, 'tools'))->filter(fn($m): bool => ($m['type'] ?? null) === 'function')->first();
        $function = $tool['function'] ?? [];

        return $function['parameters']['type'] === 'object'
            && array_key_exists('min', $function['parameters']['properties'])
            && array_key_exists('max', $function['parameters']['properties'])
            && in_array('min', $function['parameters']['required'])
            && in_array('max', $function['parameters']['required'])
            && $function['parameters']['additionalProperties'] === false;
    });
});

test('tool with empty schema includes parameters', function (): void {
    aiHttpFake(['*' => $this->fakeTextResponse('72019')]);

    agent(tools: [new FixedNumberGenerator()])->prompt('Give me a random number', provider: 'mistral');

    aiAssertHttpSent(function (AiHttpRequest $request): bool {
        $body = json_decode($request->body(), true);
        $tool = collect(Hash::get($body, 'tools'))->filter(fn($m): bool => ($m['type'] ?? null) === 'function')->first();
        $function = $tool['function'] ?? [];

        return array_key_exists('parameters', $function)
            && $function['parameters']['type'] === 'object'
            && $function['parameters']['properties'] === []
            && $function['parameters']['required'] === []
            && $function['parameters']['additionalProperties'] === false;
    });
});

test('tool with a name() method emits the declared name', function (): void {
    aiHttpFake(['*' => $this->fakeTextResponse('ok')]);

    agent(tools: [new NamedTool('my_custom_tool')])->prompt('Hi', provider: 'mistral');

    aiAssertHttpSent(function (AiHttpRequest $request): bool {
        $body = json_decode($request->body(), true);
        $names = collect(Hash::get($body, 'tools'))->extract('function.name')->toList();

        return in_array('my_custom_tool', $names, true);
    });
});

test('tool parameters are not wrapped in schema definition', function (): void {
    aiHttpFake(['*' => $this->fakeTextResponse('done')]);

    agent(tools: [new RandomNumberGenerator()])->prompt('Give me a random number', provider: 'mistral');

    aiAssertHttpSent(function (AiHttpRequest $request): bool {
        $body = json_decode($request->body(), true);
        $tool = collect(Hash::get($body, 'tools'))->filter(fn($m): bool => ($m['type'] ?? null) === 'function')->first();
        $function = $tool['function'] ?? [];

        return ! array_key_exists('schema_definition', $function['parameters']['properties'] ?? [])
            && ! in_array('schema_definition', $function['parameters']['required'] ?? []);
    });
});

test('tool with Strict attribute sends strict true', function (): void {
    aiHttpFake(['*' => $this->fakeTextResponse('42')]);

    agent(tools: [new RandomNumberGenerator()])->prompt('Give me a random number', provider: 'mistral');

    aiAssertHttpSent(function (AiHttpRequest $request): bool {
        $function = collect(Hash::get(json_decode($request->body(), true), 'tools'))
            ->filter(fn($tool): bool => ($tool['function']['name'] ?? null) === 'RandomNumberGenerator')
            ->first()['function'];

        return $function === [
            'name' => 'RandomNumberGenerator',
            'description' => 'This tool can be used to generate cryptographically secure random numbers.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'min' => ['description' => 'The minimum value of the random number', 'default' => 1, 'type' => 'integer'],
                    'max' => ['description' => 'The maximum value of the random number', 'default' => 100, 'type' => 'integer'],
                ],
                'required' => ['min', 'max'],
                'additionalProperties' => false,
            ],
            'strict' => true,
        ];
    });
});

test('tool without Strict attribute omits strict', function (): void {
    aiHttpFake(['*' => $this->fakeTextResponse('ok')]);

    agent(tools: [new NonStrictTool()])->prompt('Hi', provider: 'mistral');

    aiAssertHttpSent(function (AiHttpRequest $request): bool {
        $function = collect(Hash::get(json_decode($request->body(), true), 'tools'))
            ->filter(fn($tool): bool => ($tool['function']['name'] ?? null) === 'NonStrictTool')
            ->first()['function'];

        return ! array_key_exists('strict', $function);
    });
});
