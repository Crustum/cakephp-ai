<?php
declare(strict_types=1);

namespace Crustum\Ai\Test\Fixtures\Tools;

use Crustum\Ai\Contracts\Tool;
use Crustum\Ai\Tools\Request;
use Crustum\Ai\Tools\Response;
use Crustum\JsonSchema\Contracts\JsonSchema;
use Stringable;

/**
 * Tool fixture returning text for the model plus data for the client.
 */
class ReceiptTool implements Tool
{
    /**
     * Get the description of the tool's purpose.
     */
    public function description(): string
    {
        return 'Shows a receipt.';
    }

    /**
     * Execute the tool.
     */
    public function handle(Request $request): Stringable|string
    {
        return new Response("Total: {$request['total']}", data: ['total' => $request['total']]);
    }

    /**
     * Get the tool's schema definition.
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
