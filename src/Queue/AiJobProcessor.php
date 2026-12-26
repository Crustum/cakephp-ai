<?php
declare(strict_types=1);

namespace Crustum\Ai\Queue;

use Cake\Queue\Job\Message as CakeJobMessage;
use Crustum\Ai\Ai;
use Crustum\Queue\Processor\CallbackProcessor;
use Interop\Queue\Context;
use Interop\Queue\Message as QueueMessage;
use Override;
use Throwable;
use WeakMap;

/**
 * Extends Crustum/Callback queue processor.
 *
 * Rewrite of `Cake\Queue\Queue\Processor` event flow (`seen/start/success/
 * reject/failure/exception/invalid`) with two deliberate differences:
 *
 * - Poison messages REJECT instead of killing the worker: the
 *   `getTarget()`/resolution guard is widened from `RuntimeException|Error`
 *   to `Throwable` (League Container throws `NotFoundException`, neither of
 *   the base catches).
 * - Callback return semantics: the job's return value is data, not a
 *   protocol signal. Any return other than an explicit `REJECT` (or an
 *   explicit requeue `Result`) is success — the message is ACKed and a
 *   `success` event fires. Only a `Throwable` fails the message (requeue +
 *   `exception` event). Jobs return response objects; requiring an
 *   `ACK` string would misclassify every success as a failure.
 *
 * The processor references no job-layer types. Completion callbacks travel
 * in the payload (`then` / `catch` packed-callback lists) and run wherever
 * the job runs; a `failed(Throwable, array)` hook is invoked when the job
 * object provides one (duck-typed, never required). Jobs stay plain
 * message handlers: `execute(Message): mixed` runs, throws on failure.
 *
 * `SyncJobRunner` honors the configured `processor`, so sync, async, and
 * tests share this one lifecycle.
 *
 * `process()` flushes on-demand provider state in a `finally` around the
 * parent lifecycle when the outermost message completes (nested sync
 * dispatches do not flush), so registrations built during a job never
 * leak into the next message on a long-lived worker — after the job,
 * its callbacks and its failure hook have all run.
 */
class AiJobProcessor extends CallbackProcessor
{
    /**
     * Job exceptions this processor already handled (its `failed()` hook
     * and payload "catch" callbacks have run for them).
     *
     * Sync dispatch rethrows the recorded job exception to the caller
     * after processing, so the dispatch side uses this registry to tell
     * "the processor already notified the catch callbacks" apart from a
     * genuine dispatch failure that never reached a processor.
     *
     * @var \WeakMap<\Throwable, bool>|null
     */
    private static ?WeakMap $handledJobExceptions = null;

    /**
     * Nesting depth of `process()` calls in this process.
     *
     * Sync dispatches issued from inside a running job re-enter
     * `process()`; on-demand state must only flush when the outermost
     * message completes, never at the end of an inner sync job.
     */
    private static int $processDepth = 0;

    /**
     * Whether this processor already handled the given job exception.
     *
     * @param \Throwable $throwable Throwable recorded from a processed message
     * @return bool
     */
    public static function jobFailureHandled(Throwable $throwable): bool
    {
        return self::$handledJobExceptions instanceof WeakMap && isset(self::$handledJobExceptions[$throwable]);
    }

    /**
     * @param \Interop\Queue\Message $message Message
     * @param \Interop\Queue\Context $context Context
     * @return object|string
     */
    #[Override]
    public function process(QueueMessage $message, Context $context): string|object
    {
        self::$processDepth++;

        try {
            return parent::process($message, $context);
        } finally {
            $this->rememberHandledJobException($message);

            self::$processDepth--;

            if (self::$processDepth === 0 && Ai::hasManager()) {
                Ai::manager()->flushState();
            }
        }
    }

    /**
     * Record the message's `jobException` property, when the parent
     * processor recorded one, as already handled.
     *
     * @param \Interop\Queue\Message $message Message
     * @return void
     */
    protected function rememberHandledJobException(QueueMessage $message): void
    {
        try {
            $candidate = $message instanceof CakeJobMessage ? $message->getOriginalMessage() : $message;
            $jobException = $candidate->getProperty('jobException');
        } catch (Throwable) {
            return;
        }

        if ($jobException instanceof Throwable) {
            self::$handledJobExceptions ??= new WeakMap();
            self::$handledJobExceptions[$jobException] = true;
        }
    }
}
