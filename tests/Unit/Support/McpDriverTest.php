<?php
declare(strict_types=1);

use Cake\Core\Configure;
use Crustum\Ai\Contracts\Tool;
use Crustum\Ai\Mcp\Mcp;
use Crustum\Ai\Support\McpDriver;
use Crustum\Ai\Test\Fixtures\Mcp\FakeMcpClient;
use Crustum\Ai\Test\Fixtures\Mcp\FakeMcpServerTool;
use Crustum\Ai\Test\Fixtures\Mcp\FakeMcpTool;
use Crustum\Ai\Tools\McpServerTool;
use Crustum\Ai\Tools\McpTool;

/**
 * @param array<string, mixed> $inputSchema
 */
function mcpDriverTool(
    FakeMcpClient $client,
    string $name = 'tool',
    ?string $title = null,
    ?string $description = 'Tool description.',
    array $inputSchema = ['type' => 'object', 'properties' => []],
): FakeMcpTool {
    return new FakeMcpTool($client, $name, $title, $description, $inputSchema);
}

beforeEach(function (): void {
    Configure::write('Ai.mcp.driver', 'crustum/mcp');
});

afterEach(function (): void {
    Configure::write('Ai.mcp.driver', 'crustum/mcp');
});

test('it resolves the configured driver', function (): void {
    Configure::write('Ai.mcp.driver', 'disabled');

    expect(McpDriver::driver())->toBe('disabled')
        ->and(McpDriver::resolved())->toBe('disabled')
        ->and(McpDriver::isEnabled())->toBeFalse();
});

test('it enables crustum/mcp when configured', function (): void {
    Configure::write('Ai.mcp.driver', 'crustum/mcp');

    expect(McpDriver::driver())->toBe('crustum/mcp')
        ->and(McpDriver::isCrustumMcp())->toBeTrue()
        ->and(McpDriver::isEnabled())->toBeTrue();
});

test('it auto-enables when the package is installed', function (): void {
    Configure::write('Ai.mcp.driver', 'auto');

    expect(McpDriver::resolved())->toBe('crustum/mcp')
        ->and(McpDriver::isCrustumMcp())->toBeTrue()
        ->and(McpDriver::isEnabled())->toBeTrue();
});

test('it rejects unknown drivers', function (): void {
    Configure::write('Ai.mcp.driver', 'custom');

    expect(fn(): string => McpDriver::driver())->toThrow(InvalidArgumentException::class);
});

test('it disables bridge checks when disabled', function (): void {
    Configure::write('Ai.mcp.driver', 'disabled');

    expect(McpDriver::isClientTool(mcpDriverTool(new FakeMcpClient())))->toBeFalse()
        ->and(McpDriver::isServerTool(new FakeMcpServerTool()))->toBeFalse()
        ->and(Mcp::supports(mcpDriverTool(new FakeMcpClient())))->toBeFalse()
        ->and(Mcp::supports(new FakeMcpServerTool()))->toBeFalse()
        ->and(Mcp::supports(new stdClass()))->toBeFalse()
        ->and(McpTool::supports(mcpDriverTool(new FakeMcpClient())))->toBeTrue()
        ->and(McpServerTool::supports(new FakeMcpServerTool()))->toBeTrue()
        ->and(McpTool::supports(new stdClass()))->toBeFalse()
        ->and(McpServerTool::supports(new stdClass()))->toBeFalse();
});

test('it throws a controlled exception when constructing while disabled', function (): void {
    Configure::write('Ai.mcp.driver', 'disabled');

    expect(fn(): McpTool => new McpTool(mcpDriverTool(new FakeMcpClient())))->toThrow(LogicException::class)
        ->and(fn(): McpServerTool => new McpServerTool(new FakeMcpServerTool()))->toThrow(LogicException::class)
        ->and(fn(): Tool => Mcp::wrap(mcpDriverTool(new FakeMcpClient())))->toThrow(LogicException::class);
});

test('it wraps through the bridge when enabled', function (): void {
    Configure::write('Ai.mcp.driver', 'crustum/mcp');

    expect(Mcp::supports(mcpDriverTool(new FakeMcpClient())))->toBeTrue()
        ->and(Mcp::supports(new FakeMcpServerTool()))->toBeTrue()
        ->and(Mcp::wrap(mcpDriverTool(new FakeMcpClient())))->toBeInstanceOf(McpTool::class)
        ->and(Mcp::wrap(new FakeMcpServerTool()))->toBeInstanceOf(McpServerTool::class);
});
