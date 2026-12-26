<?php
declare(strict_types=1);

use Crustum\Ai\Messages\Message;
use Crustum\Ai\Messages\UserMessage;

test('tryFrom array without a role key throws a domain exception', function (): void {
    expect(fn(): Message => Message::tryFrom(['content' => 'hi']))
        ->toThrow(InvalidArgumentException::class, 'Array must have a role key.');
});

test('tryFrom array without content defaults content to null', function (): void {
    $message = Message::tryFrom(['role' => 'user']);

    expect($message->content)->toBeNull();
});

test('tryFrom array with role and content builds a message', function (): void {
    $message = Message::tryFrom(['role' => 'assistant', 'content' => 'hello']);

    expect($message->content)->toBe('hello');
});

test('tryFrom always returns a base Message even when called on a subclass', function (): void {
    $message = UserMessage::tryFrom(['role' => 'user', 'content' => 'hello']);

    expect($message)->toBeInstanceOf(Message::class)
        ->and($message)->not->toBeInstanceOf(UserMessage::class);
});
