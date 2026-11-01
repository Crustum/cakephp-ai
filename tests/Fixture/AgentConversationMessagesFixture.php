<?php
declare(strict_types=1);

namespace Crustum\Ai\Test\Fixture;

use Cake\TestSuite\Fixture\TestFixture;
use Override;

/**
 * Agent conversation messages fixture.
 */
class AgentConversationMessagesFixture extends TestFixture
{
    #[Override]
    public string $table = 'agent_conversation_messages';

    /**
     * @var array<int, array<string, mixed>>
     */
    #[Override]
    public array $records = [];
}
