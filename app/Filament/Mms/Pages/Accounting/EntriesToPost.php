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

/** Accounting → To post: drafts of invoices, bills and receipts, and the payments and vouchers approved. */
class EntriesToPost extends Page implements HasTable
{
    use ListsPendingEntries;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-book-open';

    protected static ?string $cluster = Approvals::class;

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'entries-to-post';

    public static function getNavigationLabel(): string
    {
        return __('To post');
    }

    public function getTitle(): string
    {
        return __('Transactions waiting to be posted');
    }

    protected static function permissions(): array
    {
        return ['Post:TradeDocument', 'Post:MoneyEntry', 'Post:JournalVoucher'];
    }

    protected static function pending(): Builder
    {
        return PendingEntries::toPost(auth()->user());
    }

    public function table(Table $table): Table
    {
        $post = fn (Collection $entries): array => app(PendingEntries::class)->post($entries, auth()->user());
        $about = __('Each is numbered by its date and enters the books. After that it cannot be changed: an invoice is only reduced by a credit note, the others are cancelled or reversed.');

        return $this->pendingTable($table, toPost: true)
            ->recordActions([
                Action::make('post')
                    ->label(__('Post'))
                    ->icon('heroicon-o-book-open')
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalDescription($about)
                    ->databaseTransaction(false)
                    ->action(fn (PendingEntry $record) => $this->told($post(collect([$record])), __('Posted.'))),
                $this->returnAction(),
            ])
            ->toolbarActions([
                $this->bulk('post_selected', __('Post the selected'), 'heroicon-o-book-open', 'success', $about, __('Posted.'), $post),
            ])
            ->emptyStateHeading(__('Nothing is waiting to be posted'))
            ->emptyStateDescription(__('Drafts of invoices, bills and receipts come here, and payments and journal vouchers once they are approved.'));
    }
}
