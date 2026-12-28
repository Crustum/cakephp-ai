<?php
declare(strict_types=1);

use Cake\Command\Command;
use Cake\Core\Configure;

beforeEach(function (): void {
    Configure::write('Ai.providers.openai.key', 'test-key');
    Configure::write('Ai.defaultProvider', 'openai');
});

it('answers a single prompt with --prompt and exits', function (): void {
    aiHttpFake(['*' => fakeOpenAiResponse('Chat reply')]);

    $this->exec('ai chat --prompt Hello');

    $this->assertExitCode(Command::CODE_SUCCESS);
    $this->assertOutputContains('Chat reply');
});

it('loops interactively until exit', function (): void {
    aiHttpFake(['*' => fakeOpenAiResponse('Chat reply')]);

    $this->exec('ai chat', ['Hello', 'exit']);

    $this->assertExitCode(Command::CODE_SUCCESS);
    $this->assertOutputContains('Chat reply');
});
