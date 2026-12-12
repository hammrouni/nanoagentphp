<?php

declare(strict_types=1);

namespace NanoAgent\Usage;

/**
 * Value object representing usage for a single turn of an Agent interaction.
 *
 * Immutable: fields are read as properties ($entry->promptTokens) and any
 * write throws an \Error, like a PHP 8.1 readonly property, while still
 * running on PHP 8.0.
 *
 * @property-read int $promptTokens Number of tokens in the prompt.
 * @property-read int $completionTokens Number of tokens in the completion.
 * @property-read int $totalTokens Total number of tokens used.
 * @property-read float $estimatedCost Estimated cost of this turn in USD.
 * @property-read string $model The model name.
 * @property-read string $provider The provider name.
 * @property-read float $timestamp The Unix timestamp of the event.
 */
final class UsageEntry
{
    /** @var array{promptTokens: int, completionTokens: int, totalTokens: int, estimatedCost: float, model: string, provider: string, timestamp: float} */
    private array $fields;

    public function __construct(
        int $promptTokens,
        int $completionTokens,
        int $totalTokens,
        float $estimatedCost,
        string $model,
        string $provider,
        float $timestamp,
    ) {
        $this->fields = [
            'promptTokens' => $promptTokens,
            'completionTokens' => $completionTokens,
            'totalTokens' => $totalTokens,
            'estimatedCost' => $estimatedCost,
            'model' => $model,
            'provider' => $provider,
            'timestamp' => $timestamp,
        ];
    }

    /**
     * @return int|float|string
     */
    public function __get(string $name)
    {
        if (!array_key_exists($name, $this->fields)) {
            throw new \Error('Undefined property: ' . self::class . '::$' . $name);
        }
        return $this->fields[$name];
    }

    public function __isset(string $name): bool
    {
        return array_key_exists($name, $this->fields);
    }

    /**
     * @param mixed $value
     */
    public function __set(string $name, $value): void
    {
        throw new \Error('Cannot modify readonly property ' . self::class . '::$' . $name);
    }

    public function __unset(string $name): void
    {
        throw new \Error('Cannot modify readonly property ' . self::class . '::$' . $name);
    }
}
