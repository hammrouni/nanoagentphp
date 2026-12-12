<?php

declare(strict_types=1);

namespace Tests;

use NanoAgent\Embedding\CosineSimilarityIndex;
use NanoAgent\Embedding\OpenAIEmbedder;
use NanoAgent\Utils\HttpClient;
use PHPUnit\Framework\TestCase;

/**
 * Covers the way examples/knowledge_base_search.php composes the two classes:
 * documents are embedded through OpenAIEmbedder (i.e. vectors come off the HTTP
 * layer), indexed with CosineSimilarityIndex, and queried with a vector that
 * also comes from the embedder. Index-only and embedder-only behaviour is
 * covered by their own tests; this is the join.
 */
class EmbedderIndexIntegrationTest extends TestCase
{
    public function testDocumentsEmbeddedOverHttpAreRetrievableInSimilarityOrder(): void
    {
        // A 3-axis "topic" space: the client embeds a text by summing one-hot
        // vectors for the keywords it contains, mirroring a real embedding API
        // closely enough that nearest-neighbour ordering is predictable.
        $client = new class extends HttpClient {
            public const AXES = ['wfh' => 0, 'it' => 1, 'snacks' => 2];
            public const KEYWORDS = [
                'wfh'    => ['remote', 'work', 'office'],
                'it'     => ['password', 'support', 'email'],
                'snacks' => ['coffee', 'snacks', 'fridge'],
            ];
            public int $calls = 0;

            public function post(string $url, array $headers, array $body): array
            {
                $this->calls++;
                $text = strtolower($body['input']);
                $vector = [0, 0, 0]; // ints on purpose: json_decode hands these back too
                foreach (self::AXES as $topic => $axis) {
                    foreach (self::KEYWORDS[$topic] as $keyword) {
                        if (str_contains($text, $keyword)) {
                            $vector[$axis] += 1;
                        }
                    }
                }
                return ['data' => [['embedding' => $vector, 'index' => 0]]];
            }
        };

        $embedder = new OpenAIEmbedder('http://127.0.0.1:1/v1/embeddings', 'k', 'm', $client);
        $index = new CosineSimilarityIndex();

        // Same indexing step as the example: title + content per document.
        $documents = [
            'policy_wfh' => 'Remote Work Policy. Work remotely from the office or abroad.',
            'it_support' => 'IT Support. Password reset via the support email.',
            'snacks'     => 'Kitchen. Coffee, snacks and the fridge.',
        ];
        foreach ($documents as $docId => $text) {
            $index->add($docId, $embedder->embed($text));
        }
        $this->assertSame(3, $index->count());
        $this->assertSame(3, $client->calls);

        // Query vector also comes from the embedder, exactly like the example's tool.
        $results = $index->topK($embedder->embed('Where do I get coffee?'), 3);

        // Only the "snacks" axis is present in the query, so that document wins with
        // a perfect score and the other two tie at zero (their relative order is
        // unspecified because usort() is not stable).
        $this->assertCount(3, $results);
        $this->assertSame('snacks', $results[0]['docId']);
        $this->assertEqualsWithDelta(1.0, $results[0]['score'], 0.0001);
        $this->assertEqualsWithDelta(0.0, $results[1]['score'], 0.0001);
        $this->assertEqualsWithDelta(0.0, $results[2]['score'], 0.0001);
        $this->assertSame(4, $client->calls);
    }

    public function testSearchPathFallsBackToKeywordOnceEmbedderFails(): void
    {
        // Mirrors the example's tool closure: &$useEmbeddings is shared so a
        // single embedder failure switches every later call to keyword search.
        $knowledgeBase = [
            'policy_wfh' => ['title' => 'Remote Work Policy', 'content' => 'Work remotely up to 3 days.'],
            'snacks'     => ['title' => 'Kitchen', 'content' => 'Coffee is free.'],
        ];
        $index = new CosineSimilarityIndex();
        $index->add('policy_wfh', [1.0, 0.0]);
        $index->add('snacks', [0.0, 1.0]);

        $embedder = new class implements \NanoAgent\Embedding\EmbedderInterface {
            public int $calls = 0;
            public bool $failNext = false;
            public function embed(string $text): array
            {
                $this->calls++;
                if ($this->failNext) {
                    $this->failNext = false;
                    throw new \RuntimeException('endpoint down');
                }
                return str_contains(strtolower($text), 'coffee') ? [0.0, 1.0] : [1.0, 0.0];
            }
            public function embedMany(array $texts): array
            {
                return array_map(fn(string $t): array => $this->embed($t), $texts);
            }
        };

        $useEmbeddings = true;
        $logs = [];
        $search = function (array $args) use ($knowledgeBase, $index, $embedder, &$useEmbeddings, &$logs): array {
            $hits = [];
            if ($useEmbeddings && $index !== null && $embedder !== null) {
                try {
                    foreach ($index->topK($embedder->embed($args['query']), 3) as $result) {
                        $hits[] = 'semantic:' . $result['docId'];
                    }
                    return $hits;
                } catch (\Throwable $e) {
                    $useEmbeddings = false;
                    $logs[] = 'semantic failed';
                }
            }
            $query = strtolower($args['query']);
            foreach ($knowledgeBase as $docId => $doc) {
                if (str_contains(strtolower($doc['title']), $query) || str_contains(strtolower($doc['content']), $query)) {
                    $hits[] = 'keyword:' . $docId;
                }
            }
            return $hits;
        };

        $this->assertSame(['semantic:snacks', 'semantic:policy_wfh'], $search(['query' => 'coffee']));

        $embedder->failNext = true;
        $this->assertSame(['keyword:snacks'], $search(['query' => 'coffee']));

        // Third call: the embedder is never contacted again and nothing is double-logged.
        $this->assertSame(['keyword:snacks'], $search(['query' => 'coffee']));
        $this->assertSame(2, $embedder->calls);
        $this->assertSame(['semantic failed'], $logs);
    }
}
