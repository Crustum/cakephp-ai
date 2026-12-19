<?php
declare(strict_types=1);

use Cake\Event\EventManager;
use Crustum\Ai\Enums\Lab;
use Crustum\Ai\Files;
use Crustum\Ai\Files\Base64Document;
use Crustum\Ai\Files\LocalImage;
use Crustum\Ai\Gateway\Anthropic\AnthropicGateway;
use Crustum\Ai\Messages\AssistantMessage;
use Crustum\Ai\Messages\ToolResultMessage;
use Crustum\Ai\Messages\UserMessage;
use Crustum\Ai\Responses\AgentResponse;
use Crustum\Ai\Responses\Data\ToolCall;
use Crustum\Ai\Responses\Data\ToolResult;
use Crustum\Ai\Test\Fixtures\Agents\AssistantAgent;
use Crustum\Ai\Test\Fixtures\Agents\ToolUsingAgent;
use Crustum\Ai\Test\Support\IntegrationPrompts;
use Crustum\Ai\Test\Support\Storage\LocalDisk;
use Crustum\Ai\Test\Support\TestFile;

test('user message maps to anthropic format', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => $this->fakeTextResponse(),
    ]);

    (new AssistantAgent())->prompt(
        IntegrationPrompts::question('knowledge'),
        provider: 'anthropic',
    );

    aiAssertHttpSent(function ($request): bool {
        $messages = $request->data()['messages'];
        $userMessage = $messages[0];

        return $userMessage['role'] === 'user'
            && $userMessage['content'][0]['type'] === 'text'
            && $userMessage['content'][0]['text'] === IntegrationPrompts::question('knowledge');
    });
});

test('tool result follow up maps assistant and tool result messages', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => aiHttpSequence([
            $this->fakeToolCallResponse(),
            $this->fakeTextResponse('The number is 72019'),
        ]),
    ]);

    (new ToolUsingAgent(fixed: true))->prompt(
        'Generate a number',
        provider: 'anthropic',
    );

    $recorded = aiHttpRecorded();

    expect($recorded)->toHaveCount(2);

    $followUpMessages = $recorded[1][0]->data()['messages'];

    $assistantMsg = null;
    $toolResultMsg = null;

    foreach ($followUpMessages as $msg) {
        if ($msg['role'] === 'assistant') {
            foreach ($msg['content'] ?? [] as $block) {
                if (($block['type'] ?? '') === 'tool_use') {
                    $assistantMsg = $msg;
                }
            }
        }

        if ($msg['role'] === 'user') {
            foreach ($msg['content'] ?? [] as $block) {
                if (($block['type'] ?? '') === 'tool_result') {
                    $toolResultMsg = $msg;
                }
            }
        }
    }

    expect($assistantMsg)->not->toBeNull('Follow-up should include assistant message')
        ->and($toolResultMsg)->not->toBeNull('Follow-up should include tool result message');

    $toolUseBlock = collect($assistantMsg['content'])->filter(fn($m): bool => ($m['type'] ?? null) === 'tool_use')->first();
    expect($toolUseBlock['name'])->toBe('FixedNumberGenerator')
        ->and($toolUseBlock)->toHaveKey('input');

    $toolResultBlock = collect($toolResultMsg['content'])->filter(fn($m): bool => ($m['type'] ?? null) === 'tool_result')->first();
    expect($toolResultBlock['tool_use_id'])->toBe($toolUseBlock['id'])
        ->and($toolResultBlock['content'])->not->toBeEmpty()
        ->and($toolResultBlock)->not->toHaveKey('is_error');
});

test('failed tool result is flagged as an error', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => aiHttpSequence([
            $this->fakeToolCallResponse(),
            $this->fakeTextResponse('The tool failed'),
        ]),
    ]);

    (new ToolUsingAgent(fixed: true, toolThrowsException: true))->prompt(
        'Generate a number',
        provider: 'anthropic',
    );

    $messages = aiHttpRecorded()[1][0]->data()['messages'];
    $toolResultBlock = null;

    foreach ($messages as $message) {
        foreach (is_array($message['content'] ?? null) ? $message['content'] : [] as $block) {
            if (($block['type'] ?? null) === 'tool_result') {
                $toolResultBlock = $block;
            }
        }
    }

    expect($toolResultBlock['content'])->toBe('The tool call failed: Forced to throw exception.')
        ->and($toolResultBlock['is_error'] ?? null)->toBeTrue();
});

test('failed tool result from a stored conversation is flagged as an error', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => $this->fakeTextResponse('ok'),
    ]);

    agent(messages: [
        new UserMessage('Generate a number'),
        new AssistantMessage('', collect([new ToolCall('toolu_123', 'FixedNumberGenerator', [])])),
        new ToolResultMessage(collect([ToolResult::fromArray([
            'id' => 'toolu_123',
            'name' => 'FixedNumberGenerator',
            'result' => 'The tool call failed: boom.',
            'failed' => true,
        ])])),
    ])->prompt('Try again', provider: 'anthropic');

    aiAssertHttpSent(function ($request): bool {
        $messages = $request->data()['messages'];
        $toolResultBlock = null;

        foreach ($messages as $message) {
            foreach (is_array($message['content'] ?? null) ? $message['content'] : [] as $block) {
                if (($block['type'] ?? null) === 'tool_result') {
                    $toolResultBlock = $block;
                }
            }
        }

        return ($toolResultBlock['is_error'] ?? null) === true;
    });
});

test('local image attachment without explicit mime type detects mime from file', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => $this->fakeTextResponse('I see an image'),
    ]);

    agent('You are helpful.')->prompt(
        'What is in this image?',
        attachments: [new LocalImage(__DIR__ . '/../../../Fixtures/Images/red.png')],
        provider: 'anthropic',
    );

    aiAssertHttpSent(function ($request): bool {
        $content = $request->data()['messages'][0]['content'];
        $imageBlock = collect($content)->filter(fn($m): bool => ($m['type'] ?? null) === 'image')->first();

        return $imageBlock !== null
            && $imageBlock['source']['type'] === 'base64'
            && $imageBlock['source']['media_type'] === 'image/png';
    });
});

test('base64 pdf document maps to document content block', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => $this->fakeTextResponse('I see a PDF'),
    ]);

    $pdf = new Base64Document(base64_encode('fake-pdf-content'), 'application/pdf');

    agent('You are helpful.')->prompt(
        'What is in this PDF?',
        attachments: [$pdf],
        provider: 'anthropic',
    );

    aiAssertHttpSent(function ($request): bool {
        $content = $request->data()['messages'][0]['content'];
        $docBlock = $content[0];

        return $docBlock['type'] === 'document'
            && $docBlock['source']['type'] === 'base64'
            && $docBlock['source']['media_type'] === 'application/pdf'
            && $docBlock['source']['data'] === base64_encode('fake-pdf-content');
    });
});

test('base64 text document maps to text source block', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => $this->fakeTextResponse(),
    ]);

    $document = Files\Document::fromString('hello world', 'text/plain');

    agent('You are helpful.')->prompt(
        'Read this.',
        attachments: [$document],
        provider: 'anthropic',
    );

    aiAssertHttpSent(function ($request): bool {
        $docBlock = $request->data()['messages'][0]['content'][0];

        return $docBlock['type'] === 'document'
            && $docBlock['source']['type'] === 'text'
            && $docBlock['source']['media_type'] === 'text/plain'
            && $docBlock['source']['data'] === 'hello world';
    });
});

test('base64 text document that is not plain text is sent as plain text', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => $this->fakeTextResponse(),
    ]);

    $document = Files\Document::fromString("email,state\na@b.it,ongoing\n", 'text/csv');

    agent('You are helpful.')->prompt(
        'Read this.',
        attachments: [$document],
        provider: 'anthropic',
    );

    aiAssertHttpSent(function ($request): bool {
        $docBlock = $request->data()['messages'][0]['content'][0];

        return $docBlock['source']['type'] === 'text'
            && $docBlock['source']['media_type'] === 'text/plain'
            && $docBlock['source']['data'] === "email,state\na@b.it,ongoing\n";
    });
});

test('stored text document maps to text source block', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => $this->fakeTextResponse(),
    ]);

    LocalDisk::put('docs', 'notes.txt', 'stored text contents');

    try {
        agent('You are helpful.')->prompt(
            'Analyze the attached record.',
            attachments: [Files\Document::fromStorage('notes.txt', 'docs')],
            provider: 'anthropic',
        );

        aiAssertHttpSent(function ($request): bool {
            $docBlock = $request->data()['messages'][0]['content'][0];

            return $docBlock['type'] === 'document'
                && $docBlock['source']['type'] === 'text'
                && $docBlock['source']['media_type'] === 'text/plain'
                && $docBlock['source']['data'] === 'stored text contents';
        });
    } finally {
        LocalDisk::cleanup('docs');
    }
});

test('local text document maps to text source block', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => $this->fakeTextResponse(),
    ]);

    $path = tempnam(sys_get_temp_dir(), 'ai-') . '.txt';
    file_put_contents($path, 'local text contents');

    try {
        agent('You are helpful.')->prompt(
            'Read this.',
            attachments: [Files\Document::fromPath($path)],
            provider: 'anthropic',
        );

        aiAssertHttpSent(function ($request): bool {
            $docBlock = $request->data()['messages'][0]['content'][0];

            return $docBlock['type'] === 'document'
                && $docBlock['source']['type'] === 'text'
                && str_starts_with((string)$docBlock['source']['media_type'], 'text/')
                && $docBlock['source']['data'] === 'local text contents';
        });
    } finally {
        if (file_exists($path)) {
            unlink($path);
        }
    }
});

test('uploaded text file maps to text source block', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => $this->fakeTextResponse(),
    ]);

    $path = tempnam(sys_get_temp_dir(), 'ai-') . '.txt';
    file_put_contents($path, 'uploaded text contents');

    try {
        $upload = TestFile::upload($path, 'notes.txt', 'text/plain');

        agent('You are helpful.')->prompt(
            'Read this.',
            attachments: [$upload],
            provider: 'anthropic',
        );

        aiAssertHttpSent(function ($request): bool {
            $docBlock = $request->data()['messages'][0]['content'][0];

            return $docBlock['type'] === 'document'
                && $docBlock['source']['type'] === 'text'
                && $docBlock['source']['data'] === 'uploaded text contents';
        });
    } finally {
        if (file_exists($path)) {
            unlink($path);
        }
    }
});

test('uploaded text file that is not plain text is sent as plain text', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => $this->fakeTextResponse(),
    ]);

    $path = tempnam(sys_get_temp_dir(), 'ai-') . '.csv';
    file_put_contents($path, "email,state\na@b.it,ongoing\n");

    try {
        $upload = TestFile::upload($path, 'leads.csv', 'text/csv');

        agent('You are helpful.')->prompt(
            'Read this.',
            attachments: [$upload],
            provider: 'anthropic',
        );

        aiAssertHttpSent(function ($request): bool {
            $docBlock = $request->data()['messages'][0]['content'][0];

            return $docBlock['source']['type'] === 'text'
                && $docBlock['source']['media_type'] === 'text/plain'
                && $docBlock['source']['data'] === "email,state\na@b.it,ongoing\n";
        });
    } finally {
        if (file_exists($path)) {
            unlink($path);
        }
    }
});

test('json document is sent as plain text', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => $this->fakeTextResponse(),
    ]);

    agent('You are helpful.')->prompt(
        'Read this.',
        attachments: [Files\Document::fromString('{"state":"ongoing"}', 'application/json')],
        provider: 'anthropic',
    );

    aiAssertHttpSent(function ($request): bool {
        $docBlock = $request->data()['messages'][0]['content'][0];

        return $docBlock['source']['type'] === 'text'
            && $docBlock['source']['media_type'] === 'text/plain'
            && $docBlock['source']['data'] === '{"state":"ongoing"}';
    });
});

test('document that is neither pdf nor plain text is rejected before sending', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => $this->fakeTextResponse(),
    ]);

    $document = Files\Document::fromString("PK\x03\x04\x14\x00\x00\x00\x08\x00", 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');

    expect(fn(): AgentResponse => agent('You are helpful.')->prompt('Read this.', attachments: [$document], provider: 'anthropic'))
        ->toThrow(InvalidArgumentException::class, 'must be converted first');

    aiAssertHttpNothingSent();
});

test('yaml document is sent as plain text', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => $this->fakeTextResponse(),
    ]);

    agent('You are helpful.')->prompt(
        'Read this.',
        attachments: [Files\Document::fromString("state: ongoing\n", 'application/x-yaml')],
        provider: 'anthropic',
    );

    aiAssertHttpSent(function ($request): bool {
        $docBlock = $request->data()['messages'][0]['content'][0];

        return $docBlock['source']['type'] === 'text'
            && $docBlock['source']['media_type'] === 'text/plain'
            && $docBlock['source']['data'] === "state: ongoing\n";
    });
});

test('pdf document without a mime type is detected from its bytes', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => $this->fakeTextResponse(),
    ]);

    $pdf = "%PDF-1.4\n\x00binary";

    agent('You are helpful.')->prompt(
        'Read this.',
        attachments: [Files\Document::fromString($pdf)],
        provider: 'anthropic',
    );

    aiAssertHttpSent(function ($request) use ($pdf): bool {
        $docBlock = $request->data()['messages'][0]['content'][0];

        return $docBlock['source']['type'] === 'base64'
            && $docBlock['source']['media_type'] === 'application/pdf'
            && $docBlock['source']['data'] === base64_encode($pdf);
    });
});

test('remote pdf document is sent as a url source', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => $this->fakeTextResponse(),
    ]);

    agent('You are helpful.')->prompt(
        'Read this.',
        attachments: [Files\Document::fromUrl('https://example.com/report.pdf')],
        provider: 'anthropic',
    );

    aiAssertHttpSent(function ($request): bool {
        $docBlock = $request->data()['messages'][0]['content'][0];

        return $docBlock['source'] === ['type' => 'url', 'url' => 'https://example.com/report.pdf'];
    });
});

test('remote text document is fetched and inlined because a url source is pdf only', function (): void {
    aiHttpFake([
        'example.com/*' => aiHttpResponse("email,state\na@b.it,ongoing\n", headers: ['Content-Type' => 'text/csv']),
        'api.anthropic.com/*' => $this->fakeTextResponse(),
    ]);

    agent('You are helpful.')->prompt(
        'Read this.',
        attachments: [Files\Document::fromUrl('https://example.com/leads.csv')],
        provider: 'anthropic',
    );

    aiAssertHttpSent(function ($request): bool {
        if ($request->url() !== 'https://api.anthropic.com/v1/messages') {
            return false;
        }

        $docBlock = $request->data()['messages'][0]['content'][0];

        return $docBlock['source']['type'] === 'text'
            && $docBlock['source']['media_type'] === 'text/plain'
            && $docBlock['source']['data'] === "email,state\na@b.it,ongoing\n";
    });
});

test('stored document carries its filename as the document title', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => $this->fakeTextResponse(),
    ]);

    LocalDisk::put('docs', 'leads.csv', "email,state\na@b.it,ongoing\n");

    try {
        agent('You are helpful.')->prompt(
            'Read this.',
            attachments: [Files\Document::fromStorage('leads.csv', 'docs')],
            provider: 'anthropic',
        );

        aiAssertHttpSent(fn($request): bool => ($request->data()['messages'][0]['content'][0]['title'] ?? null) === 'leads.csv');
    } finally {
        LocalDisk::cleanup('docs');
    }
});

test('uploaded pdf file maps to document content block', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => $this->fakeTextResponse('I see a PDF'),
    ]);

    $path = tempnam(sys_get_temp_dir(), 'ai-') . '.pdf';
    file_put_contents($path, 'fake-pdf-content');

    try {
        $file = TestFile::upload($path, 'report.pdf', 'application/pdf');

        agent('You are helpful.')->prompt(
            'What is in this file?',
            attachments: [$file],
            provider: 'anthropic',
        );

        aiAssertHttpSent(function ($request): bool {
            $content = $request->data()['messages'][0]['content'];
            $docBlock = $content[0];

            return $docBlock['type'] === 'document'
                && $docBlock['source']['type'] === 'base64'
                && $docBlock['source']['media_type'] === 'application/pdf';
        });
    } finally {
        if (file_exists($path)) {
            unlink($path);
        }
    }
});

test('document attachment provider options are forwarded to the content block', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => $this->fakeTextResponse(),
    ]);

    $document = Files\Document::fromString('hello world', 'text/plain')
        ->withProviderOptions(['citations' => ['enabled' => true], 'cache_control' => ['type' => 'ephemeral']]);

    agent('You are helpful.')->prompt(
        'Read this.',
        attachments: [$document],
        provider: 'anthropic',
    );

    aiAssertHttpSent(function ($request): bool {
        $block = $request->data()['messages'][0]['content'][0];

        return $block['type'] === 'document'
            && $block['source']['data'] === 'hello world'
            && $block['citations'] === ['enabled' => true]
            && $block['cache_control'] === ['type' => 'ephemeral'];
    });
});

test('image attachment provider options are forwarded to the content block', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => $this->fakeTextResponse(),
    ]);

    $image = (new LocalImage(__DIR__ . '/../../../Fixtures/Images/red.png'))
        ->withProviderOptions(['cache_control' => ['type' => 'ephemeral', 'ttl' => '1h']]);

    agent('You are helpful.')->prompt(
        'What is in this image?',
        attachments: [$image],
        provider: 'anthropic',
    );

    aiAssertHttpSent(function ($request): bool {
        $block = $request->data()['messages'][0]['content'][0];

        return $block['type'] === 'image'
            && $block['source']['media_type'] === 'image/png'
            && $block['cache_control'] === ['type' => 'ephemeral', 'ttl' => '1h'];
    });
});

test('attachment provider options resolve from a closure scoped to the provider', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => $this->fakeTextResponse(),
    ]);

    $document = Files\Document::fromString('hello world', 'text/plain')
        ->withProviderOptions(fn(Lab $provider): array => match ($provider) {
            Lab::Anthropic => ['context' => 'Quarterly notes'],
            default => [],
        });

    agent('You are helpful.')->prompt(
        'Read this.',
        attachments: [$document],
        provider: 'anthropic',
    );

    aiAssertHttpSent(fn($request): bool => ($request->data()['messages'][0]['content'][0]['context'] ?? null) === 'Quarterly notes');
});

test('attachment provider options do not overwrite the content block structure', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => $this->fakeTextResponse(),
    ]);

    $document = Files\Document::fromString('hello world', 'text/plain')
        ->withProviderOptions(['type' => 'image', 'source' => ['type' => 'url', 'url' => 'https://example.com']]);

    agent('You are helpful.')->prompt(
        'Read this.',
        attachments: [$document],
        provider: 'anthropic',
    );

    aiAssertHttpSent(function ($request): bool {
        $block = $request->data()['messages'][0]['content'][0];

        return $block['type'] === 'document'
            && $block['source'] === ['type' => 'text', 'media_type' => 'text/plain', 'data' => 'hello world'];
    });
});

test('empty tool arguments serialize as object on assistant replay', function (): void {
    $assistant = new AssistantMessage('Listing.', collect([
        new ToolCall(
            id: 'toolu_empty',
            name: 'ListTool',
            arguments: [],
        ),
    ]));

    $gateway = new AnthropicGateway(EventManager::instance());
    $method = (new ReflectionClass($gateway))->getMethod('mapMessages');

    $mapped = $method->invoke($gateway, [$assistant]);
    $toolUse = collect($mapped[0]['content'])->filter(fn($m): bool => ($m['type'] ?? null) === 'tool_use')->first();

    expect($toolUse['input'])->toBeInstanceOf(stdClass::class)
        ->and(get_object_vars($toolUse['input']))->toBeEmpty();
});

test('non-empty tool arguments preserve shape on assistant replay', function (): void {
    $assistant = new AssistantMessage('Searching.', collect([
        new ToolCall(
            id: 'toolu_args',
            name: 'SearchTool',
            arguments: ['query' => 'test'],
        ),
    ]));

    $gateway = new AnthropicGateway(EventManager::instance());
    $method = (new ReflectionClass($gateway))->getMethod('mapMessages');

    $mapped = $method->invoke($gateway, [$assistant]);
    $toolUse = collect($mapped[0]['content'])->filter(fn($m): bool => ($m['type'] ?? null) === 'tool_use')->first();

    expect($toolUse['input'])->toBe(['query' => 'test']);
});

test('assistant message with replay blocks is replayed verbatim preserving order', function (): void {
    $contentBlocks = [
        ['type' => 'text', 'text' => 'Let me consult the advisor.'],
        [
            'type' => 'server_tool_use',
            'id' => 'srvtoolu_abc',
            'name' => 'advisor',
            'input' => [],
        ],
        [
            'type' => 'advisor_tool_result',
            'tool_use_id' => 'srvtoolu_abc',
            'content' => [
                'type' => 'advisor_result',
                'text' => 'Use a channel-based coordination pattern.',
            ],
        ],
        [
            'type' => 'tool_use',
            'id' => 'toolu_xyz',
            'name' => 'write_file',
            'input' => ['path' => 'worker.go'],
        ],
        ['type' => 'text', 'text' => "Here's the implementation."],
    ];

    $assistant = new AssistantMessage("Here's the implementation.", null, $contentBlocks);

    $gateway = new AnthropicGateway(EventManager::instance());
    $method = (new ReflectionClass($gateway))->getMethod('mapMessages');

    $mapped = $method->invoke($gateway, [$assistant]);

    expect($mapped)->toHaveCount(1)
        ->and($mapped[0]['role'])->toBe('assistant')
        ->and(array_column($mapped[0]['content'], 'type'))->toBe([
            'text',
            'server_tool_use',
            'advisor_tool_result',
            'tool_use',
            'text',
        ]);

    $serverToolUse = collect($mapped[0]['content'])->filter(fn($m): bool => ($m['type'] ?? null) === 'server_tool_use')->first();
    expect($serverToolUse['input'])->toBeInstanceOf(stdClass::class);
});

test('parsed response populates replay blocks on the assistant message', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => aiHttpResponse([
            'id' => 'msg_1',
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-sonnet-4-6',
            'content' => [
                ['type' => 'text', 'text' => 'Consulted the advisor.'],
                [
                    'type' => 'server_tool_use',
                    'id' => 'srvtoolu_1',
                    'name' => 'advisor',
                    'input' => (object)[],
                ],
                [
                    'type' => 'advisor_tool_result',
                    'tool_use_id' => 'srvtoolu_1',
                    'content' => ['type' => 'advisor_result', 'text' => 'Proceed.'],
                ],
                ['type' => 'text', 'text' => 'Done.'],
            ],
            'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
        ]),
    ]);

    $response = (new AssistantAgent())->prompt('hi', provider: 'anthropic');

    $assistant = $response->messages->filter(fn($m): bool => $m instanceof AssistantMessage)->first();
    $blocks = $assistant->replayBlocks;

    expect($assistant)->not->toBeNull()
        ->and($blocks)->toHaveCount(4)
        ->and($blocks[0])->toBe(['type' => 'text', 'text' => 'Consulted the advisor.'])
        ->and($blocks[1])->toMatchArray([
            'type' => 'server_tool_use',
            'id' => 'srvtoolu_1',
            'name' => 'advisor',
        ])
        ->and($blocks[2])->toBe([
            'type' => 'advisor_tool_result',
            'tool_use_id' => 'srvtoolu_1',
            'content' => ['type' => 'advisor_result', 'text' => 'Proceed.'],
        ])
        ->and($blocks[3])->toBe(['type' => 'text', 'text' => 'Done.']);
});

test('assistant message produced by parser round-trips through mapping with server blocks intact', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => aiHttpResponse([
            'id' => 'msg_1',
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-sonnet-4-6',
            'content' => [
                ['type' => 'text', 'text' => 'Searching.'],
                [
                    'type' => 'server_tool_use',
                    'id' => 'srvtoolu_1',
                    'name' => 'web_search',
                    'input' => (object)['query' => 'crustum ai'],
                ],
                [
                    'type' => 'web_search_tool_result',
                    'tool_use_id' => 'srvtoolu_1',
                    'content' => [['title' => 'CakePHP', 'url' => 'https://cakephp.org']],
                ],
                ['type' => 'text', 'text' => 'Found it.'],
            ],
            'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
        ]),
    ]);

    $response = (new AssistantAgent())->prompt('search cakephp', provider: 'anthropic');
    $assistant = $response->messages->filter(fn($m): bool => $m instanceof AssistantMessage)->first();

    $gateway = new AnthropicGateway(EventManager::instance());
    $method = (new ReflectionClass($gateway))->getMethod('mapMessages');

    $mapped = $method->invoke($gateway, [$assistant]);
    $content = $mapped[0]['content'];

    expect($content)->toHaveCount(4)
        ->and($content[0])->toBe(['type' => 'text', 'text' => 'Searching.'])
        ->and($content[1])->toMatchArray([
            'type' => 'server_tool_use',
            'id' => 'srvtoolu_1',
            'name' => 'web_search',
        ])
        ->and($content[1]['input'])->toBeInstanceOf(stdClass::class)
            ->and((array)$content[1]['input'])->toBe(['query' => 'crustum ai'])
        ->and($content[2])->toBe([
            'type' => 'web_search_tool_result',
            'tool_use_id' => 'srvtoolu_1',
            'content' => [['title' => 'CakePHP', 'url' => 'https://cakephp.org']],
        ])
        ->and($content[3])->toBe(['type' => 'text', 'text' => 'Found it.']);
});

test('assistant message without replay blocks falls back to text plus tool calls rebuild', function (): void {
    $assistant = new AssistantMessage('Hello');

    $gateway = new AnthropicGateway(EventManager::instance());
    $method = (new ReflectionClass($gateway))->getMethod('mapMessages');

    $mapped = $method->invoke($gateway, [$assistant]);

    expect($mapped[0]['role'])->toBe('assistant')
        ->and($mapped[0]['content'])->toBe([
            ['type' => 'text', 'text' => 'Hello'],
        ]);
});

test('thinking and redacted_thinking blocks are preserved on replay', function (): void {
    $contentBlocks = [
        ['type' => 'thinking', 'thinking' => 'Considering options.', 'signature' => 'sig_1'],
        ['type' => 'redacted_thinking', 'data' => 'opaque'],
        ['type' => 'text', 'text' => 'Answer.'],
    ];

    $assistant = new AssistantMessage('Answer.', null, $contentBlocks);

    $gateway = new AnthropicGateway(EventManager::instance());
    $method = (new ReflectionClass($gateway))->getMethod('mapMessages');

    $mapped = $method->invoke($gateway, [$assistant]);

    expect($mapped[0]['content'])->toBe($contentBlocks);
});

test('system instructions are not in messages array', function (): void {
    aiHttpFake([
        'api.anthropic.com/*' => $this->fakeTextResponse(),
    ]);

    (new AssistantAgent())->prompt(
        'Hi',
        provider: 'anthropic',
    );

    aiAssertHttpSent(function ($request): bool {
        $body = $request->data();

        foreach ($body['messages'] as $message) {
            if ($message['role'] === 'system') {
                return false;
            }
        }

        return isset($body['system']) && is_string($body['system']);
    });
});

test('another provider reasoning on a replayed tool call is dropped rather than rebuilt as a thinking block', function (): void {
    $assistant = new AssistantMessage('Checking.', collection([
        new ToolCall(
            id: 'toolu_1',
            name: 'getWeather',
            arguments: ['city' => 'Lisbon'],
            reasoningId: 'rs_1',
            reasoningSummary: [['type' => 'summary_text', 'text' => 'They want the weather.']],
        ),
    ]));

    $gateway = new AnthropicGateway(EventManager::instance());
    $method = (new ReflectionClass($gateway))->getMethod('mapMessages');

    $mapped = $method->invoke($gateway, [$assistant]);

    expect(array_column($mapped[0]['content'], 'type'))->toBe(['text', 'tool_use']);
});
