<?php

namespace App\Services\MMS\Letters;

use App\Events\MinutesLiveUpdated;
use App\Filament\Mms\Resources\Matters\Schemas\MinutesRecordForm;
use App\Jobs\SaveMinutesToOneDrive;
use App\Models\Letterhead;
use App\Models\LetterTemplate;
use App\Models\Matter;
use App\Models\MatterMinutes;
use App\Models\MatterParty;
use App\Models\Party;
use App\Services\MMS\MatterOneDriveFolders;
use App\Services\MMS\MatterProgressRecorder;
use App\Services\Placeholders\MatterPlaceholders;
use App\Support\Documents;
use App\Support\EditorFonts;
use App\Support\FileName;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A meeting's minutes, as a document: its template filled with the matter,
 * the meeting (its date, day, time and link), who attended and the
 * questions and answers — on the letterhead, as PDF or Word, like a
 * letter. Finalised, its wording is kept and its PDF filed with the
 * matter's attachments.
 */
class MinutesService
{
    /** How an external expert's assistant attends: with the external expert ("represents" their party). */
    public const EXTERNAL_ASSISTANT = 'external_assistant';

    /**
     * @param  bool  $live  for the live view: the questions and comments switched off there left out
     */
    public static function composer(MatterMinutes $minutes, bool $live = false): LetterComposer
    {
        $minutes->loadMissing(['template', 'matter', 'letterhead']);

        // The wording kept when it was finalised; until then, the template's.
        $template = ($minutes->template ?? new LetterTemplate(['locale' => 'ar']))->replicate();
        if ($minutes->isFinal() && filled($minutes->body)) {
            $template->body = (string) $minutes->body;
        }

        $arabic = ($template->locale ?: 'ar') !== 'en';

        return new LetterComposer(
            $template,
            $minutes->matter,
            [
                ...($minutes->inputs ?? []),
                LetterComposer::MEETING_START => $minutes->meeting_at?->format('Y-m-d H:i'),
                LetterComposer::MEETING_LINK => $minutes->meeting_link,
                LetterComposer::MINUTES => [
                    'number' => $minutes->number,
                    'attendees' => $minutes->attendees ?? [],
                    'items' => $live
                        ? array_values(array_filter((array) ($minutes->items ?? []), fn ($item) => ! is_array($item) || ($item['live'] ?? true) !== false))
                        : ($minutes->items ?? []),
                    'opening' => self::opening($minutes),
                    'closing' => self::closing($minutes),
                    'ended_at' => $minutes->ended_at?->format('Y-m-d H:i'),
                ],
            ],
            [],
            $arabic ? 'محضر رقم ('.$minutes->number.')' : 'Minutes No. '.$minutes->number,
            $minutes->meeting_at ?? $minutes->created_at ?? now(),
            $minutes->letterhead ?? $template->letterhead ?? Letterhead::default(),
        );
    }

    /**
     * The opening paragraph as written while recording — until then, the
     * template's.
     */
    public static function opening(MatterMinutes $minutes): string
    {
        return (string) ($minutes->opening ?? $minutes->template?->minutes_opening);
    }

    /**
     * The closing paragraph as written while recording — until then, the
     * template's.
     */
    public static function closing(MatterMinutes $minutes): string
    {
        return (string) ($minutes->closing ?? $minutes->template?->minutes_closing);
    }

    /**
     * What was recorded at the meeting, kept: the meeting's time and link,
     * who attended, the questions and answers, the template's own fields.
     * Also while typing (the live view's autosave): nothing is required.
     *
     * @param  array<string, mixed>  $data
     */
    public static function saveRecorded(MatterMinutes $minutes, array $data): void
    {
        $minutes->update(self::recordedAttributes($minutes, $data));
    }

    /**
     * What saveRecorded() writes, from what's on the Record the meeting page.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function recordedAttributes(MatterMinutes $minutes, array $data): array
    {
        return [
            // The meeting picked from the calendar (one of the matter's); a form without the field leaves it as it was.
            'calendar_event_id' => array_key_exists('calendar_event_id', $data)
                ? MinutesRecordForm::meetingOf($minutes->matter, $data['calendar_event_id'])?->getKey()
                : $minutes->calendar_event_id,
            'meeting_at' => filled($data['meeting_at'] ?? null) ? Carbon::parse($data['meeting_at']) : $minutes->meeting_at,
            'meeting_link' => $data['meeting_link'] ?? null,
            'attendees' => array_values(array_map(fn (array $a): array => [
                'present' => (bool) ($a['present'] ?? false),
                'title' => $a['title'] ?? null,
                'name' => (string) ($a['name'] ?? ''),
                'capacity' => $a['capacity'] ?? null,
                'id_number' => $a['id_number'] ?? null,
                'phone' => $a['phone'] ?? null,
                'email' => filled($a['email'] ?? null) ? trim((string) $a['email']) : null,
                'party_id' => filled($a['party_id'] ?? null) ? (int) $a['party_id'] : null,
                // The main party they stand for, and how (lawyer, employee …).
                // Never themselves.
                'represents' => filled($a['represents'] ?? null) && (int) $a['represents'] !== (int) ($a['party_id'] ?? 0) ? (int) $a['represents'] : null,
                'as' => filled($a['as'] ?? null) ? (string) $a['as'] : null,
            ], array_filter((array) ($data['attendees'] ?? []), 'is_array'))),
            'items' => array_values(array_map(fn (array $item): array => [
                'type' => ($item['type'] ?? 'question') === 'comment' ? 'comment' : 'question',
                'text' => trim((string) ($item['text'] ?? '')),
                // Shown in the live view the attendees watch (the PDF has them all).
                'live' => (bool) ($item['live'] ?? true),
                'answer' => ($item['type'] ?? 'question') === 'comment' ? null : (filled($item['answer'] ?? null) ? trim((string) $item['answer']) : null),
            ], array_filter((array) ($data['items'] ?? []), 'is_array'))),
            'inputs' => (array) ($data['inputs'] ?? $minutes->inputs ?? []),
            'opening' => array_key_exists('opening', $data) ? (string) $data['opening'] : $minutes->opening,
            'closing' => array_key_exists('closing', $data) ? (string) $data['closing'] : $minutes->closing,
        ];
    }

    /** Seconds an unsaved draft is shown on the live view: the autosave is meant to have caught up long before. */
    public const DRAFT_SECONDS = 120;

    /**
     * What's being typed, on the live view at once — before the autosave
     * writes it (every two seconds): the text as it would be, kept apart
     * (the file cache, not the database) for the viewers to ask for, and
     * the viewers told over Pusher. A save of the minutes, from anywhere,
     * clears it (MatterMinutes): from then the saved text is the newest.
     *
     * @param  array<string, mixed>  $data
     */
    public static function previewRecorded(MatterMinutes $minutes, array $data): void
    {
        $draft = (clone $minutes)->fill(self::recordedAttributes($minutes, $data));

        self::drafts()->put(self::draftKey($minutes), self::liveHtml($draft), self::DRAFT_SECONDS);
        MinutesLiveUpdated::announce((int) $minutes->getKey());
    }

    /** What the live view shows: what's being typed if not saved yet, else what was saved. */
    public static function liveFeedHtml(MatterMinutes $minutes): string
    {
        $draft = $minutes->isFinal() ? null : self::drafts()->get(self::draftKey($minutes));

        return is_string($draft) ? $draft : self::liveHtml($minutes);
    }

    public static function forgetDraft(MatterMinutes $minutes): void
    {
        self::drafts()->forget(self::draftKey($minutes));
    }

    /** On the server's own disk (cache.minutes_live_drafts): a draft every few keystrokes is not a write to the database. */
    private static function drafts(): Repository
    {
        return Cache::store(config('cache.minutes_live_drafts', 'file'));
    }

    private static function draftKey(MatterMinutes $minutes): string
    {
        return 'minutes-live-draft.'.$minutes->getKey();
    }

    /**
     * The minutes as they read now, for the live view shown to the
     * attendees: the same text as the PDF — its sizes, fonts and pictures —
     * without the signature and stamp (files on the server, not for the
     * screen): a saved signature block keeps its room and its lines.
     */
    public static function liveHtml(MatterMinutes $minutes): string
    {
        $composer = self::composer($minutes, true);
        $rtl = $composer->isArabic();
        $html = collect(SignatureLayouts::split($composer->bodyHtml()))
            ->map(fn (string|array $part): string => is_string($part) ? $part : SignatureLayouts::browserHtml($part, $rtl))
            ->implode('');

        // Pictures in the text itself (data:) and those added to the template in the editor; no other file of the server's.
        $html = preg_replace('~<img\b(?![^>]*\ssrc="(?:data:|(?:https?://[^/"]+)?/storage/editor-images/))[^>]*>~i', '', $html) ?? '';

        // Each line in the font the PDF writes it in.
        return EditorFonts::withLetterFallback($html);
    }

    /**
     * The letterhead the live view draws the minutes on: its pages, margins,
     * background and placed elements (see LetterPdf::liveLayout()).
     *
     * @return array<string, mixed>
     */
    public static function liveLayout(MatterMinutes $minutes): array
    {
        return (new LetterPdf(self::composer($minutes)))->liveLayout();
    }

    /**
     * The layout's own fingerprint: the live view is sent it again only when it changed.
     *
     * @param  array<string, mixed>  $layout
     */
    public static function layoutVersion(array $layout): string
    {
        return md5(serialize($layout));
    }

    /**
     * Who may attend: the matter's parties and their representatives, each
     * not yet marked present, with the phone and ID number known for them.
     *
     * @return list<array{present: bool, title: string, name: string, capacity: ?string, id_number: ?string, phone: ?string, party_id: ?int}>
     */
    public static function attendeeCandidates(MatterMinutes $minutes): array
    {
        $arabic = self::arabic($minutes);
        $candidates = LetterComposer::candidates($minutes->matter, $arabic);
        $lines = collect($candidates)
            ->map(fn (array $c): array => [
                'name' => $c['name'],
                'capacity' => $c['role'],
                'party_id' => $c['party_id'],
                // A representative stands for their party; a party for itself.
                'represents' => filled($c['of'] ?? null) && filled($candidates[$c['of']]['party_id'] ?? null) ? (int) $candidates[$c['of']]['party_id'] : null,
                'as' => filled($c['of'] ?? null) ? 'agent' : null,
            ])
            ->values()
            ->concat(self::expertLines($minutes));
        $parties = Party::query()->whereIn('id', $lines->pluck('party_id')->filter())->get()->keyBy('id');

        return $lines
            ->map(fn (array $c): array => [
                'present' => false,
                'title' => self::isCompany((string) $c['name']) ? ($arabic ? 'السادة/' : 'Messrs.') : ($arabic ? 'الأستاذ/' : 'Mr.'),
                'name' => $c['name'],
                'capacity' => $c['capacity'],
                'id_number' => $parties->get($c['party_id'])?->extra['id_number'] ?? null,
                'phone' => $parties->get($c['party_id'])?->latestPhone(),
                'email' => $parties->get($c['party_id'])?->latestEmail(),
                'party_id' => $c['party_id'],
                'represents' => $c['represents'],
                'as' => $c['as'],
            ])
            ->values()
            ->all();
    }

    /**
     * The matter's external experts, each followed by the external assistants assisting them (linked on the
     * matter's experts), then any assistant of none: attendee lines, the assistant with their expert.
     *
     * @return Collection<int, array{name: string, capacity: string, party_id: int, represents: ?int, as: ?string}>
     */
    private static function expertLines(MatterMinutes $minutes): Collection
    {
        $arabic = self::arabic($minutes);
        $experts = self::expertRows($minutes->matter, 'external');
        $assistants = self::expertRows($minutes->matter, 'external-assistant');
        $expertIds = $experts->pluck('party_id')->map(fn ($id): int => (int) $id)->all();
        $assistantLine = fn (MatterParty $mp): array => [
            'name' => (string) $mp->party->nameIn($arabic),
            'capacity' => (string) (self::capacityFor($minutes, $mp->assists_party_id, self::EXTERNAL_ASSISTANT) ?? self::expertCapacity('external-assistant', $arabic)),
            'party_id' => (int) $mp->party_id,
            'represents' => in_array((int) $mp->assists_party_id, $expertIds, true) ? (int) $mp->assists_party_id : null,
            'as' => self::EXTERNAL_ASSISTANT,
        ];

        return $experts
            ->flatMap(fn (MatterParty $expert): array => [
                [
                    'name' => (string) $expert->party->nameIn($arabic),
                    'capacity' => self::expertCapacity('external', $arabic),
                    'party_id' => (int) $expert->party_id,
                    'represents' => null,
                    'as' => null,
                ],
                ...$assistants->filter(fn (MatterParty $mp): bool => (int) $mp->assists_party_id === (int) $expert->party_id)->map($assistantLine)->values()->all(),
            ])
            ->concat($assistants->reject(fn (MatterParty $mp): bool => in_array((int) $mp->assists_party_id, $expertIds, true))->map($assistantLine))
            ->values();
    }

    /**
     * The matter's experts of one type (external, external-assistant), each party once.
     *
     * @return Collection<int, MatterParty>
     */
    private static function expertRows(?Matter $matter, string $type): Collection
    {
        if (! $matter) {
            return collect();
        }

        $matter->loadMissing('matterParties.party');

        return $matter->matterParties
            ->filter(fn (MatterParty $mp): bool => empty($mp->parent_id) && $mp->role === 'expert' && $mp->type === $type && $mp->party !== null)
            ->unique('party_id')
            ->values()
            ->toBase();
    }

    /** "الخبير الخارجي", "مساعد الخبير الخارجي" — an external expert's, or their assistant's, capacity. */
    public static function expertCapacity(string $type, bool $arabic): string
    {
        return $type === 'external'
            ? ($arabic ? 'الخبير الخارجي' : 'External expert')
            : ($arabic ? 'مساعد الخبير الخارجي' : "External expert's assistant");
    }

    /**
     * Whom an external assistant can attend with: the matter's external experts — party id =>
     * "الأستاذ/ name - الخبير الخارجي".
     *
     * @return array<int, string>
     */
    public static function externalExperts(MatterMinutes $minutes): array
    {
        $arabic = self::arabic($minutes);

        return self::expertRows($minutes->matter, 'external')
            ->mapWithKeys(fn (MatterParty $mp): array => [(int) $mp->party_id => self::standsForLabel($minutes, [
                'name' => (string) $mp->party->nameIn($arabic),
                'role' => self::expertCapacity('external', $arabic),
            ])])
            ->all();
    }

    /** Whether this party is one of the matter's external experts. */
    public static function isExternalExpert(MatterMinutes $minutes, mixed $partyId): bool
    {
        return filled($partyId) && array_key_exists((int) $partyId, self::externalExperts($minutes));
    }

    /** How one who stands for this party attends unless said otherwise: with an external expert, their assistant; else their agent. */
    public static function defaultAs(MatterMinutes $minutes, mixed $represents): ?string
    {
        if (blank($represents)) {
            return null;
        }

        return self::isExternalExpert($minutes, $represents) ? self::EXTERNAL_ASSISTANT : 'agent';
    }

    /**
     * Whom a meeting not yet recorded starts with: the previous meeting's
     * attendees (the same ones present, standing for the same parties),
     * their phone and email as known now — then any of the matter's parties
     * since added. The first meeting: the parties (attendeeCandidates).
     *
     * @return list<array<string, mixed>>
     */
    public static function startingAttendees(MatterMinutes $minutes): array
    {
        $candidates = self::attendeeCandidates($minutes);

        $previous = MatterMinutes::query()
            ->where('matter_id', $minutes->matter_id)
            ->whereKeyNot($minutes->getKey())
            ->where('id', '<', $minutes->getKey())
            ->whereNotNull('attendees')
            ->latest('id')
            ->get()
            ->first(fn (MatterMinutes $m): bool => collect($m->attendees)->contains(fn ($a) => is_array($a) && filled($a['name'] ?? null)));

        if (! $previous) {
            return $candidates;
        }

        $attendees = collect($previous->attendees)->filter(fn ($a) => is_array($a) && filled($a['name'] ?? null))->values();
        $parties = Party::query()->whereIn('id', $attendees->pluck('party_id')->filter())->get()->keyBy('id');

        $attendees = $attendees->map(function (array $a) use ($parties): array {
            $party = filled($a['party_id'] ?? null) ? $parties->get((int) $a['party_id']) : null;

            return [
                'present' => (bool) ($a['present'] ?? false),
                'title' => $a['title'] ?? null,
                'name' => (string) $a['name'],
                'capacity' => $a['capacity'] ?? null,
                'id_number' => ($party?->extra['id_number'] ?? null) ?: ($a['id_number'] ?? null),
                'phone' => $party?->latestPhone() ?: ($a['phone'] ?? null),
                'email' => $party?->latestEmail() ?: ($a['email'] ?? null),
                'party_id' => $party?->getKey() ?? (filled($a['party_id'] ?? null) ? (int) $a['party_id'] : null),
                'represents' => $a['represents'] ?? null,
                'as' => $a['as'] ?? null,
            ];
        });

        $listed = $attendees->pluck('party_id')->filter()->map(fn ($id) => (int) $id)->all();
        $added = collect($candidates)->filter(fn (array $c): bool => blank($c['party_id']) || ! in_array((int) $c['party_id'], $listed, true));

        return $attendees->concat($added)->values()->all();
    }

    /**
     * Each attendee kept with the matter: one added by hand becomes a party
     * (the one of that name, else a new one of role "attendee", with the ID,
     * phone and email typed), and whoever isn't yet the matter's is linked
     * to it as an attendee — under the party they attended for. The party
     * is written back on the attendee, so it's found next time.
     */
    public static function registerAttendees(MatterMinutes $minutes): void
    {
        $matter = $minutes->matter;
        if (! $matter) {
            return;
        }

        $matter->loadMissing('matterParties.party');
        $rows = $matter->matterParties;
        $byName = $rows->pluck('party')->filter()->keyBy(fn (Party $party) => self::nameKey((string) $party->name));
        $changed = false;
        // The attendees' own parties, read at once.
        $known = Party::query()->whereKey(collect($minutes->attendees ?? [])->pluck('party_id')->filter()->all())->get()->keyBy('id');

        $attendees = collect($minutes->attendees ?? [])->map(function ($attendee) use ($matter, $known, &$rows, &$byName, &$changed) {
            if (! is_array($attendee) || blank($name = trim((string) ($attendee['name'] ?? '')))) {
                return $attendee;
            }

            $party = filled($attendee['party_id'] ?? null) ? $known->get((int) $attendee['party_id']) : null;
            // With one of the matter's external experts, as their assistant: an expert of the matter, of that type.
            $assists = ($attendee['as'] ?? null) === self::EXTERNAL_ASSISTANT && $rows->contains(fn (MatterParty $mp): bool => empty($mp->parent_id)
                && $mp->role === 'expert' && $mp->type === 'external' && (int) $mp->party_id === (int) ($attendee['represents'] ?? 0))
                ? (int) $attendee['represents'] : null;

            if (! $party) {
                $party = $byName->get(self::nameKey($name))
                    ?? Party::query()->where('name', $name)->oldest('id')->first()
                    ?? Party::create([
                        'name' => $name,
                        'role' => $assists ? ['role' => ['expert'], 'type' => ['external-assistant']] : ['role' => ['attendee']],
                        'extra' => filled($attendee['id_number'] ?? null) ? ['id_number' => trim((string) $attendee['id_number'])] : null,
                    ]);

                $attendee['party_id'] = $party->getKey();
                $byName->put(self::nameKey($name), $party);
                $changed = true;
            }

            if ($assists) {
                if ((int) $party->getKey() !== $assists) {
                    self::keepAsExternalAssistant($matter, $party, $assists, $rows);
                }

                return $attendee;
            }

            $represents = filled($attendee['represents'] ?? null) && (int) $attendee['represents'] !== (int) $party->getKey()
                ? (int) $attendee['represents'] : null;

            // Whom they came for, their party's parent — one of no one yet, and
            // no party, representative or expert in their own right (a lawyer
            // stands for many).
            if ($represents && blank($party->parent_id) && ! collect((array) ($party->role['role'] ?? []))->intersect(['party', 'representative', 'expert'])->isNotEmpty()) {
                $party->update(['parent_id' => $represents]);
            }

            $under = $represents
                ? $rows->first(fn (MatterParty $mp) => (int) $mp->party_id === $represents && $mp->role !== 'attendee')
                : null;
            $row = $rows->first(fn (MatterParty $mp) => (int) $mp->party_id === (int) $party->getKey());

            if (! $row) {
                $rows->push($matter->matterParties()->create([
                    'party_id' => $party->getKey(),
                    'role' => 'attendee',
                    'type' => 'attendee',
                    'parent_id' => $under?->getKey(),
                ])->setRelation('party', $party));
            } elseif ($row->role === 'attendee' && $under && (int) $row->parent_id !== (int) $under->getKey()) {
                // Kept under whom they now came for.
                $row->update(['parent_id' => $under->getKey()]);
            }

            return $attendee;
        });

        if ($changed) {
            $minutes->update(['attendees' => $attendees->values()->all()]);
        }
    }

    /**
     * An external expert's assistant who attended, kept on the matter as an expert of type external assistant
     * assisting them: their party an expert of that type too; their line as an attendee, if they had one,
     * becomes it. One assisting no one yet now assists this expert.
     *
     * @param  Collection<int, MatterParty>  $rows  the matter's rows, the one added pushed on
     */
    private static function keepAsExternalAssistant(Matter $matter, Party $party, int $expertId, Collection $rows): void
    {
        $role = (array) ($party->role ?? []);
        $roles = (array) ($role['role'] ?? []);
        $types = (array) ($role['type'] ?? []);
        if (! in_array('expert', $roles, true) || ! in_array('external-assistant', $types, true)) {
            $party->update(['role' => [
                ...$role,
                'role' => array_values(array_unique([...$roles, 'expert'])),
                'type' => array_values(array_unique([...$types, 'external-assistant'])),
            ]]);
        }

        $mine = $rows->filter(fn (MatterParty $mp): bool => (int) $mp->party_id === (int) $party->getKey());
        $row = $mine->first(fn (MatterParty $mp): bool => $mp->role === 'expert' && $mp->type === 'external-assistant')
            ?? $mine->first(fn (MatterParty $mp): bool => $mp->role === 'attendee');

        if (! $row) {
            $rows->push($matter->matterParties()->create([
                'party_id' => $party->getKey(),
                'role' => 'expert',
                'type' => 'external-assistant',
                'assists_party_id' => $expertId,
            ])->setRelation('party', $party));

            return;
        }

        if ($row->role === 'attendee') {
            $row->update(['role' => 'expert', 'type' => 'external-assistant', 'parent_id' => null, 'assists_party_id' => $expertId]);
        } elseif (blank($row->assists_party_id)) {
            $row->update(['assists_party_id' => $expertId]);
        }
    }

    /**
     * The assistants the minutes introduce ({{matter.assistants.introduction}}): the experts' own assistants on the
     * matter, and beside them the external experts' assistants ticked present on the minutes' attendees — picked
     * from the matter's or typed by hand, before the save keeps them on the matter — each once.
     *
     * @param  array<int, mixed>  $attendees
     * @return list<string>
     */
    public static function assistantNames(Matter $matter, array $attendees): array
    {
        $assistants = MatterPlaceholders::assistants($matter, ['assistant']);
        $known = $assistants->keys()->all();
        $names = $assistants->map(fn (string $name): string => self::nameKey($name))->all();

        // An external expert's assistant only when ticked present at the meeting.
        $lines = collect($attendees)->filter(fn ($a): bool => is_array($a) && ! empty($a['present'])
            && ($a['as'] ?? null) === self::EXTERNAL_ASSISTANT && filled(trim((string) ($a['name'] ?? ''))));
        $parties = Party::query()->whereKey($lines->pluck('party_id')->filter()->all())->get()->keyBy('id');

        foreach ($lines as $line) {
            $party = filled($line['party_id'] ?? null) ? $parties->get((int) $line['party_id']) : null;
            if ($party && in_array((int) $party->getKey(), $known, true)) {
                continue;
            }

            $name = (string) ($party?->legalName() ?: trim((string) $line['name']));
            if (in_array(self::nameKey($name), $names, true) || in_array(self::nameKey((string) $line['name']), $names, true)) {
                continue;
            }

            $assistants->push($name);
            $known[] = (int) $party?->getKey();
            $names[] = self::nameKey($name);
        }

        return $assistants->values()->all();
    }

    private static function arabic(MatterMinutes $minutes): bool
    {
        return (($minutes->template?->locale) ?: 'ar') !== 'en';
    }

    /**
     * Whom an attendee can stand for: the matter's main parties and their
     * representatives — party id => "السادة/ name - capacity" (المدعي,
     * وكيل المدعي …).
     *
     * @return array<int, string>
     */
    public static function mainParties(MatterMinutes $minutes): array
    {
        return collect(LetterComposer::candidates($minutes->matter, self::arabic($minutes)))
            ->filter(fn (array $c): bool => filled($c['party_id'] ?? null))
            ->unique('party_id')
            ->mapWithKeys(fn (array $c): array => [(int) $c['party_id'] => self::standsForLabel($minutes, $c)])
            ->all();
    }

    /**
     * "السادة/ مكتب محمد البنا للمحاماة - وكيل المدعي".
     *
     * @param  array<string, mixed>  $candidate
     */
    private static function standsForLabel(MatterMinutes $minutes, array $candidate): string
    {
        $arabic = self::arabic($minutes);
        $title = self::isCompany((string) $candidate['name']) ? ($arabic ? 'السادة/' : 'Messrs.') : ($arabic ? 'الأستاذ/' : 'Mr.');

        return trim($title.' '.$candidate['name'].(filled($candidate['role'] ?? null) ? ' - '.$candidate['role'] : ''));
    }

    /**
     * How an attendee stands for a main party: its agent or authorised by
     * it. The choices of minutes recorded before stay readable — `$current`
     * keeps the one a line has.
     *
     * @return array<string, string>
     */
    public static function attendeeRoles(?string $current = null): array
    {
        $roles = [
            'agent' => __('Agent for'),
            'authorized' => __('Authorized for'),
            self::EXTERNAL_ASSISTANT => __('External expert\'s assistant'),
        ];

        if (filled($current) && ! isset($roles[$current]) && isset(self::EARLIER_ROLES[$current])) {
            $roles[$current] = __(self::EARLIER_ROLES[$current]);
        }

        return $roles;
    }

    /** The choices before: still read on minutes recorded with them. */
    private const EARLIER_ROLES = [
        'present_for' => 'Attending for',
        'lawyer' => 'Lawyer',
        'legal_consultant' => 'Legal consultant',
        'employee' => 'Employee',
    ];

    /**
     * The capacity an attendee is listed under — whom they stand for, by
     * name and capacity: "وكيلاً عن (السادة/ المهاد للتجارة - المدعي)",
     * "مفوضاً عن (…)". Null when they stand for no one (their capacity
     * stays as typed).
     */
    public static function capacityFor(MatterMinutes $minutes, mixed $represents, ?string $as): ?string
    {
        if (blank($represents)) {
            return null;
        }

        $arabic = self::arabic($minutes);

        // With an external expert: their assistant — "مساعد الخبير الخارجي (الأستاذ/ …)".
        if (self::isExternalExpert($minutes, $represents) || $as === self::EXTERNAL_ASSISTANT) {
            $expert = self::expertRows($minutes->matter, 'external')->first(fn (MatterParty $mp): bool => (int) $mp->party_id === (int) $represents);
            $name = (string) $expert?->party->nameIn($arabic);
            $title = self::isCompany($name) ? ($arabic ? 'السادة/' : 'Messrs.') : ($arabic ? 'الأستاذ/' : 'Mr.');

            return self::expertCapacity('external-assistant', $arabic).($expert ? ' ('.$title.' '.$name.')' : '');
        }

        $candidate = collect(LetterComposer::candidates($minutes->matter, $arabic))
            ->first(fn (array $c): bool => (int) ($c['party_id'] ?? 0) === (int) $represents);

        $how = $arabic
            ? ['authorized' => 'مفوضاً عن', 'present_for' => 'حاضر عن', 'lawyer' => 'محامٍ عن', 'legal_consultant' => 'مستشار قانوني عن', 'employee' => 'موظف عن'][$as] ?? 'وكيلاً عن'
            : ['authorized' => 'Authorized for', 'present_for' => 'Attending for', 'lawyer' => 'Lawyer for', 'legal_consultant' => 'Legal consultant for', 'employee' => 'Employee for'][$as] ?? 'Agent for';

        return $candidate ? $how.' ('.self::standsForLabel($minutes, $candidate).')' : $how;
    }

    /**
     * A company, an office or an establishment — by its name — rather than
     * a person: addressed "السادة/".
     */
    public static function isCompany(string $name): bool
    {
        return (bool) preg_match(
            '/(^|[\s\-\(])(شركة|شركه|مؤسسة|مؤسسه|للمحاماة|مجموعة|مكتب|بنك|مصرف|ذ\.?\s?م\.?\s?م|ش\.?\s?م\.?\s?[عخ]|م\.?\s?م\.?\s?ح|المحدودة|القابضة|للتجارة|للمقاولات|لخدمات|LLC|L\.L\.C|FZE|FZCO|FZ-?LLC|Ltd|Limited|Company|Co\.|Inc\.?|Corp|Group|Bank|PJSC|P\.J\.S\.C|PSC|Est\.|Establishment|Trading)($|[\s\.\,\-\)])/iu',
            $name,
        );
    }

    /**
     * The ID numbers, phones and emails typed at the meeting, kept on the
     * parties for next time: the ID replaces the one known; a phone or email
     * becomes the party's latest (Party::addContact) — the attendee's own
     * party's, and the main party's they stand for. An attendee added by
     * hand counts when picked from the parties, or named as one of the
     * matter's.
     */
    public static function rememberContactDetails(MatterMinutes $minutes): void
    {
        $minutes->loadMissing('matter.matterParties.party');
        $byName = $minutes->matter?->matterParties
            ->pluck('party')->filter()
            ->keyBy(fn (Party $party) => self::nameKey((string) $party->name)) ?? collect();
        $parties = Party::query()->whereKey([
            ...collect($minutes->attendees ?? [])->pluck('party_id')->filter()->all(),
            ...$byName->map->getKey()->values()->all(),
        ])->get()->keyBy('id');

        foreach ($minutes->attendees ?? [] as $attendee) {
            if (! is_array($attendee)) {
                continue;
            }

            $id = trim((string) ($attendee['id_number'] ?? ''));
            $phone = trim((string) ($attendee['phone'] ?? ''));
            $email = trim((string) ($attendee['email'] ?? ''));
            if ($id === '' && $phone === '' && $email === '') {
                continue;
            }

            // One model a party, read once: two lines may be the same party, the second sees what the first wrote.
            $party = $parties->get((int) (filled($attendee['party_id'] ?? null)
                ? $attendee['party_id']
                : $byName->get(self::nameKey((string) ($attendee['name'] ?? '')))?->getKey()));

            if ($party) {
                if ($id !== '' && ($party->extra['id_number'] ?? null) !== $id) {
                    $party->update(['extra' => [...((array) ($party->extra ?? [])), 'id_number' => $id]]);
                }

                // Theirs only: not the main party they attended for, whose contacts (on the matter's
                // Contacts, on the send screen) are its own — an agent's number is not the company's.
                $party->addContact($phone, $email);
            }
        }
    }

    /** A name compared without its spacing or case. */
    private static function nameKey(string $name): string
    {
        return mb_strtolower(preg_replace('/\s+/u', ' ', trim($name)) ?? '');
    }

    /**
     * Final: its wording kept as it is now, the time the meeting ended
     * ({{minutes.end_time}}; now, unless given), and its PDF among the
     * matter's attachments (replacing the one of an earlier finalising).
     */
    public function finalise(MatterMinutes $minutes, ?int $userId = null, ?CarbonInterface $endedAt = null): MatterMinutes
    {
        return DB::transaction(function () use ($minutes, $userId, $endedAt) {
            $minutes->loadMissing(['template', 'matter']);
            $minutes->update([
                'ended_at' => $endedAt ?? now(),
                // Kept as they read now, as the wording is.
                'opening' => self::opening($minutes),
                'closing' => self::closing($minutes),
                'body' => SignatureLayouts::freeze(LetterComposer::normalizeMergeTags((string) ($minutes->body ?: $minutes->template?->body))),
                'status' => MatterMinutes::FINAL,
                'finalized_at' => now(),
            ]);

            self::rememberContactDetails($minutes);

            self::storePdf($minutes->fresh(), $userId);
            MatterProgressRecorder::meetingHeld($minutes, $userId);

            return $minutes->fresh();
        });
    }

    /**
     * Finalised minutes' PDF, made and kept with the matter's attachments in place of the one before (when
     * finalised, and again when made again from their template — DocumentRegenerator) — and, with OneDrive folders
     * on, put in the matter's minutes folder there too, once saved (SaveMinutesToOneDrive, on the queue).
     */
    public static function storePdf(MatterMinutes $minutes, ?int $userId = null): void
    {
        $pdf = (new LetterPdf(self::composer($minutes)))->render();
        $path = 'attachments/minutes/'.$minutes->matter_id.'/'.$minutes->number.'-'.Str::random(6).'.pdf';
        $disk = Documents::put($path, $pdf);

        $minutes->attachment?->delete();

        $attachment = $minutes->matter->attachments()->create([
            'user_id' => $userId,
            'type' => 'minutes',
            'path' => $path,
            'disk' => $disk,
            'name' => self::fileName($minutes).'.pdf',
            'size' => strlen($pdf),
            'extension' => 'pdf',
            'onedrive_status' => ($toOneDrive = MatterOneDriveFolders::enabled()) ? 'queued' : null,
        ]);

        $minutes->update(['attachment_id' => $attachment->getKey()]);

        if ($toOneDrive) {
            SaveMinutesToOneDrive::dispatch($attachment->getKey())->afterCommit();
        }
    }

    /**
     * "محضر 1 — 3153-2026 — 30-09-2026", safe as a file name.
     */
    public static function fileName(MatterMinutes $minutes): string
    {
        $name = trim(__('Minutes').' '.$minutes->number.' — '.str_replace('/', '-', (string) $minutes->matter?->reference)
            .($minutes->meeting_at ? ' — '.$minutes->meeting_at->format('d-m-Y') : ''));

        return FileName::safe($name, 'minutes');
    }
}
