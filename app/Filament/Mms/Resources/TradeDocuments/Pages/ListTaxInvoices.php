<?php

namespace App\Filament\Mms\Resources\TradeDocuments\Pages;

use App\Enums\LetterTemplateCategories;
use App\Enums\TradeDocumentKind;
use App\Filament\Mms\Resources\Companies\CompanyResource;
use App\Filament\Mms\Resources\MoneyEntries\ReceiptResource;
use App\Filament\Mms\Resources\Parties\PartyResource;
use App\Filament\Mms\Resources\TradeDocuments\TaxInvoiceResource;
use App\Filament\Support\BookActions;
use App\Filament\Support\BookDesignAction;
use App\Filament\Support\EntryTable;
use App\Models\Company;
use App\Models\Party;
use App\Models\TradeDocument;
use App\Services\Accounting\EInvoice;
use App\Support\EInvoiceParty;
use Filament\Actions\Action;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Illuminate\Support\Collection;

class ListTaxInvoices extends ListTradeDocuments
{
    protected static string $resource = TaxInvoiceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ...parent::getHeaderActions(),
            BookActions::new('new_receipt', __('Record a receipt'), 'heroicon-o-banknotes', ReceiptResource::class),
            BookActions::more([
                BookDesignAction::make(LetterTemplateCategories::TAX_INVOICE, LetterTemplateCategories::CREDIT_NOTE)->label(__('Invoice templates')),
                $this->eInvoiceAction(),
            ]),
        ];
    }

    /** What is still to be filled in before invoices go electronic, side by side: the companies', the customers'. */
    public function eInvoiceAction(): Action
    {
        return Action::make('e_invoice_check')
            ->label(__('Ready for electronic invoicing?'))
            ->icon('heroicon-o-clipboard-document-check')
            ->color('gray')
            ->modalDescription(__('An office below AED 50 million a year chooses an accredited provider by 31 March 2027 and issues electronic invoices from 1 July 2027.'))
            ->schema(fn (): array => [
                $this->missing('companies', __('Companies'), $this->companies(), __('Every company has what it needs.')),
                $this->missing('customers', __('Customers invoiced in the last twelve months'), $this->customers(), __('Every customer has what is needed.')),
            ])
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->modalWidth('5xl');
    }

    /** @param Collection<int, array{name: string, missing: string, url: string|null}> $rows */
    private function missing(string $name, string $heading, Collection $rows, string $none): Section
    {
        return Section::make($heading)->schema([
            EntryTable::make($name, [
                TextEntry::make('name')->label(__('Name'))->url(fn (TextEntry $component): ?string => EntryTable::row($component)['url'] ?? null),
                TextEntry::make('missing')->label(__('Missing')),
            ])->state($rows->all())->placeholder($none),
        ]);
    }

    /** @return Collection<int, array{name: string, missing: string, url: string|null}> */
    private function companies(): Collection
    {
        return Company::query()->whereNotNull('books_start_on')->orderBy('name')->get()
            ->map(fn (Company $company): array => [
                'name' => $company->displayName(),
                'missing' => implode(' ', app(EInvoice::class)->sellerProblems(EInvoiceParty::ofCompany($company))),
                'url' => CompanyResource::canEdit($company) ? CompanyResource::getUrl('edit', ['record' => $company]) : null,
            ])->where('missing', '!=', '')->values();
    }

    /** @return Collection<int, array{name: string, missing: string, url: string|null}> */
    private function customers(): Collection
    {
        return Party::query()
            ->whereIn('id', TradeDocument::query()->posted()->where('kind', TradeDocumentKind::INVOICE->value)->where('date', '>=', now()->subYear()->toDateString())->select('party_id'))
            ->orderBy('name')->get()
            ->map(fn (Party $party): array => [
                'name' => $party->name,
                'missing' => implode(' ', app(EInvoice::class)->buyerProblems(EInvoiceParty::ofParty($party))),
                'url' => PartyResource::canEdit($party) ? PartyResource::getUrl('edit', ['record' => $party]) : null,
            ])->where('missing', '!=', '')->values();
    }
}
