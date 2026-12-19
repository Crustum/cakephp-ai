<?php
declare(strict_types=1);

namespace Crustum\Ai\Gateway\Anthropic\Trait;

use Crustum\Ai\Attributes\Strict;
use Crustum\Ai\Contracts\Providers\Provider;
use Crustum\Ai\Contracts\Providers\SupportsCodeExecution;
use Crustum\Ai\Contracts\Providers\SupportsWebFetch;
use Crustum\Ai\Contracts\Providers\SupportsWebSearch;
use Crustum\Ai\Contracts\Tool;
use Crustum\Ai\Enums\Lab;
use Crustum\Ai\Gateway\Anthropic\AnthropicSchemaSanitizer;
use Crustum\Ai\Providers\Tools\CodeExecution;
use Crustum\Ai\Providers\Tools\ProviderTool;
use Crustum\Ai\Providers\Tools\ToolSearch;
use Crustum\Ai\Providers\Tools\WebFetch;
use Crustum\Ai\Providers\Tools\WebSearch;
use Crustum\Ai\Support\ObjectSchema;
use Crustum\Ai\Tools\ToolNameResolver;
use Crustum\Ai\Utility\Value;
use Crustum\JsonSchema\JsonSchemaTypeFactory;
use LogicException;
use RuntimeException;

/**
 * Maps tools to Anthropic tool definitions.
 */
trait MapsToolsTrait
{
    /**
     * Anthropic's dated version identifier for the hosted tool search tool.
     */
    protected const TOOL_SEARCH_TOOL_VERSION = '20251119';

    /**
     * Map the given tools to Anthropic tool definitions.
     *
     * @param array<int, mixed> $tools Available tools
     * @param \Crustum\Ai\Contracts\Providers\Provider $provider Provider instance
     * @return array<int, array<string, mixed>>
     */
    protected function mapTools(array $tools, Provider $provider): array
    {
        $mapped = [];

        foreach ($tools as $tool) {
            if ($tool instanceof ToolSearch) {
                if (blank($tool->tools)) {
                    continue;
                }

                $strategy = $tool->strategy === 'bm25' ? 'bm25' : 'regex';

                $mapped[] = [
                    'type' => 'tool_search_tool_' . $strategy . '_' . self::TOOL_SEARCH_TOOL_VERSION,
                    'name' => 'tool_search_tool_' . $strategy,
                    ...array_diff_key($tool->providerOptions(Lab::Anthropic), ['strategy' => true, 'type' => true, 'name' => true]),
                ];

                foreach ($tool->tools as $deferred) {
                    $mapped[] = $this->mapTool($deferred, $provider, defer: true);
                }
            } elseif ($tool instanceof ProviderTool) {
                $mapped[] = $this->mapProviderTool($tool, $provider);
            } elseif ($tool instanceof Tool) {
                $mapped[] = $this->mapTool($tool, $provider);
            }
        }

        return $mapped;
    }

    /**
     * Map a regular tool to an Anthropic tool definition.
     *
     * @param \Crustum\Ai\Contracts\Tool $tool Tool instance
     * @param \Crustum\Ai\Contracts\Providers\Provider $provider Provider instance
     * @param bool $defer Whether the tool should be deferred for hosted tool search
     * @return array<string, mixed>
     */
    protected function mapTool(Tool $tool, Provider $provider, bool $defer = false): array
    {
        $strict = Strict::isAppliedTo($tool) && $this->supportsNativeStructuredOutput($provider);

        $schema = $tool->schema(new JsonSchemaTypeFactory());

        $inputSchema = ['type' => 'object', 'properties' => (object)[]];

        if (Value::filled($schema)) {
            $schemaArray = (new ObjectSchema($schema))->toSchema();

            if ($strict) {
                $schemaArray = AnthropicSchemaSanitizer::sanitize($schemaArray);
            }

            $inputSchema['properties'] = (object)($schemaArray['properties'] ?? []);
            $inputSchema['required'] = $schemaArray['required'] ?? [];
        }

        $definition = [
            'name' => ToolNameResolver::resolve($tool),
            'description' => (string)$tool->description(),
            'input_schema' => $inputSchema,
        ];

        if ($strict) {
            $definition['strict'] = true;
            $definition['input_schema']['additionalProperties'] = false;
        }

        if ($defer) {
            $definition['defer_loading'] = true;
        }

        return $definition;
    }

    /**
     * Map a provider tool to an Anthropic provider tool definition.
     *
     * @param \Crustum\Ai\Providers\Tools\ProviderTool $tool Provider tool
     * @param \Crustum\Ai\Contracts\Providers\Provider $provider Provider instance
     * @return array<string, mixed>
     */
    protected function mapProviderTool(ProviderTool $tool, Provider $provider): array
    {
        return match (true) {
            $tool instanceof CodeExecution => $this->mapCodeExecutionTool($tool, $provider),
            $tool instanceof WebFetch => $this->mapWebFetchTool($tool, $provider),
            $tool instanceof WebSearch => $this->mapWebSearchTool($tool, $provider),
            default => throw new LogicException('Provider tool [' . $tool::class . '] is not supported by Anthropic.'),
        };
    }

    /**
     * Map a code execution tool to an Anthropic server-side tool definition.
     *
     * @param \Crustum\Ai\Providers\Tools\CodeExecution $tool Code execution tool
     * @param \Crustum\Ai\Contracts\Providers\Provider $provider Provider instance
     * @return array<string, mixed>
     */
    protected function mapCodeExecutionTool(CodeExecution $tool, Provider $provider): array
    {
        if (!$provider instanceof SupportsCodeExecution) {
            throw new RuntimeException('Provider [' . $provider->name() . '] does not support code execution.');
        }

        return [
            'type' => 'code_execution_20260120',
            'name' => 'code_execution',
            ...$provider->codeExecutionToolOptions($tool),
        ];
    }

    /**
     * Map a web fetch tool to an Anthropic server-side tool definition.
     *
     * @param \Crustum\Ai\Providers\Tools\WebFetch $tool Web fetch tool
     * @param \Crustum\Ai\Contracts\Providers\Provider $provider Provider instance
     * @return array<string, mixed>
     */
    protected function mapWebFetchTool(WebFetch $tool, Provider $provider): array
    {
        if (!$provider instanceof SupportsWebFetch) {
            throw new RuntimeException('Provider [' . $provider->name() . '] does not support web fetch.');
        }

        return [
            'type' => 'web_fetch_20250910',
            'name' => 'web_fetch',
            ...$provider->webFetchToolOptions($tool),
        ];
    }

    /**
     * Map a web search tool to an Anthropic server-side tool definition.
     *
     * @param \Crustum\Ai\Providers\Tools\WebSearch $tool Web search tool
     * @param \Crustum\Ai\Contracts\Providers\Provider $provider Provider instance
     * @return array<string, mixed>
     */
    protected function mapWebSearchTool(WebSearch $tool, Provider $provider): array
    {
        if (!$provider instanceof SupportsWebSearch) {
            throw new RuntimeException('Provider [' . $provider->name() . '] does not support web search.');
        }

        return [
            'type' => 'web_search_20250305',
            'name' => 'web_search',
            ...$provider->webSearchToolOptions($tool),
        ];
    }
}
