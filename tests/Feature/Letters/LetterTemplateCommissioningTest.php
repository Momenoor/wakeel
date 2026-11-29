<?php

namespace Tests\Feature\Letters;

use App\Enums\LetterTemplateCategories;
use App\Enums\MatterCommissiong;
use App\Filament\Mms\Resources\LetterTemplates\Pages\EditLetterTemplate;
use App\Filament\Mms\Resources\LetterTemplates\Pages\ListLetterTemplates;
use App\Models\LetterTemplate;
use App\Models\Matter;
use App\Models\Party;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A letter template is for committee matters, individual (one expert)
 * matters, or — none, as every template so far — both: issuing a letter
 * on a matter offers only those that fit it.
 */
class LetterTemplateCommissioningTest extends TestCase
{
    use RefreshDatabase;

    private const NAMES = ['Both', 'Committee only', 'Individual only'];

    private function template(string $name, ?MatterCommissiong $commissioning = null, ?LetterTemplateCategories $category = null): LetterTemplate
    {
        return LetterTemplate::create([
            'name' => $name, 'slug' => str($name)->slug(), 'locale' => 'ar', 'subject' => $name, 'body' => '<p>x</p>', 'is_active' => true,
            'category' => $category ?? LetterTemplateCategories::LETTER,
            'commissioning' => $commissioning,
        ]);
    }

    private function offered(Matter $matter): array
    {
        return LetterTemplate::query()->forMatter($matter)->letters()->whereIn('name', self::NAMES)->pluck('name')->all();
    }

    public function test_a_matter_is_offered_the_templates_for_its_commissioning_and_those_for_both(): void
    {
        $this->template('Both');
        $this->template('Committee only', MatterCommissiong::COMMITTEE);
        $this->template('Individual only', MatterCommissiong::INDIVIDUAL);

        $committee = Matter::factory()->create(['commissioning' => MatterCommissiong::COMMITTEE]);
        $individual = Matter::factory()->create(['commissioning' => MatterCommissiong::INDIVIDUAL]);
        $unmarked = Matter::factory()->create(['commissioning' => null]);

        $this->assertEqualsCanonicalizing(['Both', 'Committee only'], $this->offered($committee));
        $this->assertEqualsCanonicalizing(['Both', 'Individual only'], $this->offered($individual));
        // Not marked either way: every one.
        $this->assertEqualsCanonicalizing(self::NAMES, $this->offered($unmarked));
    }

    public function test_an_existing_template_is_for_both(): void
    {
        $template = $this->template('Both');

        $this->assertNull($template->fresh()->commissioning);
        $this->assertContains('Both', $this->offered(Matter::factory()->create(['commissioning' => MatterCommissiong::COMMITTEE])));
        $this->assertContains('Both', $this->offered(Matter::factory()->create(['commissioning' => MatterCommissiong::INDIVIDUAL])));
    }

    public function test_minutes_templates_follow_it_too(): void
    {
        LetterTemplate::query()->where('category', LetterTemplateCategories::MINUTES->value)->delete();
        $this->template('Committee minutes', MatterCommissiong::COMMITTEE, LetterTemplateCategories::MINUTES);
        $this->template('Minutes', null, LetterTemplateCategories::MINUTES);

        $individual = Matter::factory()->create(['commissioning' => MatterCommissiong::INDIVIDUAL]);

        $this->assertSame(['Minutes'], LetterTemplate::query()->minutesFor($individual)->pluck('name')->all());
    }

    public function test_an_entitys_template_is_picked_only_when_it_fits_the_matter(): void
    {
        $police = Party::factory()->create(['name' => 'Police', 'role' => ['role' => ['external']]]);
        $this->template('Committee only', MatterCommissiong::COMMITTEE)->entities()->sync([$police->id]);

        $this->assertSame('Committee only', LetterTemplate::forEntity($police->id, null, null, MatterCommissiong::COMMITTEE)?->name);
        $this->assertNull(LetterTemplate::forEntity($police->id, null, null, MatterCommissiong::INDIVIDUAL));
    }

    public function test_it_is_set_on_the_template_form_and_filtered_in_the_list(): void
    {
        Gate::before(fn () => true);
        Filament::setCurrentPanel('mms');
        $this->actingAs(User::factory()->create());

        $both = $this->template('Both');
        $committee = $this->template('Committee only');
        $individual = $this->template('Individual only', MatterCommissiong::INDIVIDUAL);

        Livewire::test(EditLetterTemplate::class, ['record' => $committee->getRouteKey()])
            ->assertFormSet(['commissioning' => null])
            ->fillForm(['commissioning' => MatterCommissiong::COMMITTEE->value])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(MatterCommissiong::COMMITTEE, $committee->fresh()->commissioning);

        Livewire::test(ListLetterTemplates::class)
            ->filterTable('commissioning', MatterCommissiong::COMMITTEE->value)
            ->assertCanSeeTableRecords([$both, $committee])
            ->assertCanNotSeeTableRecords([$individual]);
    }
}
