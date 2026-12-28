<?php
declare(strict_types=1);

use Cake\Console\TestSuite\ConsoleIntegrationTestTrait;
use Crustum\Ai\Ai;
use Crustum\Ai\Support\Sleeper;
use Crustum\Ai\Test\Feature\Providers\Anthropic\AnthropicHelpersTrait;
use Crustum\Ai\Test\Feature\Providers\AzureOpenAi\AzureOpenAiHelpersTrait;
use Crustum\Ai\Test\Feature\Providers\Bedrock\BedrockHelpersTrait;
use Crustum\Ai\Test\Feature\Providers\Cohere\CohereHelpersTrait;
use Crustum\Ai\Test\Feature\Providers\DeepSeek\DeepSeekHelpersTrait;
use Crustum\Ai\Test\Feature\Providers\Gemini\GeminiHelpersTrait;
use Crustum\Ai\Test\Feature\Providers\Groq\GroqHelpersTrait;
use Crustum\Ai\Test\Feature\Providers\Mistral\MistralHelpersTrait;
use Crustum\Ai\Test\Feature\Providers\Ollama\OllamaHelpersTrait;
use Crustum\Ai\Test\Feature\Providers\OpenAi\OpenAiHelpersTrait;
use Crustum\Ai\Test\Feature\Providers\OpenRouter\OpenRouterHelpersTrait;
use Crustum\Ai\Test\Feature\Providers\Xai\XaiHelpersTrait;
use Crustum\Ai\Test\Support\Http\AiHttp;
use Crustum\Ai\Test\TestCase\AiTestCase;
use Crustum\Ai\TestSuite\AiFlowTrait;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use TestApp\Application;

pest()->extend(AiTestCase::class)->in('TestCase', 'Feature', 'Integration');
pest()->use(VerifiesDoubles::class)->in('TestCase', 'Feature', 'Integration', 'Unit');

uses(AiFlowTrait::class)->in('Feature');

pest()->use(OpenAiHelpersTrait::class)->group('provider-openai')->in('Feature/Providers/OpenAi');
pest()->use(OllamaHelpersTrait::class)->group('provider-ollama')->in('Feature/Providers/Ollama');
pest()->use(OpenRouterHelpersTrait::class)->group('provider-openrouter')->in('Feature/Providers/OpenRouter');
pest()->use(BedrockHelpersTrait::class)->group('provider-bedrock')->in('Feature/Providers/Bedrock');
pest()->use(DeepSeekHelpersTrait::class)->group('provider-deepseek')->in('Feature/Providers/DeepSeek');
pest()->use(MistralHelpersTrait::class)->group('provider-mistral')->in('Feature/Providers/Mistral');
pest()->use(AnthropicHelpersTrait::class)->group('provider-anthropic')->in('Feature/Providers/Anthropic');
pest()->use(CohereHelpersTrait::class)->group('provider-cohere')->in('Feature/Providers/Cohere');
pest()->use(GeminiHelpersTrait::class)->group('provider-gemini')->in('Feature/Providers/Gemini');
pest()->use(XaiHelpersTrait::class)->group('provider-xai')->in('Feature/Providers/Xai');
pest()->use(AzureOpenAiHelpersTrait::class)->group('provider-azure')->in('Feature/Providers/AzureOpenAi');
pest()->use(GroqHelpersTrait::class)->group('provider-groq')->in('Feature/Providers/Groq');

uses()->group('providers')->in('Feature/Providers');
uses()->group('integration')->in('Integration');

uses(ConsoleIntegrationTestTrait::class)->in('Feature/Command');

expect()->extend('toBeOne', fn() => $this->toBe(1));

expect()->extend('toContainStreamEventTypes', function (array $eventClasses): object {
    $types = array_map(fn($e) => $e::class, $this->value);

    foreach ($eventClasses as $class) {
        expect($types)->toContain($class);
    }

    return $this;
});

require __DIR__ . '/Support/bake_helpers.php';

pest()->beforeEach(function (): void {
    $this->configApplication(Application::class, [CONFIG]);
    cleanAiBakeArtifacts();
})->in('Feature/Command');

pest()->afterEach(function (): void {
    cleanAiBakeArtifacts();
})->in('Feature/Command');

pest()->afterEach(function (): void {
    Ai::manager()->resetFakeState();
    AiHttp::stop();
    Sleeper::reset();
})->in('Feature', 'Integration');
