<?php
declare(strict_types=1);

namespace Crustum\Ai\Test\Fixtures\Tools;

use Crustum\Ai\Contracts\RequiresInput;
use Crustum\Ai\Contracts\Tool;
use Crustum\Ai\Tools\Request;
use Crustum\Ai\Tools\Response;
use Crustum\JsonSchema\Contracts\JsonSchema;
use Stringable;

/**
 * Tool fixture that asks the user a multiple-choice question.
 */
class AskUser implements RequiresInput, Tool
{
    /**
     * Get the description of the tool's purpose.
     */
    public function description(): string
    {
        return 'Ask the user a multiple-choice question when you need their preference. Offer 2 to 6 short options. The user may pick several when multiple is true, or type their own answer.';
    }

    /**
     * Get the tool's schema definition.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'question' => $schema->string()->required(),
            'options' => $schema->array()->items($schema->string())->min(2)->max(6)->required(),
            'multiple' => $schema->boolean()->required(),
        ];
    }

    /**
     * Get the schema for the values the caller must supply.
     */
    public function input(JsonSchema $schema, Request $request): array
    {
        return [
            'answers' => $schema->array()
                ->items($schema->string()->max(200))
                ->min(1)
                ->max($request['multiple'] ? count($request['options']) + 1 : 1)
                ->required(),
        ];
    }

    /**
     * Execute the tool.
     */
    public function handle(Request $request): Stringable|string
    {
        $answers = $request['answers'];

        $typed = array_values(array_diff($answers, $request['options']));

        return new Response(
            'The user answered: ' . implode(', ', $answers) . ($typed !== [] ? '. Typed by the user: ' . implode(', ', $typed) : ''),
            data: ['question' => $request['question'], 'answers' => $answers, 'typed' => $typed],
        );
    }
}
