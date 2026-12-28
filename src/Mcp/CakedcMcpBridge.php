<?php
declare(strict_types=1);

namespace Crustum\Ai\Mcp;

use CakeDC\Mcp\Client\McpClients;
use Crustum\Ai\Contracts\Tool;
use Crustum\Ai\Mcp\Contracts\McpBridge;
use Crustum\Ai\Support\McpDriver;
use Crustum\Ai\Tools\CakedcMcpTool;
use InvalidArgumentException;
use LogicException;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\Tool as CakedcSdkTool;

/**
 * `cakedc/cakephp-mcp` bridge.
 *
 * Adapts SDK tools served by a named `Mcp.clients` entry. The bridge owns the
 * client binding; tools only carry the executor closure.
 *
 * Tool names are kept raw, as the server defined them. One client per
 * agent run is assumed, so cross-client name collisions are out of scope.
 */
final class CakedcMcpBridge implements McpBridge
{
    /**
     * @inheritDoc
     */
    public function name(): string
    {
        return 'cakedc/cakephp-mcp';
    }

    /**
     * @inheritDoc
     */
    public function isAvailable(): bool
    {
        return McpDriver::isCakedcMcpAvailable();
    }

    /**
     * @inheritDoc
     */
    public function supports(mixed $tool): bool
    {
        return CakedcMcpTool::supports($tool);
    }

    /**
     * @inheritDoc
     */
    public function wrap(mixed $tool): Tool
    {
        if ($tool instanceof CakedcMcpTool) {
            return $tool;
        }

        if ($tool instanceof CakedcSdkTool) {
            throw new LogicException(
                'Cakedc MCP tools must be created with `CakedcMcpBridge::tools($clientName)` so the client binding is known.',
            );
        }

        throw new InvalidArgumentException(
            'Cannot wrap tool [' . get_debug_type($tool) . '] as a cakedc MCP tool.',
        );
    }

    /**
     * List the tools of a named `Mcp.clients` entry as native tools.
     *
     * @param string $clientName Client name in `Mcp.clients`
     * @param int|null $limit At most this many; pages past it are not fetched
     * @return array<int, \Crustum\Ai\Tools\CakedcMcpTool>
     */
    public function tools(string $clientName, ?int $limit = null): array
    {
        McpDriver::requireCakedcMcp();

        $client = McpClients::get($clientName);
        $tools = [];

        foreach ($client->listTools($limit) as $sdkTool) {
            $tools[] = new CakedcMcpTool(
                $sdkTool,
                fn(array $arguments): CallToolResult => $client->callTool($sdkTool->name, $arguments),
            );
        }

        return $tools;
    }

    /**
     * End the connection of a named `Mcp.clients` entry.
     *
     * @param string $clientName Client name in `Mcp.clients`
     * @return void
     */
    public function close(string $clientName): void
    {
        McpClients::get($clientName)->close();
    }
}
