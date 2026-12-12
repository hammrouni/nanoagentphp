<?php

declare(strict_types=1);

namespace NanoAgent\Embedding;

/**
 * Interface for embedding text into vector representations.
 *
 * Implementations should call an embedding model API (e.g., OpenAI /v1/embeddings)
 * and return the resulting float vector(s).
 */
interface EmbedderInterface
{
    /**
     * Embed a single text string into a vector.
     *
     * @param string $text The text to embed.
     * @return array<float> A vector of floats representing the embedding.
     */
    public function embed(string $text): array;

    /**
     * Embed multiple text strings into vectors.
     *
     * @param array<string> $texts The texts to embed.
     * @return array<array<float>> A list of vectors, one per input text.
     */
    public function embedMany(array $texts): array;
}
