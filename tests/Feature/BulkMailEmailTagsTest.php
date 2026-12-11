<?php

namespace Tests\Feature;

use App\Enums\BulkMailCampaignStatus;
use App\Filament\Mms\Resources\BulkMailCampaigns\Pages\CreateBulkMailCampaign;
use App\Filament\Mms\Resources\BulkMailCampaigns\Pages\EditBulkMailCampaign;
use App\Filament\Mms\Resources\BulkMailCampaigns\RelationManagers\RecipientsRelationManager;
use App\Filament\Support\EmailTags;
use App\Models\BulkMailCampaign;
use App\Models\BulkMailRecipient;
use App\Models\Matter;
use App\Models\MatterParty;
use App\Models\Party;
use App\Models\User;
use App\Support\Addresses;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\Support\MailSenders;
use Tests\TestCase;

/**
 * Bulk mail's address fields: several addresses typed or pasted at once are each a tag of their own, and a
 * campaign's CC starts with the assistants of the matter it is about.
 */
class BulkMailEmailTagsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        MailSenders::add('test', [
            'username' => 'sender@example.com', 'address' => 'sender@example.com', 'name' => 'Test Sender',
            'password' => 'secret', 'host' => 'mail.example.com', 'port' => 587, 'encryption' => 'tls',
        ]);

        Gate::before(fn () => true);
        Filament::setCurrentPanel(Filament::getPanel('mms'));
        $this->actingAs(User::factory()->create());
    }

    private function assistantOn(Matter $matter, array $email): void
    {
        MatterParty::create([
            'matter_id' => $matter->id, 'role' => 'expert', 'type' => 'assistant',
            'party_id' => Party::factory()->assistant()->create(['email' => $email])->id,
        ]);
    }

    public function test_addresses_separated_by_semicolons_commas_spaces_or_new_lines_are_each_their_own(): void
    {
        $this->assertSame(
            ['a@x.ae', 'b@y.ae', 'c@z.ae', 'd@w.ae', 'e@v.ae'],
            Addresses::split(["a@x.ae; b@y.ae,c@z.ae\nd@w.ae\t A@X.ae ، e@v.ae;;", ' ', 'b@y.ae']),
        );
        $this->assertSame([], Addresses::split(null));
        $this->assertSame(['one@x.ae'], Addresses::split('  one@x.ae  '));
    }

    public function test_the_field_splits_as_typed_and_as_pasted(): void
    {
        $field = EmailTags::make('cc_emails');

        $this->assertSame(EmailTags::SPLIT_KEYS, $field->getSplitKeys());
        $this->assertContains(';', $field->getSplitKeys());
        $this->assertContains(',', $field->getSplitKeys());
        $this->assertStringContainsString('clipboardData', (string) $field->getExtraInputAttributeBag()->get('x-on:paste'));
    }

    public function test_a_campaign_saves_pasted_addresses_each_once_and_refuses_a_wrong_one(): void
    {
        Livewire::test(CreateBulkMailCampaign::class)
            ->fillForm([
                'name' => 'Notice', 'subject' => 'Subject', 'body' => '<p>Body</p>', 'from_sender_key' => 'test',
                'cc_emails' => ['one@x.ae; two@y.ae, ONE@x.ae', "three@z.ae\nfour@w.ae"],
                'bcc_emails' => ['hidden@x.ae;hidden2@x.ae'],
                'daily_send_limit' => 50, 'status' => BulkMailCampaignStatus::Draft,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $campaign = BulkMailCampaign::sole();
        $this->assertSame(['one@x.ae', 'two@y.ae', 'three@z.ae', 'four@w.ae'], $campaign->cc_emails);
        $this->assertSame(['hidden@x.ae', 'hidden2@x.ae'], $campaign->bcc_emails);

        Livewire::test(CreateBulkMailCampaign::class)
            ->fillForm([
                'name' => 'Notice', 'subject' => 'Subject', 'body' => '<p>Body</p>', 'from_sender_key' => 'test',
                'cc_emails' => ['good@x.ae; not-an-address'],
                'daily_send_limit' => 50, 'status' => BulkMailCampaignStatus::Draft,
            ])
            ->call('create')
            ->assertHasFormErrors(['cc_emails.1']);
    }

    public function test_choosing_a_matter_copies_its_assistants_in_and_changing_it_swaps_them(): void
    {
        $first = Matter::factory()->create();
        $this->assistantOn($first, ['amr@firm.ae']);
        $second = Matter::factory()->create();
        $this->assistantOn($second, ['sara@firm.ae']);
        $this->assistantOn($second, ['SARA@firm.ae', 'omar@firm.ae']);

        $this->assertSame(['sara@firm.ae', 'omar@firm.ae'], $second->assistantEmails());

        Livewire::test(CreateBulkMailCampaign::class)
            ->fillForm(['cc_emails' => ['boss@firm.ae']])
            ->fillForm(['matter_id' => $first->id])
            ->assertSchemaStateSet(['cc_emails' => ['boss@firm.ae', 'amr@firm.ae']])
            // Another matter: the first one's assistant out, this one's in — what was typed stays.
            ->fillForm(['matter_id' => $second->id])
            ->assertSchemaStateSet(['cc_emails' => ['boss@firm.ae', 'sara@firm.ae', 'omar@firm.ae']])
            ->fillForm(['matter_id' => null])
            ->assertSchemaStateSet(['cc_emails' => ['boss@firm.ae']]);
    }

    public function test_an_assistant_removed_from_the_cc_stays_removed_when_the_campaign_is_saved(): void
    {
        $matter = Matter::factory()->create();
        $this->assistantOn($matter, ['amr@firm.ae']);
        $campaign = BulkMailCampaign::create([
            'name' => 'Notice', 'subject' => 's', 'body' => 'b', 'from_sender_key' => 'test', 'matter_id' => $matter->id,
            'cc_emails' => [], 'daily_send_limit' => 50, 'status' => BulkMailCampaignStatus::Draft, 'created_by' => auth()->id(),
        ]);

        Livewire::test(EditBulkMailCampaign::class, ['record' => $campaign->getRouteKey()])
            ->assertSchemaStateSet(['cc_emails' => []])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame([], $campaign->fresh()->cc_emails);
    }

    public function test_a_recipient_added_by_hand_takes_several_addresses_at_once(): void
    {
        $campaign = BulkMailCampaign::create([
            'name' => 'Notice', 'subject' => 's', 'body' => 'b', 'from_sender_key' => 'test',
            'daily_send_limit' => 50, 'status' => BulkMailCampaignStatus::Draft, 'created_by' => auth()->id(),
        ]);

        Livewire::test(RecipientsRelationManager::class, ['ownerRecord' => $campaign, 'pageClass' => EditBulkMailCampaign::class])
            ->callAction(TestAction::make('create')->table(), data: [
                'email' => ['claims@bank.ae; legal@bank.ae, claims@bank.ae'],
                'name' => 'Bank',
                'cc_emails' => ['agent@law.ae agent2@law.ae'],
            ])
            ->assertHasNoFormErrors();

        $recipient = BulkMailRecipient::sole();
        $this->assertSame(['claims@bank.ae', 'legal@bank.ae'], $recipient->email);
        $this->assertSame(['agent@law.ae', 'agent2@law.ae'], $recipient->cc_emails);
    }
}
