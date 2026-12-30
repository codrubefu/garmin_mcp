<?php

namespace Tests\Feature;

use App\Mcp\Servers\GarminServer;
use App\Mcp\Tools\GetActivityDetails;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\BuildsFitFiles;
use Tests\TestCase;

class GetActivityDetailsTest extends TestCase
{
    use BuildsFitFiles;

    private const FILE_URL = 'https://garmin.test/download-service/files/activity/42';

    protected function setUp(): void
    {
        parent::setUp();

        config(['garmin.base_url' => 'https://garmin.test', 'garmin.api_key' => 'key']);
        Cache::put('garmin:token:'.hash('sha256', 'key'), 'jwt', 3600);
        Http::preventStrayRequests();
    }

    public function test_it_downloads_and_reads_the_activity_file(): void
    {
        Http::fake([self::FILE_URL => Http::response($this->zippedFit(
            $this->activeSetMessage(start: 0, seconds: 45, repetitions: 10, kilograms: 20.5),
        ))]);

        GarminServer::tool(GetActivityDetails::class, ['activity_id' => 42])
            ->assertOk()
            ->assertSee(['PUSH_UP', '20.5']);

        Http::assertSent(fn (Request $r) => $r->url() === self::FILE_URL
            && $r->hasHeader('Authorization', 'Bearer jwt'));
    }

    public function test_an_activity_without_a_fit_file_is_a_tool_error(): void
    {
        Http::fake([self::FILE_URL => Http::response($this->zip('42.gpx', '<gpx/>'))]);

        GarminServer::tool(GetActivityDetails::class, ['activity_id' => 42])->assertHasErrors(['no FIT file']);
    }

    #[DataProvider('invalidArguments')]
    public function test_invalid_arguments_never_reach_garmin(array $arguments): void
    {
        Http::fake();

        GarminServer::tool(GetActivityDetails::class, $arguments)->assertHasErrors();

        Http::assertNothingSent();
    }

    public static function invalidArguments(): array
    {
        return [
            'missing activity' => [[]],
            'path in activity' => [['activity_id' => '42/../../x']],
            'too few points' => [['activity_id' => 42, 'points' => 9]],
            'too many points' => [['activity_id' => 42, 'points' => 201]],
        ];
    }
}
