<?php

declare(strict_types=1);

use NanoAgent\Embedding\CosineSimilarityIndex;
use PHPUnit\Framework\TestCase;

class CosineSimilarityIndexTest extends TestCase
{
    private CosineSimilarityIndex $index;

    protected function setUp(): void
    {
        $this->index = new CosineSimilarityIndex();
    }

    public function testAddAndTopK(): void
    {
        // Add three vectors with known relationships
        // [1, 0] - points along X axis
        // [0, 1] - points along Y axis
        // [1, 1] - points at 45 degrees between X and Y
        $this->index->add('doc_x', [1.0, 0.0]);
        $this->index->add('doc_y', [0.0, 1.0]);
        $this->index->add('doc_xy', [1.0, 1.0]);

        // Query with [1, 0] - should match doc_x best (cosine = 1)
        // doc_xy has cosine = 1/sqrt(2) ≈ 0.707
        // doc_y has cosine = 0
        $results = $this->index->topK([1.0, 0.0], 3);

        $this->assertCount(3, $results);
        $this->assertEquals('doc_x', $results[0]['docId']);
        $this->assertEqualsWithDelta(1.0, $results[0]['score'], 0.0001);
        
        $this->assertEquals('doc_xy', $results[1]['docId']);
        $this->assertEqualsWithDelta(1.0 / sqrt(2), $results[1]['score'], 0.0001);
        
        $this->assertEquals('doc_y', $results[2]['docId']);
        $this->assertEqualsWithDelta(0.0, $results[2]['score'], 0.0001);
    }

    public function testTopKLimitsResults(): void
    {
        $this->index->add('doc1', [1.0, 0.0]);
        $this->index->add('doc2', [0.0, 1.0]);
        $this->index->add('doc3', [1.0, 1.0]);

        $results = $this->index->topK([1.0, 0.0], 2);
        $this->assertCount(2, $results);
        $this->assertEquals('doc1', $results[0]['docId']);
        $this->assertEquals('doc3', $results[1]['docId']);
    }

    public function testTopKWithEmptyIndex(): void
    {
        $results = $this->index->topK([1.0, 0.0], 5);
        $this->assertEmpty($results);
    }

    public function testTopKWithKGreaterThanIndexSize(): void
    {
        $this->index->add('doc1', [1.0, 0.0]);
        $results = $this->index->topK([1.0, 0.0], 10);
        $this->assertCount(1, $results);
    }

    public function testAddThrowsOnEmptyVector(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->index->add('doc1', []);
    }

    public function testTopKThrowsOnEmptyQueryVector(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->index->topK([], 5);
    }

    public function testTopKThrowsOnZeroK(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->index->topK([1.0, 0.0], 0);
    }

    public function testTopKThrowsOnNegativeK(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->index->topK([1.0, 0.0], -1);
    }

    public function testTopKThrowsOnZeroQueryVector(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->index->add('doc1', [1.0, 0.0]);
        $this->index->topK([0.0, 0.0], 5);
    }

    public function testVectorsWithDifferentDimensionsReturnNegativeOne(): void
    {
        $this->index->add('doc1', [1.0, 0.0, 0.0]);
        $results = $this->index->topK([1.0, 0.0], 1);
        $this->assertEquals(-1.0, $results[0]['score']);
    }

    public function testCount(): void
    {
        $this->assertEquals(0, $this->index->count());
        $this->index->add('doc1', [1.0, 0.0]);
        $this->assertEquals(1, $this->index->count());
        $this->index->add('doc2', [0.0, 1.0]);
        $this->assertEquals(2, $this->index->count());
    }

    public function testHas(): void
    {
        $this->assertFalse($this->index->has('doc1'));
        $this->index->add('doc1', [1.0, 0.0]);
        $this->assertTrue($this->index->has('doc1'));
        $this->assertFalse($this->index->has('doc2'));
    }

    public function testRemove(): void
    {
        $this->index->add('doc1', [1.0, 0.0]);
        $this->assertTrue($this->index->remove('doc1'));
        $this->assertFalse($this->index->has('doc1'));
        $this->assertFalse($this->index->remove('doc1')); // Already removed
    }

    public function testClear(): void
    {
        $this->index->add('doc1', [1.0, 0.0]);
        $this->index->add('doc2', [0.0, 1.0]);
        $this->index->clear();
        $this->assertEquals(0, $this->index->count());
        $this->assertEmpty($this->index->topK([1.0, 0.0], 5));
    }

    public function testIdenticalVectorsHaveScoreOne(): void
    {
        $this->index->add('doc1', [0.5, 0.5, 0.5, 0.5]);
        $results = $this->index->topK([0.5, 0.5, 0.5, 0.5], 1);
        $this->assertEqualsWithDelta(1.0, $results[0]['score'], 0.0001);
    }

    public function testOppositeVectorsHaveScoreNegativeOne(): void
    {
        $this->index->add('doc1', [1.0, 0.0]);
        $results = $this->index->topK([-1.0, 0.0], 1);
        $this->assertEqualsWithDelta(-1.0, $results[0]['score'], 0.0001);
    }

    public function testOrthogonalVectorsHaveScoreZero(): void
    {
        $this->index->add('doc1', [1.0, 0.0]);
        $results = $this->index->topK([0.0, 1.0], 1);
        $this->assertEqualsWithDelta(0.0, $results[0]['score'], 0.0001);
    }
}
