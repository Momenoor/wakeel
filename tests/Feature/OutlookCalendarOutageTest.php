<?php

namespace Tests\Feature;

use App\Console\Commands\SyncOutlookCalendar;
use App\Models\ErrorReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * Microsoft 365 out for a moment ("HTTP Error 503. The service is unavailable."): the calendar sync, every five
 * minutes, asks once more and leaves it for the next run — not "the scheduled command failed" on Error tracking
 * each time; only an outage that has lasted is an error to look into.
 */
class OutlookCalendarOutageTest extends TestCase
{
    use RefreshDatabase;

    private int $asked = 0;

    private bool $out = true;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.outlook' => [
            'tenant_id' => 'tenant', 'client_id' => 'client', 'client_secret' => 'secret',
            'user_email' => 'calendar@firm.ae', 'redirect_uri' => null,
        ]]);
        cache()->forget('outlook_access_token');
        Sleep::fake();

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'login.microsoftonline.com')) {
                return Http::response(['access_token' => 'test-token']);
            }

            $this->asked++;

            if (! $this->out) {
                return Http::response(['value' => []]);
            }

            return Http::response('<HTML><HEAD><TITLE>Service Unavailable</TITLE></HEAD><BODY><h2>Service Unavailable</h2><p>HTTP Error 503. The service is unavailable.</p></BODY></HTML>', 503);
        });
    }

    public function test_a_503_is_asked_again_and_the_run_ends_well_until_it_has_lasted(): void
    {
        $this->artisan('calendar:sync-outlook')->expectsOutputToContain('Outlook sync skipped')->assertSuccessful();

        $this->assertSame(2, $this->asked);
        $this->assertSame(0, ErrorReport::query()->count());

        // Still out two hours later: an error, and a run that failed.
        $this->travel(SyncOutlookCalendar::OUTAGE_MINUTES + 1)->minutes();
        $this->artisan('calendar:sync-outlook')->assertFailed();
        $this->assertStringContainsString('Service Unavailable', (string) ErrorReport::query()->sole()->message);
    }

    public function test_once_it_works_again_a_new_outage_starts_from_nothing(): void
    {
        $this->artisan('calendar:sync-outlook')->assertSuccessful();
        $this->travel(SyncOutlookCalendar::OUTAGE_MINUTES + 1)->minutes();

        $this->out = false;
        $this->artisan('calendar:sync-outlook')->assertSuccessful();

        $this->out = true;
        $this->artisan('calendar:sync-outlook')->assertSuccessful();
        $this->assertSame(0, ErrorReport::query()->count());
    }
}
