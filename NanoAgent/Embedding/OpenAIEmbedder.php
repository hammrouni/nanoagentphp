<?php

declare(strict_types=1);

namespace NanoAgent\Embedding;

use NanoAgent\Exceptions\ProviderException;
use NanoAgent\Utils\HttpClient;

/**
 * Embedder for any OpenAI-compatible /embeddings endpoint (OpenAI, Groq,
 * OpenRouter, local gateways such as Ollama or LM Studio, ...).
 *
 * Each text is sent as its own request with a single string "input", which every
 * compatible endpoint accepts; batch ("input" as an array) support varies between
 * vendors, so it is not relied upon.
 */
class OpenAIEmbedder implements EmbedderInterface
{
    /**
     * @param string $endpoint Full URL of the embeddings endpoint (e.g. "https://api.openai.com/v1/embeddings").
     * @param string $apiKey Bearer token; empty for endpoints that don't authenticate (e.g. a local gateway).
     * @param string $model Embedding model name (e.g. "text-embedding-3-small").
     * @param HttpClient|null $client HTTP client to use; a default one is created when null (useful for tests).
     */
    public function __construct(
        private string $endpoint,
        private string $apiKey = '',
        private string $model = 'text-embedding-3-small',
        private ?HttpClient $client = null
    ) {}

    /**
     * Embed a single text string into a vector.
     *
     * @param string $text The text to embed.
     * @return array<float> A vector of floats representing the embedding.
     * @throws ProviderException If the API request fails or returns an unusable response.
     */
    public function embed(string $text): array
    {
        $headers = ['Content-Type: application/json'];
        if ($this->apiKey !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->apiKey;
        }

        $data = $this->httpClient()->post($this->endpoint, $headers, [
            'model' => $this->model,
            'input' => $text,
        ]);

        return $this->extractVector($data);
    }

    /**
     * Embed multiple text strings into vectors, in input order.
     *
     * @param array<string> $texts The texts to embed.
     * @return array<array<float>> A list of vectors, one per input text.
     * @throws ProviderException If any API request fails or returns an unusable response.
     */
    public function embedMany(array $texts): array
    {
        $vectors = [];
        foreach ($texts as $text) {
            $vectors[] = $this->embed($text);
        }
        return $vectors;
    }

    private function httpClient(): HttpClient
    {
        return $this->client ??= new HttpClient();
    }

    /**
     * Pull the "embedding" float array out of an OpenAI-style response.
     *
     * @param array $data Decoded JSON response.
     * @return array<float>
     * @throws ProviderException If the response has no usable "data.0.embedding".
     */
    private function extractVector(array $data): array
    {
        $embedding = $data['data'][0]['embedding'] ?? null;
        if (!is_array($embedding) || $embedding === []) {
            throw new ProviderException('Invalid embedding response: missing "data.0.embedding" array');
        }

        $vector = [];
        foreach ($embedding as $value) {
            if (!is_int($value) && !is_float($value)) {
                throw new ProviderException('Invalid embedding response: "embedding" contains a non-numeric value');
            }
            $vector[] = (float) $value;
        }

        return $vector;
    }
}
