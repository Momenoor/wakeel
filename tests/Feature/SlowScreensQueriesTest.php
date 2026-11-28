<?php

namespace Tests\Feature;

use App\Filament\Mms\Pages\PartyDuplicatesMaintenance;
use App\Models\Matter;
use App\Models\MatterMinutes;
use App\Models\Party;
use App\Models\User;
use App\Services\MMS\ContactMap;
use App\Services\MMS\PartyDuplicates;
use App\Services\MMS\PartyMerger;
use App\Support\PartyNames;
use App\Support\RequestMemo;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The screens the performance report named slowest, kept to the queries they need: Maintenance → Duplicate parties
 * drawn (each party read once, not three times a row), its groups merged together (the tables pointing at a party
 * read once, not again for each group; a table's rows moved in one statement), and the contact map imported (an
 * entity saved once with all its cards, its contacts read once).
 */
class SlowScreensQueriesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Gate::before(fn () => true);
        Filament::setCurrentPanel(Filament::getPanel('mms'));
        Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
        $this->actingAs(User::factory()->create()->assignRole('super-admin'));
    }

    /** @return list<string> the SQL of every query the callback runs */
    private function queries(callable $run): array
    {
        $sql = [];
        DB::listen(function ($query) use (&$sql): void {
            $sql[] = $query->sql;
        });
        $run();
        DB::flushQueryLog();

        return $sql;
    }

    private function makeGroups(int $count): void
    {
        foreach (range(1, $count) as $i) {
            Party::factory()->create(['name' => "شركة الاختبار رقم {$i}", 'email' => ["a{$i}@x.test"], 'phone' => []]);
            Party::factory()->create(['name' => "شركة الاختبار رقم {$i} ش.ذ.م.م", 'email' => [], 'phone' => []]);
        }
    }

    public function test_the_duplicate_parties_page_reads_the_parties_once_however_many_groups(): void
    {
        $this->makeGroups(12);
        app(PartyDuplicates::class)->forget();

        $sql = $this->queries(fn () => Livewire::test(PartyDuplicatesMaintenance::class)->assertSuccessful()->assertSee('شركة الاختبار رقم 7'));

        $partyReads = collect($sql)->filter(fn (string $q): bool => str_contains($q, 'from "parties" where "parties"."id" in'))->count();
        $this->assertLessThanOrEqual(1, $partyReads, 'The parties of the groups shown are read in one query, not one a row and column.');
    }

    public function test_merging_the_groups_ticked_reads_the_tables_pointing_at_a_party_once(): void
    {
        $this->makeGroups(4);
        $duplicates = app(PartyDuplicates::class);
        $duplicates->forget();
        $groups = array_values($duplicates->groups());
        $this->assertCount(4, $groups);

        $sql = $this->queries(function () use ($groups): void {
            foreach ($groups as $group) {
                app(PartyDuplicates::class)->merge($group['keep'], $group['ids'], $group['final_name']);
            }
        });

        $schemaReads = collect($sql)->filter(fn (string $q): bool => str_contains(strtolower($q), 'foreign_key_list'))->count();
        $tables = count(DB::getSchemaBuilder()->getTableListing(schemaQualified: false));
        $this->assertLessThanOrEqual($tables, $schemaReads, 'Each table\'s foreign keys are read once in the request, not again for every group.');
        $this->assertSame(4, Party::query()->where('name', 'like', 'شركة الاختبار رقم %')->count());
    }

    public function test_the_groups_ticked_are_merged_from_the_screen_in_one_go(): void
    {
        $this->makeGroups(3);
        app(PartyDuplicates::class)->forget();

        Livewire::test(PartyDuplicatesMaintenance::class)
            ->selectTableRecords(array_keys(app(PartyDuplicates::class)->groups()))
            ->callAction(TestAction::make('mergeSelected')->table()->bulk())
            ->assertNotified();

        $this->assertSame(3, Party::query()->where('name', 'like', 'شركة الاختبار رقم %')->count());
        $this->assertSame([], app(PartyDuplicates::class)->groups());
    }

    public function test_a_merge_moves_a_tables_rows_together_and_still_one_at_a_time_where_the_kept_party_is_there(): void
    {
        $keep = Party::factory()->create(['name' => 'المؤسسة', 'email' => [], 'phone' => []]);
        $other = Party::factory()->create(['name' => 'المؤسسة ذ.م.م', 'email' => [], 'phone' => []]);
        $contacts = Party::factory()->count(3)->create(['parent_id' => $other->id, 'email' => [], 'phone' => []]);

        $matter = Matter::factory()->create();
        $matter->parties()->attach($keep->id, ['role' => 'claimant', 'type' => 'party']);
        $matter->parties()->attach($other->id, ['role' => 'claimant', 'type' => 'party']);

        $minutes = MatterMinutes::query()->create(['matter_id' => $matter->id, 'number' => 1, 'attendees' => [
            ['name' => 'أ', 'party_id' => $other->id, 'present' => true],
            ['name' => 'ب', 'party_id' => 999999, 'present' => true],
        ]]);
        $untouched = MatterMinutes::query()->create(['matter_id' => $matter->id, 'number' => 2, 'attendees' => [['name' => 'ج', 'party_id' => 999998]]]);

        app(PartyMerger::class)->merge($keep, [$other->id]);

        $this->assertModelMissing($other);
        $this->assertSame(3, Party::query()->where('parent_id', $keep->id)->count());
        $this->assertSame(1, DB::table('matter_party')->where('matter_id', $matter->id)->where('party_id', $keep->id)->count());
        $this->assertSame($keep->id, (int) $minutes->fresh()->attendees[0]['party_id']);
        $this->assertSame(999999, (int) $minutes->fresh()->attendees[1]['party_id']);
        $this->assertSame(999998, (int) $untouched->fresh()->attendees[0]['party_id']);
        $this->assertNotNull(RequestMemo::remember('party-merger.references', fn () => null), 'The tables pointing at a party are kept for the rest of the request.');
        $contacts->each(fn (Party $c) => $this->assertSame($keep->id, (int) $c->fresh()->parent_id));
    }

    public function test_the_contact_map_saves_an_entity_once_with_all_its_cards(): void
    {
        $cards = collect(range(1, 8))->map(fn (int $i): array => [
            'entity' => 'بنك الاختبار', 'entity_en' => 'Test Bank', 'name' => "موظف {$i}", 'name_en' => "Officer {$i}",
            'title' => 'مدير', 'kind' => 'bank', 'city' => 'دبي', 'phones' => ["04 000 00{$i}"], 'emails' => ["o{$i}@bank.test"],
        ])->all();

        $sql = $this->queries(fn () => app(ContactMap::class)->import($cards));

        $entityUpdates = collect($sql)->filter(fn (string $q): bool => str_starts_with(strtolower($q), 'update "parties"'))->count();
        $this->assertLessThanOrEqual(1, $entityUpdates, 'The entity is written once with every card\'s phones and emails, not again for each card.');

        $entity = Party::query()->whereNull('parent_id')->where('name', 'بنك الاختبار')->sole();
        $this->assertCount(8, $entity->email);
        $this->assertSame(8, Party::query()->where('parent_id', $entity->id)->count());
        $this->assertSame(['o3@bank.test'], Party::query()->where('parent_id', $entity->id)->where('name', 'موظف 3')->sole()->email);

        // Again: nothing doubled, the contacts read once for the entity (not one query a card).
        $again = $this->queries(fn () => $this->assertSame(['entities' => 0, 'contacts' => 0], app(ContactMap::class)->import($cards)));
        $contactReads = collect($again)->filter(fn (string $q): bool => str_contains($q, 'where "parent_id" = ?'))->count();
        $this->assertLessThanOrEqual(1, $contactReads);
        $this->assertSame(8, Party::query()->where('parent_id', $entity->id)->count());
    }

    public function test_a_merge_reads_its_parties_in_one_query_not_one_each(): void
    {
        $keep = Party::factory()->create(['name' => 'دار الاختبار', 'email' => [], 'phone' => []]);
        $others = Party::factory()->count(4)->create(['name' => 'دار الاختبار ذ.م.م', 'email' => [], 'phone' => []]);

        $sql = $this->queries(fn () => app(PartyDuplicates::class)->merge($keep->id, [$keep->id, ...$others->modelKeys()]));

        $this->assertSame(0, collect($sql)->filter(fn (string $q): bool => str_contains($q, 'from "parties" where "parties"."id" = ? limit 1'))->count());
        $this->assertSame(1, Party::query()->where('name', 'like', 'دار الاختبار%')->count());
    }

    public function test_the_distance_between_names_is_counted_by_letter_as_before(): void
    {
        $slow = new \ReflectionMethod(PartyNames::class, 'slowDistance');

        foreach ([['محمد احمد', 'محمود احمد'], ['النور للتجاره', 'النورر للتجاره'], ['abc', 'abd'], ['', 'شركه'], ['عبدالله', 'عبدالله'], ['ثقه', 'ثقة']] as [$a, $b]) {
            $this->assertSame($slow->invoke(null, mb_str_split($a), mb_str_split($b)), PartyNames::distance($a, $b), "{$a} / {$b}");
        }
        $this->assertSame(1, PartyNames::distance('محمد', 'محمود'));
        $this->assertTrue(PartyNames::close('النور للتجاره', 'النورر للتجاره'));
    }
}
