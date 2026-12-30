<?php

namespace App\Garmin;

use DateTimeInterface;
use ReflectionClass;
use Sportlog\FIT\Decoder;
use Sportlog\FIT\Profile\Message;
use Sportlog\FIT\Profile\Messages\LapMessage;
use Sportlog\FIT\Profile\Messages\RecordMessage;
use Sportlog\FIT\Profile\Messages\SessionMessage;
use Sportlog\FIT\Profile\Messages\SetMessage;
use Sportlog\FIT\Profile\Types\ExerciseCategory;
use Sportlog\FIT\Profile\Types\Intensity;
use Sportlog\FIT\Profile\Types\LapTrigger;
use Sportlog\FIT\Profile\Types\SetType;
use Sportlog\FIT\Profile\Types\Sport;
use Throwable;
use ZipArchive;

/**
 * The laps, sets and sensor readings of one activity, taken from the FIT file recorded by the watch.
 */
class ActivityFile
{
    /** Far above a real activity, so this only stops a broken archive from filling the memory. */
    private const MAX_BYTES = 50 * 1024 * 1024;

    /** FIT counts one foot for these sports, while Garmin Connect shows steps per minute. */
    private const STEP_SPORTS = [Sport::RUNNING, Sport::WALKING, Sport::HIKING];

    private ?int $sport = null;

    private ?int $startedAt = null;

    /** @var list<LapMessage> */
    private array $laps = [];

    /** @var list<SetMessage> */
    private array $sets = [];

    /** @var list<int> */
    private array $times = [];

    /** @var array<string, list<int|float|null>> */
    private array $readings = [
        'heart_rate' => [],
        'speed_mps' => [],
        'cadence' => [],
        'power_w' => [],
        'altitude_m' => [],
        'temperature_c' => [],
    ];

    private function __construct() {}

    /**
     * @throws GarminException
     */
    public static function fromZip(string $zip): self
    {
        $fit = fopen('php://temp', 'r+b');
        fwrite($fit, self::extract($zip));
        rewind($fit);

        $file = new self;

        try {
            // The decoder closes the stream.
            (new Decoder)->stream($fit, $file->add(...));
        } catch (Throwable $e) {
            report($e);

            throw new GarminException('The FIT file of this activity is damaged or uses an unsupported format. Use get_activity for its totals.');
        }

        if ($file->laps === [] && $file->sets === [] && $file->times === []) {
            throw new GarminException('The FIT file of this activity has no laps, sets or sensor readings. Use get_activity for its totals.');
        }

        return $file;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(int $points): array
    {
        $readings = $this->readings;
        $problems = [];

        foreach (['altitude_m' => new SensorSpikes(-450, 9000, 50), 'temperature_c' => new SensorSpikes(-40, 60, 10)] as $name => $spikes) {
            ['values' => $readings[$name], 'problem' => $problem] = $spikes->remove($readings[$name]);

            if ($problem !== null) {
                $problems[$name] = $problem;
            }
        }

        if (isset($problems['altitude_m'])) {
            $problems['note'] = 'The ascent totals saved by the watch, including those of laps, still contain the removed altitude readings.';
        }

        return array_filter([
            'sport' => $this->name(Sport::class, $this->sport),
            'start_time_utc' => $this->start() === null ? null : gmdate('Y-m-d\TH:i:s\Z', $this->start()),
            'cadence_unit' => $this->countsSteps() ? 'steps/min' : 'rpm',
            'laps' => array_map($this->lap(...), $this->laps, array_keys($this->laps)),
            'sets' => array_map($this->set(...), $this->sets, array_keys($this->sets)),
            'series' => $this->series($readings, $points),
            'sensor_problems' => $problems,
        ], fn (mixed $value): bool => $value !== null && $value !== []);
    }

    private static function extract(string $zip): string
    {
        $path = tempnam(sys_get_temp_dir(), 'fit');
        $archive = new ZipArchive;

        try {
            file_put_contents($path, $zip);

            if ($archive->open($path) !== true) {
                throw new GarminException('Garmin returned an activity file that is not a valid ZIP archive.');
            }

            for ($i = 0; $i < $archive->numFiles; $i++) {
                $entry = $archive->statIndex($i);

                if (! str_ends_with(strtolower($entry['name']), '.fit')) {
                    continue;
                }

                if ($entry['size'] > self::MAX_BYTES) {
                    throw new GarminException('The FIT file of this activity is too large to read.');
                }

                return (string) $archive->getFromIndex($i);
            }

            throw new GarminException('This activity has no FIT file, usually because it was added by hand or imported. Use get_activity for its totals.');
        } finally {
            unlink($path);
        }
    }

    private function add(Message $message): void
    {
        match (true) {
            $message instanceof RecordMessage => $this->addReadings($message),
            $message instanceof LapMessage => $this->laps[] = $message,
            $message instanceof SetMessage => $this->sets[] = $message,
            $message instanceof SessionMessage => $this->addSession($message),
            default => null,
        };
    }

    private function addSession(SessionMessage $session): void
    {
        $this->sport ??= $this->number($session->getSport());
        $this->startedAt ??= $session->getStartTime()?->getTimestamp();
    }

    private function addReadings(RecordMessage $record): void
    {
        $time = $record->getTimestamp();

        if ($time === null) {
            return;
        }

        $this->times[] = $time->getTimestamp();
        $this->readings['heart_rate'][] = $this->number($record->getHeartRate()) ?: null;
        $this->readings['speed_mps'][] = $this->number($record->getEnhancedSpeed()) ?? $this->number($record->getSpeed());
        $this->readings['cadence'][] = $this->number($record->getCadence());
        $this->readings['power_w'][] = $this->number($record->getPower());
        $this->readings['altitude_m'][] = $this->number($record->getEnhancedAltitude()) ?? $this->number($record->getAltitude());
        $this->readings['temperature_c'][] = $this->number($record->getTemperature());
    }

    /**
     * @return array<string, int|float|string>
     */
    private function lap(LapMessage $lap, int $index): array
    {
        return $this->withoutNulls([
            'lap' => $index + 1,
            'start_s' => $this->offset($lap->getStartTime()),
            'duration_s' => $this->rounded($this->number($lap->getTotalTimerTime()), 1),
            'distance_m' => $this->rounded($this->number($lap->getTotalDistance()), 1),
            'avg_speed_mps' => $this->rounded($this->number($lap->getEnhancedAvgSpeed()) ?? $this->number($lap->getAvgSpeed()), 2),
            'avg_heart_rate' => $this->number($lap->getAvgHeartRate()),
            'max_heart_rate' => $this->number($lap->getMaxHeartRate()),
            'avg_cadence' => $this->cadence($this->number($lap->getAvgCadence())),
            'avg_power_w' => $this->number($lap->getAvgPower()),
            'ascent_m' => $this->number($lap->getTotalAscent()),
            'intensity' => $this->name(Intensity::class, $this->number($lap->getIntensity())),
            'trigger' => $this->name(LapTrigger::class, $this->number($lap->getLapTrigger())),
        ]);
    }

    /**
     * @return array<string, int|float|string>
     */
    private function set(SetMessage $set, int $index): array
    {
        $category = $this->name(ExerciseCategory::class, $this->number($set->getCategory()));

        return $this->withoutNulls([
            'set' => $index + 1,
            'type' => $this->name(SetType::class, $this->number($set->getSetType())),
            'start_s' => $this->offset($set->getStartTime()),
            'duration_s' => $this->rounded($this->number($set->getDuration()), 1),
            'category' => $category,
            'exercise' => $category === null ? null : $this->exercise($category, $this->number($set->getCategorySubtype())),
            'repetitions' => $this->number($set->getRepetitions()),
            'weight_kg' => $this->rounded($this->number($set->getWeight()), 2),
        ]);
    }

    /**
     * Averages the readings over equal stretches of time. Stretches without readings, such as pauses, are left out.
     *
     * @param  array<string, list<int|float|null>>  $readings
     * @return array{interval_s: int, columns: list<string>, rows: list<list<int|float|null>>}|null
     */
    private function series(array $readings, int $points): ?array
    {
        $recorded = array_filter($readings, fn (array $values): bool => array_filter($values, is_numeric(...)) !== []);

        if ($recorded === []) {
            return null;
        }

        $start = $this->start();
        $interval = max(1, (int) ceil((max($this->times) - $start + 1) / $points));
        $stretches = [];

        foreach ($this->times as $i => $time) {
            $stretches[intdiv(max(0, $time - $start), $interval)][] = $i;
        }

        ksort($stretches);
        $rows = [];

        foreach ($stretches as $stretch => $indexes) {
            $row = ['start_s' => $stretch * $interval];

            foreach ($recorded as $name => $values) {
                $present = array_filter(array_map(fn (int $i): int|float|null => $values[$i], $indexes), is_numeric(...));
                $average = $present === [] ? null : array_sum($present) / count($present);

                $row[$name] = match ($name) {
                    'cadence' => $this->cadence($average),
                    'speed_mps' => $this->rounded($average, 2),
                    default => $this->rounded($average, 0),
                };

                if ($name === 'heart_rate') {
                    $row['max_heart_rate'] = $present === [] ? null : max($present);
                }
            }

            $rows[] = $row;
        }

        return [
            'interval_s' => $interval,
            'columns' => array_keys($rows[0]),
            'rows' => array_map(array_values(...), $rows),
        ];
    }

    private function start(): ?int
    {
        return $this->startedAt ?? ($this->times === [] ? null : min($this->times));
    }

    private function offset(?DateTimeInterface $time): ?int
    {
        return $time === null || $this->start() === null ? null : $time->getTimestamp() - $this->start();
    }

    private function countsSteps(): bool
    {
        return in_array($this->sport, self::STEP_SPORTS, true);
    }

    private function cadence(int|float|null $cadence): int|float|null
    {
        return $cadence === null ? null : $this->rounded($this->countsSteps() ? $cadence * 2 : $cadence, 0);
    }

    private function exercise(string $category, ?int $exercise): ?string
    {
        $class = 'Sportlog\\FIT\\Profile\\Types\\'.str($category)->lower()->studly().'ExerciseName';

        return class_exists($class) ? $this->name($class, $exercise) : null;
    }

    /**
     * @param  class-string  $type
     */
    private function name(string $type, ?int $value): ?string
    {
        return $value === null ? null : (array_search($value, (new ReflectionClass($type))->getConstants(), true) ?: null);
    }

    /**
     * Any FIT field may hold a list. The first value is the main one, for example the exercise the watch found most likely.
     *
     * @param  int|float|list<int|float>|null  $value
     */
    private function number(int|float|array|null $value): int|float|null
    {
        return is_array($value) ? ($value[0] ?? null) : $value;
    }

    private function rounded(int|float|null $value, int $decimals): int|float|null
    {
        if ($value === null) {
            return null;
        }

        return $decimals === 0 ? (int) round($value) : round($value, $decimals);
    }

    /**
     * @param  array<string, int|float|string|null>  $values
     * @return array<string, int|float|string>
     */
    private function withoutNulls(array $values): array
    {
        return array_filter($values, fn (int|float|string|null $value): bool => $value !== null);
    }
}
