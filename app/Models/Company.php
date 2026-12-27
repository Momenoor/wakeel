<?php

namespace App\Models;

use App\Enums\AttachmentCategory;
use App\Models\Concerns\HasAttachments;
use App\Models\Contracts\AttachmentOwner;
use App\Support\RequestMemo;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;
use Symfony\Component\Mime\MimeTypes;

/**
 * One of the office's companies (Human Resources → Companies): its trade licence and establishment card, their
 * expiry watched (ExpiringDocuments), their copies kept as its documents.
 */
class Company extends Model implements AttachmentOwner
{
    use HasAttachments;
    use LogsActivity;
    use SoftDeletes;

    /** RequestMemo's key for whether the office has any company (anyExists()). */
    private const ANY = 'companies.any';

    protected static function booted(): void
    {
        static::saved(fn () => RequestMemo::forget(self::ANY));
        static::deleted(fn () => RequestMemo::forget(self::ANY));
    }

    /** Whether the office has any company — asked once a request, not once a column, filter and row of the payroll runs. */
    public static function anyExists(): bool
    {
        return RequestMemo::remember(self::ANY, fn (): bool => self::query()->exists());
    }

    public const LOGO_DISK = 'public';

    public const LOGO_DIRECTORY = 'company-logos';

    /** The documents whose expiry is watched (ExpiringDocuments): column => label. */
    public const EXPIRING = [
        'trade_license_expiry' => 'Trade licence',
        'establishment_card_expiry' => 'Establishment card',
    ];

    /** Where a supply is reported on the VAT return: its box => emirate. */
    public const EMIRATES = [
        'abu_dhabi' => 'Abu Dhabi',
        'dubai' => 'Dubai',
        'sharjah' => 'Sharjah',
        'ajman' => 'Ajman',
        'umm_al_quwain' => 'Umm Al Quwain',
        'ras_al_khaimah' => 'Ras Al Khaimah',
        'fujairah' => 'Fujairah',
    ];

    protected $fillable = [
        'name',
        'name_ar',
        'trade_license_no',
        'license_authority',
        'trade_license_start',
        'trade_license_expiry',
        'establishment_card_no',
        'establishment_card_issue',
        'establishment_card_expiry',
        'wps_employer_id',
        'wps_gl_number',
        'wps_exchange_house',
        'payroll_bank_fee_amount',
        'books_start_on',
        'books_trial_from',
        'trn',
        'invoice_address',
        'invoice_logo',
        'invoice_phone',
        'invoice_email',
        'invoice_stamp_id',
        'emirate',
        'invoice_prefix',
        'invoice_payment_details',
        'e_invoice',
        'vat_period_months',
        'vat_first_month',
        'partner_id',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'trade_license_start' => 'date',
            'trade_license_expiry' => 'date',
            'establishment_card_issue' => 'date',
            'establishment_card_expiry' => 'date',
            'payroll_bank_fee_amount' => 'decimal:2',
            // The first day of its books (App\Services\Accounting\Books); none: nothing is posted to it.
            'books_start_on' => 'date',
            // Its test period (App\Services\Accounting\BooksTrial); none: nothing dated before its books start is taken.
            'books_trial_from' => 'date',
            'e_invoice' => 'array',
            'vat_period_months' => 'integer',
            'vat_first_month' => 'integer',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logAll();
    }

    /**
     * The employees it sponsors (their visas under its establishment card).
     *
     * @return HasMany<EmployeeProfile, $this>
     */
    public function employees(): HasMany
    {
        return $this->hasMany(EmployeeProfile::class);
    }

    /**
     * Whose current account the office shares are credited to (MatterCollections).
     *
     * @return BelongsTo<Party, $this>
     */
    public function partner(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'partner_id');
    }

    /**
     * The stamp on its issued invoices and receipts.
     *
     * @return BelongsTo<SignatureStamp, $this>
     */
    public function invoiceStamp(): BelongsTo
    {
        return $this->belongsTo(SignatureStamp::class, 'invoice_stamp_id');
    }

    /** What its printed invoices say of it; an issued invoice keeps them (TradeDocuments). @return array<string, ?string> */
    public function invoiceDetails(): array
    {
        return $this->only(['name', 'name_ar', 'trn', 'invoice_address', 'invoice_phone', 'invoice_email', 'invoice_payment_details']);
    }

    /** Its logo within a page to print, as a data address; null without one. */
    public function invoiceLogoData(): ?string
    {
        return self::imageData(Storage::disk(self::LOGO_DISK), $this->invoice_logo);
    }

    /** Its stamp the same: only while the office still shares it. */
    public function invoiceStampData(): ?string
    {
        $stamp = $this->invoiceStamp;

        return $stamp?->is_shared ? self::imageData($stamp->storage(), $stamp->path) : null;
    }

    private static function imageData(Filesystem $disk, ?string $path): ?string
    {
        if (blank($path)) {
            return null;
        }

        // A new image has a new name: read from where it is stored (Azure: about a second) once a day.
        return Cache::remember('company-print-image.'.md5($path), now()->addDay(), function () use ($disk, $path): ?string {
            $contents = rescue(fn () => $disk->get($path), null, report: false);
            $mime = MimeTypes::getDefault()->getMimeTypes(strtolower(pathinfo($path, PATHINFO_EXTENSION)))[0] ?? 'image/png';

            return $contents === null ? null : 'data:'.$mime.';base64,'.base64_encode($contents);
        });
    }

    /**
     * Its payroll runs, one a month.
     *
     * @return HasMany<PayrollRun, $this>
     */
    public function payrollRuns(): HasMany
    {
        return $this->hasMany(PayrollRun::class);
    }

    /** The company of this name, in English or Arabic, whatever its letters' case. */
    public static function named(string $name): ?self
    {
        $name = mb_strtolower(trim($name));

        return $name === '' ? null : self::query()
            ->where(fn ($query) => $query->whereRaw('LOWER(TRIM(name)) = ?', [$name])->orWhereRaw('LOWER(TRIM(name_ar)) = ?', [$name]))
            ->oldest('id')
            ->first();
    }

    /**
     * The companies to choose from, by name in the user's language: id => name.
     *
     * @return array<int, string>
     */
    public static function options(): array
    {
        return self::query()->orderBy('name')->get(['id', 'name', 'name_ar'])
            ->mapWithKeys(fn (self $company): array => [$company->getKey() => $company->displayName()])
            ->all();
    }

    /**
     * The companies whose books are open, by name: id => name.
     *
     * @return array<int, string>
     */
    public static function withBooks(): array
    {
        $open = self::query()->whereNotNull('books_start_on')->pluck('id')->all();

        return array_intersect_key(self::options(), array_flip($open));
    }

    /** The first day something can be dated in its books: of the test period, until they start. */
    public function booksOpenFrom(): ?Carbon
    {
        return $this->books_trial_from !== null && now()->toDateString() < $this->books_start_on?->toDateString() ? $this->books_trial_from : $this->books_start_on;
    }

    /** Its name in the user's language. */
    public function displayName(): string
    {
        return app()->getLocale() === 'ar' && filled($this->name_ar) ? (string) $this->name_ar : (string) $this->name;
    }

    public function attachmentMatterId(): ?int
    {
        return null;
    }

    public function attachmentCategories(): array
    {
        return [AttachmentCategory::TRADE_LICENSE, AttachmentCategory::ESTABLISHMENT_CARD, AttachmentCategory::OTHER];
    }

    /** Its documents are seen by whoever may see it, and added or removed by whoever may change it. */
    public function allowsAttachment(User $user, string $ability): bool
    {
        return $user->can($ability === 'view' ? 'view' : 'update', $this);
    }
}
