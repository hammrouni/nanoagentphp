<?php

declare(strict_types=1);

namespace Tests;

use NanoAgent\Embedding\EmbedderInterface;
use NanoAgent\Embedding\OpenAIEmbedder;
use NanoAgent\Exceptions\ProviderException;
use NanoAgent\Utils\HttpClient;
use PHPUnit\Framework\TestCase;

/**
 * Stand-in HttpClient that records the request and replays a canned response,
 * so the embedder is exercised without any network access.
 */
class StubEmbeddingHttpClient extends HttpClient
{
    public int $calls = 0;
    public string $lastUrl = '';
    public array $lastHeaders = [];
    public array $lastBody = [];

    public function __construct(private array $response) {}

    public function post(string $url, array $headers, array $body): array
    {
        $this->calls++;
        $this->lastUrl = $url;
        $this->lastHeaders = $headers;
        $this->lastBody = $body;
        return $this->response;
    }
}

class OpenAIEmbedderTest extends TestCase
{
    private const ENDPOINT = 'https://api.openai.com/v1/embeddings';

    private function embedder(array $response, string $apiKey = 'sk-test', string $model = 'text-embedding-3-small'): array
    {
        $client = new StubEmbeddingHttpClient($response);
        $embedder = new OpenAIEmbedder(self::ENDPOINT, $apiKey, $model, $client);
        return [$embedder, $client];
    }

    public function testImplementsEmbedderInterface(): void
    {
        $this->assertInstanceOf(EmbedderInterface::class, new OpenAIEmbedder(self::ENDPOINT));
    }

    public function testEmbedSendsOpenAiPayloadAndReturnsFloatVector(): void
    {
        [$embedder, $client] = $this->embedder([
            'data' => [['embedding' => [0.25, -1, 2.5], 'index' => 0]],
        ]);

        $vector = $embedder->embed('Remote work policy');

        $this->assertSame([0.25, -1.0, 2.5], $vector);
        $this->assertSame(self::ENDPOINT, $client->lastUrl);
        $this->assertSame(['model' => 'text-embedding-3-small', 'input' => 'Remote work policy'], $client->lastBody);
        $this->assertContains('Content-Type: application/json', $client->lastHeaders);
        $this->assertContains('Authorization: Bearer sk-test', $client->lastHeaders);
    }

    public function testEmptyApiKeyOmitsAuthorizationHeader(): void
    {
        [$embedder, $client] = $this->embedder(['data' => [['embedding' => [1.0]]]], apiKey: '');

        $embedder->embed('x');

        $this->assertSame(['Content-Type: application/json'], $client->lastHeaders);
    }

    public function testModelIsConfigurable(): void
    {
        [$embedder, $client] = $this->embedder(['data' => [['embedding' => [1.0]]]], model: 'nomic-embed-text');

        $embedder->embed('x');

        $this->assertSame('nomic-embed-text', $client->lastBody['model']);
    }

    public function testEmbedManyLoopsOverTextsInOrder(): void
    {
        $client = new class extends HttpClient {
            public array $inputs = [];
            public function post(string $url, array $headers, array $body): array
            {
                $this->inputs[] = $body['input'];
                // Echo the text length back as a 1-dim vector so each result is distinguishable.
                return ['data' => [['embedding' => [strlen($body['input'])]]]];
            }
        };
        $embedder = new OpenAIEmbedder(self::ENDPOINT, 'k', 'm', $client);

        $vectors = $embedder->embedMany(['a', 'bb', 'ccc']);

        $this->assertSame([[1.0], [2.0], [3.0]], $vectors);
        $this->assertSame(['a', 'bb', 'ccc'], $client->inputs);
    }

    public function testEmbedManyWithNoTextsMakesNoRequest(): void
    {
        [$embedder, $client] = $this->embedder([]);

        $this->assertSame([], $embedder->embedMany([]));
        $this->assertSame(0, $client->calls);
    }

    public function testEmbedThrowsOnMissingEmbedding(): void
    {
        [$embedder] = $this->embedder(['data' => []]);

        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage('missing "data.0.embedding"');

        $embedder->embed('x');
    }

    public function testEmbedThrowsOnNonNumericEmbeddingValue(): void
    {
        [$embedder] = $this->embedder(['data' => [['embedding' => [0.5, 'oops']]]]);

        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage('non-numeric value');

        $embedder->embed('x');
    }

    public function testHttpErrorsPropagateAsProviderException(): void
    {
        $client = new class extends HttpClient {
            public function post(string $url, array $headers, array $body): array
            {
                throw new ProviderException('HTTP 401 error from API: invalid key', 401);
            }
        };
        $embedder = new OpenAIEmbedder(self::ENDPOINT, 'bad', 'm', $client);

        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage('HTTP 401');

        $embedder->embed('x');
    }
}
