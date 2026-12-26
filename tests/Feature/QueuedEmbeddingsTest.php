<?php
declare(strict_types=1);

use Cake\Queue\Job\Message as CakeJobMessage;
use Cake\Queue\TestSuite\TestQueueClient;
use Crustum\Ai\Embeddings;
use Crustum\Ai\Event\EmbeddingsGenerated;
use Crustum\Ai\Job\GenerateEmbeddingsJob;
use Crustum\Ai\Queue\AiJobProcessor;
use Crustum\Ai\Test\Support\Event\EventRecorder;
use Enqueue\Null\NullContext;
use Enqueue\Null\NullMessage;
use Interop\Queue\Processor;
use Psr\Log\NullLogger;

test('queued embeddings with closure provider options run through the job processor', function (): void {
    aiFakeQueue();
    Embeddings::fake([[[0.1, 0.2]]]);
    $GLOBALS['queuedEmbeddingsClosureProvider'] = null;

    $recorder = EventRecorder::start([EmbeddingsGenerated::class]);

    $response = Embeddings::for(['I love to watch Star Trek.'])
        ->withProviderOptions(function ($provider): array {
            $GLOBALS['queuedEmbeddingsClosureProvider'] = $provider->name();

            return [];
        })
        ->queue(provider: 'openai');
    unset($response);

    $jobs = TestQueueClient::getQueuedJobsByConfig('ai');

    expect($jobs)->toHaveCount(1)
        ->and($jobs[0]['jobClass'])->toBe(GenerateEmbeddingsJob::class);

    $data = $jobs[0]['data'];
    $body = [
        'class' => [$jobs[0]['jobClass'], 'execute'],
        'args' => [$data],
        'data' => $data,
    ];
    $message = (new CakeJobMessage(
        new NullMessage(json_encode($body, JSON_THROW_ON_ERROR)),
        new NullContext(),
    ))->getOriginalMessage();
    $result = (new AiJobProcessor(new NullLogger()))->process($message, new NullContext());

    $recorder->assertMatches(
        EmbeddingsGenerated::class,
        fn(EmbeddingsGenerated $event): bool => $event->prompt->timeout === 30,
    );

    expect($result)->toBe(Processor::ACK)
        ->and($GLOBALS['queuedEmbeddingsClosureProvider'])->toBe('openai');
});
