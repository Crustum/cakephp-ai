<?php
declare(strict_types=1);

use Cake\Core\Configure;
use Cake\Core\Container;
use Cake\Utility\Text;
use Crustum\Ai\Agents\ConversationTitleAgent;
use Crustum\Ai\Ai;
use Crustum\Ai\AiPlugin;
use Crustum\Ai\Event\AgentPrompted;
use Crustum\Ai\Providers\GroqProvider;
use Crustum\Ai\Storage\DatabaseConversationStore;
use Crustum\Ai\Test\Fixtures\Agents\RememberingAssistantAgent;
use Crustum\Ai\Test\Fixtures\Agents\SupportTitleAgent;
use Crustum\Ai\Test\Fixtures\ConversationStores\InMemoryConversationStore;
use Crustum\Ai\TestSuite\AiFlow;

function titleOfConversationStartedWith(InMemoryConversationStore $store, string $message): string
{
    $response = (new RememberingAssistantAgent())->forUser((object)['id' => 1])->prompt($message, provider: 'groq');

    return $store->conversations[$response->conversationId]['title'];
}

function titleTestStore(): InMemoryConversationStore
{
    $store = new InMemoryConversationStore();

    Ai::manager()->setConversationStore($store);

    return $store;
}

beforeEach(function (): void {
    Configure::write('Ai.providers.groq', [
        'className' => GroqProvider::class,
        'driver' => 'groq',
        'key' => 'test-key',
        'name' => 'groq',
    ]);
});

afterEach(function (): void {
    Ai::manager()->setConversationStore(new DatabaseConversationStore());
});

test('a conversation is titled by the title agent on the cheapest model of its provider', function (): void {
    $store = titleTestStore();

    aiHttpFake([
        '*' => aiHttpSequence([
            fakeGroqResponse('Hello there.'),
            fakeGroqResponse('Greeting Conversation'),
        ]),
    ]);

    $response = (new RememberingAssistantAgent())->forUser((object)['id' => 1])->prompt('Hello', provider: 'groq');

    expect($store->conversations[$response->conversationId]['title'])->toBe('Greeting Conversation');

    $titles = collect(AiFlow::getAiEvents())->filter(fn($event): bool => $event instanceof AgentPrompted && $event->prompt->agent instanceof ConversationTitleAgent)->toList();

    expect($titles)->toHaveCount(1);

    $title = $titles[0];

    expect($title->prompt->prompt)->toBe('Hello')
        ->and($title->prompt->model)->toBe('openai/gpt-oss-20b')
        ->and($title->prompt->parentInvocationId)->toBe($response->invocationId);
});

test('a title agent bound in the container titles the conversation', function (): void {
    $container = new Container();
    (new AiPlugin(['path' => dirname(__DIR__, 2) . DIRECTORY_SEPARATOR]))->services($container);
    $container->add(ConversationTitleAgent::class, fn(): SupportTitleAgent => new SupportTitleAgent(), true);
    Ai::setContainer($container);

    try {
        $store = titleTestStore();

        aiHttpFake([
            '*' => aiHttpSequence([
                fakeGroqResponse('Hello there.'),
                fakeGroqResponse('Billing Refund Request'),
            ]),
        ]);

        expect(titleOfConversationStartedWith($store, 'I want a refund'))->toBe('Billing Refund Request');

        $this->assertAiEventDispatched(AgentPrompted::class, fn(AgentPrompted $event): bool => $event->prompt->agent instanceof SupportTitleAgent
            && $event->prompt->model === 'llama-3.1-8b-instant');
    } finally {
        $container = new Container();
        (new AiPlugin(['path' => dirname(__DIR__, 2) . DIRECTORY_SEPARATOR]))->services($container);
        Ai::setContainer($container);
    }
});

test('a failed title run falls back to the message', function (): void {
    $store = titleTestStore();

    aiHttpFake([
        '*' => aiHttpSequence([
            fakeGroqResponse('Hello there.'),
            aiHttpResponse(['error' => ['message' => 'Server error']], 500),
        ]),
    ]);

    $message = str_repeat('word ', 30);

    expect(titleOfConversationStartedWith($store, $message))->toBe(Text::truncate($message, 100));
});

test('disabled title generation shortens the message without a title run', function (): void {
    Configure::write('Ai.conversations.generate_title', false);

    $store = titleTestStore();

    aiHttpFake([
        '*' => fakeGroqResponse('Hello there.'),
    ]);

    $message = str_repeat('word ', 20);

    expect(titleOfConversationStartedWith($store, $message))->toBe(Text::truncate($message, 50));

    $this->assertHttpSentCount(1);
});

test('a faked conversation fakes its title run instead of spending its own responses', function (): void {
    $store = titleTestStore();

    RememberingAssistantAgent::fake(['First answer', 'Second answer']);

    $user = (object)['id' => 1];

    $first = (new RememberingAssistantAgent())->forUser($user)->prompt('Hello');
    $second = (new RememberingAssistantAgent())->continue($first->conversationId, $user)->prompt('Again');

    expect($second->text)->toBe('Second answer')
        ->and($store->conversations[$first->conversationId]['title'])->toBe('Fake response for prompt: Hello');

    ConversationTitleAgent::assertPrompted('Hello');
});

test('a faked title agent titles a faked conversation', function (): void {
    $store = titleTestStore();

    RememberingAssistantAgent::fake(['First answer']);
    ConversationTitleAgent::fake(['Greeting Conversation']);

    $response = (new RememberingAssistantAgent())->forUser((object)['id' => 1])->prompt('Hello');

    expect($response->text)->toBe('First answer')
        ->and($store->conversations[$response->conversationId]['title'])->toBe('Greeting Conversation');
});

test('a bound title agent is faked under its own class', function (): void {
    $container = new Container();
    (new AiPlugin(['path' => dirname(__DIR__, 2) . DIRECTORY_SEPARATOR]))->services($container);
    $container->add(ConversationTitleAgent::class, fn(): SupportTitleAgent => new SupportTitleAgent(), true);
    Ai::setContainer($container);

    try {
        $store = titleTestStore();

        RememberingAssistantAgent::fake(['First answer']);
        SupportTitleAgent::fake(['Billing Refund Request']);

        expect(titleOfConversationStartedWith($store, 'I want a refund'))->toBe('Billing Refund Request');
    } finally {
        $container = new Container();
        (new AiPlugin(['path' => dirname(__DIR__, 2) . DIRECTORY_SEPARATOR]))->services($container);
        Ai::setContainer($container);
    }
});

test('the generated title is trimmed before it is shortened', function (string $title, string $expected): void {
    $store = titleTestStore();

    RememberingAssistantAgent::fake(['First answer']);
    ConversationTitleAgent::fake([$title]);

    expect(titleOfConversationStartedWith($store, 'Hello'))->toBe($expected);
})->with([
    'surrounding whitespace' => ["\n\nGreeting Conversation\n", 'Greeting Conversation'],
    'whitespace past the limit' => ["\n\n" . str_repeat('a', 100), str_repeat('a', 100)],
]);
