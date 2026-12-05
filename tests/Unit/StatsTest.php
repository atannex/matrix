<?php

namespace Atannex\Matrix\Tests\Unit;

use Atannex\Matrix\Stats;
use Atannex\Matrix\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;

class StatsTest extends TestCase
{
    public function test_derived_scores(): void
    {
        $stats = new Stats(['reactions.like' => 90, 'reactions.dislike' => 10, 'views' => 100, 'comments' => 5]);

        $this->assertEqualsWithDelta(0.8256, $stats->approval(), 0.001);
        $this->assertSame(0.0, (new Stats)->approval());
        $this->assertSame(100.0 + 15.0, $stats->score(['views' => 1, 'comments' => 3]));
        $this->assertSame(0, $stats->shares);
        $this->assertSame(90, $stats['reactions.like']);
    }

    public function test_hotness_decays_with_age(): void
    {
        $stats = new Stats(['views' => 100]);

        $this->assertGreaterThan($stats->hotness(now()->subDay()), $stats->hotness(now()->subHour()));
    }

    public function test_hotness_reads_an_age_that_is_not_cast_to_a_date(): void
    {
        $item = new class extends Model {};
        $item->setRawAttributes(['created_at' => now()->subHours(3)->toDateTimeString()]);

        $this->assertGreaterThan(0.0, (new Stats(['views' => 100], $item))->hotness());
    }

    public function test_missing_metrics_are_not_set(): void
    {
        $stats = new Stats(['views' => 3]);

        $this->assertTrue(isset($stats->views));
        $this->assertFalse(isset($stats->shares));
        $this->assertSame(0, $stats->shares);
    }
}
