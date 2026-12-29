<?php

namespace Tests\Feature;

use App\Filament\Mms\Resources\Matters\Pages\CreateMatter;
use App\Filament\Mms\Resources\Matters\Pages\EditMatter;
use App\Models\Court;
use App\Models\Matter;
use App\Models\MatterParty;
use App\Models\Party;
use App\Services\Accounting\FeeInvoices;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Select;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\KeepsBooks;
use Tests\TestCase;

/** "Invoice to" on the matter's form follows the court and the parties on it, before the matter is saved. */
class MatterFormInvoiceToTest extends TestCase
{
    use KeepsBooks;
    use RefreshDatabase;

    private Court $court;

    private Party $first;

    private Party $second;

    private Party $lawyer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openBooks();
        Gate::before(fn () => true);
        $this->court = Court::factory()->create(['name' => 'Test Court', 'is_invoiced' => true]);
        [$this->first, $this->second, $this->lawyer] = array_map(fn (string $name): Party => Party::factory()->create(['name' => $name]), ['First Party', 'Second Party', 'The Lawyer']);
    }

    /** @return array<string, mixed> */
    private function row(Party $party, string $type, array $lawyers = []): array
    {
        return ['type' => $type, 'party_id' => $party->id, 'role' => 'party', 'representatives' => array_map(fn (Party $lawyer): array => ['party_id' => $lawyer->id, 'role' => 'representative'], $lawyers)];
    }

    private function offers(Testable $page, array $options): void
    {
        $page->assertFormFieldExists('invoice_party_id', fn (Select $field): bool => $field->getOptions() === $options);
    }

    private function unlessChosen(string $name): string
    {
        return __('If none is chosen: :name.', ['name' => $name]);
    }

    public function test_a_new_matter_offers_its_court_and_parties_as_they_are_chosen(): void
    {
        $page = Livewire::test(CreateMatter::class);
        $this->offers($page, []);

        $page->set('data.court_id', $this->court->id)->assertSee($this->unlessChosen('Test Court'));
        $this->offers($page, ['court' => 'Test Court']);

        // Of one party: to them. Of two: to the court again. Who represents them is offered too.
        $page->set('data.mainPartiesOnly', ['a' => $this->row($this->first, 'defendant', [$this->lawyer])])->assertSee($this->unlessChosen('First Party'));
        $page->set('data.mainPartiesOnly.b', $this->row($this->second, 'plaintiff'))->assertSee($this->unlessChosen('Test Court'));
        $this->offers($page, ['court' => 'Test Court', $this->first->id => 'First Party', $this->second->id => 'Second Party', $this->lawyer->id => 'The Lawyer']);

        // A court that is not invoiced is not offered: to the plaintiff.
        $page->set('data.court_id', Court::factory()->create(['is_invoiced' => false])->id)->assertSee($this->unlessChosen('Second Party'));
        $this->offers($page, [$this->first->id => 'First Party', $this->second->id => 'Second Party', $this->lawyer->id => 'The Lawyer']);

        // Only looking made no customer of the court.
        $this->assertNull($this->court->refresh()->party_id);
        $this->assertSame(0, Party::where('name', 'Test Court')->count());
    }

    public function test_a_choice_follows_the_court_and_goes_with_a_party_taken_off(): void
    {
        $other = Court::factory()->create(['name' => 'Other Court', 'is_invoiced' => true]);
        $customer = $other->customer();
        $page = Livewire::test(CreateMatter::class)->set('data.court_id', $this->court->id)
            ->set('data.mainPartiesOnly', ['a' => $this->row($this->first, 'plaintiff'), 'b' => $this->row($this->second, 'defendant')])
            ->set('data.invoice_party_id', 'court')->assertDontSee($this->unlessChosen('Test Court'))
            ->set('data.court_id', $other->id)->assertSet('data.invoice_party_id', $customer->id)
            ->set('data.court_id', $this->court->id)->assertSet('data.invoice_party_id', 'court');

        // A party chosen is not the court's to change, and goes when they do.
        $page->set('data.invoice_party_id', $this->first->id)->set('data.court_id', $other->id)->assertSet('data.invoice_party_id', $this->first->id)
            ->set('data.mainPartiesOnly.a.party_id', $this->lawyer->id)->assertSet('data.invoice_party_id', null);
        $page->set('data.invoice_party_id', $this->second->id)
            ->callAction(TestAction::make('delete')->schemaComponent('mainPartiesOnly')->arguments(['item' => 'b']))
            ->assertSet('data.invoice_party_id', null)->assertSee($this->unlessChosen('The Lawyer'));
        $page->set('data.invoice_party_id', $this->lawyer->id)->set('data.mainPartiesOnly.a.type', 'defendant')->assertSet('data.invoice_party_id', null);

        // One who is not of the matter stays.
        $page->set('data.mainPartiesOnly.a.party_id', $this->second->id)->set('data.invoice_party_id', $this->first->id)
            ->set('data.mainPartiesOnly.a.party_id', $this->lawyer->id)->assertSet('data.invoice_party_id', $this->first->id);
    }

    public function test_the_court_chosen_is_kept_as_its_customer_when_saved(): void
    {
        $source = Matter::factory()->create(['number' => '986', 'year' => '2027', 'level' => 'first_instance', 'court_id' => $this->court->id]);
        MatterParty::create(['matter_id' => $source->id, 'party_id' => Party::factory()->assistant()->create()->id, 'role' => 'expert', 'type' => 'assistant']);
        MatterParty::create(['matter_id' => $source->id, 'party_id' => $this->first->id, 'role' => 'party', 'type' => 'plaintiff']);

        // Of one party, the court chosen instead.
        Livewire::withQueryParams(['copy' => $source->id])->test(CreateMatter::class)
            ->fillForm(['number' => '1200', 'received_at' => '2027-03-01', 'distributed_at' => '2027-03-02', 'next_session_date' => '2027-04-01 10:00', 'fees' => [], 'invoice_party_id' => 'court'])
            ->call('create')->assertHasNoFormErrors();

        $matter = Matter::where('number', '1200')->sole();
        $this->assertNotNull($matter->invoice_party_id);
        $this->assertSame([$this->court->refresh()->party_id, 'Test Court'], [$matter->invoice_party_id, app(FeeInvoices::class)->customerOf($matter)->name]);

        // Edited: what is on the form, not only what was saved.
        $page = Livewire::test(EditMatter::class, ['record' => $matter->id])->assertSet('data.invoice_party_id', $this->court->party_id);
        $page->set('data.mainPartiesOnly.new', $this->row($this->second, 'defendant'));
        $this->offers($page, [$this->court->party_id => 'Test Court', $this->first->id => 'First Party', $this->second->id => 'Second Party']);
    }
}
