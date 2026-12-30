<?php

namespace App\Mcp\Tools;

use App\Garmin\ActivityFile;
use App\Garmin\GarminClient;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('get_activity_details')]
#[Description(<<<'TEXT'
    Get what happened inside one activity, read from its original FIT file: every lap, every strength set with
    reps and weight, and heart rate, speed, cadence, power, altitude and temperature over time. Use it for pacing,
    heart rate drift, recovery between rounds or fatigue across sets; use get_activity for totals. Impossible
    altitude and temperature readings are removed and listed in sensor_problems. Find the ID with search_activities.
    TEXT)]
class GetActivityDetails extends GarminTool
{
    private const DEFAULT_POINTS = 60;

    public function schema(JsonSchema $schema): array
    {
        return [
            'activity_id' => $schema->integer()->min(1)->description('Garmin activity ID.')->required(),
            'points' => $schema->integer()->min(10)->max(200)
                ->description('Most points in the time series. Raise it to see short intervals. Defaults to '.self::DEFAULT_POINTS.'.'),
        ];
    }

    protected function fetch(Request $request, GarminClient $garmin): mixed
    {
        $valid = $request->validate([
            'activity_id' => ['required', 'integer', 'min:1'],
            'points' => ['integer', 'between:10,200'],
        ]);

        $zip = $garmin->download("/download-service/files/activity/{$valid['activity_id']}");

        return ActivityFile::fromZip($zip)->toArray($valid['points'] ?? self::DEFAULT_POINTS);
    }
}
