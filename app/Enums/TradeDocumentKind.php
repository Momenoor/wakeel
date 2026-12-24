<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/** What was sold or bought, on paper: an invoice or a bill, and the note that reduces one. */
enum TradeDocumentKind: string implements HasColor, HasLabel
{
    case INVOICE = 'invoice';
    case CREDIT_NOTE = 'credit_note';
    case BILL = 'bill';
    case SUPPLIER_CREDIT = 'supplier_credit';

    public function getLabel(): ?string
    {
        return match ($this) {
            self::INVOICE => __('Tax invoice'),
            self::CREDIT_NOTE => __('Tax credit note'),
            self::BILL => __('Supplier bill'),
            self::SUPPLIER_CREDIT => __('Supplier credit note'),
        };
    }

    public function getColor(): string|array|null
    {
        return $this->reduces() ? 'warning' : 'primary';
    }

    /** Issued by the office, not received by it. */
    public function isSale(): bool
    {
        return $this === self::INVOICE || $this === self::CREDIT_NOTE;
    }

    /** Whether it takes off an invoice or a bill. */
    public function reduces(): bool
    {
        return $this === self::CREDIT_NOTE || $this === self::SUPPLIER_CREDIT;
    }

    /** The note that reduces it. */
    public function reducedBy(): self
    {
        return $this->isSale() ? self::CREDIT_NOTE : self::SUPPLIER_CREDIT;
    }

    public function voucherKind(): JournalVoucherKind
    {
        return JournalVoucherKind::from($this->value);
    }

    /** The account with whom it was: what customers owe, or what suppliers are owed. */
    public function controlKey(): string
    {
        return $this->isSale() ? 'receivables' : 'payables';
    }

    /** @return array{0: self, 1: self} */
    public static function ofSide(bool $sale): array
    {
        return $sale ? [self::INVOICE, self::CREDIT_NOTE] : [self::BILL, self::SUPPLIER_CREDIT];
    }
}
