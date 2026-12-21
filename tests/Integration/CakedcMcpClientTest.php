<?php
declare(strict_types=1);

use Cake\Core\Configure;
use CakeDC\Mcp\Client\McpClients;
use Crustum\Ai\Mcp\CakedcMcpBridge;
use Crustum\Ai\Test\Support\Skips\ApiKey;
use Crustum\JsonSchema\JsonSchemaTypeFactory;

function requiresCakedcNpx(): void
{
    $npx = trim((string)shell_exec('command -v npx 2>/dev/null'));
    if ($npx === '' && DIRECTORY_SEPARATOR === '\\') {
        $npx = trim((string)shell_exec('where npx.cmd 2>nul'));
    }
    if ($npx === '') {
        test()->markTestSkipped('Missing npx — skipping live MCP server test.');
    }
}

/**
 * Whether something already listens on the local everything-server port.
 *
 * @return bool
 */
function cakedcPortOpen(): bool
{
    set_error_handler(static function (): bool {
        return true;
    });
    try {
        $socket = stream_socket_client('tcp://127.0.0.1:3001', $errno, $errstr, 1);
    } finally {
        restore_error_handler();
    }
    if (is_resource($socket)) {
        fclose($socket);

        return true;
    }

    return false;
}

/**
 * Everything-server client config for this machine, plus the server process when
 * the test starts its own.
 *
 * mcp/sdk stdio transport before 0.10 deadlocks on Windows: fread() on a quiet
 * pipe blocks even in non-blocking mode, so the handshake completes and every
 * later call hangs. There the same server runs over local HTTP, which exercises
 * the identical bridge code; elsewhere it is spawned over stdio.
 *
 * @return array{0: resource|null, 1: array<string, mixed>}
 */
function cakedcEverythingServer(): array
{
    if (DIRECTORY_SEPARATOR !== '\\') {
        return [null, [
            'command' => 'npx',
            'args' => ['-y', '@modelcontextprotocol/server-everything'],
            'timeout' => 60,
        ]];
    }

    $httpConfig = [
        'url' => 'http://127.0.0.1:3001/mcp',
        'timeout' => 60,
    ];

    if (cakedcPortOpen()) {
        return [null, $httpConfig];
    }

    $pipes = [];
    $server = proc_open(
        'npx -y @modelcontextprotocol/server-everything streamableHttp',
        [0 => ['pipe', 'r'], 1 => ['file', 'nul', 'w'], 2 => ['file', 'nul', 'w']],
        $pipes,
    );
    if (!is_resource($server)) {
        test()->markTestSkipped('Could not start a local MCP server.');
    }

    $deadline = microtime(true) + 180;
    while (microtime(true) < $deadline) {
        if (cakedcPortOpen()) {
            return [$server, $httpConfig];
        }
        usleep(250000);
    }

    cakedcStopServer($server);
    test()->markTestSkipped('Local MCP server did not come up.');
}

/**
 * Stop a server started by cakedcEverythingServer(). On Windows the whole process
 * tree is killed: the direct child is a cmd shim, and proc_close() would wait out
 * the orphaned node server forever.
 *
 * @param resource|null $server Server process, if the test started its own
 * @return void
 */
function cakedcStopServer(mixed $server): void
{
    if (!is_resource($server)) {
        return;
    }
    if (DIRECTORY_SEPARATOR === '\\') {
        $pid = proc_get_status($server)['pid'] ?? 0;
        exec('taskkill /PID ' . $pid . ' /T /F 2>nul');
    } else {
        proc_terminate($server);
    }
    proc_close($server);
}

test('every weird MCP tool from the everything server works across providers', function (string $provider, string $apiKey, string $model): void {
    ApiKey::required($apiKey);
    requiresCakedcNpx();

    $previousDriver = (string)Configure::read('Ai.mcp.driver', 'disabled');
    Configure::write('Ai.mcp.driver', 'cakedc/cakephp-mcp');
    [$server, $clientConfig] = cakedcEverythingServer();
    Configure::write('Mcp.clients.cakedc-everything', $clientConfig);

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

        expect($response->toolCalls->some(fn($call): bool => $call->name === 'echo'))->toBeTrue()
            ->and($response->text)->toContain('hello-mcp-123');
    } finally {
        (new CakedcMcpBridge())->close('cakedc-everything');
        McpClients::reset();
        Configure::delete('Mcp.clients.cakedc-everything');
        Configure::write('Ai.mcp.driver', $previousDriver);
        cakedcStopServer($server);
    }
})->with('agent-providers');
