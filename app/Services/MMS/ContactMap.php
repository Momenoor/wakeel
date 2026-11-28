<?php

namespace App\Services\MMS;

use App\Models\Party;
use App\Support\PartyNames;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The shared contact map (Contact_Map.pdf: courts and judicial departments, banks, government bodies and companies)
 * as parties: each body an external entity, the people and offices on its cards its contacts — parties of their own
 * under it (parent_id), external entities too, each with its position there (title). Picked as a letter's
 * recipient or copied in on its email (LettersRelationManager, EmailSendFields::ccEntity()).
 *
 * The list itself is not in the code (people's phones and emails): a JSON file of its cards — each
 * {entity, entity_en?, name?, name_en?, title?, kind?, city?, phones[], emails[]} (each name in Arabic and English), a card with no name the entity's own — uploaded on the
 * Parties page ("Import contact map") or given to `php artisan parties:import-contact-map {path}`.
 *
 * An entity carries all its cards' phones and emails, its contacts' included; a contact, its own.
 *
 * Run again it adds nothing twice: an entity is found by its name (a party there already of that name, of whatever
 * role, is made an external entity too), a contact by its name under its entity; their phones and emails take any
 * new ones.
 */
class ContactMap
{
    /** @var array<int, Party> the parties changed and not saved yet, each saved once, at the end of import() */
    private array $changed = [];

    /** @var array<int, Collection<int, Party>> an entity's contacts, read once (by the entity's id) */
    private array $contacts = [];

    /** @var array<int, Party> each party read, once: the same row never two models (by id) */
    private array $read = [];

    /**
     * @return array{entities: int, contacts: int} how many were made new
     */
    public function importFile(string $path): array
    {
        $records = json_decode((string) @file_get_contents($path), true);

        if (! is_array($records) || ! array_is_list($records)) {
            throw new RuntimeException(__('That file is not a contact map: a JSON list of cards was expected.'));
        }

        return $this->import($records);
    }

    /**
     * @param  list<array<string, mixed>>  $records
     * @return array{entities: int, contacts: int} how many were made new
     */
    public function import(array $records): array
    {
        $made = ['entities' => 0, 'contacts' => 0];

        // Quietly: no activity row and no English name asked of Claude for each of hundreds ("Translate names
        // now" does them when wanted).
        DB::transaction(function () use ($records, &$made): void {
            Party::withoutEvents(function () use ($records, &$made): void {
                $entities = [];
                $this->changed = $this->contacts = $this->read = [];

                foreach ($records as $record) {
                    $name = trim((string) ($record['entity'] ?? ''));

                    if ($name === '') {
                        continue;
                    }

                    $entity = $entities[$name] ??= $this->entity($name, $this->english($record['entity_en'] ?? null), $made);
                    $this->fill($entity, $record['kind'] ?? null, $record['city'] ?? null, $record['title'] ?? null);

                    $contact = trim((string) ($record['name'] ?? ''));
                    $target = $contact === '' ? $entity : $this->contact($entity, $contact, $this->english($record['name_en'] ?? null), $made);

                    if ($target !== $entity) {
                        $this->fill($target, $record['kind'] ?? null, $record['city'] ?? null, $record['title'] ?? null);
                    }

                    $this->addDetails($target, (array) ($record['phones'] ?? []), (array) ($record['emails'] ?? []));

                    // The entity has all of them too: its full information on its own page, a contact's as well.
                    if ($target !== $entity) {
                        $this->addDetails($entity, (array) ($record['phones'] ?? []), (array) ($record['emails'] ?? []));
                    }
                }

                // Each saved once, with all its cards' details: not again for every card of its (an entity has dozens).
                foreach ($this->changed as $party) {
                    if (! $party->exists || $party->isDirty()) {
                        $party->save();
                    }
                }
                $this->changed = $this->contacts = $this->read = [];
            });
        });

        return $made;
    }

    private function english(mixed $name): ?string
    {
        return trim((string) $name) ?: null;
    }

    /**
     * The entity of that name: the party there already by its name in either language (made an external entity,
     * and named in both), else a new one.
     */
    private function entity(string $name, ?string $english, array &$made): Party
    {
        $party = $this->named(Party::query()->whereNull('parent_id'), $name, $english);
        $party = $party === null ? null : ($this->read[(int) $party->getKey()] ??= $party);

        if (! $party) {
            $made['entities']++;

            return $this->create($name, $english, null);
        }

        $this->makeExternal($party);
        $this->rename($party, $name, $english);

        return $party;
    }

    private function contact(Party $entity, string $name, ?string $english, array &$made): Party
    {
        $party = $this->namedContact($entity, $name, $english);

        if ($party) {
            $this->makeExternal($party);
            $this->rename($party, $name, $english);

            return $party;
        }

        $made['contacts']++;

        return $this->create($name, $english, $entity->getKey());
    }

    /**
     * The party of that name, or of its English name (as an earlier import named an English one: "ADCB").
     *
     * @param  Builder<Party>  $query
     */
    private function named(Builder $query, string $name, ?string $english): ?Party
    {
        return $query
            ->where(fn (Builder $q) => $q->whereIn('name_key', array_filter([PartyNames::key($name), PartyNames::key($english)]))->when($english, fn (Builder $q) => $q->orWhere('name_en', $english)))
            ->orderByRaw('case when name_key = ? then 0 else 1 end', [PartyNames::key($name)])
            ->orderBy('id')
            ->first();
    }

    /**
     * The entity's contact of that name, as named() finds a party: from its contacts read once (one query an
     * entity, not one a card), the new ones of this import among them.
     */
    private function namedContact(Party $entity, string $name, ?string $english): ?Party
    {
        $contacts = $this->contacts[(int) $entity->getKey()] ??= $entity->wasRecentlyCreated
            ? collect()
            : Party::query()->where('parent_id', $entity->getKey())->orderBy('id')->get()->map(fn (Party $p): Party => $this->read[(int) $p->getKey()] ??= $p);
        $key = PartyNames::key($name);
        $keys = array_filter([$key, PartyNames::key($english)]);

        return $contacts
            ->filter(fn (Party $p): bool => in_array((string) $p->name_key, $keys, true)
                || ($english !== null && mb_strtolower((string) $p->name_en) === mb_strtolower($english)))
            ->sortBy(fn (Party $p): array => [$p->name_key === $key ? 0 : 1, $p->getKey() ?? PHP_INT_MAX])
            ->first();
    }

    /** Named in both: its name in the map's (Arabic) where it had the English one, its English name where it had none. */
    private function rename(Party $party, string $name, ?string $english): void
    {
        if ($english !== null && PartyNames::key($party->name) === PartyNames::key($english) && $name !== $english) {
            $party->name = $name;
        }

        if ($english !== null && blank($party->name_en)) {
            $party->name_en = $english;
        }

        if ($party->isDirty()) {
            $party->save();
        }
    }

    private function create(string $name, ?string $english, ?int $parentId): Party
    {
        $party = new Party(['name' => $name, 'name_en' => $english, 'parent_id' => $parentId]);
        $party->role = [['role' => 'external']];
        $party->phone = [];
        $party->email = [];

        // An entity at once (its contacts are under its id); a contact with the rest, at the end.
        if ($parentId === null) {
            $party->save();
            $this->read[(int) $party->getKey()] = $party;
        } else {
            $this->contacts[$parentId] ??= collect();
            $this->contacts[$parentId]->push($party);
        }
        $this->changed[spl_object_id($party)] = $party;

        return $party;
    }

    /** Its roles as stored, with "external" among them. */
    private function makeExternal(Party $party): void
    {
        $roles = json_decode((string) $party->getRawOriginal('role'), true);
        $roles = is_array($roles) && ! isset($roles['role']) ? $roles : [];

        if (collect($roles)->contains(fn ($r): bool => ($r['role'] ?? null) === 'external')) {
            return;
        }

        $party->role = [...$roles, ['role' => 'external']];
        $this->changed[spl_object_id($party)] = $party;
    }

    /** What it is, where, and its title there: each only where it has none yet. */
    private function fill(Party $party, ?string $kind, ?string $city, ?string $title): void
    {
        $party->entity_kind = $party->parent_id === null ? ($party->entity_kind ?: $kind) : $party->entity_kind;
        $party->address = filled($party->address) ? $party->address : ($city ?: null);

        if ($party->parent_id !== null && filled($title) && blank($party->title)) {
            $party->title = $title;
        }

        if ($party->isDirty()) {
            $this->changed[spl_object_id($party)] = $party;
        }
    }

    /**
     * @param  list<string>  $phones
     * @param  list<string>  $emails
     */
    private function addDetails(Party $party, array $phones, array $emails): void
    {
        $merge = fn (array $have, array $new, bool $caseless): array => collect([...$have, ...$new])
            ->map(fn ($v): string => trim((string) $v))
            ->filter()
            ->unique(fn (string $v): string => $caseless ? mb_strtolower($v) : $v)
            ->values()->all();

        $party->phone = $merge(array_values(array_filter((array) $party->phone)), $phones, false);
        $party->email = $merge(array_values(array_filter((array) $party->email)), $emails, true);

        if ($party->isDirty()) {
            $this->changed[spl_object_id($party)] = $party;
        }
    }
}
