<?php
declare(strict_types=1);

namespace Crustum\Ai\Mcp;

use Crustum\Ai\Contracts\Tool;
use Crustum\Ai\Mcp\Contracts\McpBridge;
use Crustum\Ai\Support\McpDriver;
use LogicException;

/**
 * MCP registry.
 *
 * Enables at most one bridge based on `Ai.mcp.driver`. All driver checks
 * live here; bridges and native tools stay driver-agnostic.
 */
final class Mcp
{
    /**
     * Get the active bridge, or null when MCP is disabled.
     *
     * @return \Crustum\Ai\Mcp\Contracts\McpBridge|null
     */
    public static function bridge(): ?McpBridge
    {
        if (McpDriver::isCrustumMcp()) {
            $bridge = new CrustumMcpBridge();

            return $bridge->isAvailable() ? $bridge : null;
        }

        if (McpDriver::isCakedcMcp()) {
            $bridge = new CakedcMcpBridge();

            return $bridge->isAvailable() ? $bridge : null;
        }

        return null;
    }

    /**
     * Determine whether the given value is an enabled MCP tool.
     *
     * @param mixed $tool Tool candidate
     * @return bool
     */
    public static function supports(mixed $tool): bool
    {
        if (!McpDriver::isCrustumMcp() && !McpDriver::isCakedcMcp()) {
            return false;
        }

        return self::bridge()?->supports($tool) ?? false;
    }

    /**
     * Wrap an enabled MCP tool as a native AI tool.
     *
     * @param mixed $tool MCP tool
     * @return \Crustum\Ai\Contracts\Tool
     */
    public static function wrap(mixed $tool): Tool
    {
        $bridge = self::bridge();

        if ($bridge instanceof McpBridge) {
            return $bridge->wrap($tool);
        }

        if (McpDriver::isCrustumMcp()) {
            McpDriver::requireCrustumMcp();
        }

        if (McpDriver::isCakedcMcp()) {
            McpDriver::requireCakedcMcp();
        }

        throw new LogicException(
            'MCP support is disabled. Set `Ai.mcp.driver` to `crustum/mcp` or `cakedc/cakephp-mcp` and install the matching package to use MCP tools.',
        );
    }
}
