<?php
declare(strict_types=1);

namespace Crustum\Ai\Test\Fixtures\Agents;

use Crustum\Ai\Contracts\Agent;
use Crustum\Ai\Contracts\HasTools;
use Crustum\Ai\Contracts\RemembersConversations;
use Crustum\Ai\Test\Fixtures\Tools\ChoiceTool;
use Crustum\Ai\Test\Fixtures\Tools\DescribedApprovalTool;
use Crustum\Ai\Test\Fixtures\Tools\GuardedGeolocationTool;
use Crustum\Ai\Test\Fixtures\Tools\ReceiptTool;
use Crustum\Ai\Test\Fixtures\Tools\SilentGeolocationTool;
use Crustum\Ai\Trait\PromptableTrait;
use Crustum\Ai\Trait\RemembersConversationsTrait;

/**
 * Remembering agent fixture exposing the input and client-data tools.
 */
class RememberingAskingAgent implements Agent, HasTools, RemembersConversations
{
    use PromptableTrait;
    use RemembersConversationsTrait;

    /**
     * Get the agent's instructions.
     */
    public function instructions(): string
    {
        return 'You put a choice in front of the user.';
    }

    /**
     * Get the tools available to the agent.
     */
    public function tools(): iterable
    {
        return [new DescribedApprovalTool(), new GuardedGeolocationTool(), new ChoiceTool(), new ReceiptTool(), new SilentGeolocationTool()];
    }
}
