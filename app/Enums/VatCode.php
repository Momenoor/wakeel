<?php

namespace App\Enums;

use App\Support\Vat;
use Filament\Support\Contracts\HasLabel;

/** How VAT treats a line. */
enum VatCode: string implements HasLabel
{
    case STANDARD = 'standard';
    case ZERO = 'zero';
    case EXEMPT = 'exempt';
    case OUT_OF_SCOPE = 'out_of_scope';

    /** Bought from abroad: the office accounts for the VAT itself, and nothing is added to what it pays. */
    case REVERSE_CHARGE = 'reverse_charge';

    public function getLabel(): ?string
    {
        return match ($this) {
            self::STANDARD => __('Standard rate :rate%', ['rate' => (string) Vat::rate()]),
            self::ZERO => __('Zero-rated'),
            self::EXEMPT => __('Exempt from VAT'),
            self::OUT_OF_SCOPE => __('No VAT'),
            self::REVERSE_CHARGE => __('Reverse charge (from abroad)'),
        };
    }

    public function hasVat(): bool
    {
        return $this === self::STANDARD || $this === self::REVERSE_CHARGE;
    }

    /** The VAT of a net amount. */
    public function vatOn(float $net): float
    {
        return $this->hasVat() ? round($net * Vat::fraction(), 2) : 0.0;
    }

    /** @return array<string, string> */
    public static function optionsFor(bool $sale): array
    {
        return collect(self::cases())
            ->reject(fn (self $code): bool => $sale && $code === self::REVERSE_CHARGE)
            ->mapWithKeys(fn (self $code): array => [$code->value => (string) $code->getLabel()])
            ->all();
    }
}
