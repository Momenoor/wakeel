<?php

namespace App\Filament\Mms\Resources\MatterRequests\Schemas;

use App\Models\Attachment;
use App\Models\MatterRequest;
use App\Services\MMS\Requests\RequestHistory;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Illuminate\Support\Collection;

/**
 * A request's history as a table — submitted, changes requested, resubmitted, approved — each step with who,
 * when and what they wrote (RequestHistory). On the request's page and under each request on its matter.
 */
class RequestHistoryEntry
{
    public static function make(string $name = 'history'): RepeatableEntry
    {
        $item = fn (TextEntry $component, string $key): mixed => data_get($component->getContainer()->getConstantState(), $key);

        return RepeatableEntry::make($name)
            ->label(__('History'))
            ->state(fn (MatterRequest $record): array => RequestHistory::for($record))
            // Room for the step's badge and the date on one line; the note takes the rest.
            ->table([
                TableColumn::make(__('Step'))->width('8rem'),
                TableColumn::make(__('By'))->width('9rem'),
                TableColumn::make(__('Date'))->width('11rem'),
                TableColumn::make(__('Note')),
            ])
            // Below a wide screen the table's rows stack, each value under its own name: the same names as the
            // table's headings, in the reader's language (not "Label", "By", "At", "Comment").
            ->schema([
                TextEntry::make('label')
                    ->label(__('Step'))
                    ->badge()
                    ->color(fn (TextEntry $component): string => $item($component, 'color'))
                    ->icon(fn (TextEntry $component): string => $item($component, 'icon')),
                TextEntry::make('by')->label(__('By'))->placeholder('—'),
                TextEntry::make('at')->label(__('Date'))->dateTime()->placeholder('—'),
                TextEntry::make('comment')->label(__('Note'))->placeholder('—')->wrap(),
            ])
            ->columnSpanFull();
    }

    /**
     * The request's files, each knowing its request (no query a file) — for stage(): $record->attachments each with
     * its owner set.
     *
     * @return Collection<int, Attachment>
     */
    public static function files(MatterRequest $request): Collection
    {
        return $request->attachments->each(fn (Attachment $file) => $file->setRelation('attachable', $request))->values();
    }

    /** The step of the request a file was added at (RequestHistory::stageOf()), as a badge. Its rows from files(). */
    public static function stage(string $name = 'stage'): TextEntry
    {
        $stage = fn (Attachment $record): ?array => $record->attachable instanceof MatterRequest ? RequestHistory::stageOf($record->attachable, $record) : null;

        return TextEntry::make($name)
            ->label(__('Stage'))
            ->state(fn (Attachment $record): ?string => $stage($record)['label'] ?? null)
            ->badge()
            ->color(fn (Attachment $record): string => $stage($record)['color'] ?? 'gray')
            ->icon(fn (Attachment $record): ?string => $stage($record)['icon'] ?? null)
            ->placeholder('—');
    }
}
