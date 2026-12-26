<?php
declare(strict_types=1);

use Crustum\Ai\Job\BroadcastAgentJob;
use Crustum\Ai\Job\GenerateAudioJob;
use Crustum\Ai\Job\GenerateEmbeddingsJob;
use Crustum\Ai\Job\GenerateImageJob;
use Crustum\Ai\Job\GenerateTranscriptionJob;
use Crustum\Ai\Job\InvokeAgentJob;

test('generation jobs reject a missing pending payload with a named key', function (object $job): void {
    $job->run([]);
    $this->fail('Expected InvalidArgumentException for missing pending payload.');
})->with([
    'audio' => [new GenerateAudioJob()],
    'embeddings' => [new GenerateEmbeddingsJob()],
    'image' => [new GenerateImageJob()],
    'transcription' => [new GenerateTranscriptionJob()],
])->throws(InvalidArgumentException::class, 'Job payload [pending] is missing or invalid.');

test('agent jobs reject a missing agent payload with a named key', function (object $job): void {
    $job->run([]);
    $this->fail('Expected InvalidArgumentException for missing agent payload.');
})->with([
    'invoke' => [new InvokeAgentJob()],
    'broadcast' => [new BroadcastAgentJob()],
])->throws(InvalidArgumentException::class, 'Job payload [agent] is missing or invalid.');
