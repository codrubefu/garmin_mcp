<?php

namespace App\Garmin;

/**
 * Removes readings a sensor cannot have measured: those outside the possible range,
 * and short jumps far away from the readings around them.
 */
class SensorSpikes
{
    /** Readings on each side that a value is compared with. */
    private const NEIGHBOURS = 15;

    public function __construct(
        private float $min,
        private float $max,
        private float $maxJump,
    ) {}

    /**
     * @param  list<int|float|null>  $values
     * @return array{values: list<int|float|null>, problem: array<string, int|float|null>|null}
     */
    public function remove(array $values): array
    {
        $readings = array_filter($values, fn (int|float|null $value): bool => $value !== null);
        $possible = array_filter($readings, fn (int|float $value): bool => $value >= $this->min && $value <= $this->max);
        $positions = array_keys($possible);
        $ordered = array_values($possible);
        $kept = [];

        foreach ($ordered as $i => $value) {
            $from = max(0, $i - self::NEIGHBOURS);
            $nearby = array_slice($ordered, $from, $i + self::NEIGHBOURS + 1 - $from);

            if (abs($value - $this->median($nearby)) <= $this->maxJump) {
                $kept[$positions[$i]] = $value;
            }
        }

        $removed = array_diff_key($readings, $kept);

        if ($removed === []) {
            return ['values' => $values, 'problem' => null];
        }

        return [
            'values' => array_map(fn (int $i): int|float|null => $kept[$i] ?? null, array_keys($values)),
            'problem' => [
                'readings' => count($readings),
                'removed' => count($removed),
                'removed_min' => min($removed),
                'removed_max' => max($removed),
                'remaining_min' => $kept === [] ? null : min($kept),
                'remaining_max' => $kept === [] ? null : max($kept),
            ],
        ];
    }

    /**
     * @param  non-empty-list<int|float>  $values
     */
    private function median(array $values): int|float
    {
        sort($values);

        return $values[intdiv(count($values), 2)];
    }
}
