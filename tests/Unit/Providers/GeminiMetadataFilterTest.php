<?php
declare(strict_types=1);

use Crustum\Ai\Providers\GeminiProvider;

test('gemini metadata filter rejects unknown filter types', function (): void {
    $provider = new class ([]) extends GeminiProvider {
        /** @param array<int, array{type: string, key: string, value: mixed}> $filters */
        public function format(array $filters): string
        {
            return $this->formatMetadataFilter($filters);
        }
    };

    expect(fn(): string => $provider->format([
        ['type' => 'equals', 'key' => 'tenant', 'value' => 'acme'],
    ]))->toThrow(InvalidArgumentException::class, 'Invalid metadata filter type [equals].');
});
