<?php
declare(strict_types=1);

namespace Crustum\Ai\Test\Fixtures\Agents;

use Crustum\Ai\Contracts\Agent;
use Crustum\Ai\Contracts\HasTools;
use Crustum\Ai\Contracts\RemembersConversations;
use Crustum\Ai\Test\Fixtures\Tools\AskUser;
use Crustum\Ai\Trait\PromptableTrait;
use Crustum\Ai\Trait\RemembersConversationsTrait;

/**
 * Remembering agent fixture that asks the user about trip preferences.
 */
class TripPlanner implements Agent, HasTools, RemembersConversations
{
    use PromptableTrait;
    use RemembersConversationsTrait;

    /**
     * Get the agent's instructions.
     */
    public function instructions(): string
    {
        return 'You plan trips. When a preference is unclear, call AskUser instead of guessing.';
    }

    /**
     * Get the tools available to the agent.
     */
    public function tools(): iterable
    {
        return [new AskUser()];
    }
}
