<?php

namespace App\Filament\Mms\Resources\Matters\Pages;

use App\Events\MinutesLiveUpdated;
use App\Filament\Mms\Resources\Matters\MatterResource;
use App\Filament\Mms\Resources\Matters\Schemas\MinutesRecordForm;
use App\Filament\Schemas\Components\WizardWithSave;
use App\Filament\Support\OwnWindow;
use App\Models\Matter;
use App\Models\MatterMinutes;
use App\Services\MMS\Letters\MinutesLiveFiles;
use App\Services\MMS\Letters\MinutesService;
use App\Services\MMS\MatterOneDriveFolders;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\On;

/**
 * Recording a meeting, as a page in three steps (MinutesRecordForm):
 * attendees and opening, questions and answers, other items and closing.
 * Saved as it's typed for the live view (autosaveMinutes), and on Save —
 * when the attendees' ID numbers, phones and emails are kept on their
 * parties too. A file from the matter's OneDrive folders — its folder as
 * a file manager (MatterOneDriveFiles) — is shown over the minutes on
 * every live view from here (MinutesLiveFiles), and hidden.
 */
class RecordMinutes extends Page
{
    use InteractsWithRecord;

    protected static string $resource = MatterResource::class;

    public int $minutesId;

    /** Read once a request — the title, the header actions, the form and the save each ask for it. */
    private ?MatterMinutes $loadedMinutes = null;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public function mount(int|string $record, int|string $minutes): void
    {
        $this->record = $this->resolveRecord($record);

        abort_unless(auth()->user()?->can('update', $this->getRecord()), 403);

        $found = $this->getRecord()->minutes()->whereKey($minutes)->firstOrFail();
        $this->minutesId = $found->getKey();

        // Finalised: reopened first, from the minutes tab.
        if ($found->isFinal()) {
            Notification::make()->warning()->title(__('These minutes are finalised — reopen them to change them.'))->send();
            $this->redirect($this->backUrl());

            return;
        }

        $this->form->fill(MinutesRecordForm::fill($found));
    }

    public function minutes(): MatterMinutes
    {
        return $this->loadedMinutes ??= MatterMinutes::with('template')->findOrFail($this->minutesId);
    }

    public function getTitle(): string
    {
        /** @var Matter $matter */
        $matter = $this->getRecord();

        return __('Minutes (:number)', ['number' => $this->minutes()->number]).' — '.$matter->number.'/'.$matter->year;
    }

    public function getBreadcrumbs(): array
    {
        return [
            MatterResource::getUrl() => MatterResource::getPluralModelLabel(),
            $this->backUrl() => $this->getRecord()->number.'/'.$this->getRecord()->year,
            __('Record the meeting'),
        ];
    }

    public function form(Schema $schema): Schema
    {
        $minutes = $this->minutes();

        return $schema
            ->statePath('data')
            ->components([
                // Saved as it's typed, for the live view the attendees watch.
                View::make('filament.mms.minutes.live-bar')->viewData(['url' => route('minutes.live', $minutes), 'window' => OwnWindow::onclick('minutes-live-'.$minutes->getKey()), 'preview' => MinutesLiveUpdated::broadcasting()]),
                // Save beside Next: what's typed kept without going on.
                WizardWithSave::make(MinutesRecordForm::steps($minutes))
                    ->skippable()
                    ->persistStepInQueryString()
                    ->submitAction(new HtmlString(Blade::render(
                        '<x-filament::button wire:click="saveAndClose" icon="heroicon-o-check-circle">{{ $label }}</x-filament::button>',
                        ['label' => __('Save and close')],
                    ))),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedSchema::make('form')]);
    }

    protected function getHeaderActions(): array
    {
        return [
            // Into the meeting being recorded: its own link (Teams), when it has one.
            Action::make('join')
                ->label(__('Join the meeting'))
                ->icon('heroicon-o-video-camera')
                ->color('success')
                ->visible(fn (): bool => $this->minutes()->joinUrl() !== null)
                ->url(fn (): ?string => $this->minutes()->joinUrl(), shouldOpenInNewTab: true),
            // The matter's folder in OneDrive as a file manager: a file shown over the minutes on every live
            // view the attendees watch, until hidden (MatterOneDriveFiles, picking for these minutes).
            Action::make('showFile')
                ->label(__('Show a file on the live view'))
                ->icon('heroicon-o-document-magnifying-glass')
                ->visible(fn (): bool => MatterOneDriveFolders::readyFor($this->getRecord(), auth()->user())->isNotEmpty())
                ->modalHeading(__('Show a file on the live view'))
                ->modalDescription(__('The matter\'s folder in OneDrive: open its folders, and "Show on the live view" puts a file over the minutes on every live view the attendees watch, until it is hidden.'))
                ->modalWidth('6xl')
                ->modalContent(fn () => view('filament.mms.minutes.pick-live-file', ['matter' => $this->getRecord(), 'minutesId' => $this->minutesId]))
                ->modalSubmitAction(false)
                ->modalCancelActionLabel(__('Close')),
            Action::make('hideFile')
                ->label(__('Hide the file'))
                ->icon('heroicon-o-eye-slash')
                ->color('gray')
                ->visible(fn (): bool => MinutesLiveFiles::shown($this->minutes()) !== null)
                ->action(function (): void {
                    MinutesLiveFiles::hide($this->minutes());
                    $this->loadedMinutes = null;
                    Notification::make()->success()->title(__('The live view shows the minutes again'))->send();
                }),
            Action::make('save')
                ->label(__('Save'))
                ->icon('heroicon-o-check')
                ->keyBindings(['mod+s'])
                ->action(fn () => $this->save()),
            Action::make('back')
                ->label(__('Back to the minutes'))
                ->icon('heroicon-o-arrow-uturn-left')
                ->color('gray')
                ->url(fn (): string => $this->backUrl()),
        ];
    }

    /**
     * Saves what's on every step and stays on the page.
     */
    public function save(): void
    {
        $minutes = $this->minutes();

        if ($minutes->isFinal()) {
            Notification::make()->warning()->title(__('These minutes are finalised — reopen them to change them.'))->send();

            return;
        }

        MinutesService::saveRecorded($minutes, $this->form->getState());
        // As saved, read once; what follows writes through this very instance.
        $minutes->refresh();
        // Not while typing (autosave): only names saved become parties.
        MinutesService::registerAttendees($minutes);
        MinutesService::rememberContactDetails($minutes);

        // The parties found or added, on the lines (in the order saved).
        $saved = array_values($minutes->attendees ?? []);
        foreach (array_keys((array) ($this->data['attendees'] ?? [])) as $i => $key) {
            if (filled($saved[$i]['party_id'] ?? null) && is_array($this->data['attendees'][$key])) {
                $this->data['attendees'][$key]['party_id'] = $saved[$i]['party_id'];
            }
        }

        Notification::make()->success()->title(__('Minutes (:number) saved', ['number' => $minutes->number]))->send();
    }

    public function saveAndClose(): void
    {
        $this->save();

        $this->redirect($this->backUrl());
    }

    /**
     * What's being typed, saved for the live view — every few seconds,
     * without redrawing the page (nothing typed is disturbed).
     */
    public function autosaveMinutes(): void
    {
        $this->skipRender();

        $minutes = $this->minutes();

        if ($minutes->isFinal() || ! auth()->user()?->can('update', $this->getRecord())) {
            return;
        }

        MinutesService::saveRecorded($minutes, (array) $this->data);
    }

    /**
     * What's being typed, on the live view at once (a moment after a key is
     * pressed) — not saved: the autosave writes it a second or two later.
     * Only with Pusher (or Reverb): without, the viewers ask every five
     * seconds for what was saved.
     */
    public function previewMinutes(): void
    {
        $this->skipRender();

        $minutes = $this->minutes();

        if (! MinutesLiveUpdated::broadcasting() || $minutes->isFinal() || ! auth()->user()?->can('update', $this->getRecord())) {
            return;
        }

        MinutesService::previewRecorded($minutes, (array) $this->data);
    }

    /** The file manager in Show a file on the live view showed one: closed, and Hide the file offered. */
    #[On('live-file-shown')]
    public function liveFileShown(): void
    {
        $this->loadedMinutes = null;
        $this->unmountAction();
    }

    /** The matter, on its minutes tab. */
    private function backUrl(): string
    {
        // The tab by its key in the address (MatterInfolist's tabs): the old ?relation= opened the first tab.
        return MatterResource::getUrl('view', ['record' => $this->getRecord(), 'tab' => 'minutes']);
    }
}
