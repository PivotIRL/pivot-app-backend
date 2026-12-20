<?php

namespace App\Organization\Support;

/**
 * Small deterministic random source (xorshift32) for the demo report data.
 *
 * It keeps its own state, so it never reseeds PHP's global generators, and the same seed always
 * produces the same data.
 */
final class DemoRandom
{
    private int $state;

    public function __construct(int $seed)
    {
        $this->state = ($seed & 0xFFFFFFFF) ?: 2463534242;
    }

    /** A float in [0, 1). */
    public function float(): float
    {
        $x = $this->state;
        $x ^= ($x << 13) & 0xFFFFFFFF;
        $x ^= $x >> 17;
        $x ^= ($x << 5) & 0xFFFFFFFF;
        $this->state = $x & 0xFFFFFFFF;

        return $this->state / 4294967296;
    }

    /** An integer in [$min, $max]. */
    public function int(int $min, int $max): int
    {
        return $min + (int) floor($this->float() * ($max - $min + 1));
    }

    /**
     * $count distinct items, weighted: a higher weight is more likely to be kept (Efraimidis-Spirakis).
     *
     * @param  list<int>  $items
     * @param  array<int, float>  $weights  keyed by item; missing items weigh 1.0
     * @return list<int>
     */
    public function weightedSample(array $items, int $count, array $weights = []): array
    {
        $count = max(0, min($count, count($items)));
        $keyed = [];

        foreach ($items as $item) {
            $weight = max(0.0001, (float) ($weights[$item] ?? 1.0));
            $keyed[$item] = $this->float() ** (1 / $weight);
        }

        arsort($keyed);

        return array_map('intval', array_slice(array_keys($keyed), 0, $count));
    }
}
