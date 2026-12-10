<?php
declare(strict_types=1);

use Cake\Core\Configure;
use CakeDC\Mcp\Client\Exception\ClientException;
use Crustum\Ai\Contracts\Tool;
use Crustum\Ai\Mcp\Mcp;
use Crustum\Ai\Support\ObjectSchema;
use Crustum\Ai\Test\Fixtures\Mcp\FakeMcpClient;
use Crustum\Ai\Test\Fixtures\Mcp\FakeMcpTool;
use Crustum\Ai\Tools\CakedcMcpTool;
use Crustum\Ai\Tools\Request;
use Crustum\JsonSchema\JsonSchemaTypeFactory;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\Tool as SdkTool;
use Mcp\Schema\ToolAnnotations;

/**
 * @param array<string, mixed> $inputSchema
 */
function cakedcTool(
    string $name = 'tool',
    ?string $title = null,
    ?string $description = 'Tool description.',
    array $inputSchema = ['type' => 'object', 'properties' => []],
    ?ToolAnnotations $annotations = null,
    ?Closure $caller = null,
): CakedcMcpTool {
    $sdkTool = new SdkTool($name, $title, $inputSchema, $description, $annotations);

    return new CakedcMcpTool(
        $sdkTool,
        $caller ?? fn(array $arguments): CallToolResult => new CallToolResult([new TextContent('ok')]),
    );
}

/**
 * @param array<string, mixed> $inputSchema
 */
function cakedcSdkTool(
    string $name = 'tool',
    ?string $title = null,
    ?string $description = 'Tool description.',
    array $inputSchema = ['type' => 'object', 'properties' => []],
    ?ToolAnnotations $annotations = null,
): SdkTool {
    return new SdkTool($name, $title, $inputSchema, $description, $annotations);
}

beforeEach(function (): void {
    if (!class_exists(SdkTool::class)) {
        $this->markTestSkipped('cakedc/cakephp-mcp has no Cake 6 port yet.');
    }

    Configure::write('Ai.mcp.driver', 'cakedc/cakephp-mcp');
});

afterEach(function (): void {
    Configure::write('Ai.mcp.driver', 'crustum/mcp');
});

test('it detects sdk tool primitives but not foreign tools', function (): void {
    expect(CakedcMcpTool::supports(cakedcSdkTool()))->toBeTrue()
        ->and(CakedcMcpTool::supports(cakedcTool()))->toBeTrue()
        ->and(CakedcMcpTool::supports(new stdClass()))->toBeFalse()
        ->and(CakedcMcpTool::supports(new FakeMcpTool(new FakeMcpClient(), 'x', null, 'd', ['type' => 'object'])))->toBeFalse();
});

test('it does not invoke the caller on construction', function (): void {
    $called = 0;

    new CakedcMcpTool(
        cakedcSdkTool(),
        function (array $arguments) use (&$called): CallToolResult {
            $called++;

            return new CallToolResult([new TextContent('ok')]);
        },
    );

    expect($called)->toBe(0);
});

test('it translates sdk input schemas to crustum tool schemas', function (): void {
    $tool = cakedcTool(inputSchema: [
        'type' => 'object',
        'properties' => [
            'query' => [
                'type' => 'string',
                'description' => 'Search query.',
                'enum' => ['name', 'email'],
            ],
            'limit' => [
                'type' => 'integer',
                'description' => 'Maximum result count.',
                'minimum' => 1,
                'maximum' => 10,
            ],
            'filters' => [
                'type' => 'object',
                'properties' => [
                    'active' => [
                        'type' => 'boolean',
                        'description' => 'Only active records.',
                    ],
                ],
                'required' => ['active'],
            ],
            'tags' => [
                'type' => 'array',
                'items' => [
                    'type' => 'string',
                    'enum' => ['vip', 'trial'],
                ],
            ],
            'email' => [
                'type' => ['string', 'null'],
                'format' => 'email',
            ],
        ],
        'required' => ['query', 'filters'],
    ]);

    $schema = new ObjectSchema($tool->schema(new JsonSchemaTypeFactory()))->toSchema();

    expect($schema)->toMatchArray([
        'required' => ['query', 'filters'],
        'properties' => [
            'query' => [
                'type' => 'string',
                'description' => 'Search query.',
                'enum' => ['name', 'email'],
            ],
            'limit' => [
                'type' => 'integer',
                'description' => 'Maximum result count.',
                'minimum' => 1,
                'maximum' => 10,
            ],
            'filters' => [
                'type' => 'object',
                'required' => ['active'],
                'additionalProperties' => false,
                'properties' => [
                    'active' => [
                        'type' => 'boolean',
                        'description' => 'Only active records.',
                    ],
                ],
            ],
            'tags' => [
                'type' => 'array',
                'items' => [
                    'type' => 'string',
                    'enum' => ['vip', 'trial'],
                ],
            ],
            'email' => [
                'type' => ['string', 'null'],
                'format' => 'email',
            ],
        ],
    ]);
});

test('it resolves $ref against $defs and merges sibling keys', function (): void {
    $tool = cakedcTool(inputSchema: [
        'type' => 'object',
        'properties' => [
            'address' => [
                '$ref' => '#/$defs/Address',
                'description' => 'Shipping address.',
            ],
        ],
        'required' => ['address'],
        '$defs' => [
            'Address' => [
                'type' => 'object',
                'properties' => [
                    'city' => ['type' => 'string'],
                ],
                'required' => ['city'],
            ],
        ],
    ]);

    $schema = new ObjectSchema($tool->schema(new JsonSchemaTypeFactory()))->toSchema();

    expect($schema['properties']['address'])->toMatchArray([
        'type' => 'object',
        'description' => 'Shipping address.',
        'required' => ['city'],
        'properties' => [
            'city' => ['type' => 'string'],
        ],
    ]);
});

test('it drops an unresolvable $ref instead of failing the whole tool', function (): void {
    $tool = cakedcTool(inputSchema: [
        'type' => 'object',
        'properties' => [
            'address' => ['$ref' => '#/$defs/Missing', 'description' => 'Shipping address.'],
            'name' => ['type' => 'string'],
        ],
        'required' => ['name'],
    ]);

    $schema = new ObjectSchema($tool->schema(new JsonSchemaTypeFactory()))->toSchema();

    expect($schema['properties'])->toHaveKeys(['address', 'name'])
        ->and($schema['properties']['address'])->toMatchArray([
            'type' => 'string',
            'description' => 'Shipping address.',
        ])
        ->and($schema['properties']['name'])->toMatchArray(['type' => 'string']);
});

test('it rejects non-object roots at sdk construction', function (): void {
    // The SDK itself enforces object roots, so the adapter only ever sees
    // object-rooted schemas. Crustum client tools tolerate anything instead.
    expect(fn(): SdkTool => cakedcSdkTool(inputSchema: [
        'anyOf' => [
            [
                'type' => 'object',
                'properties' => ['query' => ['type' => 'string']],
                'required' => ['query'],
            ],
            ['type' => 'null'],
        ],
    ]))->toThrow(InvalidArgumentException::class);
});

test('it drops the parameter schema when shared $ref expansion exceeds the node budget', function (): void {
    $defs = ['a13' => ['type' => 'string']];

    for ($i = 0; $i < 13; $i++) {
        $defs["a{$i}"] = [
            'type' => 'object',
            'properties' => [
                'left' => ['$ref' => '#/$defs/a' . ($i + 1)],
                'right' => ['$ref' => '#/$defs/a' . ($i + 1)],
            ],
        ];
    }

    $tool = cakedcTool(inputSchema: [
        'type' => 'object',
        'properties' => ['tree' => ['$ref' => '#/$defs/a0']],
        '$defs' => $defs,
    ]);

    expect($tool->schema(new JsonSchemaTypeFactory()))->toBe([]);
});

test('it marks fields nullable when anyOf or oneOf lists null after the typed branch', function (): void {
    $tool = cakedcTool(inputSchema: [
        'type' => 'object',
        'properties' => [
            'nickname' => [
                'anyOf' => [
                    ['type' => 'string', 'minLength' => 1],
                    ['type' => 'null'],
                ],
            ],
            'count' => [
                'oneOf' => [
                    ['type' => 'integer', 'minimum' => 0],
                    ['type' => 'null'],
                ],
            ],
        ],
    ]);

    $schema = new ObjectSchema($tool->schema(new JsonSchemaTypeFactory()))->toSchema();

    expect($schema['properties']['nickname'])->toMatchArray([
        'type' => ['string', 'null'],
        'minLength' => 1,
    ])->and($schema['properties']['count'])->toMatchArray([
        'type' => ['integer', 'null'],
        'minimum' => 0,
    ]);
});

test('it returns an empty schema for empty sdk properties', function (): void {
    $tool = cakedcTool(inputSchema: ['type' => 'object', 'properties' => []]);

    expect($tool->schema(new JsonSchemaTypeFactory()))->toBe([]);
});

test('it degrades unknown types to string instead of failing the whole tool', function (): void {
    $tool = cakedcTool(inputSchema: [
        'type' => 'object',
        'properties' => ['weird' => ['type' => 'nonsense']],
    ]);

    $schema = new ObjectSchema($tool->schema(new JsonSchemaTypeFactory()))->toSchema();

    expect($schema['properties']['weird'])->toMatchArray(['type' => 'string']);
});

test('it keeps multi-type unions while dropping unsupported per-type constraints', function (): void {
    $tool = cakedcTool(inputSchema: [
        'type' => 'object',
        'properties' => ['code' => ['type' => ['string', 'integer'], 'minLength' => 1]],
    ]);

    $schema = new ObjectSchema($tool->schema(new JsonSchemaTypeFactory()))->toSchema();

    expect($schema['properties']['code']['type'])->toEqualCanonicalizing(['string', 'integer']);
});

test('it returns an empty schema for malformed fragments instead of throwing', function (): void {
    $tool = cakedcTool(inputSchema: [
        'type' => 'object',
        'properties' => ['broken' => 'not-a-schema'],
    ]);

    expect($tool->schema(new JsonSchemaTypeFactory()))->toBe([]);
});

test('it returns text content from successful sdk calls', function (): void {
    $calls = [];
    $tool = cakedcTool(
        name: 'search',
        caller: function (array $arguments) use (&$calls): CallToolResult {
            $calls[] = $arguments;

            return new CallToolResult([new TextContent('Found results.')]);
        },
    );

    expect($tool->handle(new Request(['query' => 'cakephp'])))->toBe('Found results.')
        ->and($calls)->toBe([['query' => 'cakephp']]);
});

test('it prefers structured content from successful sdk calls', function (): void {
    $tool = cakedcTool(
        name: 'lookup',
        caller: fn(array $arguments): CallToolResult => new CallToolResult(
            [new TextContent('ignored')],
            false,
            ['id' => 1, 'name' => 'Larry'],
        ),
    );

    $result = $tool->handle(new Request(['id' => 1]));

    expect($result)->toBeJson()
        ->and(json_decode($result, true))->toMatchArray([
            'id' => 1,
            'name' => 'Larry',
        ]);
});

test('it does not escape slashes in structured content json', function (): void {
    $tool = cakedcTool(
        name: 'lookup',
        caller: fn(array $arguments): CallToolResult => new CallToolResult(
            [new TextContent('ignored')],
            false,
            ['url' => 'https://example.com/report'],
        ),
    );

    expect($tool->handle(new Request(['id' => 1])))
        ->toBe('{"url":"https://example.com/report"}');
});

test('it surfaces sdk tool errors as tool output', function (): void {
    $tool = cakedcTool(
        name: 'lookup',
        caller: fn(array $arguments): CallToolResult => new CallToolResult(
            [new TextContent('Record not found.')],
            true,
        ),
    );

    expect($tool->handle(new Request(['id' => 1])))->toBe('MCP tool error: Record not found.');
});

test('it surfaces filtered calls as tool output', function (): void {
    $tool = cakedcTool(
        name: 'lookup',
        caller: function (array $arguments): CallToolResult {
            throw new ClientException('The tool "lookup" is not allowed.');
        },
    );

    expect($tool->handle(new Request(['id' => 1])))->toBe('MCP tool error: The tool "lookup" is not allowed.');
});

test('it falls back to title then name when description is null', function (): void {
    $withTitle = cakedcTool(name: 'lookup', title: 'Lookup record', description: null);
    $withoutTitle = cakedcTool(name: 'fallback_name', description: null);

    expect($withTitle->description())->toBe('Lookup record')
        ->and($withoutTitle->description())->toBe('fallback_name');
});

test('it exposes sdk annotations as an array', function (): void {
    $tool = cakedcTool(annotations: new ToolAnnotations(readOnlyHint: true));

    expect($tool->annotations())->toBe(['readOnlyHint' => true]);
});

test('it keeps the raw sdk name without a prefix', function (): void {
    expect(cakedcTool(name: 'echo')->name())->toBe('echo');
});

test('it resolves through the bridge when enabled', function (): void {
    $wrapped = cakedcTool();

    expect(Mcp::supports(cakedcSdkTool()))->toBeTrue()
        ->and(Mcp::wrap($wrapped))->toBe($wrapped)
        ->and(fn(): Tool => Mcp::wrap(cakedcSdkTool()))->toThrow(LogicException::class);
});

test('it stays inert when disabled', function (): void {
    Configure::write('Ai.mcp.driver', 'disabled');

    expect(Mcp::supports(cakedcSdkTool()))->toBeFalse()
        ->and(fn(): CakedcMcpTool => new CakedcMcpTool(cakedcSdkTool(), fn(array $arguments): CallToolResult => new CallToolResult([new TextContent('ok')])))
        ->toThrow(LogicException::class);
});
