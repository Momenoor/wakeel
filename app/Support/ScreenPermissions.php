<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * The permissions for parts of a screen that Shield does not generate on
 * its own: each relation manager and each tab has one, so a role can be
 * given a record without every table and tab that hangs off it.
 *
 * Listed here once. config/filament-shield.php declares them all as custom
 * permissions (the role editor SYNCS a role's permissions on save, so an
 * undeclared one would be stripped), and the migration that introduced
 * them granted each to the roles that could already see that part — the
 * `grantedFrom` permissions below.
 */
final class ScreenPermissions
{
    // ── Relation managers ────────────────────────────────────────────────
    public const BULK_MAIL_RECIPIENTS = 'View:BulkMailCampaignRecipientsRelation';

    public const COURT_MATTERS = 'View:CourtMattersRelation';

    public const LOAN_INSTALLMENTS = 'View:EmployeeLoanInstallmentsRelation';

    public const EMPLOYEE_SALARY = 'View:EmployeeSalaryComponentsRelation';

    public const EMPLOYEE_LEAVE_BALANCE = 'View:EmployeeLeaveBalanceRelation';

    public const EMPLOYEE_FLIGHT_TICKETS = 'View:EmployeeFlightTicketsRelation';

    public const MATTER_LETTERS = 'View:MatterLettersRelation';

    public const MATTER_MINUTES = 'View:MatterMinutesRelation';

    public const PARTY_MATTERS = 'View:PartyMattersRelation';

    public const PAYROLL_PAYSLIPS = 'View:PayrollRunPayslipsRelation';

    public const TYPE_FIELD_DEFINITIONS = 'View:TypeFieldDefinitionsRelation';

    public const TYPE_PROCEDURES = 'View:TypeProceduresRelation';

    public const CONDITION_TEMPLATE_ITEMS = 'View:ConditionTemplateItemsRelation';

    public const PRINT_TEMPLATE_PAGES = 'View:LeasePrintTemplatePagesRelation';

    public const LEASE_INSTALLMENTS = 'View:LeaseInstallmentsRelation';

    public const OWNER_GROUP_PROPERTIES = 'View:OwnerGroupPropertiesRelation';

    public const PROPERTY_UNITS = 'View:PropertyUnitsRelation';

    // ── Matter page tabs ─────────────────────────────────────────────────
    public const MATTER_OVERVIEW_TAB = 'View:MatterOverviewTab';

    public const MATTER_SESSIONS_TAB = 'View:MatterSessionsTab';

    public const MATTER_FEES_TAB = 'View:MatterFeesTab';

    public const MATTER_REQUESTS_TAB = 'View:MatterRequestsTab';

    public const MATTER_FILES_TAB = 'View:MatterFilesTab';

    public const MATTER_LETTERS_TAB = 'View:MatterLettersTab';

    public const MATTER_MINUTES_TAB = 'View:MatterMinutesTab';

    public const MATTER_PROGRESS_TAB = 'View:MatterProgressTab';

    public const MATTER_BULK_MAIL_TAB = 'View:MatterBulkMailTab';

    public const MATTER_EMAILS_TAB = 'View:MatterEmailsTab';

    public const MATTER_WHATSAPP_TAB = 'View:MatterWhatsAppTab';

    public const MATTER_CONTACTS_TAB = 'View:MatterContactsTab';

    public const MATTER_HISTORY_TAB = 'View:MatterHistoryTab';

    // ── Matters list tabs ────────────────────────────────────────────────
    public const MATTERS_ALL_TAB = 'View:MattersAllTab';

    public const MATTERS_IN_PROGRESS_TAB = 'View:MattersInProgressTab';

    public const MATTERS_INITIAL_TAB = 'View:MattersInitialPreparedTab';

    public const MATTERS_FINAL_TAB = 'View:MattersFinalSubmittedTab';

    public const MATTERS_DELETED_TAB = 'View:MattersDeletedTab';

    // ── Parties list tabs ────────────────────────────────────────────────
    public const PARTIES_ALL_TAB = 'View:PartiesAllTab';

    public const PARTIES_PARTIES_TAB = 'View:PartiesPartiesTab';

    public const PARTIES_REPRESENTATIVES_TAB = 'View:PartiesRepresentativesTab';

    public const PARTIES_EXPERTS_TAB = 'View:PartiesExpertsTab';

    public const PARTIES_EMPLOYEES_TAB = 'View:PartiesEmployeesTab';

    public const PARTIES_EXTERNAL_TAB = 'View:PartiesExternalTab';

    // ── Financial Configuration tabs ─────────────────────────────────────
    public const FINANCIAL_INCENTIVE_TAB = 'View:FinancialIncentiveTab';

    public const FINANCIAL_INCENTIVE_RATES_TAB = 'View:FinancialIncentiveRatesTab';

    public const FINANCIAL_TYPE_CONFIGS_TAB = 'View:FinancialTypeConfigurationsTab';

    public const FINANCIAL_EXTRA_RULES_TAB = 'View:FinancialExtraRulesTab';

    public const FINANCIAL_META_ADJUSTMENTS_TAB = 'View:FinancialMetaAdjustmentsTab';

    public const FINANCIAL_PAYROLL_TAB = 'View:FinancialPayrollTab';

    // ── System Settings pages — once its tabs; each page is gated by its tab's permission ──
    public const SETTINGS_MAINTENANCE_TAB = 'View:SystemSettingsMaintenanceTab';

    public const SETTINGS_GENERAL_TAB = 'View:SystemSettingsGeneralTab';

    public const SETTINGS_EMAIL_TAB = 'View:SystemSettingsEmailTab';

    public const SETTINGS_NOTIFICATIONS_TAB = 'View:SystemSettingsNotificationsTab';

    public const SETTINGS_LETTERS_TAB = 'View:SystemSettingsLettersTab';

    // ── Signing PDFs (the Sign PDF page and the signatures & stamps library) ──
    public const SIGN_PDF = 'Use:SignPdf';

    /** Putting the office's (shared) signatures and stamps on a PDF. */
    public const SHARED_SIGNATURES = 'UseShared:SignatureStamp';

    /** Adding, changing and deleting the office's signatures and stamps. */
    public const MANAGE_SHARED_SIGNATURES = 'ManageShared:SignatureStamp';

    /** Splitting a PDF into parts (the Split PDF page), from the computer or the user's own OneDrive. */
    public const SPLIT_PDF = 'Use:SplitPdf';

    /** Merging PDFs into one (the Merge PDF page) — files chosen, or a whole folder — from the computer or OneDrive. */
    public const MERGE_PDF = 'Use:MergePdf';

    /** Making a PDF smaller (the Compress PDF page): its pictures and scans saved again at a lower resolution. */
    public const COMPRESS_PDF = 'Use:CompressPdf';

    /** Accounting → Months and closing: opening a company's books and closing a month. */
    public const CLOSE_BOOK_MONTH = 'Close:BookMonth';

    /** … and opening a closed month again. */
    public const REOPEN_BOOK_MONTH = 'Reopen:BookMonth';

    /** Accounting → VAT return: recording that a period's return was filed. */
    public const FILE_VAT_RETURN = 'File:VatReturn';

    /** … and taking that back. */
    public const WITHDRAW_VAT_RETURN = 'Withdraw:VatReturn';

    /** The PDF tools that work in the browser on a file from the computer or OneDrive. */
    public const PDF_TOOLS = [self::SPLIT_PDF, self::MERGE_PDF, self::COMPRESS_PDF];

    /**
     * Each permission, and the existing permissions whose holders could
     * already see that part — any one of them is enough.
     *
     * @return array<string, list<string>>
     */
    public static function grantedFrom(): array
    {
        $matterViewers = ['View:Matter', 'ViewOwn:Matter', 'ViewAdministered:Matter'];
        $matterListers = ['ViewAny:Matter', 'ViewOwn:Matter', 'ViewAdministered:Matter'];

        return [
            self::BULK_MAIL_RECIPIENTS => ['View:BulkMailCampaign'],
            self::COURT_MATTERS => ['View:Court'],
            self::LOAN_INSTALLMENTS => ['View:EmployeeLoan'],
            self::EMPLOYEE_SALARY => ['View:PayrollRun'],
            self::EMPLOYEE_LEAVE_BALANCE => ['View:PayrollRun'],
            self::EMPLOYEE_FLIGHT_TICKETS => ['View:PayrollRun'],
            self::MATTER_LETTERS => $matterViewers,
            self::MATTER_MINUTES => $matterViewers,
            self::PARTY_MATTERS => ['View:Party'],
            self::PAYROLL_PAYSLIPS => ['View:PayrollRun'],
            self::TYPE_FIELD_DEFINITIONS => ['View:Type'],
            self::TYPE_PROCEDURES => ['View:Type'],
            self::CONDITION_TEMPLATE_ITEMS => ['View:ConditionTemplate'],
            self::PRINT_TEMPLATE_PAGES => ['View:LeasePrintTemplate'],
            self::LEASE_INSTALLMENTS => ['View:Lease'],
            self::OWNER_GROUP_PROPERTIES => ['View:OwnerGroup'],
            self::PROPERTY_UNITS => ['View:Property'],

            self::MATTER_OVERVIEW_TAB => $matterViewers,
            self::MATTER_SESSIONS_TAB => $matterViewers,
            self::MATTER_FEES_TAB => $matterViewers,
            self::MATTER_REQUESTS_TAB => $matterViewers,
            self::MATTER_FILES_TAB => $matterViewers,
            self::MATTER_LETTERS_TAB => $matterViewers,
            self::MATTER_MINUTES_TAB => $matterViewers,
            self::MATTER_PROGRESS_TAB => $matterViewers,
            self::MATTER_BULK_MAIL_TAB => $matterViewers,
            self::MATTER_EMAILS_TAB => $matterViewers,
            self::MATTER_WHATSAPP_TAB => $matterViewers,
            self::MATTER_CONTACTS_TAB => $matterViewers,
            self::MATTER_HISTORY_TAB => $matterViewers,

            self::MATTERS_ALL_TAB => $matterListers,
            self::MATTERS_IN_PROGRESS_TAB => $matterListers,
            self::MATTERS_INITIAL_TAB => $matterListers,
            self::MATTERS_FINAL_TAB => $matterListers,
            self::MATTERS_DELETED_TAB => ['ViewTrashed:Matter'],

            self::PARTIES_ALL_TAB => ['ViewAny:Party'],
            self::PARTIES_PARTIES_TAB => ['ViewAny:Party'],
            self::PARTIES_REPRESENTATIVES_TAB => ['ViewAny:Party'],
            self::PARTIES_EXPERTS_TAB => ['ViewAny:Party'],
            self::PARTIES_EMPLOYEES_TAB => ['ViewAny:Party'],
            self::PARTIES_EXTERNAL_TAB => ['ViewAny:Party'],

            // The Financial Configuration tabs are granted by the migration's
            // own rule (the page's old per-cluster check), not a simple list.
            self::FINANCIAL_INCENTIVE_TAB => [],
            self::FINANCIAL_INCENTIVE_RATES_TAB => [],
            self::FINANCIAL_TYPE_CONFIGS_TAB => [],
            self::FINANCIAL_EXTRA_RULES_TAB => [],
            self::FINANCIAL_META_ADJUSTMENTS_TAB => [],
            self::FINANCIAL_PAYROLL_TAB => [],

            self::SETTINGS_MAINTENANCE_TAB => ['View:SystemSettings'],
            self::SETTINGS_GENERAL_TAB => ['View:SystemSettings'],
            self::SETTINGS_EMAIL_TAB => ['View:SystemSettings'],
            self::SETTINGS_NOTIFICATIONS_TAB => ['View:SystemSettings'],
            self::SETTINGS_LETTERS_TAB => ['View:SystemSettings'],

            // Signing: whoever adds files to matters signs them; whoever looks after the letterheads
            // (where the office's signature and stamp were kept until now) looks after the shared ones.
            self::SIGN_PDF => ['CreateAttachment:Matter'],
            self::SHARED_SIGNATURES => ['CreateAttachment:Matter'],
            self::MANAGE_SHARED_SIGNATURES => ['Update:Letterhead'],
            // Splitting: whoever signs PDFs, as they too add files to matters (and meet the portals' size limits).
            self::SPLIT_PDF => ['CreateAttachment:Matter'],
            // Merging and compressing: whoever splits PDFs — the same work on the way to a portal.
            self::MERGE_PDF => [self::SPLIT_PDF],
            self::COMPRESS_PDF => [self::SPLIT_PDF],

            // Whoever prepares the payroll closes the months; whoever approves it for Finance opens them again.
            self::CLOSE_BOOK_MONTH => ['Generate:PayrollRun'],
            self::REOPEN_BOOK_MONTH => ['FinanceApprove:PayrollRun'],
            // Whoever posts vouchers files the VAT; whoever approves them takes a filing back.
            self::FILE_VAT_RETURN => ['Post:JournalVoucher'],
            self::WITHDRAW_VAT_RETURN => ['Approve:JournalVoucher'],
        ];
    }

    /**
     * A new screen permission, given to every role and user already holding
     * one of the permissions it comes from (grantedFrom(), or $from for a
     * page's own) — for the migration that adds it.
     *
     * @param  list<string>|null  $from
     */
    public static function grant(string $permission, ?array $from = null): void
    {
        $sources = DB::table('permissions')->whereIn('name', $from ?? self::grantedFrom()[$permission] ?? [])->pluck('id');
        $id = DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')->value('id')
            ?? DB::table('permissions')->insertGetId(['name' => $permission, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);

        foreach (DB::table('role_has_permissions')->whereIn('permission_id', $sources)->distinct()->pluck('role_id') as $roleId) {
            DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $id, 'role_id' => $roleId]);
        }

        foreach (DB::table('model_has_permissions')->whereIn('permission_id', $sources)->select(['model_type', 'model_id'])->distinct()->get() as $row) {
            DB::table('model_has_permissions')->insertOrIgnore(['permission_id' => $id, 'model_type' => $row->model_type, 'model_id' => $row->model_id]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return array_keys(self::grantedFrom());
    }

    public static function can(string $permission): bool
    {
        return auth()->user()?->can($permission) ?? false;
    }
}
