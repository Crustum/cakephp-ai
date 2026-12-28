<?php
declare(strict_types=1);

namespace Crustum\Ai\Test\Fixtures\Agents;

use Crustum\Ai\Contracts\Agent;
use Crustum\Ai\Contracts\HasTools;
use Crustum\Ai\Test\Fixtures\Tools\ChoiceTool;
use Crustum\Ai\Test\Fixtures\Tools\ReceiptTool;
use Crustum\Ai\Test\Fixtures\Tools\SilentGeolocationTool;
use Crustum\Ai\Trait\PromptableTrait;

/**
 * Agent fixture exposing the input and client-data tools.
 */
class AskingAgent implements Agent, HasTools
{
    use PromptableTrait;

    /**
     * Get the agent's instructions.
     */
    public function instructions(): string
    {
        return 'You put cards in front of the user.';
    }

    /**
     * Get the tools available to the agent.
     */
    public function tools(): iterable
    {
        return [new ChoiceTool(), new ReceiptTool(), new SilentGeolocationTool()];
    }
}
