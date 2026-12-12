<?php

declare(strict_types=1);

namespace NanoAgent\Usage;

/**
 * Normalizes vendor-specific usage payloads into one shape.
 *
 * Output shape: array{prompt_tokens: int, completion_tokens: int, total_tokens: int}
 *
 * Only fields the provider actually sent are accounted for. A missing or
 * malformed payload yields zeros; total_tokens is derived from the parts only
 * when the provider did not send it itself, so a vendor's own total is never
 * overwritten by our arithmetic.
 */
final class UsageNormalizer
{
    /**
     * OpenAI chat-completions shape (also Groq, DeepSeek, OpenRouter, and
     * OpenAI-compatible local servers): prompt_tokens / completion_tokens / total_tokens.
     *
     * @param mixed $usage Raw 'usage' value from the API response.
     * @return array{prompt_tokens: int, completion_tokens: int, total_tokens: int}
     */
    public static function fromOpenAi(mixed $usage): array
    {
        $usage = is_array($usage) ? $usage : [];

        $prompt = self::intOrNull($usage['prompt_tokens'] ?? null);
        $completion = self::intOrNull($usage['completion_tokens'] ?? null);
        $total = self::intOrNull($usage['total_tokens'] ?? null);

        return self::build($prompt, $completion, $total);
    }

    /**
     * Anthropic Messages shape: input_tokens / output_tokens (no total is sent).
     *
     * @param mixed $usage Raw 'usage' value from the API response.
     * @return array{prompt_tokens: int, completion_tokens: int, total_tokens: int}
     */
    public static function fromAnthropic(mixed $usage): array
    {
        $usage = is_array($usage) ? $usage : [];

        $prompt = self::intOrNull($usage['input_tokens'] ?? null);
        $completion = self::intOrNull($usage['output_tokens'] ?? null);

        return self::build($prompt, $completion, null);
    }

    /**
     * Normalize a usage array that a custom Provider put on its response under
     * 'usage'. Accepts either vendor naming (prompt/completion or input/output).
     *
     * @param mixed $usage
     * @return array{prompt_tokens: int, completion_tokens: int, total_tokens: int}
     */
    public static function fromResponse(mixed $usage): array
    {
        if (!is_array($usage)) {
            return ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0];
        }

        if (isset($usage['prompt_tokens']) || isset($usage['completion_tokens']) || isset($usage['total_tokens'])) {
            return self::fromOpenAi($usage);
        }

        return self::fromAnthropic($usage);
    }

    /**
     * @param int|null $prompt
     * @param int|null $completion
     * @param int|null $total Vendor-supplied total, if any.
     * @return array{prompt_tokens: int, completion_tokens: int, total_tokens: int}
     */
    private static function build(?int $prompt, ?int $completion, ?int $total): array
    {
        $prompt ??= 0;
        $completion ??= 0;
        // Only derive a total when the vendor did not supply one.
        $total ??= $prompt + $completion;

        return [
            'prompt_tokens' => $prompt,
            'completion_tokens' => $completion,
            'total_tokens' => $total,
        ];
    }

    /**
     * Accept ints and integral numeric strings (some compatible servers send
     * strings); anything else is treated as "not supplied".
     */
    private static function intOrNull(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }
        return null;
    }
}
