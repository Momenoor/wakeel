<?php

namespace Database\Seeders;

use App\Enums\ProcedureDirection as D;
use App\Enums\ProgressType as P;
use App\Models\Procedure;
use App\Models\Type;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Schema;

/**
 * The procedures of an accounting expertise case (the office's "اجراءات قضايا الخبرة (حسابي)"), each with what to note
 * of it and the wording that goes in the report, linked to the accounting expertise types — every type but a
 * bankruptcy or insolvency's, a liquidation's or a consultancy's (`php artisan db:seed --class=AccountingExpertiseProceduresSeeder`).
 *
 * Run again, a procedure already there (by section and name) is left as it is — changed by hand since, it stays —
 * and is linked to the types it is not linked to yet; none is unlinked.
 */
class AccountingExpertiseProceduresSeeder extends Seeder
{
    /** A type these words name is not an accounting expertise's. */
    private const NOT_ACCOUNTING = ['إفلاس', 'افلاس', 'إعسار', 'اعسار', 'تصفية', 'استشار'];

    /**
     * The procedures done by a step Wakeel records by itself. A letter sent is any of four notices: each is put down
     * as one once it is limited to its letter templates (the type's Procedures tab).
     *
     * @var array<string, P>
     */
    public const SYSTEM_STEPS = [
        'إخطار مباشرة المأمورية' => P::LETTER_SENT,
        'عقد اجتماع الخبرة' => P::MEETING_HELD,
        'عدم انعقاد الاجتماع وإعادة الدعوة' => P::LETTER_SENT,
        'إرسال المحضر' => P::MINUTES_SENT,
        'اجتماع إضافي' => P::LETTER_SENT,
        'إخطار بالانتقال والمعاينة' => P::LETTER_SENT,
        'إرسال التقرير المبدئي' => P::INITIAL_REPORT,
    ];

    public const MEETINGS = 'إجراءات التكليف والاجتماعات';

    public const DOCUMENTS = 'إجراءات المستندات والمعاينة والمخاطبات';

    public const REPORT = 'إجراءات النتيجة المبدئية والإيداع للتقرير النهائي';

    public function run(): void
    {
        $count = self::load();

        $this->command?->info("  {$count} procedures linked to the accounting expertise types");
    }

    /** Puts the procedures in and links them to the accounting expertise types: how many there are. */
    public static function load(): int
    {
        $types = Type::query()->pluck('name', 'id')->filter(fn ($name): bool => self::isAccounting((string) $name))->keys()->all();
        $order = 0;
        // Put in by the migration that made the procedures, before they had a system step (the next one gives them theirs).
        $withSteps = Schema::hasColumn('procedures', 'system_step');

        foreach (self::procedures() as $row) {
            if (! $withSteps) {
                unset($row['system_step']);
            }

            $procedure = Procedure::query()->firstOrCreate(
                ['section' => $row['section'], 'name' => $row['name']],
                [...$row, 'sort_order' => ++$order * 10],
            );

            $procedure->types()->syncWithoutDetaching($types);
        }

        return count(self::procedures());
    }

    /** Whether a type, by its name, is an accounting expertise's. */
    public static function isAccounting(string $name): bool
    {
        return ! collect(self::NOT_ACCOUNTING)->contains(fn (string $word): bool => str_contains($name, $word));
    }

    /**
     * @return list<array{section: string, report_clause: string, name: string, direction: ?D, progress_type: P, summary: string, wording: string, system_step: ?P}>
     */
    public static function procedures(): array
    {
        $rows = [
            [self::MEETINGS, 'استلام التكليف', D::INCOMING, P::OTHER,
                'قرار، أو إشعار المحكمة، أو المركز، بتكليف الخبير أو اللجنة.',
                'بتاريخ [الاستلام]، تسلمت الخبرة التكليف بالمأمورية وفق القرار الصادر بجلسة [تاريخ القرار].'],
            [self::MEETINGS, 'تعديل نطاق المأمورية أو إدخال خصم', D::INCOMING, P::OTHER,
                'قرار المحكمة، الطرف المدخل وصفته، البند المضاف. يُسجّل ورود لائحة الإدخال وإخطار الخصم ورده كوقائع مستقلة عند حصولها.',
                'بتاريخ [التاريخ]، قررت المحكمة توسيع نطاق المأمورية لبحث الدعوى في مواجهة الخصم المدخل. وبتاريخ [التاريخ]، طلبت الخبرة من وكيله تقديم [المطلوب].'],
            [self::MEETINGS, 'إخطار مباشرة المأمورية', D::OUTGOING, P::LETTER_SENT,
                'موعد الاجتماع، الوسيلة أو المكان، رابط الاجتماع في السجل، وقائمة المطلوب من كل طرف.',
                'بتاريخ [التاريخ]، أخطرت الخبرة [الأطراف] بموعد الاجتماع المحدد بتاريخ [الموعد] عبر الاتصال المرئي، وطلبت تقديم [المطلوب].'],
            [self::MEETINGS, 'ورود مستندات الحضور والتمثيل', D::INCOMING, P::DOCUMENTS_RECEIVED,
                'بريد وارد أو تقديم مباشر. صفة مقدمها وبيان الوكالة أو التفويض أو مستندات إثبات الحضور.',
                'بتاريخ [التاريخ]، ورد للخبرة من [الطرف] سند الوكالة والتفويض بالحضور.'],
            [self::MEETINGS, 'عقد اجتماع الخبرة', null, P::MEETING_HELD,
                'محضر أو سجل يدوي. طريقة الانعقاد، الحاضرون وصفاتهم، الغائبون، ما نوقش، والمطلوب والمهلة.',
                'بتاريخ [التاريخ]، عقدت الخبرة اجتماعها عبر الاتصال المرئي، بحضور [الصفة]. ولم يحضر من ينوب عن [الطرف]. وقررت الخبرة [الإجراء والأجل].'],
            [self::MEETINGS, 'عدم انعقاد الاجتماع وإعادة الدعوة', null, P::LETTER_SENT,
                'محضر أو سجل يفيد سبب عدم الانعقاد، ثم إخطار جديد بموعد الجلسة.',
                'بتاريخ [التاريخ]، تعذر عقد الاجتماع بسبب [السبب المثبت]. وبتاريخ [تاريخ الإخطار]، أخطرت الخبرة [الطرف] بالموعد الجديد.'],
            [self::MEETINGS, 'إرسال المحضر', D::OUTGOING, P::MINUTES_SENT,
                'إرسال المحضر، مع بيان الأطراف المعنية.',
                'بتاريخ [التاريخ]، أرسلت الخبرة محضر الاجتماع إلى [الطرف] للتوقيع.'],
            [self::MEETINGS, 'ورود المحضر موقعًا', D::INCOMING, P::REPLY_RECEIVED,
                'ورود استلام النسخة الموقعة، مع بيان الأطراف المعنية.',
                'بتاريخ [التاريخ]، ورد المحضر موقعًا من [الطرف].'],
            [self::MEETINGS, 'اجتماع إضافي', D::OUTGOING, P::LETTER_SENT,
                'بناء على طلب طرف أو قرار من الخبرة.',
                'بتاريخ [التاريخ]، أخطرت الخبرة الأطراف بتحديد اجتماع إضافي لمناقشة [الموضوع] بتاريخ [الموعد].'],

            [self::DOCUMENTS, 'ورود مذكرة أو حافظة', D::INCOMING, P::DOCUMENTS_RECEIVED,
                'بريد وارد أو ملف المحكمة أو تسليم مباشر. صفة المقدم ونوع المذكرة والمرفقات والعدد بعد التحقق.',
                'بتاريخ [التاريخ]، ورد للخبرة من وكيل [الطرف] مذكرة [شارحة أو جوابية أو ختامية] مرفق بها حافظة مستندات.'],
            [self::DOCUMENTS, 'مشاركة مستندات أو طلب تعقيب', D::OUTGOING, P::EMAIL_SENT,
                'الجهة التي قدمت المستندات والجهة المبلغة والأجل للتعقيب.',
                'بتاريخ [التاريخ]، أرسلت الخبرة إلى [الطرف] نسخة من المستندات المقدمة من [الطرف الآخر] للاطلاع والتعقيب حتى [الأجل].'],
            [self::DOCUMENTS, 'طلب استكمال أو إيضاح', D::OUTGOING, P::EMAIL_SENT,
                'المطلوب والسبب والمهلة وبند الحكم. يشمل طلب إيضاح بنكي أو ترجمة قانونية أو إعادة إرسال ملفات لا تفتح.',
                'بتاريخ [التاريخ]، طلبت الخبرة من [الطرف] بيان الشيكات المنصرفة في كشف الحساب، واستكمال [المطلوب] حتى [الأجل].'],
            [self::DOCUMENTS, 'ورود الاستكمال', D::INCOMING, P::DOCUMENTS_RECEIVED,
                'يحدد ما ورد وما بقي، وهل ورد خلال الأجل أو بعده.',
                'بتاريخ [التاريخ]، ورد للخبرة [المستند المستكمل]. وحتى [تاريخ التحقق]، لم يرد [المطلوب المتبقي].'],
            [self::DOCUMENTS, 'طلب مهلة أو تمديد إيداع', D::BOTH, P::OTHER,
                'طلب مهلة من طرف أو إلى المحكمة. تحديد من طلب الأجل، والغرض، والقرار، وتاريخه. يسجل كل من مهلة الطرف وأجل إيداع التقرير على حدة.',
                'بتاريخ [التاريخ]، طلب [الطرف] مهلة لاستكمال المستندات، وأُخطر بالمهلة المعتمدة حتى [التاريخ].'],
            [self::DOCUMENTS, 'إخطار بالانتقال والمعاينة', D::OUTGOING, P::LETTER_SENT,
                'الموعد والمكان المحدد.',
                'بتاريخ [التاريخ]، انتقلت الخبرة إلى [المقر] واطلعت على [السجلات]، وأثبتت ما تم بمحضر الانتقال.'],
            [self::DOCUMENTS, 'طلب مخاطبة أو إذن المحكمة', D::OUTGOING, P::DOCUMENTS_SUBMITTED,
                'طلب يُقدّم عبر نظام المحكمة.',
                'بتاريخ [التاريخ]، قدمت [الخبرة] طلبًا إلى المحكمة لإصدار مخاطبة إلى [الجهة] بشأن [الموضوع].'],
            [self::DOCUMENTS, 'ورود إفادة جهة خارجية', D::INCOMING, P::EMAIL_RECEIVED,
                'بريد وارد من جهة خارجية ليست طرفًا في الدعوى.',
                'بتاريخ [التاريخ]، ورد للخبرة إفادة [الجهة] بشأن [الموضوع].'],

            [self::REPORT, 'إرسال التقرير المبدئي', D::OUTGOING, P::INITIAL_REPORT,
                'بريد صادر إلى الأطراف مرفق به التقرير.',
                'بتاريخ [التاريخ]، أرسلت الخبرة التقرير المبدئي إلى أطراف التداعي بالبريد الإلكتروني، وحددت [الأجل] لتلقي التعقيبات.'],
            [self::REPORT, 'ورود تعقيب أو موافقة', D::INCOMING, P::REPLY_RECEIVED,
                'بريد وارد أو مذكرة من الأطراف.',
                'بتاريخ [التاريخ]، ورد للخبرة من وكيل [الطرف] [مذكرة تعقيب على النتيجة المبدئية أو رسالة تفيد الموافقة عليها].'],
            [self::REPORT, 'عدم ورود تعقيب', D::CONFIRMATION, P::OTHER,
                'تأكيد من المساعد مسؤول المأمورية بعد مراجعة سجل المراسلات وملف الدعوى.',
                'حتى [تاريخ التحقق]، لم يرد للخبرة تعقيب من [الطرف] على النتيجة المبدئية.'],
        ];

        return array_map(fn (array $row): array => [
            'section' => $row[0],
            // Where in the report its wording goes.
            'report_clause' => $row[0] === self::REPORT ? 'بحث تعقيب الأطراف على النتيجة المبدئية للتقرير' : 'إجراءات الخبرة',
            'name' => $row[1],
            'direction' => $row[2],
            'progress_type' => $row[3],
            'summary' => $row[4],
            'wording' => $row[5],
            'system_step' => self::SYSTEM_STEPS[$row[1]] ?? null,
        ], $rows);
    }
}
