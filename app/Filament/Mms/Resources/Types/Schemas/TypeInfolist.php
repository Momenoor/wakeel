<?php

namespace App\Filament\Mms\Resources\Types\Schemas;

use App\Enums\MatterDifficulty;
use App\Filament\Mms\Resources\Incentive\MatterTypeIncentiveConfigs\MatterTypeIncentiveConfigResource;
use App\Filament\Support\FolderSettingsLayout;
use App\Models\LetterTemplate;
use App\Models\Matter;
use App\Models\MatterTypeIncentiveConfig;
use App\Models\Type;
use App\Services\MMS\MatterOneDriveFolders;
use App\Services\MMS\PeriodicReports;
use App\Services\MMS\ReceivedEmailFiling;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\HtmlString;

/**
 * A matter type, all it governs in one place: its matters, how incentives
 * are calculated for them, what their sides are called, their OneDrive
 * folder structure, their own fields and the letter templates offered.
 */
class TypeInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                // Two columns, each its sections one under another.
                Grid::make(1)->columnSpan(1)->schema([
                    Section::make(__('General Information'))
                        ->icon(Heroicon::OutlinedInformationCircle)
                        ->columns(2)
                        ->components([
                            TextEntry::make('name')
                                ->label(__('Name'))
                                ->icon(Heroicon::OutlinedTag)
                                ->weight('bold')
                                ->columnSpanFull(),
                            IconEntry::make('active')->label(__('Active'))->boolean(),
                            IconEntry::make('allow_current_status_import')->label(__('Allow Current Status Import'))->boolean(),
                            IconEntry::make('exclude_from_incentive_count')->label(__('Exclude from Incentive Count'))->boolean(),
                            IconEntry::make('final_report_only')->label(__('Final report request only'))->boolean(),
                            TextEntry::make('matters_count')
                                ->counts('matters')
                                ->label(__('Total Matters'))
                                ->icon(Heroicon::OutlinedFolder)
                                ->numeric(),
                            // Still being worked on: no final report yet.
                            TextEntry::make('active_matters')
                                ->label(__('Active matters'))
                                ->state(fn (Type $record): int => $record->matters()->whereNull('final_report_at')->count())
                                ->icon(Heroicon::OutlinedBriefcase)
                                ->numeric(),
                            TextEntry::make('phases')
                                ->label(__('Phases'))
                                ->state(fn (Type $record): array => $record->phaseNames())
                                ->badge()
                                ->visible(fn (Type $record): bool => $record->phaseNames() !== [])
                                ->columnSpanFull(),
                            IconEntry::make('has_creditors')->label(__('Has creditors'))->boolean(),
                        ]),
                    Section::make(__('Party capacities'))
                        ->description(__('What each side is called in this type\'s matters — in letters, minutes and the matter page.'))
                        ->icon(Heroicon::OutlinedUsers)
                        ->columns(1)
                        ->components(collect(Type::SIDES)->map(fn (string $side) => TextEntry::make('capacity_'.$side)
                            ->label(Type::sideLabel(null, $side))
                            ->state(fn (Type $record): string => Type::sideLabel($record, $side))
                            // The type's own name, or the usual one.
                            ->helperText(fn (Type $record): ?string => $record->capacity($side) ? null : __('The usual name'))
                            ->weight(fn (Type $record): ?string => $record->capacity($side) ? 'bold' : null))
                            ->all()),
                    Section::make(__('OneDrive folder structure'))
                        ->description(__('The subfolders made in each of this type\'s matter folders in the assistants\' OneDrive.'))
                        ->icon(Heroicon::OutlinedFolderOpen)
                        ->components([
                            TextEntry::make('onedrive_source')
                                ->hiddenLabel()
                                ->state(fn (Type $record): string => filled($record->onedrive_subfolders) ? __('This type\'s own structure') : __('The default structure (Settings → OneDrive Folders)'))
                                ->badge()
                                ->color(fn (Type $record): string => filled($record->onedrive_subfolders) ? 'success' : 'gray'),
                            TextEntry::make('onedrive_structure')
                                ->hiddenLabel()
                                ->state(fn (Type $record): HtmlString => self::tree(MatterOneDriveFolders::subfolders($record)))
                                ->html(),
                            // Each phase with folders of its own: as made for a matter in it.
                            TextEntry::make('phase_structures')
                                ->label(__('Each phase\'s folders'))
                                ->state(fn (Type $record): HtmlString => new HtmlString(collect($record->phaseNames())
                                    ->filter(fn (string $phase): bool => $record->phaseFolders($phase) !== [])
                                    ->map(fn (string $phase): string => '<div class="font-semibold" dir="'.FolderSettingsLayout::dir().'">'.e($phase).'</div>'.self::tree(array_map(
                                        fn (string $line): string => str_replace(MatterOneDriveFolders::PHASE, $phase, $line),
                                        MatterOneDriveFolders::subfolders((new Matter(['phase' => $phase]))->setRelation('type', $record)),
                                    )))
                                    ->implode('<div class="h-3"></div>')))
                                ->html()
                                ->visible(fn (Type $record): bool => collect($record->phaseNames())->contains(fn (string $phase): bool => $record->phaseFolders($phase) !== [])),
                            // Where the emails that come in, the emails sent and the signed minutes are saved: its own, or the default.
                            ...collect([
                                ['onedrive_received_emails', __('Received emails folder structure'), fn () => MatterOneDriveFolders::receivedEmailsFolder() ?: __('Not saved in OneDrive')],
                                ['onedrive_received_plaintiff', __('Emails from the plaintiff side — folder'), fn () => ReceivedEmailFiling::folderTemplate(null, ReceivedEmailFiling::PLAINTIFF) ?: __('Not saved in OneDrive')],
                                ['onedrive_received_defendant', __('Emails from the defendant side — folder'), fn () => ReceivedEmailFiling::folderTemplate(null, ReceivedEmailFiling::DEFENDANT) ?: __('Not saved in OneDrive')],
                                ['received_name', __('Received emails — file name'), fn () => ReceivedEmailFiling::nameTemplate(null, ReceivedEmailFiling::GENERAL) ?: ReceivedEmailFiling::DEFAULT_NAME],
                                ['received_name_plaintiff', __('Emails from the plaintiff side — file name'), fn () => ReceivedEmailFiling::nameTemplate(null, ReceivedEmailFiling::PLAINTIFF) ?: ReceivedEmailFiling::DEFAULT_NAME],
                                ['received_name_defendant', __('Emails from the defendant side — file name'), fn () => ReceivedEmailFiling::nameTemplate(null, ReceivedEmailFiling::DEFENDANT) ?: ReceivedEmailFiling::DEFAULT_NAME],
                                ['onedrive_received_creditors', __('Emails from creditors — folder'), fn () => ReceivedEmailFiling::folderTemplate(null, ReceivedEmailFiling::CREDITOR) ?: __('Not saved in OneDrive')],
                                ['received_name_creditor', __('Emails from creditors — file name'), fn () => ReceivedEmailFiling::nameTemplate(null, ReceivedEmailFiling::CREDITOR) ?: ReceivedEmailFiling::DEFAULT_NAME],
                                ['onedrive_sent_emails', __('Sent emails folder'), fn () => MatterOneDriveFolders::sentEmailsFolder() ?: __('Not saved in OneDrive')],
                                ['onedrive_minutes', __('Minutes folder'), fn () => MatterOneDriveFolders::minutesFolder()],
                                ['onedrive_signed_minutes', __('Signed minutes folder'), fn () => MatterOneDriveFolders::signedMinutesFolder()],
                                ['onedrive_periodic_reports', __('Periodic report folder'), fn () => PeriodicReports::template()],
                            ])->map(fn (array $folder): TextEntry => TextEntry::make($folder[0])
                                ->label($folder[1])
                                ->state(fn (Type $record): string => filled($record->{$folder[0]}) ? $record->{$folder[0]} : (string) $folder[2]())
                                ->helperText(fn (Type $record): string => filled($record->{$folder[0]}) ? __('This type\'s own structure') : __('The default structure (Settings → OneDrive Folders)'))
                                ->extraAttributes(['dir' => FolderSettingsLayout::dir()]))->all(),
                        ]),
                ]),
                Grid::make(1)->columnSpan(1)->schema([
                    Section::make(__('Incentive Configuration'))
                        ->icon(Heroicon::OutlinedCalculator)
                        ->columns(2)
                        ->components([
                            TextEntry::make('incentive_trigger_type')
                                ->label(__('Incentive Trigger Type'))
                                ->badge()
                                ->formatStateUsing(fn ($state) => match ($state) {
                                    'final_report_date' => __('Matter Final Reported'),
                                    'fees_registered_date' => __('Fee Registered'),
                                    default => $state ? __($state) : '-',
                                }),
                            TextEntry::make('incentiveConfig.name')
                                ->label(__('Incentive Configuration'))
                                ->placeholder(__('None'))
                                ->url(fn (Type $record): ?string => $record->incentiveConfig ? MatterTypeIncentiveConfigResource::getUrl('view', ['record' => $record->incentiveConfig]) : null)
                                ->color('primary'),
                            TextEntry::make('incentiveConfig.calculation_type')
                                ->label(__('Calculation Type'))
                                ->badge()
                                ->placeholder('—')
                                ->formatStateUsing(fn (?string $state): string => MatterTypeIncentiveConfig::calculationTypes()[$state] ?? (string) $state),
                            TextEntry::make('incentiveConfig.fixed_percentage')
                                ->label(__('Fixed Percentage (%)'))
                                ->suffix('%')
                                ->visible(fn (Type $record): bool => $record->incentiveConfig?->calculation_type === 'fixed'),
                            TextEntry::make('incentiveConfig.assistant_rate')
                                ->label(__('Assistant Rate (%)'))
                                ->suffix('%')
                                ->placeholder('—'),
                            RepeatableEntry::make('incentiveConfig.tiers')
                                ->label(__('Tiers'))
                                ->visible(fn (Type $record): bool => (bool) $record->incentiveConfig?->tiers()->exists())
                                ->table([
                                    RepeatableEntry\TableColumn::make(__('Difficulty')),
                                    RepeatableEntry\TableColumn::make(__('Days From')),
                                    RepeatableEntry\TableColumn::make(__('Days To')),
                                    RepeatableEntry\TableColumn::make(__('Percentage')),
                                ])
                                // Stacked on a phone, each value under its heading's name.
                                ->schema([
                                    TextEntry::make('difficulty')
                                        ->label(__('Difficulty'))
                                        ->formatStateUsing(fn ($state): string => $state instanceof MatterDifficulty ? (string) $state->getLabel() : (MatterDifficulty::tryFrom((string) $state)?->getLabel() ?? (string) $state)),
                                    TextEntry::make('days_from')->label(__('Days From')),
                                    TextEntry::make('days_to')->label(__('Days To'))->placeholder('∞'),
                                    TextEntry::make('percentage')->label(__('Percentage'))->suffix('%'),
                                ])
                                ->columnSpanFull(),
                        ]),
                    Section::make(__('Letter templates'))
                        ->description(__('The letter templates offered for this type\'s matters.'))
                        ->icon(Heroicon::OutlinedDocumentText)
                        ->components([
                            // Those linked to this type, then the general ones (linked to no type).
                            TextEntry::make('letter_templates_own')
                                ->label(__('For this type'))
                                ->state(fn (Type $record): string => $record->offeredLetterTemplates->where('is_active', true)->pluck('name')->implode('، ') ?: __('None')),
                            TextEntry::make('letter_templates_excluded')
                                ->label(__('Left out for this type'))
                                ->state(fn (Type $record): string => $record->excludedLetterTemplates->where('is_active', true)->pluck('name')->implode('، ') ?: __('None')),
                            TextEntry::make('letter_templates_general')
                                ->label(__('General (for every type)'))
                                // For no type in particular: every type, or every type except others.
                                ->state(fn (Type $record): string => LetterTemplate::query()->where('is_active', true)->offeredForType($record->getKey())->whereDoesntHave('types', fn ($t) => $t->whereKey($record->getKey())->where('letter_template_type.excluded', false))->orderBy('name')->pluck('name')->implode('، ') ?: __('None')),
                        ]),
                    Section::make(__('Custom fields'))
                        ->description(__('The fields this type\'s matters have besides the usual ones.'))
                        ->icon(Heroicon::OutlinedRectangleStack)
                        ->components([
                            TextEntry::make('custom_fields')
                                ->hiddenLabel()
                                ->state(fn (Type $record): HtmlString|string => $record->fieldDefinitions->isEmpty()
                                    ? __('None')
                                    : new HtmlString('<ul style="list-style: disc; padding-inline-start: 1.25rem;">'.$record->fieldDefinitions
                                        ->map(fn ($field): string => '<li>'.e($field->label).' <span style="opacity: .65;">('.e(__(ucfirst((string) $field->type))).($field->required ? ' · '.e(__('Required')) : '').')</span></li>')
                                        ->implode('').'</ul>'))
                                ->html(),
                        ]),
                ]),
                Section::make(__('Timestamps'))
                    ->icon(Heroicon::OutlinedClock)
                    ->columns(2)
                    ->columnSpanFull()
                    ->collapsed()
                    ->components([
                        TextEntry::make('created_at')->label(__('Created'))->dateTime()->placeholder('-')->icon(Heroicon::OutlinedCalendar),
                        TextEntry::make('updated_at')->label(__('Updated'))->dateTime()->placeholder('-')->icon(Heroicon::OutlinedCalendar),
                    ]),
            ]);
    }

    /**
     * The subfolders as the tree they make: "02 المستندات/من المدعي" under
     * "02 المستندات".
     *
     * @param  list<string>  $lines
     */
    private static function tree(array $lines): HtmlString
    {
        if ($lines === []) {
            return new HtmlString(e(__('No subfolders — the matter folder alone.')));
        }

        // Each folder once, at its depth — "a/b" shows a, then b under it.
        $shown = [];
        $html = '';

        foreach ($lines as $line) {
            $segments = array_values(array_filter(array_map('trim', explode('/', $line)), 'filled'));

            foreach ($segments as $depth => $segment) {
                $path = implode('/', array_slice($segments, 0, $depth + 1));

                if (! isset($shown[$path])) {
                    $shown[$path] = true;
                    $html .= '<div dir="'.FolderSettingsLayout::dir().'" style="padding-inline-start: '.($depth * 1.5).'rem;">📁 '.e($segment).'</div>';
                }
            }
        }

        return new HtmlString($html);
    }
}
