<?php

namespace App\Filament\Mms\Resources\Matters\Pages;

use App\Enums\AttachmentCategory;
use App\Enums\MatterCollectionStatus;
use App\Enums\MatterLevel;
use App\Filament\Mms\Actions\Calendar\CreateSingleCalendarEventAction;
use App\Filament\Mms\Actions\Calendar\SyncToOutlookAction;
use App\Filament\Mms\Resources\CalendarEvents\Schemas\CalendarEventForm;
use App\Filament\Mms\Resources\Matters\MatterResource;
use App\Filament\Support\AttachmentFields;
use App\Filament\Support\CustomFieldInput;
use App\Models\Matter;
use App\Models\MatterFieldDefinition;
use App\Services\MMS\MatterContactsExport;
use App\Support\MatterEvents;
use App\Support\RequestMemo;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Section;
use Filament\Support\Colors\Color;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\On;

class ViewMatter extends ViewRecord
{
    protected static string $resource = MatterResource::class;

    /**
     * The requests' attachments and requesters loaded with the matter: each
     * request on the page fetched its own otherwise.
     */
    protected function resolveRecord(int|string $key): Model
    {
        return parent::resolveRecord($key)->loadMissing(self::EAGER);
    }

    private const EAGER = ['requests.attachments', 'requests.requestBy', 'fees.ownedAttachments', 'fees.allocations.ownedAttachments', 'fees.creditNotes.ownedAttachments', 'expenses.ownedAttachments', 'marketingCommissions.party', 'marketingCommissions.calculation'];

    /**
     * And again before each render: an action's refresh() reads the fees and requests again without what
     * they had loaded — each fee, payment and request then fetched its own files (ten a fee tab).
     */
    public function rendering(): void
    {
        $this->record->loadMissing(self::EAGER);
        // What the page's sections read once a draw (MatterInfolist): as things are now, not as they were a draw ago.
        RequestMemo::forget('matter-page:');
    }

    /**
     * Something done in one of its tables (letters, minutes, progress,
     * OneDrive): the matter read again — the tabs' counts and the sections
     * as they now are.
     */
    #[On(MatterEvents::CHANGED)]
    public function matterChanged(): void
    {
        $this->record = $this->resolveRecord($this->record->getKey());

        // Its sections built anew from it — their badges (the tabs' counts)
        // were built from the matter as it was.
        $this->cachedSchemas = [];
    }

    /**
     * Something done on the page itself — a fee, a collection, a request, a note, its header's actions: its
     * tabs that are components of their own (emails, progress, history …) drawn again as well.
     */
    protected function afterActionCalled(Action $action): void
    {
        parent::afterActionCalled($action);

        // Deleted for good, the page holds no matter any more (the parent emptied it): nothing to draw again.
        if ($this->record?->exists) {
            $this->dispatch(MatterEvents::CHANGED);
        }
    }

    /**
     * Letters show in their own tab of the page (MatterInfolist), not as a
     * table under it.
     */
    public function getRelationManagers(): array
    {
        return [];
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateSingleCalendarEventAction::make('createCalendarEvent')
                ->label(__('Create Calendar Event'))
                ->icon('heroicon-o-calendar-days')
                ->color('gray')
                ->visible(fn () => auth()->user()->can('CreateSingle:CalendarEvent'))
                ->fillForm(fn (Matter $record): array => CalendarEventForm::forMatter($record)),
            SyncToOutlookAction::make(),
            // Everyone dealt with on it, and how to reach them.
            Action::make('exportContacts')
                ->label(__('Export contacts'))
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->action(fn (Matter $record) => MatterContactsExport::download($record)),
            MatterResource::duplicateAction(),
            Action::make('initial_report')
                ->label(__('Initial Report'))
                ->color(fn ($record) => $record->initial_report_at === null ? 'warning' : Color::Stone)
                ->visible(fn ($record) => auth()->user()->can('initialReport', $record))
                ->disabled(fn ($record) => $record->initial_report_at !== null)
                ->label(fn ($record) => $record->initial_report_at ? __('Initial Report Submitted') : __('Submit Initial Report'))
                ->schema([
                    AttachmentFields::upload('screen_shot')
                        ->label(__('Screenshot'))
                        ->multiple(false)
                        ->acceptedFileTypes(['image/*', 'application/pdf']),
                    DatePicker::make('date')
                        ->label(__('Date'))
                        ->visible(auth()->user()->can('UpdateInitialReportDate:Matter')),
                ])
                ->requiresConfirmation()
                // Outside the panel's transaction: its file goes to storage (Azure) — see initialReportSubmit().
                ->databaseTransaction(false)
                ->action(fn ($record, array $data) => $this->initialReportSubmit($record, $data)),

            Action::make('final_report')
                ->label(fn ($record) => $record->final_report_at ? __('Final Report Submitted') : __('Submit Final Report'))
                ->color(fn ($record) => $record->final_report_at === null ? 'success' : Color::Stone)
                ->visible(fn ($record) => auth()->user()->can('finalReport', $record))
                ->disabled(fn ($record) => $record->final_report_at !== null || $record->final_report_memo_date == null)
                ->tooltip(fn ($record) => $record->final_report_memo_date == null ? __('Final Report must be approved first.') : null)
                ->schema([
                    DatePicker::make('date')
                        ->label(__('Date'))
                        ->visible(auth()->user()->can('UpdateFinalReportDate:Matter')),
                ])
                ->requiresConfirmation()
                ->action(fn ($record, array $data) => $this->finalReportSubmit($record, $data)),

            Action::make('clone')
                ->label(__('Supplementary Matter'))
                ->color('info')
                ->visible(fn ($record) => auth()->user()->can('replicate', $record))
                ->schema(fn ($record) => [
                    Section::make(__('Supplementary Matter Details'))
                        ->columns(2)
                        ->schema([
                            TextInput::make('number')
                                ->label(__('Number'))
                                ->default($record->number),
                            TextInput::make('year')
                                ->label(__('Year'))
                                ->default($record->year),
                            DatePicker::make('received_at')
                                ->label(__('Received Date'))
                                ->default(now()),
                            DatePicker::make('distributed_at')
                                ->label(__('Distributed Date'))
                                ->default(now()),
                            DatePicker::make('next_session_date')
                                ->label(__('Next Session Date'))
                                ->default(now()->addDays(7)),
                            Select::make('level')
                                ->label(__('Level'))
                                ->options(MatterLevel::class)
                                ->default($record->level)
                                ->required(),
                            // Its type's phases: the one after the parent's, to start from.
                            Select::make('phase')
                                ->label(__('Phase'))
                                ->options($record->type?->phaseOptions($record->phase) ?? [])
                                ->default($record->type?->nextPhase($record->phase))
                                ->visible((bool) $record->type?->has_phases)
                                ->required(),
                        ]),
                    // The custom fields marked to be asked for here (on the matter type): filled for the
                    // new matter, starting from the parent's value; the others keep the parent's.
                    ...(($fields = $this->supplementaryFields($record))->isEmpty() ? [] : [
                        Section::make(__('Custom fields'))
                            ->columns(2)
                            ->schema($fields->map(fn (MatterFieldDefinition $field) => CustomFieldInput::make($field, 'custom_fields.'.$field->label)
                                ->default($field->optionKey(($record->custom_fields ?? [])[$field->label] ?? null)))->all()),
                    ]),
                ])
                ->action(fn ($record, $data) => $this->cloneMatter($record, $data)),
            EditAction::make(),
            DeleteAction::make(),
            ForceDeleteAction::make()
                ->visible(fn ($record) => $record->trashed()),
            RestoreAction::make()
                ->visible(fn ($record) => $record->trashed()),
        ];
    }

    /**
     * The custom fields of the matter's type that are asked for when a supplementary
     * matter is added from it.
     *
     * @return Collection<int, MatterFieldDefinition>
     */
    private function supplementaryFields($record): Collection
    {
        return $record->type
            ? $record->type->fieldDefinitions()->where('show_in_supplementary', true)->orderBy('label')->get()
            : new Collection;
    }

    private function cloneMatter($record, $data): void
    {
        DB::transaction(callback: function () use ($record, $data) {
            // ── 1. Clone the matter itself ────────────────────────────────
            $newMatter = $record->replicate();

            // Clear all dates except received_date
            $newMatter->distributed_at = $data['distributed_at'];
            $newMatter->next_session_date = $data['next_session_date'];
            $newMatter->initial_report_at = null;
            $newMatter->final_report_at = null;
            $newMatter->received_at = $data['received_at'];
            $newMatter->number = $data['number'];
            $newMatter->year = $data['year'];
            $newMatter->level = $data['level'];
            $newMatter->phase = $data['phase'] ?? $newMatter->phase;

            // What was filled in for the fields asked for here replaces the parent's value; no other field changes.
            $asked = $this->supplementaryFields($record)->pluck('label')->all();
            $custom = (array) ($newMatter->custom_fields ?? []);
            foreach ((array) ($data['custom_fields'] ?? []) as $label => $value) {
                if (in_array($label, $asked, true)) {
                    $custom[$label] = $value;
                }
            }
            $newMatter->custom_fields = $custom;

            // Reset status fields
            $newMatter->collection_status = MatterCollectionStatus::NO_FEES;
            $newMatter->parent_id = $record->id;

            $newMatter->save();

            // ── 2. Clone main parties (plaintiffs / defendants etc.) ───────
            $mainParties = $record->mainPartiesOnly()
                ->with('representatives')
                ->get();

            foreach ($mainParties as $mp) {
                $newMp = $mp->replicate();
                $newMp->matter_id = $newMatter->id;
                $newMp->save();

                // Clone representatives for this party
                foreach ($mp->representatives as $rep) {
                    $newRep = $rep->replicate();
                    $newRep->matter_id = $newMatter->id;
                    $newRep->parent_id = $newMp->id;
                    $newRep->save();
                }
            }

            // ── 3. Clone experts ──────────────────────────────────────────
            $experts = $record->expertsOnly()->get();

            foreach ($experts as $expert) {
                $newExpert = $expert->replicate();
                $newExpert->matter_id = $newMatter->id;
                $newExpert->save();
            }

            // ── 4. Fees are intentionally NOT cloned ──────────────────────

            Notification::make()
                ->success()
                ->title(__('Supplementary Matter cloned successfully'))
                ->body(__('Redirecting to the new matter...'))
                ->send();

            // Redirect to the new matter's view page
            $this->redirect(
                MatterResource::getUrl('view', ['record' => $newMatter->id])
            );
        });
    }

    private function finalReportSubmit($record, array $data): void
    {
        if (! $record->initial_report_at) {
            $record->initial_report_at = $data['date'] ?? now();
        }
        $record->final_report_at = $data['date'] ?? now();
        $record->saveQuietly();
    }

    private function initialReportSubmit($record, array $data): void
    {
        // The file first, the date after: a file that cannot be kept leaves the report as not submitted.
        AttachmentFields::attach($record, [$data['screen_shot']], AttachmentCategory::REPORT, description: __('Initial Report'));

        $record->initial_report_at = $data['date'] ?? now();
        $record->save();

        Notification::make('Initial Report Submitted')
            ->title(__('Initial Report Submitted'))
            ->success()
            ->send();
    }
}
