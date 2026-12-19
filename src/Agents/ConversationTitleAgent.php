<?php
declare(strict_types=1);

namespace Crustum\Ai\Agents;

use Crustum\Ai\Attributes\UseCheapestModel;
use Crustum\Ai\Contracts\Agent;
use Crustum\Ai\Trait\PromptableTrait;

/**
 * Agent that generates concise conversation titles.
 */
#[UseCheapestModel]
class ConversationTitleAgent implements Agent
{
    use PromptableTrait;

    /**
     * Get the instructions that the agent should follow.
     *
     * @return string
     */
    public function instructions(): string
    {
        return 'Generate a concise 3-5 word title for a conversation that starts with the following message. Use the same language as the message. Respond with only the title, no quotes or punctuation.';
    }
}
