<?php

namespace Tests\Feature;

use App\Models\Type;
use App\Services\MMS\CreditorFolderLayout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A matter type's email folders put in line with its own folders, and all of a creditor's correspondence in its folder
 * in the claims folder: what is sent to it under الصادر, what comes from it under الوارد.
 */
class CreditorFolderLayoutTest extends TestCase
{
    use RefreshDatabase;

    /** An insolvency type whose folders were renumbered by hand, its email folders left as they were. */
    private function insolvency(): Type
    {
        $type = Type::factory()->create(['name' => 'إعسار', 'has_creditors' => true]);
        $type->forceFill([
            'onedrive_subfolders' => implode("\n", [
                '{{matter.phase}}/01 السيستم', '{{matter.phase}}/02 {{matter.plaintiff_capacity}}', '{{matter.phase}}/03 الإجراءات',
                '{{matter.phase}}/04 مطالبات الدائنين', '{{matter.phase}}/05 محاضر موقعة', '{{matter.phase}}/06 التقارير',
            ]),
            'onedrive_received_emails' => '{{matter.phase}}/04 الإجراءات/بريد وارد/{{day}}/{{serial}}',
            'onedrive_received_plaintiff' => '{{matter.phase}}/04 الإجراءات/بريد وارد/{{day}}/{{serial}}',
            'onedrive_sent_emails' => '{{matter.phase}}/04 الإجراءات/صادر',
            'onedrive_received_creditors' => '{{matter.phase}}/05 مطالبات الدائنين/{{creditor.number}} {{creditor}}/{{serial}}',
            'onedrive_attachments_creditors' => '{{matter.phase}}/05 مطالبات الدائنين/{{creditor.number}} {{creditor}}/{{serial}}',
            'onedrive_sent_creditors' => '{{matter.phase}}/05 مطالبات الدائنين/{{creditor.number}} {{creditor}}/صادر',
            'onedrive_first_to_creditors' => '{{matter.phase}}/05 مطالبات الدائنين/الرسالة الأولى',
            'onedrive_signed_minutes' => '{{matter.phase}}/06 محاضر موقعة',
            'onedrive_periodic_reports' => '{{matter.phase}}/07 تقارير دورية/تقرير دوري رقم {{number}}',
            'onedrive_attachments_defendant' => '{{matter.phase}}/03 {{matter.defendant_capacity}}',
            'phase_keep_folders' => '05 مطالبات الدائنين',
        ])->save();

        return $type;
    }

    public function test_the_email_folders_follow_the_types_folders_and_a_creditors_correspondence_is_split_into_outgoing_and_incoming(): void
    {
        $type = $this->insolvency();

        $this->assertTrue(CreditorFolderLayout::apply($type));
        $type->refresh();

        // The proceedings and the minutes: as the type's folders number them now.
        $this->assertSame('{{matter.phase}}/03 الإجراءات/بريد وارد/{{day}}/{{serial}}', $type->onedrive_received_emails);
        $this->assertSame('{{matter.phase}}/03 الإجراءات/بريد وارد/{{day}}/{{serial}}', $type->onedrive_received_plaintiff);
        $this->assertSame('{{matter.phase}}/03 الإجراءات/صادر', $type->onedrive_sent_emails);
        $this->assertSame('{{matter.phase}}/05 محاضر موقعة', $type->onedrive_signed_minutes);
        $this->assertSame('04 مطالبات الدائنين', $type->phase_keep_folders);

        // The creditors': each in its own folder in 04 — sent under الصادر, received with their files under الوارد.
        $creditor = '{{matter.phase}}/04 مطالبات الدائنين/{{creditor.number}} {{creditor}}';
        $this->assertSame($creditor.'/الوارد/{{serial}}', $type->onedrive_received_creditors);
        $this->assertSame($creditor.'/الوارد/{{serial}}', $type->onedrive_attachments_creditors);
        $this->assertSame($creditor.'/الصادر', $type->onedrive_sent_creditors);
        $this->assertSame('{{matter.phase}}/04 مطالبات الدائنين/الرسالة الأولى', $type->onedrive_first_to_creditors);

        // Folders the list has none of by that name stay as they are.
        $this->assertSame('{{matter.phase}}/07 تقارير دورية/تقرير دوري رقم {{number}}', $type->onedrive_periodic_reports);
        $this->assertSame('{{matter.phase}}/03 {{matter.defendant_capacity}}', $type->onedrive_attachments_defendant);

        // Run again: nothing left to change.
        $this->assertSame([], CreditorFolderLayout::changes($type));
    }

    public function test_a_type_with_no_creditors_only_has_its_folders_put_in_line(): void
    {
        $type = Type::factory()->create(['name' => 'خبرة', 'has_creditors' => false]);
        $type->forceFill([
            'onedrive_subfolders' => "01 السيستم\n03 – المراسلات",
            'onedrive_sent_emails' => '04 المراسلات/صادر',
        ])->save();

        $this->assertSame(['onedrive_sent_emails' => '03 – المراسلات/صادر'], CreditorFolderLayout::changes($type));
        $this->assertNull($type->onedrive_sent_creditors);
    }

    public function test_the_migration_lays_out_every_types_folders(): void
    {
        $type = $this->insolvency();

        (require database_path('migrations/2020_01_01_000265_creditor_correspondence_folders.php'))->up();

        $this->assertSame('{{matter.phase}}/04 مطالبات الدائنين/{{creditor.number}} {{creditor}}/الصادر', $type->fresh()->onedrive_sent_creditors);
    }
}
