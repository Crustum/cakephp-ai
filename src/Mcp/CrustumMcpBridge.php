<?php
declare(strict_types=1);

namespace Crustum\Ai\Mcp;

use Crustum\Ai\Contracts\Tool;
use Crustum\Ai\Mcp\Contracts\McpBridge;
use Crustum\Ai\Tools\McpServerTool;
use Crustum\Ai\Tools\McpTool;
use Crustum\Mcp\Client\Primitives\Tool as McpClientTool;
use Crustum\Mcp\Server\Tool as McpServerToolContract;
use InvalidArgumentException;

/**
 * Crustum MCP bridge.
 *
 * Adapts `crustum/mcp` client and server tools. Type checks are pure;
 * driver gating lives in the `Mcp` registry.
 */
final class CrustumMcpBridge implements McpBridge
{
    /**
     * @inheritDoc
     */
    public function name(): string
    {
        return 'crustum/mcp';
    }

    /**
     * @inheritDoc
     */
    public function isAvailable(): bool
    {
        return class_exists(McpClientTool::class) && class_exists(McpServerToolContract::class);
    }

    /**
     * @inheritDoc
     */
    public function supports(mixed $tool): bool
    {
        return McpTool::supports($tool) || McpServerTool::supports($tool);
    }

    /**
     * @inheritDoc
     */
    public function wrap(mixed $tool): Tool
    {
        if ($tool instanceof McpClientTool) {
            return new McpTool($tool);
        }

        if ($tool instanceof McpServerToolContract) {
            return new McpServerTool($tool);
        }

        throw new InvalidArgumentException(
            'Cannot wrap tool [' . get_debug_type($tool) . '] as a crustum MCP tool.',
        );
    }
}
