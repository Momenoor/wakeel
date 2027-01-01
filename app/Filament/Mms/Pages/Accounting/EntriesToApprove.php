<?php

namespace App\Filament\Mms\Pages\Accounting;

use App\Filament\Mms\Clusters\Accounting\Approvals;
use App\Filament\Mms\Concerns\ListsPendingEntries;
use App\Models\PendingEntry;
use App\Services\Accounting\PendingEntries;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Accounting → To approve: the payments and journal vouchers sent for approval. */
class EntriesToApprove extends Page implements HasTable
{
    use ListsPendingEntries;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-check-badge';

    protected static ?string $cluster = Approvals::class;

    protected static ?int $navigationSort = 1;

    protected static ?string $slug = 'entries-to-approve';

    public static function getNavigationLabel(): string
    {
        return __('To approve');
    }

    public function getTitle(): string
    {
        return __('Transactions waiting for approval');
    }

    protected static function permissions(): array
    {
        return ['Approve:MoneyEntry', 'Approve:JournalVoucher'];
    }

    protected static function pending(): Builder
    {
        return PendingEntries::toApprove(auth()->user());
    }

    public function table(Table $table): Table
    {
        $approve = fn (Collection $entries): array => app(PendingEntries::class)->approve($entries, auth()->user());

        return $this->pendingTable($table, toPost: false)
            ->recordActions([
                Action::make('approve')
                    ->label(__('Approve'))
                    ->icon('heroicon-o-check-badge')
                    ->color('success')
                    ->requiresConfirmation()
                    ->databaseTransaction(false)
                    ->action(fn (PendingEntry $record) => $this->told($approve(collect([$record])), __('Approved.'))),
                $this->returnAction(),
            ])
            ->toolbarActions([
                $this->bulk('approve_selected', __('Approve the selected'), 'heroicon-o-check-badge', 'success', __('What you prepared yourself is approved by someone else, and stays in the list. Once approved, they wait to be posted.'), __('Approved.'), $approve),
                $this->bulk('return_selected', __('Return the selected to draft'), 'heroicon-o-arrow-uturn-left', 'gray', __('They go back to who prepared them, to be corrected and sent again.'), __('Returned to draft.'), fn (Collection $entries): array => app(PendingEntries::class)->returnToDraft($entries, auth()->user())),
            ])
            ->emptyStateHeading(__('Nothing is waiting for your approval'))
            ->emptyStateDescription(__('Payments and journal vouchers come here once they are sent for approval.'));
    }
}
