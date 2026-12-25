<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A matter's fees are invoiced to its court, or to whoever the matter says; and a sale is on the VAT return under an
 * emirate. The courts there are given their emirate by their name, and the customer of theirs when one is there.
 */
return new class extends Migration
{
    /** A place in a court's name => its emirate, and how a customer's name in English has it. */
    private const PLACES = [
        'خورفكان' => ['sharjah', ['khorfakkan', 'khor fakkan']],
        'كلباء' => ['sharjah', ['kalba']],
        'الشارقه' => ['sharjah', ['sharjah']],
        'العين' => ['abu_dhabi', ['al ain']],
        'الظفره' => ['abu_dhabi', ['dhafra']],
        'ابوظبي' => ['abu_dhabi', ['abu dhabi']],
        'ابوظي' => ['abu_dhabi', ['abu dhabi']],
        'عجمان' => ['ajman', ['ajman']],
        'امالقيوين' => ['umm_al_quwain', ['quwain', 'qwain', 'qwein']],
        'امالقوين' => ['umm_al_quwain', ['quwain', 'qwain', 'qwein']],
        'راسالخيمه' => ['ras_al_khaimah', ['ras al khaimah']],
        'الفجيره' => ['fujairah', ['fujairah']],
        'دبي' => ['dubai', ['dubai']],
    ];

    public function up(): void
    {
        Schema::table('courts', function (Blueprint $table) {
            $table->string('emirate', 20)->nullable()->comment('Where what it is invoiced is on the VAT return');
            $table->boolean('is_invoiced')->default(true)->comment('Its matters\' fees are invoiced to it; else to the first party');
            $table->foreignId('party_id')->nullable()->constrained('parties')->nullOnDelete()->comment('The customer it is; empty: made when it is first invoiced');
        });
        Schema::table('matters', fn (Blueprint $table) => $table->foreignId('invoice_party_id')->nullable()->constrained('parties')->nullOnDelete()->comment('Whom its fees are invoiced to; empty: its court or its party'));
        Schema::table('trade_documents', fn (Blueprint $table) => $table->string('emirate', 20)->nullable()->comment('Its line of the VAT return; empty on a draft: by its customer and court'));
        Schema::table('vat_entries', fn (Blueprint $table) => $table->string('emirate', 20)->nullable()->comment('Of a standard rated sale'));

        // What is there was on the return under the company's own.
        foreach (DB::table('companies')->pluck('emirate', 'id') as $company => $emirate) {
            DB::table('vat_entries')->where('company_id', $company)->where('side', 'output')->update(['emirate' => $emirate ?: 'dubai']);
            DB::table('trade_documents')->where('company_id', $company)->whereIn('kind', ['invoice', 'credit_note'])->where('status', 'posted')->update(['emirate' => $emirate ?: 'dubai']);
        }

        foreach (DB::table('courts')->get(['id', 'name']) as $court) {
            $this->fill($court);
        }
    }

    private function fill(object $court): void
    {
        $name = str_replace(['أ', 'إ', 'آ', 'ة', 'ى', ' '], ['ا', 'ا', 'ا', 'ه', 'ي', ''], (string) $court->name);

        // No court at all: an advisory matter, or another.
        if (in_array($name, ['استشاري', 'اخري'], true)) {
            DB::table('courts')->where('id', $court->id)->update(['is_invoiced' => false]);

            return;
        }

        foreach (self::PLACES as $place => [$emirate, $spellings]) {
            if (! str_contains($name, $place) && ! array_filter($spellings, fn (string $spelling): bool => str_contains(mb_strtolower((string) $court->name), $spelling))) {
                continue;
            }

            DB::table('courts')->where('id', $court->id)->update(['emirate' => $emirate, 'party_id' => $this->customer($name, $spellings)]);

            return;
        }
    }

    /**
     * The one customer whose name in English says the same; none when none or more than one does.
     *
     * @param  list<string>  $spellings
     */
    private function customer(string $court, array $spellings): ?int
    {
        [$words, $needsPlace] = match (true) {
            str_starts_with($court, 'محكمه'), str_starts_with($court, 'محاكم') => [['% court', '% courts'], true],
            str_contains($court, 'تحكيم') => [['%arbitration cent%'], true],
            // Dubai's alone has a centre of the name.
            str_contains($court, 'منازعاتايجاريه') && $spellings === ['dubai'] => [['rental disputes cent%', 'dubai rental disputes cent%'], false],
            default => [[], true],
        };

        if ($words === []) {
            return null;
        }

        $found = DB::table('parties')->whereNull('parent_id')->where('role', 'like', '%"customer"%')
            ->where(function ($query) use ($words): void {
                foreach ($words as $word) {
                    $query->orWhere('name', 'like', $word);
                }
            })
            ->when($needsPlace, fn ($query) => $query->where(function ($query) use ($spellings): void {
                foreach ($spellings as $spelling) {
                    $query->orWhere('name', 'like', '%'.$spelling.'%');
                }
            }))
            ->limit(2)->pluck('id');

        return $found->count() === 1 ? (int) $found->first() : null;
    }

    public function down(): void
    {
        Schema::table('vat_entries', fn (Blueprint $table) => $table->dropColumn('emirate'));
        Schema::table('trade_documents', fn (Blueprint $table) => $table->dropColumn('emirate'));
        Schema::table('matters', fn (Blueprint $table) => $table->dropConstrainedForeignId('invoice_party_id'));
        Schema::table('courts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('party_id');
            $table->dropColumn(['emirate', 'is_invoiced']);
        });
    }
};
