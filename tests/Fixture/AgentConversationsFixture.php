<?php
declare(strict_types=1);

namespace Crustum\Ai\Test\Fixture;

use Cake\TestSuite\Fixture\TestFixture;
use Override;

/**
 * Agent conversations fixture.
 */
class AgentConversationsFixture extends TestFixture
{
    #[Override]
    public string $table = 'agent_conversations';

    /**
     * @var array<int, array<string, mixed>>
     */
    #[Override]
    public array $records = [];
}
