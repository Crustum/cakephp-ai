<?php
declare(strict_types=1);

namespace Crustum\Ai\Providers\Trait;

use Cake\Collection\CollectionInterface;
use Closure;
use Crustum\Ai\Ai;
use Crustum\Ai\Messages\AssistantMessage;
use Crustum\Ai\Messages\Message;
use Crustum\Ai\Prompts\AgentPrompt;
use Crustum\Ai\Trait\RemembersConversationsTrait;
use Crustum\Ai\Utility\Reflection;
use Crustum\Ai\Utility\Value;

/**
 * Resumes paused tool-approval runs for the provider's text gateway.
 */
trait ResumesToolApprovalsTrait
{
    /**
     * Get the tool approval to resume with, unless a faked agent has no paused approval to resume.
     *
     * @param \Crustum\Ai\Prompts\AgentPrompt $prompt Agent prompt
     * @param array<int, \Crustum\Ai\Messages\Message> $messages Conversation messages
     * @param array<int, \Crustum\Ai\Contracts\Tool|\Crustum\Ai\Providers\Tools\ProviderTool> $tools Available tools
     * @return array<string, \Crustum\Ai\Approvals\Decision>|null
     */
    protected function resumableApprovalFor(AgentPrompt $prompt, array $messages, array $tools): ?array
    {
        return $this->resumesApproval($prompt, $messages, $tools)
            ? $this->textGenerationLoop()->approvalDecisionsFor($prompt->approvalDecisions->all(), $messages, $tools)
            : null;
    }

    /**
     * Replace another provider's raw paused-turn replay state with its generic mapping, since raw blocks are only valid verbatim on the provider that produced them.
     *
     * @param array<int, \Crustum\Ai\Messages\Message> $messages Conversation messages
     * @return array<int, \Crustum\Ai\Messages\Message>
     */
    protected function withoutForeignReplayBlocks(array $messages): array
    {
        return array_map(function (Message $message): Message {
            if (
                $message instanceof AssistantMessage
                && Value::filled($message->replayBlocks)
                && $message->replayBlocksProvider !== null
                && $message->replayBlocksProvider !== $this->name()
            ) {
                return new AssistantMessage($message->content, $message->toolCalls);
            }

            return $message;
        }, $messages);
    }

    /**
     * Determine whether the prompt is a resume that runs the approved tools.
     *
     * A faked agent resumes like the real gateway once it actually paused
     * for approval; decisions sent to a fake with nothing paused still
     * just take its next response.
     *
     * @param \Crustum\Ai\Prompts\AgentPrompt $prompt Agent prompt
     * @param array<int, \Crustum\Ai\Messages\Message> $messages Conversation messages
     * @param array<int, \Crustum\Ai\Contracts\Tool|\Crustum\Ai\Providers\Tools\ProviderTool> $tools Available tools
     * @return bool
     */
    protected function resumesApproval(AgentPrompt $prompt, array $messages, array $tools): bool
    {
        if (!$prompt->hasApprovalDecisions()) {
            return false;
        }

        if (!Ai::manager()->hasFakeGatewayFor($prompt->agent::class)) {
            return true;
        }

        return $this->textGenerationLoop()->pausedForApproval($messages, $tools);
    }

    /**
     * Get a callback that captures a resume's resolved approval results, also durably recording them when the store supports it.
     *
     * @param \Crustum\Ai\Prompts\AgentPrompt $prompt Agent prompt
     * @param array<string, \Crustum\Ai\Approvals\Decision>|null $approval Approval decisions keyed by tool call id
     * @param \Cake\Collection\CollectionInterface<int, \Crustum\Ai\Responses\Data\ToolResult>|null $resolvedApprovalResults Reference populated with the resolved results
     * @return \Closure|null
     */
    protected function approvalResultRecorderFor(AgentPrompt $prompt, ?array $approval, ?CollectionInterface &$resolvedApprovalResults): ?Closure
    {
        if ($approval === null) {
            return null;
        }

        $storeRecorder = $this->storeApprovalResultRecorderFor($prompt);

        return function (array $toolResults) use ($storeRecorder, &$resolvedApprovalResults): void {
            $resolvedApprovalResults = collection($toolResults);

            if ($storeRecorder !== null) {
                $storeRecorder($toolResults);
            }
        };
    }

    /**
     * Get a callback that durably records resolved approval results before the run continues, if the store supports it.
     *
     * @param \Crustum\Ai\Prompts\AgentPrompt $prompt Agent prompt
     * @return \Closure|null
     */
    protected function storeApprovalResultRecorderFor(AgentPrompt $prompt): ?Closure
    {
        $agent = $prompt->agent;

        if (!in_array(RemembersConversationsTrait::class, Reflection::classUsesRecursive($agent), true)) {
            return null;
        }

        /** @var \Crustum\Ai\Contracts\Agent&\Crustum\Ai\Contracts\RemembersConversations $agent */
        $conversationId = $agent->currentConversation();

        if ($conversationId === null) {
            return null;
        }

        $store = Ai::manager()->conversationStore();

        return fn(array $toolResults) => $store->storeApprovalResults($conversationId, $toolResults);
    }
}
