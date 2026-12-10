<?php
declare(strict_types=1);

namespace Crustum\Ai\Mcp\Contracts;

use Crustum\Ai\Contracts\Tool;

/**
 * MCP bridge.
 *
 * Adapts one MCP stack to native tools. Bridges never read driver
 * configuration; the `Mcp` registry enables at most one bridge.
 */
interface McpBridge
{
    /**
     * Get the bridge driver name.
     *
     * @return string
     */
    public function name(): string;

    /**
     * Check whether the underlying MCP package is installed.
     *
     * @return bool
     */
    public function isAvailable(): bool;

    /**
     * Determine whether the given value belongs to this MCP stack.
     *
     * @param mixed $tool Tool candidate
     * @return bool
     */
    public function supports(mixed $tool): bool;

    /**
     * Wrap a native MCP tool as a native AI tool.
     *
     * @param mixed $tool MCP tool
     * @return \Crustum\Ai\Contracts\Tool
     */
    public function wrap(mixed $tool): Tool;
}
