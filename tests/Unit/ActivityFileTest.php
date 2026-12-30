<?php

namespace Tests\Unit;

use App\Garmin\ActivityFile;
use App\Garmin\GarminException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\BuildsFitFiles;
use Tests\TestCase;

class ActivityFileTest extends TestCase
{
    use BuildsFitFiles;

    public function test_a_run_has_laps_and_averaged_readings(): void
    {
        $zip = $this->zippedFit(
            $this->recordMessage(0, heartRate: 120),
            $this->recordMessage(9, heartRate: 130),
            $this->recordMessage(10, heartRate: 140),
            $this->recordMessage(99, heartRate: 150),
            $this->lapMessage(start: 0, seconds: 100, metres: 250),
            $this->sessionMessage(sport: 1),
        );

        $activity = ActivityFile::fromZip($zip)->toArray(points: 10);

        $this->assertSame([
            'sport' => 'RUNNING',
            'start_time_utc' => '2026-12-29T11:15:14Z',
            'cadence_unit' => 'steps/min',
            'laps' => [[
                'lap' => 1,
                'start_s' => 0,
                'duration_s' => 100.0,
                'distance_m' => 250.0,
                'avg_heart_rate' => 142,
                'max_heart_rate' => 158,
                'avg_cadence' => 146,
                'intensity' => 'ACTIVE',
                'trigger' => 'DISTANCE',
            ]],
            'series' => [
                'interval_s' => 10,
                'columns' => ['start_s', 'heart_rate', 'max_heart_rate', 'cadence', 'altitude_m', 'temperature_c'],
                'rows' => [
                    [0, 125, 130, 146, 60, 22],
                    [10, 140, 140, 146, 60, 22],
                    [90, 150, 150, 146, 60, 22],
                ],
            ],
        ], $activity);
    }

    public function test_a_strength_workout_has_every_set(): void
    {
        $zip = $this->zippedFit(
            $this->activeSetMessage(start: 0, seconds: 45, repetitions: 10, kilograms: 20.5),
            $this->restSetMessage(start: 45, seconds: 60),
            $this->sessionMessage(sport: 10),
        );

        $activity = ActivityFile::fromZip($zip)->toArray(points: 60);

        $this->assertSame([
            [
                'set' => 1,
                'type' => 'ACTIVE',
                'start_s' => 0,
                'duration_s' => 45.0,
                'category' => 'PUSH_UP',
                'exercise' => 'PUSH_UP',
                'repetitions' => 10,
                'weight_kg' => 20.5,
            ],
            ['set' => 2, 'type' => 'REST', 'start_s' => 45, 'duration_s' => 60.0],
        ], $activity['sets']);
    }

    public function test_cadence_is_not_doubled_outside_step_sports(): void
    {
        $zip = $this->zippedFit($this->recordMessage(0), $this->sessionMessage(sport: 2));

        $activity = ActivityFile::fromZip($zip)->toArray(points: 60);

        $this->assertSame('rpm', $activity['cadence_unit']);
        $this->assertSame([[0, 120, 120, 73, 60, 22]], $activity['series']['rows']);
    }

    public function test_impossible_sensor_readings_are_removed_and_reported(): void
    {
        $records = array_map(fn (int $second): string => match ($second) {
            // Out of range, and possible on its own but far from the readings around it.
            50 => $this->recordMessage($second, altitude: -500, temperature: -101),
            51 => $this->recordMessage($second, altitude: 319, temperature: -17),
            default => $this->recordMessage($second, altitude: 60 + $second),
        }, range(0, 99));

        $activity = ActivityFile::fromZip($this->zippedFit(...$records))->toArray(points: 100);

        $this->assertSame([
            'readings' => 100,
            'removed' => 2,
            'removed_min' => -500.0,
            'removed_max' => 319.0,
            'remaining_min' => 60.0,
            'remaining_max' => 159.0,
        ], $activity['sensor_problems']['altitude_m']);
        $this->assertSame([-101, -17], [
            $activity['sensor_problems']['temperature_c']['removed_min'],
            $activity['sensor_problems']['temperature_c']['removed_max'],
        ]);
        $this->assertSame([50, 120, 120, 73, null, null], $activity['series']['rows'][50]);
    }

    public function test_a_steep_descent_is_not_a_sensor_problem(): void
    {
        $records = array_map(
            fn (int $second): string => $this->recordMessage($second, altitude: 1500 - 5 * $second),
            range(0, 99),
        );

        $activity = ActivityFile::fromZip($this->zippedFit(...$records))->toArray(points: 60);

        $this->assertArrayNotHasKey('sensor_problems', $activity);
    }

    #[DataProvider('unreadableFiles')]
    public function test_unreadable_files_are_explained(string $contents, string $message): void
    {
        $this->expectException(GarminException::class);
        $this->expectExceptionMessage($message);

        ActivityFile::fromZip(match ($contents) {
            'not a zip' => 'oops',
            'other format' => $this->zip('42.gpx', '<gpx/>'),
            'not fit' => $this->zip('42.fit', 'not a FIT file at all'),
            'cut short' => $this->zip('42.fit', substr($this->fit($this->recordMessage(0), $this->recordMessage(1)), 0, -12)),
            'no readings' => $this->zippedFit($this->sessionMessage(sport: 1)),
        });
    }

    public static function unreadableFiles(): array
    {
        return [
            ['not a zip', 'not a valid ZIP'],
            ['other format', 'no FIT file'],
            ['not fit', 'damaged'],
            ['cut short', 'damaged'],
            ['no readings', 'no laps, sets or sensor readings'],
        ];
    }
}
