<?php
declare(strict_types=1);

use Cake\Core\Configure;
use CakeDC\Mcp\Client\McpClients;
use Crustum\Ai\Mcp\CakedcMcpBridge;
use Crustum\Ai\Test\Support\Skips\ApiKey;
use Crustum\JsonSchema\JsonSchemaTypeFactory;

function requiresCakedcNpx(): void
{
    if (! is_executable(trim((string)shell_exec('command -v npx 2>/dev/null')))) {
        test()->markTestSkipped('Missing npx — skipping live MCP server test.');
    }
}

test('every weird MCP tool from the everything server works across providers', function (string $provider, string $apiKey, string $model): void {
    ApiKey::required($apiKey);
    requiresCakedcNpx();

    $previousDriver = (string)Configure::read('Ai.mcp.driver', 'disabled');
    Configure::write('Ai.mcp.driver', 'cakedc/cakephp-mcp');
    Configure::write('Mcp.clients.cakedc-everything', [
        'command' => 'npx',
        'args' => ['-y', '@modelcontextprotocol/server-everything'],
        'timeout' => 60,
    ]);

    try {
        $tools = (new CakedcMcpBridge())->tools('cakedc-everything');

        expect($tools)->not->toBeEmpty();

        foreach ($tools as $tool) {
            expect($tool->schema(new JsonSchemaTypeFactory()))->toBeArray();
        }

        $response = agent(
            instructions: 'You echo text for the user. Always call the echo tool with the exact text provided, then reply with the tool output verbatim.',
            tools: $tools,
        )->prompt(
            "Echo the text 'hello-mcp-123' using the echo tool.",
            provider: $provider,
            model: $model,
        );

        expect($response->toolCalls->contains(fn($call): bool => $call->name === 'echo'))->toBeTrue()
            ->and($response->text)->toContain('hello-mcp-123');
    } finally {
        (new CakedcMcpBridge())->close('cakedc-everything');
        McpClients::reset();
        Configure::delete('Mcp.clients.cakedc-everything');
        Configure::write('Ai.mcp.driver', $previousDriver);
    }
})->with('agent-providers');
