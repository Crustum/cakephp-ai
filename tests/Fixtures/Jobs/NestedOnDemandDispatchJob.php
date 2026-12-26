<?php
declare(strict_types=1);

namespace Crustum\Ai\Test\Fixtures\Jobs;

use Cake\Queue\Job\Message;
use Crustum\Ai\Ai;
use Crustum\Ai\Job\AiJobInterface;
use Crustum\Ai\Job\DispatchableTrait;
use Crustum\Ai\Job\PendingDispatch;
use Interop\Queue\Processor;
use InvalidArgumentException;
use Throwable;

/**
 * Fixture Ai job that builds an on-demand provider, dispatches an inner
 * sync job, then checks whether its provider is still resolvable.
 */
class NestedOnDemandDispatchJob implements AiJobInterface
{
    use DispatchableTrait;

    /**
     * Name of the on-demand provider built during the last run.
     */
    public static ?string $builtName = null;

    /**
     * Whether the built provider was still resolvable after the inner dispatch.
     */
    public static bool $resolvableAfterInner = false;

    /**
     * First error recorded while running, for diagnostics.
     */
    public static ?string $error = null;

    /**
     * Reset recorded build state.
     */
    public static function reset(): void
    {
        static::$builtName = null;
        static::$resolvableAfterInner = false;
        static::$error = null;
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
        try {
            $provider = Ai::manager()->build([
                'driver' => 'anthropic',
                'key' => 'tenant-key',
                'url' => 'https://tenant.example.com/v1',
            ]);
            static::$builtName = $provider->name();

            $inner = new PendingDispatch(PlainJob::class, []);
            unset($inner);

            try {
                static::$resolvableAfterInner = Ai::manager()->provider(static::$builtName) === $provider;
            } catch (InvalidArgumentException) {
                static::$resolvableAfterInner = false;
            }

            return 'built';
        } catch (Throwable $throwable) {
            static::$error = $throwable::class . ': ' . $throwable->getMessage();

            throw $throwable;
        }
    }
}
