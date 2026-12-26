<?php
declare(strict_types=1);

namespace Crustum\Ai\Test\Fixtures\Tools;

use Crustum\Ai\Contracts\RequiresInput;
use Crustum\Ai\Contracts\Tool;
use Crustum\Ai\Tools\Request;
use Crustum\Ai\Tools\Response;
use Crustum\JsonSchema\Contracts\JsonSchema;
use Stringable;

/**
 * Tool fixture that pauses until the caller submits an answer.
 */
class ChoiceTool implements RequiresInput, Tool
{
    /**
     * Number of times the caller-submitted input schema was requested.
     */
    public static int $inputRequests = 0;

    /**
     * Get the description of the tool's purpose.
     */
    public function description(): string
    {
        return 'Asks the user to choose.';
    }

    /**
     * Get the schema for the values the caller must supply.
     */
    public function input(JsonSchema $schema, Request $request): array
    {
        static::$inputRequests++;

        return ['answer' => $schema->string()->enum($request['options'] ?? [])->required()];
    }

    /**
     * Execute the tool.
     */
    public function handle(Request $request): Stringable|string
    {
        return new Response("chose: {$request['answer']}", data: ['chosen' => $request['answer']]);
    }

    /**
     * Get the tool's schema definition.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'question' => $schema->string()->required(),
            'options' => $schema->array()->items($schema->string())->required(),
        ];
    }
}
