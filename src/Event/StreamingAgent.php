<?php
declare(strict_types=1);

namespace Crustum\Ai\Event;

/**
 * Dispatched before an agent stream is started.
 */
class StreamingAgent extends PromptingAgent
{
    /**
     * Event name.
     */
    protected const NAME = 'Ai.streamingAgent';
}
