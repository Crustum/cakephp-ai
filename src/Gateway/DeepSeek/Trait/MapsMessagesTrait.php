<?php
declare(strict_types=1);

namespace Crustum\Ai\Gateway\DeepSeek\Trait;

use Crustum\Ai\Gateway\OpenAiCompatible\Trait\MapsChatCompletionMessagesTrait;
use Crustum\Ai\Messages\AssistantMessage;

/**
 * Maps messages to DeepSeek Chat Completions format.
 */
trait MapsMessagesTrait
{
    use MapsChatCompletionMessagesTrait {
        mapReasoningReplay as mapChatCompletionReasoningReplay;
    }

    /**
     * Map the reasoning of a tool call turn, which DeepSeek's thinking mode requires even when empty.
     *
     * @param \Crustum\Ai\Messages\AssistantMessage $message Assistant message
     * @return array<string, mixed>
     */
    protected function mapReasoningReplay(AssistantMessage $message): array
    {
        return $this->mapChatCompletionReasoningReplay($message) ?: ['reasoning_content' => ''];
    }
}
