<?php
declare(strict_types=1);

use Cake\Core\Configure;
use Crustum\Ai\Approvals\Decisions;
use Crustum\Ai\Contracts\Agent;
use Crustum\Ai\Contracts\Conversational;
use Crustum\Ai\Contracts\HasProviderOptions;
use Crustum\Ai\Contracts\HasTools;
use Crustum\Ai\Enums\Lab;
use Crustum\Ai\Storage\DatabaseConversationStore;
use Crustum\Ai\Test\Fixtures\Tools\ApprovableNumberGenerator;
use Crustum\Ai\Test\Fixtures\Tools\FixedNumberGenerator;
use Crustum\Ai\Test\Support\Database\ConversationSchema;
use Crustum\Ai\Test\Support\Skips\ApiKey;
use Crustum\Ai\Trait\PromptableTrait;
use Crustum\Ai\Trait\RemembersConversationsTrait;

beforeEach(function (): void {
    Configure::write('Ai.conversations.generate_title', false);
    Configure::write('Ai.conversations.connection', 'test');
    Configure::write('Ai.conversations.tables.conversations', 'agent_conversations');
    Configure::write('Ai.conversations.tables.messages', 'agent_conversation_messages');
    Configure::write('Ai.conversationStore', DatabaseConversationStore::class);
    ConversationSchema::create('test');
});

test('a second resume replays a mixed batch so the thinking signed after the first resume still verifies', function (): void {
    ApiKey::required('ANTHROPIC_API_KEY');

    Configure::write('Ai.providers.anthropic.anthropic_beta', 'thinking-binding-controls-2026-08-01');

    $agent = fn(): Agent => new class implements Agent, Conversational, HasProviderOptions, HasTools {
        use PromptableTrait;
        use RemembersConversationsTrait;

        public function instructions(): string
        {
            return 'In your first response, call ApprovableNumberGenerator and FixedNumberGenerator together, ApprovableNumberGenerator first. '
                . 'Once you have both results, call ApprovableNumberGenerator exactly once more, alone. Then reply with one short sentence listing the numbers. '
                . 'Before every tool call, think carefully about whether the numbers so far look cryptographically plausible.';
        }

        public function tools(): iterable
        {
            return [new ApprovableNumberGenerator(), new FixedNumberGenerator()];
        }

        public function providerOptions(Lab|string $provider): array
        {
            return [
                'thinking' => ['type' => 'adaptive', 'block_binding' => ['prefix_mismatch_behavior' => 'error']],
                'output_config' => ['effort' => 'max'],
            ];
        }
    };

    $user = (object)['id' => '00000000-0000-0000-0000-000000000001'];

    $paused = $agent()->forUser($user)->prompt('Generate the numbers.', provider: 'anthropic', model: 'claude-sonnet-5-5');

    expect($paused->toolCalls->map(fn($toolCall): string => $toolCall->name)->toList())->toBe(['ApprovableNumberGenerator', 'FixedNumberGenerator']);

    $pausedAgain = $agent()->continue($paused->conversationId, $user)
        ->prompt(Decisions::from([$paused->pendingApprovals->first()->id => true]), provider: 'anthropic', model: 'claude-sonnet-5-5');

    expect($pausedAgain->hasPendingApprovals())->toBeTrue();

    $resumed = $agent()->continue($paused->conversationId, $user)
        ->prompt(Decisions::from([$pausedAgain->pendingApprovals->first()->id => true]), provider: 'anthropic', model: 'claude-sonnet-5-5');

    expect($resumed->hasPendingApprovals())->toBeFalse()
        ->and($resumed->text)->not->toBeEmpty();
});
