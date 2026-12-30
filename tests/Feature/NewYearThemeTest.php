<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\NewYearTheme;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The New Year theme (snow, lights, greeting): on every panel page between its two dates, in the office's time, and
 * gone by itself after them.
 */
class NewYearThemeTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string, bool}> */
    public static function moments(): array
    {
        return [
            'the day before' => ['2026-12-29 23:59:59', false],
            'its first day' => ['2026-12-30 00:00:00', true],
            'New Year' => ['2027-01-01 00:00:00', true],
            'the end of its last day' => ['2027-01-04 23:59:59', true],
            'the day after' => ['2027-01-05 00:00:00', false],
            'the next New Year' => ['2028-01-01 00:00:00', false],
        ];
    }

    #[DataProvider('moments')]
    public function test_it_is_on_between_its_dates_only(string $moment, bool $on): void
    {
        $this->travelTo(Carbon::parse($moment));

        $this->assertSame($on, NewYearTheme::isOn());
    }

    public function test_the_pages_have_the_snow_and_the_greeting_until_it_ends(): void
    {
        Gate::before(fn () => true);
        $this->actingAs(User::factory()->create());
        $url = Filament::getPanel('mms')->getUrl();

        $this->travelTo(Carbon::parse('2026-12-31 10:00'));
        $this->get($url)->assertOk()
            ->assertSee('Happy New Year 2027')
            ->assertSee('window.wkNewYear', false)
            // A page left open stops at the same midnight.
            ->assertSee((string) Carbon::parse('2027-01-05 00:00')->getTimestampMs(), false);

        $this->travelTo(Carbon::parse('2027-01-05 08:00'));
        $this->get($url)->assertOk()
            ->assertDontSee('Happy New Year')
            ->assertDontSee('wkNewYear', false);
    }

    public function test_the_sign_in_page_has_the_snow_too(): void
    {
        $this->travelTo(Carbon::parse('2026-12-31 10:00'));

        $this->get(Filament::getPanel('mms')->getLoginUrl())->assertOk()->assertSee('window.wkNewYear', false);
    }
}
