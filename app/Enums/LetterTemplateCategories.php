<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;
use Illuminate\Contracts\Support\Htmlable;

enum LetterTemplateCategories: string implements HasColor, HasLabel
{
    case LETTER = 'letter';
    case COURT_NOTICES = 'court_notices';
    case MEETING_NOTICES = 'meeting_notices';
    case APPOINTMENTS = 'appointments';
    case REPORTS = 'reports';
    case MINUTES = 'minutes';
    case CERTIFICATES = 'certificates';
    case TAX_INVOICE = 'tax_invoice';
    case CREDIT_NOTE = 'credit_note';
    case RECEIPT = 'receipt';
    case OTHERS = 'others';

    public function getColor(): string|array|null
    {
        return match ($this) {
            self::LETTER => 'success',
            self::COURT_NOTICES => 'warning',
            self::MEETING_NOTICES => 'info',
            self::APPOINTMENTS => 'primary',
            self::REPORTS => 'danger',
            self::MINUTES => 'info',
            self::CERTIFICATES => 'success',
            self::TAX_INVOICE, self::CREDIT_NOTE, self::RECEIPT => 'primary',
            self::OTHERS => 'gray',
        };
    }

    public function getLabel(): string|Htmlable|null
    {
        return match ($this) {
            self::LETTER => __('Letter'),
            self::COURT_NOTICES => __('Court Notices'),
            self::MEETING_NOTICES => __('Meeting Notices'),
            self::APPOINTMENTS => __('Appointments'),
            self::REPORTS => __('Reports'),
            self::MINUTES => __('Meeting minutes'),
            self::CERTIFICATES => __('Employee certificates'),
            self::TAX_INVOICE => __('Tax invoice'),
            self::CREDIT_NOTE => __('Tax credit note'),
            self::RECEIPT => __('Receipt'),
            self::OTHERS => __('Others'),
        };
    }

    /** The designs invoices, credit notes and receipts are printed in (App\Services\Accounting\BookPrint). @return list<self> */
    public static function ofTheBooks(): array
    {
        return [self::TAX_INVOICE, self::CREDIT_NOTE, self::RECEIPT];
    }

    /** One of them, from a form's state; null for any other. */
    public static function bookDesign(mixed $state): ?self
    {
        $category = $state instanceof self ? $state : self::tryFrom((string) $state);

        return in_array($category, self::ofTheBooks(), true) ? $category : null;
    }

    /** Not issued as a matter's letter: minutes are made from a meeting, certificates for an employee, the rest by the books. */
    public static function notLetters(): array
    {
        return [self::MINUTES->value, self::CERTIFICATES->value, ...array_column(self::ofTheBooks(), 'value')];
    }
}
