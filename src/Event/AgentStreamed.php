<?php
declare(strict_types=1);

namespace Crustum\Ai\Event;

/**
 * Dispatched after an agent stream completes.
 */
class AgentStreamed extends AgentPrompted
{
    /**
     * Event name.
     */
    protected const NAME = 'Ai.agentStreamed';
}
