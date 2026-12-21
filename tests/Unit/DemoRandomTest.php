<?php

namespace Tests\Unit;

use App\Organization\Support\DemoRandom;
use PHPUnit\Framework\TestCase;

class DemoRandomTest extends TestCase
{
    public function test_the_same_seed_gives_the_same_sequence(): void
    {
        $a = new DemoRandom(12345);
        $b = new DemoRandom(12345);

        for ($i = 0; $i < 50; $i++) {
            $this->assertSame($a->int(1, 1000), $b->int(1, 1000));
        }
        $this->assertNotSame((new DemoRandom(1))->int(1, 1_000_000), (new DemoRandom(2))->int(1, 1_000_000));
    }

    public function test_values_stay_inside_their_bounds(): void
    {
        $rng = new DemoRandom(99);

        for ($i = 0; $i < 500; $i++) {
            $float = $rng->float();
            $this->assertGreaterThanOrEqual(0.0, $float);
            $this->assertLessThan(1.0, $float);
            $int = $rng->int(3, 7);
            $this->assertGreaterThanOrEqual(3, $int);
            $this->assertLessThanOrEqual(7, $int);
        }
    }

    public function test_a_weighted_sample_has_distinct_items_of_the_requested_size(): void
    {
        $rng = new DemoRandom(7);
        $items = range(1, 40);
        $sample = $rng->weightedSample($items, 25, [1 => 5.0]);

        $this->assertCount(25, $sample);
        $this->assertCount(25, array_unique($sample));
        $this->assertSame([], array_diff($sample, $items));
        $this->assertCount(40, $rng->weightedSample($items, 100));
        $this->assertSame([], $rng->weightedSample($items, 0));
    }

    public function test_it_does_not_touch_the_global_random_generators(): void
    {
        mt_srand(555);
        $expected = [mt_rand(), mt_rand()];
        mt_srand(555);

        (new DemoRandom(1))->weightedSample(range(1, 10), 5);

        $this->assertSame($expected, [mt_rand(), mt_rand()]);
    }
}
