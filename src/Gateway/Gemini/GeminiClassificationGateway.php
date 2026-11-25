<?php
declare(strict_types=1);

namespace Crustum\Ai\Gateway\Gemini;

use Cake\Event\EventManagerInterface;
use Crustum\Ai\Classification\Boolean;
use Crustum\Ai\Classification\Choice;
use Crustum\Ai\Classification\Score;
use Crustum\Ai\Contracts\Gateway\ClassificationGateway;
use Crustum\Ai\Contracts\Question;
use Crustum\Ai\Enums\Lab;
use Crustum\Ai\Files\File;
use Crustum\Ai\Files\ProviderImage;
use Crustum\Ai\Gateway\Gemini\Trait\CreatesGeminiClientTrait;
use Crustum\Ai\Gateway\Gemini\Trait\HandlesGeminiErrorsTrait;
use Crustum\Ai\Gateway\Trait\AnswersQuestionsTrait;
use Crustum\Ai\Gateway\Trait\ResolvesInlineImagesTrait;
use Crustum\Ai\Responses\Data\TextUsage;
use Laminas\Diactoros\UploadedFile;

/**
 * Gemini Decisions classification gateway.
 *
 * Answers questions about a state through the Gemini decisions endpoint,
 * optionally with image attachments sent by URI or inline as base64 data.
 */
class GeminiClassificationGateway implements ClassificationGateway
{
    use AnswersQuestionsTrait;
    use CreatesGeminiClientTrait;
    use HandlesGeminiErrorsTrait;
    use ResolvesInlineImagesTrait;

    /**
     * Constructor.
     *
     * @param \Cake\Event\EventManagerInterface $events Event manager instance
     */
    public function __construct(protected EventManagerInterface $events)
    {
    }

    /**
     * Build the request payload for the given questions about the state.
     *
     * @param array<string, \Crustum\Ai\Contracts\Question> $questions Questions to answer
     * @param array<int|string, \Crustum\Ai\Files\File|\Laminas\Diactoros\UploadedFile> $attachments Attachments to classify alongside the state
     * @return array<string, mixed>
     */
    protected function payload(string $model, string|array $state, array $questions, array $attachments): array
    {
        return [
            'model' => $model,
            'input' => $this->mapInput($state, $attachments),
            'questions' => array_map($this->mapQuestion(...), $questions),
        ];
    }

    /**
     * Map the state and attachments to the decisions input.
     *
     * @param array<string, mixed>|string $state State to classify
     * @param array<int|string, \Crustum\Ai\Files\File|\Laminas\Diactoros\UploadedFile> $attachments Attachments to classify alongside the state
     * @return array<int, array<string, mixed>>|string
     */
    protected function mapInput(string|array $state, array $attachments): string|array
    {
        $text = $this->toText($state);

        if ($attachments === []) {
            return $text;
        }

        $content = [['type' => 'text', 'text' => $text]];

        foreach ($attachments as $name => $attachment) {
            if (is_string($name)) {
                $content[] = ['type' => 'text', 'text' => "{$name}:"];
            }

            $content[] = $this->mapImage($attachment);
        }

        return $content;
    }

    /**
     * Map an image to an image content block, referencing uploaded files by URI.
     *
     * @param \Crustum\Ai\Files\File|\Laminas\Diactoros\UploadedFile $attachment Image attachment
     * @return array<string, mixed>
     * @throws \InvalidArgumentException if the attachment is not an uploaded file or a JPEG, PNG, GIF, WebP, HEIC, HEIF, BMP, or TIFF image with inline content.
     */
    protected function mapImage(File|UploadedFile $attachment): array
    {
        if ($attachment instanceof ProviderImage) {
            return array_merge($attachment->providerOptions(Lab::Gemini), [
                'type' => 'image',
                'uri' => $attachment->id,
            ]);
        }

        [$image, $content, $mime] = $this->resolveInlineImage($attachment, 'Gemini decisions', [
            'image/jpeg' => 'JPEG', 'image/png' => 'PNG', 'image/gif' => 'GIF', 'image/webp' => 'WebP',
            'image/heic' => 'HEIC', 'image/heif' => 'HEIF', 'image/bmp' => 'BMP', 'image/tiff' => 'TIFF',
        ]);

        return array_merge($image->providerOptions(Lab::Gemini), [
            'type' => 'image',
            'data' => base64_encode($content),
            'mime_type' => $mime,
        ]);
    }

    /**
     * Map a question to the Gemini decisions wire format.
     *
     * @param \Crustum\Ai\Contracts\Question $question Question to map
     * @return array<string, mixed>
     */
    protected function mapQuestion(Question $question): array
    {
        return match (true) {
            $question instanceof Boolean => array_filter([
                'type' => 'noul',
                'instructions' => $this->toText($question->instructions),
                'criteria' => $question->criteria === null ? null : array_filter([
                    'true_description' => isset($question->criteria['true']) ? $this->toText($question->criteria['true']) : null,
                    'false_description' => isset($question->criteria['false']) ? $this->toText($question->criteria['false']) : null,
                ], fn($value): bool => $value !== null),
            ], fn($value): bool => $value !== null),
            $question instanceof Choice => [
                'type' => 'choice',
                'instructions' => $this->toText($question->instructions),
                'criteria' => array_map(fn($description): ?string => is_null($description) ? null : $this->toText($description), $question->options),
            ],
            $question instanceof Score => [
                'type' => 'score',
                'instructions' => $this->toText($question->instructions),
                'criteria' => array_map($this->toText(...), $question->levels),
            ],
            default => $question->toArray(),
        };
    }

    /**
     * Map the response usage to text usage.
     *
     * @param array<string, mixed> $data Response data
     * @return \Crustum\Ai\Responses\Data\TextUsage
     */
    protected function usage(array $data): TextUsage
    {
        return new TextUsage(
            inputTokens: $data['usage']['total_input_tokens'] ?? 0,
            outputTokens: $data['usage']['total_output_tokens'] ?? 0,
            cacheReadInputTokens: $data['usage']['total_cached_tokens'] ?? null,
        );
    }

    /**
     * Get the path of the endpoint that answers questions.
     *
     * @return string
     */
    protected function classificationEndpoint(): string
    {
        return 'decisions';
    }

    /**
     * Convert structured content to the text the endpoint accepts.
     *
     * @param array<string, mixed>|string $value Value to convert
     * @return string
     */
    protected function toText(string|array $value): string
    {
        return is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
