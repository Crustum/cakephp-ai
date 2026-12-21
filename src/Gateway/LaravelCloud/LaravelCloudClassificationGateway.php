<?php
declare(strict_types=1);

namespace Crustum\Ai\Gateway\LaravelCloud;

use Crustum\Ai\Contracts\Gateway\ClassificationGateway;
use Crustum\Ai\Contracts\Providers\Provider;
use Crustum\Ai\Enums\Lab;
use Crustum\Ai\Files\File;
use Crustum\Ai\Gateway\LaravelCloud\Trait\HandlesLaravelCloudErrorsTrait;
use Crustum\Ai\Gateway\LaravelCloud\Trait\ResolvesLaravelCloudUrlTrait;
use Crustum\Ai\Gateway\OpenResponses\Trait\CreatesOpenResponsesClientTrait;
use Crustum\Ai\Gateway\Trait\AnswersQuestionsTrait;
use Crustum\Ai\Gateway\Trait\HandlesFailoverErrorsTrait;
use Crustum\Ai\Gateway\Trait\ResolvesInlineImagesTrait;
use Laminas\Diactoros\UploadedFile;

/**
 * Laravel Cloud Decisions classification gateway.
 *
 * Answers questions about a state through the gateway's Clef endpoint,
 * optionally with image attachments sent inline as base64 images.
 */
class LaravelCloudClassificationGateway implements ClassificationGateway
{
    use AnswersQuestionsTrait;
    use CreatesOpenResponsesClientTrait;
    use HandlesLaravelCloudErrorsTrait {
        HandlesLaravelCloudErrorsTrait::isInvalidApiKey insteadof HandlesFailoverErrorsTrait;
        HandlesLaravelCloudErrorsTrait::overloadedStatusCodes insteadof HandlesFailoverErrorsTrait;
    }
    use HandlesFailoverErrorsTrait;
    use ResolvesLaravelCloudUrlTrait;
    use ResolvesInlineImagesTrait;

    /**
     * Build the request payload, sending image attachments before the state and naming each named image in the state.
     *
     * @param string $model Model name
     * @param array<array-key, mixed>|string $state State to classify
     * @param array<string, \Crustum\Ai\Contracts\Question> $questions Questions to answer
     * @param array<int|string, \Crustum\Ai\Files\File|\Laminas\Diactoros\UploadedFile> $attachments Attachments to classify alongside the state
     * @return array<string, mixed>
     */
    protected function payload(string $model, string|array $state, array $questions, array $attachments): array
    {
        $labels = [];

        foreach (array_keys($attachments) as $index => $name) {
            if (is_string($name)) {
                $labels[] = 'Image ' . ($index + 1) . ": {$name}";
            }
        }

        $payload = [
            'model' => $model,
            'state' => $labels === [] ? $state : [...(is_array($state) && array_is_list($state) ? $state : [$state]), ...$labels],
            'questions' => array_map($this->mapQuestion(...), $questions),
        ];

        if ($attachments !== []) {
            $payload['images'] = array_values(array_map($this->mapImage(...), $attachments));
        }

        return $payload;
    }

    /**
     * Map an image to a base64 Clef image.
     *
     * @param \Crustum\Ai\Files\File|\Laminas\Diactoros\UploadedFile $attachment Image attachment
     * @return array<string, mixed>
     * @throws \InvalidArgumentException if the attachment is not a JPEG, PNG, or WebP image with inline content.
     */
    protected function mapImage(File|UploadedFile $attachment): array
    {
        [$image, $content, $mime] = $this->resolveInlineImage($attachment, 'Laravel Cloud decisions', [
            'image/jpeg' => 'JPEG',
            'image/png' => 'PNG',
            'image/webp' => 'WebP',
        ]);

        return array_merge($image->providerOptions(Lab::LaravelCloud), [
            'content_type' => $mime,
            'base64' => base64_encode($content),
        ]);
    }

    /**
     * Get the path of the endpoint that answers questions.
     *
     * @return string
     */
    protected function classificationEndpoint(): string
    {
        return 'v1/cloudflare/v1/evaluate';
    }

    /**
     * Get the base URL for the gateway, which is served at the gateway root.
     *
     * @param \Crustum\Ai\Contracts\Providers\Provider $provider Provider instance
     * @return string
     */
    protected function baseUrl(Provider $provider): string
    {
        return $this->gatewayUrl($provider);
    }
}
