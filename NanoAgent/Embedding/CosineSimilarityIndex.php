<?php

declare(strict_types=1);

namespace NanoAgent\Embedding;

/**
 * In-memory cosine similarity index for vector search.
 *
 * Stores document vectors and provides top-K similarity search using
 * cosine similarity. Not suitable for large-scale production use;
 * consider a dedicated vector database for that.
 */
class CosineSimilarityIndex
{
    /**
     * @var array<string, array<float>> Map of docId => vector
     */
    private array $vectors = [];

    /**
     * Add a document vector to the index.
     *
     * @param string $docId Unique identifier for the document.
     * @param array<float> $vector The embedding vector.
     * @throws \InvalidArgumentException If the vector is empty.
     */
    public function add(string $docId, array $vector): void
    {
        if (empty($vector)) {
            throw new \InvalidArgumentException('Vector cannot be empty');
        }
        $this->vectors[$docId] = $vector;
    }

    /**
     * Find the top-K most similar documents to a query vector.
     *
     * @param array<float> $queryVector The query vector.
     * @param int $k Number of top results to return.
     * @return array<array{docId: string, score: float}> List of (docId, score) pairs sorted by score descending.
     * @throws \InvalidArgumentException If the query vector is empty or $k <= 0.
     */
    public function topK(array $queryVector, int $k): array
    {
        if (empty($queryVector)) {
            throw new \InvalidArgumentException('Query vector cannot be empty');
        }
        if ($k <= 0) {
            throw new \InvalidArgumentException('k must be positive');
        }
        if (empty($this->vectors)) {
            return [];
        }

        $queryNorm = $this->norm($queryVector);
        if ($queryNorm === 0.0) {
            throw new \InvalidArgumentException('Query vector cannot be zero vector');
        }

        $results = [];
        foreach ($this->vectors as $docId => $vector) {
            $similarity = $this->cosineSimilarity($queryVector, $vector, $queryNorm);
            $results[] = ['docId' => $docId, 'score' => $similarity];
        }

        // Sort by score descending
        usort($results, fn(array $a, array $b) => $b['score'] <=> $a['score']);

        return array_slice($results, 0, $k);
    }

    /**
     * Compute cosine similarity between two vectors.
     *
     * @param array<float> $a First vector.
     * @param array<float> $b Second vector.
     * @param float|null $normA Precomputed norm of $a.
     * @return float Cosine similarity in range [-1, 1].
     */
    private function cosineSimilarity(array $a, array $b, ?float $normA = null): float
    {
        if (count($a) !== count($b)) {
            // Vectors of different dimensions - return minimum similarity
            return -1.0;
        }

        $dotProduct = 0.0;
        $normB = 0.0;

        for ($i = 0; $i < count($a); $i++) {
            $dotProduct += $a[$i] * $b[$i];
            $normB += $b[$i] * $b[$i];
        }

        $normB = sqrt($normB);

        if ($normA === null) {
            $normA = $this->norm($a);
        }

        if ($normA === 0.0 || $normB === 0.0) {
            return 0.0;
        }

        return $dotProduct / ($normA * $normB);
    }

    /**
     * Compute the L2 norm of a vector.
     *
     * @param array<float> $vector
     * @return float
     */
    private function norm(array $vector): float
    {
        $sum = 0.0;
        foreach ($vector as $value) {
            $sum += $value * $value;
        }
        return sqrt($sum);
    }

    /**
     * Get the number of indexed documents.
     *
     * @return int
     */
    public function count(): int
    {
        return count($this->vectors);
    }

    /**
     * Check if a document ID exists in the index.
     *
     * @param string $docId
     * @return bool
     */
    public function has(string $docId): bool
    {
        return isset($this->vectors[$docId]);
    }

    /**
     * Remove a document from the index.
     *
     * @param string $docId
     * @return bool True if the document was removed, false if it didn't exist.
     */
    public function remove(string $docId): bool
    {
        if (isset($this->vectors[$docId])) {
            unset($this->vectors[$docId]);
            return true;
        }
        return false;
    }

    /**
     * Clear all documents from the index.
     */
    public function clear(): void
    {
        $this->vectors = [];
    }
}
