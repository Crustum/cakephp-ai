<?php
declare(strict_types=1);

namespace Crustum\Ai\Test\Fixtures\Jobs;

use Cake\Queue\Job\Message;
use Crustum\Ai\Ai;
use Crustum\Ai\Job\AiJobInterface;
use Crustum\Ai\Job\DispatchableTrait;
use Interop\Queue\Processor;
use RuntimeException;

/**
 * Fixture Ai job that builds an on-demand provider while running.
 */
class OnDemandBuildingJob implements AiJobInterface
{
    use DispatchableTrait;

    /**
     * Name of the on-demand provider built during the last run.
     */
    public static ?string $builtName = null;

    /**
     * Whether the built provider was resolvable through the manager during the run.
     */
    public static bool $resolvableDuringJob = false;

    /**
     * Reset recorded build state.
     */
    public static function reset(): void
    {
        static::$builtName = null;
        static::$resolvableDuringJob = false;
    }

    /**
     * Execute the job from a queue message.
     *
     * @param \Cake\Queue\Job\Message $message Job message
     * @return string|null
     */
    public function execute(Message $message): ?string
    {
        $this->response = $this->run($message->getArgument() ?? []);

        return Processor::ACK;
    }

    /**
     * Run the job from a decoded payload.
     *
     * @param array<string, mixed> $data Job payload
     * @return mixed
     */
    public function run(array $data): mixed
    {
        $provider = Ai::manager()->build([
            'driver' => 'anthropic',
            'key' => 'tenant-key',
            'url' => 'https://tenant.example.com/v1',
        ]);
        static::$builtName = $provider->name();
        static::$resolvableDuringJob = Ai::manager()->provider(static::$builtName) === $provider;

        if ($data['fail'] ?? false) {
            throw new RuntimeException('job failed after building provider');
        }

        return 'built';
    }
}
