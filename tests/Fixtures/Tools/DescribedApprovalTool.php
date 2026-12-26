<?php
declare(strict_types=1);

namespace Crustum\Ai\Test\Fixtures\Tools;

use Crustum\Ai\Approvals\Approval;
use Crustum\Ai\Contracts\Approvable;
use Crustum\Ai\Contracts\Tool;
use Crustum\Ai\Tools\Request;
use Crustum\Ai\Trait\InteractsWithApprovalsTrait;
use Crustum\JsonSchema\Contracts\JsonSchema;

/**
 * Tool fixture whose approval carries a payload for the client to render.
 */
class DescribedApprovalTool implements Approvable, Tool
{
    use InteractsWithApprovalsTrait;

    /**
     * Get the description of the tool's purpose.
     */
    public function description(): string
    {
        return 'Deletes the account after a confirmation the client renders.';
    }

    /**
     * Execute the tool.
     */
    public function handle(Request $request): string
    {
        return 'deleted';
    }

    /**
     * Get the tool's schema definition.
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    /**
     * Determine whether the tool needs approval for the given request.
     */
    protected function needsApproval(Request $request): Approval|bool
    {
        return Approval::required('Deletes the account.', data: ['scope' => 'account:delete']);
    }
}
