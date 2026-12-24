<?php

namespace App\Services\Accounting;

use App\Enums\LedgerAccountType;
use App\Models\LedgerAccount;
use Illuminate\Support\Facades\DB;

/**
 * The chart of accounts the module starts with. The accounts payroll already names on its vouchers
 * (PayrollService, PayrollJournalVoucherService, LoanKind …) are here under those same names, with a system key.
 * An account already there (its code) is left as it is.
 */
final class StartingChart
{
    /**
     * code => [name, Arabic name, type, parent's code, group?, system key, needs a party?]
     *
     * @return array<int, array{0: string, 1: string, 2: LedgerAccountType, 3: int|null, 4?: bool, 5?: string|null, 6?: bool}>
     */
    private static function accounts(): array
    {
        [$asset, $liability, $equity, $income, $expense] = LedgerAccountType::cases();

        return [
            1000 => ['Assets', 'الأصول', $asset, null, true],
            1100 => ['Cash and bank', 'النقد والبنوك', $asset, 1000, true],
            1110 => ['Cash on hand', 'النقد في الصندوق', $asset, 1100, false, 'cash'],
            1120 => ['Main bank account', 'الحساب البنكي الرئيسي', $asset, 1100],
            1130 => ['Cheques in hand', 'شيكات برسم التحصيل', $asset, 1100, false, 'cheques_in_hand'],
            1200 => ['Receivables', 'الذمم المدينة', $asset, 1000, true],
            1210 => ['Accounts receivable', 'ذمم العملاء', $asset, 1200, false, 'receivables'],
            1300 => ['Staff advances', 'سلف الموظفين', $asset, 1000, true],
            1310 => ['Staff Loans Receivable', 'قروض الموظفين', $asset, 1300, false, 'staff_loans', true],
            1320 => ['Petty Cash Advances', 'عهد المصروفات النثرية', $asset, 1300, false, 'petty_cash_advances', true],
            1330 => ['Salary Advances', 'سلف الرواتب', $asset, 1300, false, 'salary_advances', true],
            1400 => ['Other current assets', 'أصول متداولة أخرى', $asset, 1000, true],
            1410 => ['Prepaid expenses', 'مصروفات مدفوعة مقدماً', $asset, 1400],
            1420 => ['Deposits paid', 'تأمينات مدفوعة', $asset, 1400],
            1430 => ['VAT recoverable', 'ضريبة القيمة المضافة القابلة للاسترداد', $asset, 1400, false, 'vat_recoverable'],
            1500 => ['Fixed assets', 'الأصول الثابتة', $asset, 1000, true],
            1510 => ['Furniture and equipment', 'الأثاث والمعدات', $asset, 1500],
            1520 => ['Computers and software', 'أجهزة الحاسوب والبرامج', $asset, 1500],
            1530 => ['Vehicles', 'المركبات', $asset, 1500],
            1590 => ['Accumulated depreciation', 'مجمع الإهلاك', $asset, 1500, false, 'accumulated_depreciation'],

            2000 => ['Liabilities', 'الالتزامات', $liability, null, true],
            2100 => ['Current liabilities', 'الالتزامات المتداولة', $liability, 2000, true],
            2110 => ['Accounts payable', 'ذمم الموردين', $liability, 2100, false, 'payables'],
            2120 => ['Customer advances', 'دفعات مقدمة من العملاء', $liability, 2100, false, 'customer_advances'],
            2130 => ['Matter expenses held for clients', 'مصاريف قضايا محتفظ بها للعملاء', $liability, 2100, false, 'matter_expenses_held'],
            2140 => ['Commissions payable', 'عمولات مستحقة الدفع', $liability, 2100, false, 'commissions_payable'],
            2150 => ['Net Salary Payable', 'صافي الرواتب المستحقة', $liability, 2100, false, 'net_salary_payable'],
            2160 => ['VAT payable', 'ضريبة القيمة المضافة المستحقة', $liability, 2100, false, 'vat_payable'],
            2170 => ['Corporate tax payable', 'ضريبة الشركات المستحقة', $liability, 2100],
            2180 => ['Accrued expenses', 'مصروفات مستحقة', $liability, 2100],
            2200 => ['Long-term liabilities', 'التزامات طويلة الأجل', $liability, 2000, true],
            2210 => ['EOSG Provision (Liability)', 'مخصص مكافأة نهاية الخدمة', $liability, 2200, false, 'eosg_provision'],

            3000 => ['Equity', 'حقوق الملكية', $equity, null, true],
            3100 => ['Capital', 'رأس المال', $equity, 3000],
            3200 => ['Partner current account', 'الحساب الجاري للشريك', $equity, 3000, false, LedgerAccount::PARTNER_CURRENT, true],
            3300 => ['Retained earnings', 'الأرباح المحتجزة', $equity, 3000, false, LedgerAccount::RETAINED_EARNINGS],

            4000 => ['Income', 'الإيرادات', $income, null, true],
            4100 => ['Expert fees', 'أتعاب الخبرة', $income, 4000, false, 'fee_income'],
            4200 => ['Other fees', 'أتعاب أخرى', $income, 4000, false, 'other_fee_income'],
            4300 => ['Discounts allowed', 'خصومات ممنوحة', $income, 4000, false, 'discounts'],
            4900 => ['Other income', 'إيرادات أخرى', $income, 4000],

            5000 => ['Expenses', 'المصروفات', $expense, null, true],
            5100 => ['Staff costs', 'تكاليف الموظفين', $expense, 5000, true],
            5110 => ['Salaries Expense', 'مصروف الرواتب', $expense, 5100, false, 'salaries'],
            5120 => ['Car Allowance Expense', 'مصروف بدل السيارة', $expense, 5100, false, 'car_allowance'],
            5130 => ['Staff Incentive Expense', 'مصروف حوافز الموظفين', $expense, 5100, false, 'staff_incentive'],
            5140 => ['Air Ticket Allowance Expense', 'مصروف بدل تذاكر السفر', $expense, 5100, false, 'air_tickets'],
            5150 => ['Employer EOSG Accrual Expense', 'مصروف مكافأة نهاية الخدمة', $expense, 5100, false, 'eosg_expense'],
            5160 => ['Salary Fraction Differences', 'فروق كسور الرواتب', $expense, 5100, false, 'salary_rounding'],
            5170 => ['Other Salary Deductions', 'خصومات رواتب أخرى', $expense, 5100, false, 'salary_deductions'],
            5180 => ['Salary transfer fees', 'مصروفات رسوم التحويل', $expense, 5100, false, 'salary_transfer_fees'],
            5200 => ['Matter costs', 'تكاليف القضايا', $expense, 5000, true],
            5210 => ['Marketing commissions', 'عمولات التسويق', $expense, 5200, false, 'marketing_commissions'],
            5220 => ['Court penalties', 'غرامات المحاكم', $expense, 5200, false, 'court_penalties'],
            5230 => ['Bad debts', 'ديون معدومة', $expense, 5200, false, 'bad_debts'],
            5300 => ['Office expenses', 'مصروفات المكتب', $expense, 5000, true],
            5310 => ['Office rent', 'إيجار المكتب', $expense, 5300],
            5320 => ['Electricity, water and telephone', 'الكهرباء والماء والهاتف', $expense, 5300],
            5330 => ['Stationery and printing', 'القرطاسية والطباعة', $expense, 5300],
            5340 => ['Software and subscriptions', 'البرامج والاشتراكات', $expense, 5300],
            5350 => ['Licences and government fees', 'الرخص والرسوم الحكومية', $expense, 5300],
            5360 => ['Professional fees', 'أتعاب مهنية', $expense, 5300],
            5370 => ['Vehicle expenses', 'مصروفات المركبات', $expense, 5300],
            5380 => ['Hospitality', 'الضيافة', $expense, 5300],
            5390 => ['Other office expenses', 'مصروفات مكتبية أخرى', $expense, 5300],
            5400 => ['Finance and depreciation', 'التمويل والإهلاك', $expense, 5000, true],
            5410 => ['Bank charges', 'رسوم بنكية', $expense, 5400, false, 'bank_charges'],
            5420 => ['Depreciation', 'الإهلاك', $expense, 5400, false, 'depreciation'],
            5430 => ['Corporate tax', 'ضريبة الشركات', $expense, 5400],
        ];
    }

    /** @return array<int, string> the name each account started with, by code */
    public static function names(): array
    {
        return array_map(fn (array $row): string => $row[0], self::accounts());
    }

    /** Which of Wakeel's own accounts a name is — as the chart started with it, in either language; null for another. */
    public static function keyOf(string $name): ?string
    {
        foreach (self::accounts() as $row) {
            if (in_array($name, [$row[0], $row[1]], true) && isset($row[5])) {
                return $row[5];
            }
        }

        return null;
    }

    /** Written straight to the table: a migration runs it, before whatever the model has later. */
    public function install(): void
    {
        $ids = DB::table('ledger_accounts')->pluck('id', 'code')->all();

        foreach (self::accounts() as $code => $row) {
            if (isset($ids[$code])) {
                continue;
            }

            $ids[$code] = DB::table('ledger_accounts')->insertGetId([
                'code' => (string) $code,
                'name' => $row[0],
                'name_ar' => $row[1],
                'type' => $row[2]->value,
                'parent_id' => $row[3] === null ? null : $ids[$row[3]],
                'is_group' => $row[4] ?? false,
                'system_key' => $row[5] ?? null,
                'needs_party' => $row[6] ?? false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}
