<?php
declare(strict_types=1);

use Cake\Command\Command;
use Crustum\Ai\Contracts\HasStructuredOutput;
use Crustum\JsonSchema\JsonSchemaTypeFactory;

it('can create an agent class', function (): void {
    $this->exec('bake agent Test', ['n']);

    $this->assertExitCode(Command::CODE_SUCCESS);
    expect(aiBakeClassPath('Agents/TestAgent.php'))->toBeFile();
});

it('can create a structured agent class', function (): void {
    $this->exec('bake agent Structured --structured');

    $this->assertExitCode(Command::CODE_SUCCESS);
    $path = aiBakeClassPath('Agents/StructuredAgent.php');
    expect($path)->toBeFile();

    $content = (string)file_get_contents($path);

    expect($content)->toContain('HasStructuredOutput')
        ->and($content)->not->toContain('Illuminate');

    preg_match('/namespace\s+([^;]+);/', $content, $namespaceMatch);
    preg_match('/\bclass\s+(\w+)/', $content, $classMatch);
    $fqcn = trim($namespaceMatch[1]) . '\\' . trim($classMatch[1]);

    require_once $path;

    expect(class_exists($fqcn))->toBeTrue();

    $agent = new $fqcn();

    expect($agent)->toBeInstanceOf(HasStructuredOutput::class)
        ->and(array_keys($agent->schema(new JsonSchemaTypeFactory())))->toBe(['value']);
});

it('asks whether the agent generates structured output when not specified', function (): void {
    $this->exec('bake agent Interactive', ['y']);

    $this->assertExitCode(Command::CODE_SUCCESS);

    $content = (string)file_get_contents(aiBakeClassPath('Agents/InteractiveAgent.php'));

    expect($content)->toContain('HasStructuredOutput');
});

it('accepts an uppercase Y answer to the structured question', function (): void {
    $this->exec('bake agent Uppercase', ['Y']);

    $this->assertExitCode(Command::CODE_SUCCESS);

    $content = (string)file_get_contents(aiBakeClassPath('Agents/UppercaseAgent.php'));

    expect($content)->toContain('HasStructuredOutput');
});

it('defaults to a plain agent when the structured question is declined', function (): void {
    $this->exec('bake agent Plain', ['n']);

    $this->assertExitCode(Command::CODE_SUCCESS);

    $content = (string)file_get_contents(aiBakeClassPath('Agents/PlainAgent.php'));

    expect($content)->not->toContain('HasStructuredOutput');
});

it('has bake templates available from the plugin', function (): void {
    expect(aiBakeTemplatePath('Agent', 'agent'))->toBeFile()
        ->and(aiBakeTemplatePath('Agent', 'structured_agent'))->toBeFile();
});

it('respects force flag for existing files', function (): void {
    $this->exec('bake agent Test', ['n']);
    $this->assertExitCode(Command::CODE_SUCCESS);

    $this->exec('bake agent Test --force', ['n']);
    $this->assertExitCode(Command::CODE_SUCCESS);

    expect(aiBakeClassPath('Agents/TestAgent.php'))->toBeFile();
});
