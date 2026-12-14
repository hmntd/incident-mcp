<?php

namespace Tests\Unit;

use App\Services\Triage\HybridSearchService;
use PHPUnit\Framework\TestCase;

class HybridSearchRrfTest extends TestCase
{
    public function test_reciprocal_rank_fusion_combines_boosts_and_truncates(): void
    {
        $service = new HybridSearchService;

        $vectorResults = [
            ['id' => 'pm-a', 'title' => 'A'],
            ['id' => 'pm-b', 'title' => 'B'],
            ['id' => 'pm-c', 'title' => 'C'],
        ];

        $ftsResults = [
            ['id' => 'pm-b', 'title' => 'B'],
            ['id' => 'pm-d', 'title' => 'D'],
            ['id' => 'pm-a', 'title' => 'A'],
        ];

        $fused = $service->fuseReciprocalRank($vectorResults, $ftsResults, 3, 60, 'id');

        $this->assertCount(3, $fused);
        // pm-b has rank 2 in vector + rank 1 in FTS => 1/62 + 1/61 (highest)
        // pm-a has rank 1 in vector + rank 3 in FTS => 1/61 + 1/63
        $this->assertSame('pm-b', $fused[0]['id']);
        $this->assertSame(2, $fused[0]['vector_rank']);
        $this->assertSame(1, $fused[0]['fts_rank']);
        $this->assertEqualsWithDelta((1.0 / 62) + (1.0 / 61), $fused[0]['rrf_score'], 1e-12);

        $this->assertSame('pm-a', $fused[1]['id']);
        $this->assertEqualsWithDelta((1.0 / 61) + (1.0 / 63), $fused[1]['rrf_score'], 1e-12);

        // Next is pm-d (rank 2 FTS = 1/62) ahead of pm-c (rank 3 vector = 1/63)
        $this->assertSame('pm-d', $fused[2]['id']);
        $this->assertNull($fused[2]['vector_rank']);
        $this->assertSame(2, $fused[2]['fts_rank']);
    }
}
