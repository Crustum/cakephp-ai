<?php
declare(strict_types=1);

use Cake\Log\Engine\ArrayLog;
use Cake\Log\Log;
use Crustum\Ai\Http\Stream\EventStreamResponse;

test('a failure mid-stream is logged with the real message while the wire frame stays generic', function (): void {
    Log::setConfig('event_stream_test', ['className' => ArrayLog::class, 'levels' => ['error']]);

    try {
        $events = (function (): Generator {
            yield 'chunk-1';

            throw new RuntimeException('Connection refused at db.internal:3306');
        })();

        $response = new class ($events) extends EventStreamResponse {
            public function streamNow(): void
            {
                $this->streamData();
            }
        };

        ob_start();

        try {
            $response->streamNow();
        } finally {
            $output = (string)ob_get_clean();
        }

        /** @var \Cake\Log\Engine\ArrayLog $engine */
        $engine = Log::engine('event_stream_test');

        expect($output)->toContain('An error occurred.')
            ->and($output)->not->toContain('db.internal')
            ->and($engine->read())->toHaveCount(1)
            ->and(implode(' ', $engine->read()))->toContain('Connection refused at db.internal:3306');
    } finally {
        Log::drop('event_stream_test');
    }
});
