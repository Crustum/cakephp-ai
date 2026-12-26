<?php
declare(strict_types=1);

use Cake\Command\Command;
use Crustum\Ai\Contracts\HasStructuredOutput;
use Crustum\JsonSchema\JsonSchemaTypeFactory;

it('can create an agent class', function (): void {
    $this->exec('bake agent Test');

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

it('has bake templates available from the plugin', function (): void {
    expect(aiBakeTemplatePath('Agent', 'agent'))->toBeFile()
        ->and(aiBakeTemplatePath('Agent', 'structured_agent'))->toBeFile();
});

it('respects force flag for existing files', function (): void {
    $this->exec('bake agent Test');
    $this->assertExitCode(Command::CODE_SUCCESS);

    $this->exec('bake agent Test --force');
    $this->assertExitCode(Command::CODE_SUCCESS);

    expect(aiBakeClassPath('Agents/TestAgent.php'))->toBeFile();
});
