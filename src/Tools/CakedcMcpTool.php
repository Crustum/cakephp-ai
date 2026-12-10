<?php
declare(strict_types=1);

namespace Crustum\Ai\Tools;

use CakeDC\Mcp\Client\Exception\ClientException;
use Closure;
use Crustum\Ai\Approvals\Approval;
use Crustum\Ai\Contracts\Approvable;
use Crustum\Ai\Contracts\Tool;
use Crustum\Ai\Schema\SchemaNormalizer;
use Crustum\Ai\Support\McpDriver;
use Crustum\Ai\Tools\Trait\NormalizesMcpResultTrait;
use Crustum\Ai\Trait\InteractsWithApprovalsTrait;
use Crustum\JsonSchema\Contracts\JsonSchema;
use Crustum\JsonSchema\JsonSchema as JsonSchemaFactory;
use Crustum\JsonSchema\Types\ObjectType;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\Tool as CakedcSdkTool;
use Throwable;

/**
 * Wraps a `cakedc/cakephp-mcp` SDK tool as a native tool.
 *
 * The SDK tool is a plain DTO without an executor, so the caller that runs
 * it against a named `Mcp.clients` entry travels with the wrapper. Tools are
 * created through `CakedcMcpBridge::tools()`, never by hand.
 */
class CakedcMcpTool implements Approvable, Tool
{
    use InteractsWithApprovalsTrait;
    use NormalizesMcpResultTrait;

    /**
     * @param \Mcp\Schema\Tool $tool SDK tool definition
     * @param \Closure(array<string, mixed>): \Mcp\Schema\Result\CallToolResult $caller Tool executor
     */
    public function __construct(protected CakedcSdkTool $tool, protected Closure $caller)
    {
        if (!McpDriver::isCakedcMcp() || !McpDriver::isCakedcMcpAvailable()) {
            McpDriver::requireCakedcMcp();
        }
    }

    /**
     * Determine whether the given value is a `cakedc` SDK tool or wrapper.
     *
     * @param mixed $tool Tool candidate
     * @return bool
     */
    public static function supports(mixed $tool): bool
    {
        return $tool instanceof CakedcSdkTool || $tool instanceof self;
    }

    /**
     * Get the name of the tool.
     *
     * Names are kept raw, as the server defined them.
     *
     * @return string
     */
    public function name(): string
    {
        return $this->tool->name;
    }

    /**
     * Get the description of the tool's purpose.
     *
     * @return string
     */
    public function description(): string
    {
        return $this->tool->description ?? $this->tool->title ?? $this->tool->name;
    }

    /**
     * Get the SDK annotations describing the tool's behavior.
     *
     * @return array<string, mixed>
     */
    public function annotations(): array
    {
        return $this->tool->annotations?->jsonSerialize() ?? [];
    }

    /**
     * Execute the tool.
     *
     * @param \Crustum\Ai\Tools\Request $request Tool request
     * @return string
     */
    public function handle(Request $request): string
    {
        try {
            $result = ($this->caller)($request->all());
        } catch (ClientException $clientException) {
            return $this->errorMessage($clientException->getMessage());
        }

        return $this->convertResult($result);
    }

    /**
     * Get the tool's schema definition.
     *
     * @param \Crustum\JsonSchema\Contracts\JsonSchema $schema Schema builder
     * @return array<string, \Crustum\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        $input = $this->plainArrays($this->tool->inputSchema);

        if ($input === []) {
            return [];
        }

        try {
            $type = JsonSchemaFactory::fromArray(SchemaNormalizer::normalize($input));
        } catch (Throwable) {
            return [];
        }

        return $type instanceof ObjectType
            ? (fn(): array => $this->properties)->call($type)
            : [];
    }

    /**
     * Convert an SDK tool result into tool output.
     *
     * @param \Mcp\Schema\Result\CallToolResult $result SDK tool result
     * @return string
     */
    protected function convertResult(CallToolResult $result): string
    {
        if ($result->isError) {
            return $this->errorResult($result);
        }

        if (is_array($result->structuredContent) && $result->structuredContent !== []) {
            return $this->json($result->structuredContent);
        }

        if (is_string($result->structuredContent) || is_numeric($result->structuredContent)) {
            return (string)$result->structuredContent;
        }

        return $this->text($result);
    }

    /**
     * Convert an SDK error result into tool output.
     *
     * @param \Mcp\Schema\Result\CallToolResult $result SDK tool result
     * @return string
     */
    protected function errorResult(CallToolResult $result): string
    {
        $text = $this->text($result);

        if ($text === '' && is_array($result->structuredContent) && $result->structuredContent !== []) {
            $text = $this->json($result->structuredContent);
        }

        return $this->errorMessage($text);
    }

    /**
     * Extract concatenated text content from SDK result blocks.
     *
     * @param \Mcp\Schema\Result\CallToolResult $result SDK tool result
     * @return string
     */
    protected function text(CallToolResult $result): string
    {
        $parts = [];

        foreach ($result->content as $item) {
            if ($item instanceof TextContent) {
                $parts[] = (string)$item->text;
            }
        }

        return implode('', $parts);
    }

    /**
     * Decode SDK schema arrays to plain PHP arrays.
     *
     * The SDK normalizes empty sub-schemas to `\stdClass` so they encode as
     * `{}`; the round trip turns them back into `[]` for the normalizer.
     *
     * @param array<string, mixed> $schema SDK schema fragment
     * @return array<string, mixed>
     */
    protected function plainArrays(array $schema): array
    {
        $plain = json_decode((string)json_encode($schema), true);

        return is_array($plain) ? $plain : [];
    }

    /**
     * Determine whether the tool needs approval for the given request.
     *
     * @param \Crustum\Ai\Tools\Request $request Tool request
     * @return \Crustum\Ai\Approvals\Approval|bool
     */
    protected function needsApproval(Request $request): Approval|bool
    {
        return false;
    }
}
