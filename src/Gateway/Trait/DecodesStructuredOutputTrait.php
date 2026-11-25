<?php
declare(strict_types=1);

namespace Crustum\Ai\Gateway\Trait;

/**
 * Decodes Structured Output Trait
 *
 * Decodes structured JSON output from model responses, tolerating markdown fences.
 */
trait DecodesStructuredOutputTrait
{
    /**
     * Decode a structured output payload, tolerating markdown code fences.
     *
     * @param string|null $text Raw model output
     * @return array<string, mixed>
     */
    protected function decodeStructuredOutput(?string $text): array
    {
        $trimmed = trim((string)$text);

        if ($trimmed === '') {
            return [];
        }

        $decoded = json_decode($trimmed, true);

        if (!is_array($decoded)) {
            $decoded = json_decode($this->extractJsonCodeFence($trimmed) ?? '', true);
        }

        if (!is_array($decoded)) {
            $decoded = json_decode($this->escapeQuotesInObjectKeys($this->extractJsonCodeFence($trimmed) ?? $trimmed), true);
        }

        if (!is_array($decoded)) {
            $decoded = $this->decodeUnpairedFence($trimmed);
        }

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Decode a payload whose code fence lost some of its backticks, as a whole or up to its first or last stray run.
     *
     * @param string $text Raw model output
     * @return array<string, mixed>|null
     */
    private function decodeUnpairedFence(string $text): ?array
    {
        $unfenced = ltrim($text, '`');

        if ($unfenced !== $text && strncasecmp($unfenced, 'json', 4) === 0) {
            $unfenced = substr($unfenced, 4);
        }

        $beforePosition = strpos($unfenced, '``');
        $before = $beforePosition === false ? $unfenced : substr($unfenced, 0, $beforePosition);

        $lastPosition = strrpos($unfenced, '``');
        $beforeLast = $lastPosition === false ? $unfenced : substr($unfenced, 0, $lastPosition);

        foreach (array_unique([$unfenced, $before, $beforeLast]) as $candidate) {
            $decoded = json_decode($candidate, true);

            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
    }

    /**
     * Escape unescaped double quotes in object keys, where only a quote followed by a colon closes the key.
     *
     * @param string $json Raw JSON payload
     * @return string
     */
    private function escapeQuotesInObjectKeys(string $json): string
    {
        $result = '';
        $containers = [];
        $offset = 0;

        while (preg_match('/\G([^"]*)"/', $json, $match, offset: $offset) === 1) {
            $structure = $match[1];

            preg_match_all('/[{}\[\]]/', $structure, $brackets);

            foreach ($brackets[0] as $bracket) {
                if ($bracket === '{' || $bracket === '[') {
                    $containers[] = $bracket;
                } else {
                    array_pop($containers);
                }
            }

            $isKey = end($containers) === '{' && preg_match('/[{,]\s*$/', $structure) === 1;

            $pattern = $isKey
                ? '/\G"((?:\\\\.|[^\\\\])*?)"(?=\s*:)/s'
                : '/\G"((?:\\\\.|[^"\\\\])*)"/s';

            if (preg_match($pattern, $json, $string, offset: $offset + strlen($structure)) !== 1) {
                break;
            }

            $contents = $isKey
                ? preg_replace_callback('/\\\\.|"/s', fn(array $token): string => $token[0] === '"' ? '\\"' : $token[0], $string[1])
                : $string[1];

            $result .= $structure . '"' . $contents . '"';
            $offset += strlen($structure) + strlen($string[0]);
        }

        return $result . substr($json, $offset);
    }

    /**
     * Extract the contents of a markdown code fence from the payload, if present.
     *
     * @param string $text Raw model output
     * @return string|null
     */
    private function extractJsonCodeFence(string $text): ?string
    {
        if (preg_match('/```(?:json)?\s*(.*?)\s*```/si', $text, $matches) === 1) {
            return trim($matches[1]);
        }

        return null;
    }
}
