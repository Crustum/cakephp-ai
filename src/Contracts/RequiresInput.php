<?php
declare(strict_types=1);

namespace Crustum\Ai\Contracts;

use Crustum\Ai\Tools\Request;
use Crustum\JsonSchema\Contracts\JsonSchema;

/**
 * Contract for tools that pause a run until the caller supplies values.
 *
 * The tool pauses only while a required value is missing or invalid;
 * values supplied with a submission are merged into the tool call.
 */
interface RequiresInput
{
    /**
     * Get the schema for the values the caller must supply.
     *
     * @param \Crustum\JsonSchema\Contracts\JsonSchema $schema The schema builder instance
     * @param \Crustum\Ai\Tools\Request $request The tool invocation request with parameters
     * @return array<string, \Crustum\JsonSchema\Types\Type> Input schema properties
     */
    public function input(JsonSchema $schema, Request $request): array;
}
