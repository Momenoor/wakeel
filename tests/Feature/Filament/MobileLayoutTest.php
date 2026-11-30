<?php

namespace Tests\Feature\Filament;

use App\Filament\Mms\Pages\Reports\MattersMonthlyReport;
use App\Filament\Mms\Resources\BulkMailCampaigns\Widgets\CampaignStatsWidget;
use App\Filament\Mms\Resources\Incentive\MatterTypeIncentiveConfigs\Pages\ViewMatterTypeIncentiveConfig;
use App\Filament\Mms\Resources\LetterTemplates\Pages\ListLetterTemplates;
use App\Filament\Mms\Resources\MatterRequests\Pages\ViewMatterRequest;
use App\Filament\Mms\Resources\MatterRequests\Schemas\RequestHistoryEntry;
use App\Filament\Mms\Resources\Matters\Pages\ListMatters;
use App\Filament\Mms\Resources\Matters\Pages\ViewMatter;
use App\Filament\Mms\Resources\Matters\RelationManagers\EmailsRelationManager;
use App\Filament\Mms\Resources\PayrollRuns\Pages\ListPayrollRuns;
use App\Filament\Mms\Widgets\AttentionNeededWidget;
use App\Filament\Mms\Widgets\CalendarWidget;
use App\Filament\Mms\Widgets\MatterStatsWidget;
use App\Filament\Mms\Widgets\VacationCalendarWidget;
use App\Filament\Pms\Widgets\PMSOverviewWidget;
use App\Models\Fee;
use App\Models\Matter;
use App\Models\MatterParty;
use App\Models\MatterRequest;
use App\Models\MatterTypeIncentiveConfig;
use App\Models\Party;
use App\Models\User;
use App\Support\MobileDevice;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * On a phone: a table stays a table (scrolled sideways, not stacked into
 * cards), shows its main columns only, its row buttons sit in one ⋮ menu;
 * the dashboard's stat cards go two a row; the sessions calendar puts its view buttons under it.
 */
class MobileLayoutTest extends TestCase
{
    use RefreshDatabase;

    private const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';

    private const ANDROID_PHONE = 'Mozilla/5.0 (Linux; Android 15; Pixel 9) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Mobile Safari/537.36';

    private const IPAD = 'Mozilla/5.0 (iPad; CPU OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';

    private const ANDROID_TABLET = 'Mozilla/5.0 (Linux; Android 15; SM-X910) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

    private const DESKTOP = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

    protected function setUp(): void
    {
        parent::setUp();

        Gate::before(fn () => true);
        Filament::setCurrentPanel('mms');
        $this->actingAs(User::factory()->create());
    }

    public function test_the_matters_table_is_not_stacked_on_a_phone(): void
    {
        $table = Livewire::test(ListMatters::class)->instance()->getTable();

        $this->assertFalse($table->isStackedOnMobile());
    }

    /**
     * On a phone the secondary columns start hidden — and stay in the column menu, to be turned on. Elsewhere
     * they show, and can be turned off.
     */
    public function test_the_matters_secondary_columns_start_hidden_on_a_phone_and_can_be_turned_on(): void
    {
        Matter::factory()->create();

        $table = Livewire::withHeaders(['User-Agent' => self::IPHONE])->test(ListMatters::class)->instance()->getTable();

        foreach (['reference', 'court.name', 'indexedParties', 'next_session_date'] as $main) {
            $this->assertFalse($table->getColumn($main)->isToggledHiddenByDefault(), "{$main} shows on a phone");
        }

        foreach (['level', 'indexedExperts', 'fees_summary'] as $secondary) {
            $column = $table->getColumn($secondary);
            $this->assertTrue($column->isToggleable(), "{$secondary} is in the column menu");
            $this->assertTrue($column->isToggledHiddenByDefault(), "{$secondary} starts hidden on a phone");
            $this->assertNull($column->getVisibleFrom(), "{$secondary} is not cut off by width");
        }

        $table = Livewire::withHeaders(['User-Agent' => self::DESKTOP])->test(ListMatters::class)->instance()->getTable();

        foreach (['level', 'indexedExperts', 'fees_summary'] as $secondary) {
            $this->assertTrue($table->getColumn($secondary)->isToggleable());
            $this->assertFalse($table->getColumn($secondary)->isToggledHiddenByDefault(), "{$secondary} shows on a desktop");
        }
    }

    /** No column anywhere is cut off by screen width any more: each hidden on a phone can be turned on there. */
    public function test_no_column_is_hidden_by_screen_width(): void
    {
        $files = glob(app_path('Filament/{,*/,*/*/,*/*/*/,*/*/*/*/,*/*/*/*/*/}*.php'), GLOB_BRACE);

        $this->assertNotEmpty($files);
        foreach ($files as $file) {
            $this->assertStringNotContainsString('->visibleFrom(', file_get_contents($file), $file);
        }
    }

    public function test_the_matters_row_buttons_are_one_menu(): void
    {
        $actions = Livewire::test(ListMatters::class)->instance()->getTable()->getRecordActions();

        $this->assertCount(1, $actions);
        $this->assertInstanceOf(ActionGroup::class, $actions[0]);
        $this->assertContains('edit', array_keys($actions[0]->getFlatActions()));

        // In the menu each shows its name, not an icon alone.
        foreach ($actions[0]->getFlatActions() as $name => $action) {
            $this->assertFalse($action->isIconButton(), "{$name} shows its name in the menu");
        }
    }

    public function test_payroll_runs_documents_show_their_names_in_the_row_menu(): void
    {
        $actions = Livewire::test(ListPayrollRuns::class)->instance()->getTable()->getRecordActions();

        $this->assertInstanceOf(ActionGroup::class, $actions[0]);
        foreach ($actions[0]->getFlatActions() as $name => $action) {
            $this->assertFalse($action->isIconButton(), "{$name} shows its name in the menu");
        }
    }

    public function test_dashboard_stat_cards_go_two_a_row_on_a_phone_and_four_on_a_wide_screen(): void
    {
        foreach ([AttentionNeededWidget::class, MatterStatsWidget::class, PMSOverviewWidget::class] as $widget) {
            $this->assertSame(['default' => 2, 'lg' => 4], (new $widget)->getColumns(), $widget);
        }
    }

    public function test_a_phone_is_told_from_a_tablet_and_a_desktop(): void
    {
        $this->assertTrue(MobileDevice::is(self::IPHONE));
        $this->assertTrue(MobileDevice::is(self::ANDROID_PHONE));
        $this->assertFalse(MobileDevice::is(self::IPAD));
        $this->assertFalse(MobileDevice::is(self::ANDROID_TABLET));
        $this->assertFalse(MobileDevice::is(self::DESKTOP));
        $this->assertFalse(MobileDevice::is(''));
    }

    public function test_the_vacation_calendar_stays_a_month_on_a_phone(): void
    {
        request()->headers->set('User-Agent', self::IPHONE);

        $this->assertSame('dayGridMonth', (new VacationCalendarWidget)->config()['initialView']);
    }

    public function test_the_matters_parties_and_dates_keep_their_width_so_the_table_scrolls_instead(): void
    {
        $table = Livewire::test(ListMatters::class)->instance()->getTable();

        $this->assertSame(['style' => 'min-width: 18rem'], $table->getColumn('indexedParties')->getExtraHeaderAttributes());
        $this->assertStringContainsString('min-width: 8rem', $table->getColumn('next_session_date')->getExtraHeaderAttributes()['style']);
        $this->assertStringContainsString('white-space: nowrap', $table->getColumn('next_session_date')->getExtraCellAttributes()['style']);
    }

    public function test_the_calendar_puts_its_view_buttons_under_it_on_a_phone(): void
    {
        request()->headers->set('User-Agent', self::IPHONE);
        $phone = (new CalendarWidget)->config();
        $this->assertSame('listWeek', $phone['initialView']);
        $this->assertSame('prev,next', $phone['headerToolbar']['left']);
        $this->assertArrayHasKey('footerToolbar', $phone);

        request()->headers->set('User-Agent', self::DESKTOP);
        $desktop = (new CalendarWidget)->config();
        $this->assertSame('timeGridDay,timeGridWeek,dayGridMonth,listWeek', $desktop['headerToolbar']['left']);
        $this->assertArrayNotHasKey('footerToolbar', $desktop);
    }

    /**
     * A matter's page: its two columns of sections only on a wide screen
     * (one under the other below it); its facts two across on a phone; a
     * party's row its role and number side by side, name and contact
     * under them, across the whole width — seven across from tablet width.
     */
    public function test_the_matter_page_lays_out_for_a_phone(): void
    {
        $matter = Matter::factory()->create();
        MatterParty::create(['matter_id' => $matter->id, 'party_id' => Party::factory()->create()->id, 'role' => 'party', 'type' => 'plaintiff']);

        $html = Livewire::test(ViewMatter::class, ['record' => $matter->getKey()])->html();

        $this->assertStringContainsString('--cols-default: repeat(1, minmax(0, 1fr)); --cols-xl: repeat(2, minmax(0, 1fr))', $html);
        $this->assertStringContainsString('--cols-default: repeat(2, minmax(0, 1fr)); --cols-md: repeat(7, minmax(0, 1fr))', $html);
        $this->assertStringNotContainsString('--cols-lg: repeat(7, minmax(0, 1fr))', $html);
    }

    public function test_a_requests_page_is_one_column_on_a_phone_its_facts_two_across(): void
    {
        $matter = Matter::factory()->create();
        $request = MatterRequest::create(['matter_id' => $matter->id, 'request_by' => auth()->id(), 'type' => 'review_report', 'status' => 'pending', 'comment' => 'x']);

        $html = Livewire::test(ViewMatterRequest::class, ['record' => $request->getKey()])->html();

        // The request beside its approval and dates on a wide screen only.
        $this->assertStringContainsString('--cols-lg: repeat(3, minmax(0, 1fr))', $html);
        $this->assertStringNotContainsString('--cols-default: repeat(2, minmax(0, 1fr)); --cols-md: repeat(3, minmax(0, 1fr))', $html);
    }

    public function test_the_fees_totals_and_each_fee_have_room_on_a_phone(): void
    {
        $matter = Matter::factory()->create();
        Fee::factory()->create(['matter_id' => $matter->id]);

        $html = Livewire::test(ViewMatter::class, ['record' => $matter->getKey()])->html();

        // The basic amount and the VAT side by side, the total under them; three across from tablet width.
        $this->assertStringContainsString('--cols-default: repeat(2, minmax(0, 1fr)); --cols-md: repeat(3, minmax(0, 1fr))', $html);
        $this->assertStringNotContainsString('--cols-default: repeat(3, minmax(0, 1fr))', $html);
    }

    public function test_the_matters_emails_scroll_sideways_on_a_phone_with_room_for_the_subject(): void
    {
        $matter = Matter::factory()->create();
        $table = Livewire::test(EmailsRelationManager::class, ['ownerRecord' => $matter, 'pageClass' => ViewMatter::class])->instance()->getTable();

        $this->assertSame(['style' => 'min-width: 9rem'], $table->getColumn('subject')->getExtraHeaderAttributes());
        $this->assertSame(['style' => 'white-space: nowrap'], $table->getColumn('at')->getExtraCellAttributes());
        $this->assertStringNotContainsString('overflow-x-hidden', (string) ($table->getExtraAttributes()['class'] ?? ''));

        // The OneDrive columns: hidden by default on a phone, in the column menu.
        $this->assertTrue($table->getColumn('pdf_saved')->isToggleable());
    }

    public function test_a_matters_attachment_is_three_short_rows_on_a_phone(): void
    {
        $matter = Matter::factory()->create();
        $matter->attachments()->create(['user_id' => auth()->id(), 'name' => 'a.pdf', 'path' => 'x/a.pdf', 'size' => '1234', 'extension' => 'pdf', 'type' => 'correspondence']);

        $html = Livewire::test(ViewMatter::class, ['record' => $matter->getKey()])->html();

        $this->assertStringContainsString('--cols-default: repeat(3, minmax(0, 1fr)); --cols-md: repeat(5, minmax(0, 1fr))', $html);
    }

    /** A request's steps, stacked on a phone: each value under the name its table heading has, not "Label" or "By". */
    public function test_a_requests_steps_are_named_on_a_phone(): void
    {
        $names = collect(RequestHistoryEntry::make()->getDefaultChildComponents())
            ->map(fn ($entry): string => (string) $entry->getLabel())
            ->all();

        $this->assertSame([__('Step'), __('By'), __('Date'), __('Note')], $names);
    }

    /** Words that showed in English on the screens checked at phone width. */
    public function test_labels_found_in_english_on_a_phone_are_in_the_readers_language(): void
    {
        app()->setLocale('ar');

        $this->assertSame(__('Year'), Livewire::test(MattersMonthlyReport::class)->instance()->getTable()->getFilter('year')->getLabel());

        $config = MatterTypeIncentiveConfig::create(['name' => 'Liquidation', 'calculation_type' => 'fixed', 'fixed_percentage' => 8, 'assistant_rate' => 10]);
        Livewire::test(ViewMatterTypeIncentiveConfig::class, ['record' => $config->getKey()])
            ->assertSee(__('Fixed'))
            ->assertDontSeeHtml('>fixed<');
    }

    /**
     * On a phone the chat and the to-do note open as a sheet across the screen, and a page's buttons are smaller
     * — in the theme, and in its built file the pages load.
     */
    public function test_the_phone_design_is_in_the_built_theme(): void
    {
        $manifest = json_decode(file_get_contents(public_path('build/manifest.json')), true);
        $built = file_get_contents(public_path('build/'.$manifest['resources/css/filament/admin/theme.css']['file']));

        $this->assertStringContainsString('.fi-chat-widget:not(.wakeel-docked) .wakeel-dock-panel', $built);
        $this->assertStringContainsString('.fi-todo-note:not(.wakeel-docked) .wakeel-dock-panel', $built);
        $this->assertStringContainsString('.fi-header-actions-ctn .fi-btn', $built);
        $this->assertStringContainsString('.fi-ta-text.fi-wrapped{min-width:8rem}', $built);
        $this->assertStringContainsString('.fc .fc-header-toolbar', $built);
    }

    /** A column, a filter, an entry or a field that names itself from its attribute is named in the reader's language. */
    public function test_a_self_named_column_is_translated(): void
    {
        app()->setLocale('ar');
        $table = Livewire::test(ListLetterTemplates::class)->instance()->getTable();

        $this->assertSame(__('Name'), $table->getColumn('name')->getLabel());
        $this->assertSame(__('Is active'), $table->getColumn('is_active')->getLabel());
        $this->assertNotSame('Is active', __('Is active'));
    }

    public function test_a_bulk_mail_campaigns_numbers_go_two_a_row_on_a_phone(): void
    {
        $this->assertSame(['default' => 2, 'lg' => 5], (fn () => $this->getColumns())->call(new CampaignStatsWidget));
    }
}
