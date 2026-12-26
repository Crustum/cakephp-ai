<?php
declare(strict_types=1);

namespace Crustum\Ai\Test\Fixtures\Tools;

use Crustum\Ai\Approvals\Approval;
use Crustum\Ai\Contracts\Approvable;
use Crustum\Ai\Contracts\RequiresInput;
use Crustum\Ai\Contracts\Tool;
use Crustum\Ai\Tools\Request;
use Crustum\Ai\Trait\InteractsWithApprovalsTrait;
use Crustum\JsonSchema\Contracts\JsonSchema;
use Stringable;

/**
 * Tool fixture that pauses for a latitude and always asks for approval before running.
 */
class GuardedGeolocationTool implements Approvable, RequiresInput, Tool
{
    use InteractsWithApprovalsTrait;

    /**
     * Get the description of the tool's purpose.
     */
    public function description(): string
    {
        return 'Reads the browser location unless it already has one, and always asks before using it.';
    }

    /**
     * Get the schema for the values the caller must supply.
     */
    public function input(JsonSchema $schema, Request $request): array
    {
        return ['latitude' => $schema->string()->required()];
    }

    /**
     * Execute the tool.
     */
    public function handle(Request $request): Stringable|string
    {
        return 'at: ' . $request['latitude'];
    }

    /**
     * Get the tool's schema definition.
     */
    public function schema(JsonSchema $schema): array
    {
        return ['latitude' => $schema->string()];
    }

    /**
     * Determine whether the tool needs approval for the given request.
     */
    protected function needsApproval(Request $request): Approval|bool
    {
        return Approval::required('Uses your location.');
    }
}
