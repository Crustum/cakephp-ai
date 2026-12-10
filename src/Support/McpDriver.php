<?php
declare(strict_types=1);

namespace Crustum\Ai\Support;

use Cake\Core\Configure;
use CakeDC\Mcp\Client\McpClients;
use Crustum\Mcp\Client\Primitives\Tool as CrustumClientTool;
use Crustum\Mcp\Server\Tool as CrustumServerTool;
use InvalidArgumentException;
use LogicException;
use Mcp\Schema\Tool as CakedcSdkTool;

/**
 * MCP driver switcher.
 *
 * Centralizes the `Ai.mcp.driver` setting so MCP support can be fully
 * disabled without installing `crustum/mcp`. Production without the package
 * must not fatal: callers check `isEnabled()` before touching MCP classes.
 */
final class McpDriver
{
    public const string DISABLED = 'disabled';

    public const string CRUSTUM_MCP = 'crustum/mcp';

    public const string CAKEDC_MCP = 'cakedc/cakephp-mcp';

    public const string AUTO = 'auto';

    public const string CLIENT_CLASS = CrustumClientTool::class;

    public const string SERVER_CLASS = CrustumServerTool::class;

    public const string CAKEDC_TOOL_CLASS = CakedcSdkTool::class;

    public const string CAKEDC_CLIENTS_CLASS = McpClients::class;

    /**
     * Get the configured driver name.
     *
     * @return string
     */
    public static function driver(): string
    {
        $driver = Configure::read('Ai.mcp.driver', self::DISABLED);

        if (!is_string($driver)) {
            throw new InvalidArgumentException('The "Ai.mcp.driver" config value must be a string.');
        }

        $driver = strtolower(trim($driver));

        if (!in_array($driver, [self::DISABLED, self::CRUSTUM_MCP, self::CAKEDC_MCP, self::AUTO], true)) {
            throw new InvalidArgumentException(
                'Unknown MCP driver [' . $driver . ']. Allowed drivers: disabled, crustum/mcp, cakedc/cakephp-mcp, auto.',
            );
        }

        return $driver;
    }

    /**
     * Check whether the `crustum/mcp` package is installed.
     *
     * @return bool
     */
    public static function isCrustumMcpAvailable(): bool
    {
        return class_exists(self::CLIENT_CLASS) && class_exists(self::SERVER_CLASS);
    }

    /**
     * Get the resolved driver after `auto` detection.
     *
     * @return string
     */
    public static function resolved(): string
    {
        $driver = self::driver();

        if ($driver === self::AUTO) {
            if (self::isCrustumMcpAvailable()) {
                return self::CRUSTUM_MCP;
            }

            return self::isCakedcMcpAvailable() ? self::CAKEDC_MCP : self::DISABLED;
        }

        return $driver;
    }

    /**
     * Check whether any MCP driver is enabled.
     *
     * @return bool
     */
    public static function isEnabled(): bool
    {
        return self::resolved() !== self::DISABLED;
    }

    /**
     * Check whether the `crustum/mcp` driver is active.
     *
     * @return bool
     */
    public static function isCrustumMcp(): bool
    {
        return self::resolved() === self::CRUSTUM_MCP;
    }

    /**
     * Check whether the `cakedc/cakephp-mcp` driver is active.
     *
     * @return bool
     */
    public static function isCakedcMcp(): bool
    {
        return self::resolved() === self::CAKEDC_MCP;
    }

    /**
     * Check whether the `cakedc/cakephp-mcp` client stack is installed.
     *
     * @return bool
     */
    public static function isCakedcMcpAvailable(): bool
    {
        return class_exists(self::CAKEDC_TOOL_CLASS) && class_exists(self::CAKEDC_CLIENTS_CLASS);
    }

    /**
     * Require the `cakedc/cakephp-mcp` driver to be enabled and installed.
     *
     * @return void
     */
    public static function requireCakedcMcp(): void
    {
        if (self::isCakedcMcp() && self::isCakedcMcpAvailable()) {
            return;
        }

        if (self::driver() === self::CAKEDC_MCP && !self::isCakedcMcpAvailable()) {
            throw new LogicException(
                'MCP support requires the `cakedc/cakephp-mcp` package. Install it with `composer require cakedc/cakephp-mcp`.',
            );
        }

        throw new LogicException(
            'MCP support is disabled. Set `Ai.mcp.driver` to `cakedc/cakephp-mcp` and install `cakedc/cakephp-mcp` to use MCP tools.',
        );
    }

    /**
     * Determine whether the given value is an enabled `cakedc` MCP tool.
     *
     * @param mixed $tool Tool candidate
     * @return bool
     */
    public static function isCakedcTool(mixed $tool): bool
    {
        if (!self::isCakedcMcp()) {
            return false;
        }

        return is_a($tool, self::CAKEDC_TOOL_CLASS);
    }

    /**
     * Require the `crustum/mcp` driver to be enabled and installed.
     *
     * @return void
     */
    public static function requireCrustumMcp(): void
    {
        if (self::isCrustumMcp() && self::isCrustumMcpAvailable()) {
            return;
        }

        if (self::driver() === self::CRUSTUM_MCP && !self::isCrustumMcpAvailable()) {
            throw new LogicException(
                'MCP support requires the `crustum/mcp` package. Install it with `composer require crustum/mcp`.',
            );
        }

        throw new LogicException(
            'MCP support is disabled. Set `Ai.mcp.driver` to `crustum/mcp` and install `crustum/mcp` to use MCP tools.',
        );
    }

    /**
     * Check whether the given value is an enabled MCP client tool.
     *
     * @param mixed $tool Tool candidate
     * @return bool
     */
    public static function isClientTool(mixed $tool): bool
    {
        if (!self::isCrustumMcp()) {
            return false;
        }

        return is_a($tool, self::CLIENT_CLASS);
    }

    /**
     * Check whether the given value is an enabled MCP server tool.
     *
     * @param mixed $tool Tool candidate
     * @return bool
     */
    public static function isServerTool(mixed $tool): bool
    {
        if (!self::isCrustumMcp()) {
            return false;
        }

        return is_a($tool, self::SERVER_CLASS);
    }
}
