<?php

namespace Tests\Feature;

use App\Filament\Mms\Pages\Chat;
use App\Filament\Mms\Pages\UnfiledEmails;
use App\Filament\Mms\Resources\PayrollRuns\PayrollRunResource;
use App\Models\Setting;
use App\Models\Theme;
use App\Models\User;
use App\Support\ThemeManager;
use App\Support\ThemeOptions;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The side menu: narrow, its items' names short in English and Arabic (lang/<language>/menu.php), while each
 * screen's own heading keeps its full name.
 */
class SidebarMenuTest extends TestCase
{
    use RefreshDatabase;

    /** What fits the menu beside an icon and a count. */
    private const LONGEST = 16;

    protected function setUp(): void
    {
        parent::setUp();

        Gate::before(fn () => true);
        $this->actingAs(User::factory()->create());
    }

    /** @return array<string, array{string, string}> */
    public static function menus(): array
    {
        return [
            'matters, English' => ['mms', 'en'],
            'matters, Arabic' => ['mms', 'ar'],
            'properties, English' => ['pms', 'en'],
            'properties, Arabic' => ['pms', 'ar'],
        ];
    }

    #[DataProvider('menus')]
    public function test_every_name_in_the_menu_is_short(string $panel, string $locale): void
    {
        app()->setLocale($locale);
        Filament::setCurrentPanel($panel);

        $labels = collect(Filament::getNavigation())
            ->flatMap(fn (NavigationGroup $group) => $group->getItems())
            ->map(fn (NavigationItem $item): string => $item->getLabel());

        $this->assertGreaterThan(8, $labels->count());
        $this->assertSame([], $labels->filter(fn (string $label): bool => mb_strlen($label) > self::LONGEST)->values()->all());
        $this->assertSame([], $labels->filter(fn (string $label): bool => str_starts_with($label, 'menu.'))->values()->all());
        // No two items of one menu with the same name.
        $this->assertSame([], $labels->duplicates()->values()->all());
    }

    public function test_both_languages_name_the_same_items(): void
    {
        $this->assertSame(array_keys(require lang_path('en/menu.php')), array_keys(require lang_path('ar/menu.php')));
    }

    public function test_a_screen_keeps_its_full_name_as_its_heading(): void
    {
        Filament::setCurrentPanel('mms');

        app()->setLocale('en');
        $this->assertSame('Payroll', PayrollRunResource::getNavigationLabel());
        $this->assertSame('Payroll Runs', PayrollRunResource::getPluralModelLabel());
        $this->assertSame('Unfiled', UnfiledEmails::getNavigationLabel());
        $this->assertSame('Unfiled emails', app(UnfiledEmails::class)->getTitle());

        app()->setLocale('ar');
        $this->assertSame('الرواتب', PayrollRunResource::getNavigationLabel());
        $this->assertSame('دورات الرواتب', PayrollRunResource::getPluralModelLabel());
    }

    public function test_the_menu_is_narrow_and_each_width_of_a_theme_narrower_than_before(): void
    {
        Filament::setCurrentPanel('mms');
        $this->get(Chat::getUrl())->assertOk();
        $this->assertSame('14rem', Filament::getPanel('mms')->getSidebarWidth());
        $this->assertSame('14rem', Filament::getPanel('pms')->getSidebarWidth());

        // Every width a theme can choose has one here.
        $this->assertSame(array_keys(ThemeOptions::all()['sidebar_width']['options']), array_keys(ThemeOptions::SIDEBAR_WIDTHS));

        foreach (ThemeOptions::SIDEBAR_WIDTHS as $chosen => $width) {
            $this->assertLessThan((float) $chosen, (float) $width);

            $theme = Theme::create(['name' => $chosen, 'options' => ['sidebar_width' => $chosen]]);
            Setting::set(ThemeManager::SETTING, $theme->id, 'appearance');
            app(ThemeManager::class)->forget();
            app(ThemeManager::class)->applyToPanel(Filament::getPanel('mms'));
            $this->assertSame($width, Filament::getPanel('mms')->getSidebarWidth());
        }
    }
}
