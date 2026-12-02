<?php

namespace Tests\Feature;

use App\Enums\NotificationType;
use App\Enums\RequestStatus;
use App\Enums\RequestType;
use App\Enums\WhatsAppMessageStatus;
use App\Filament\Mms\Actions\Request\ResendRequestWhatsAppAction;
use App\Filament\Mms\RelationManagers\WhatsAppMessagesRelationManager;
use App\Filament\Mms\Resources\MatterRequests\Pages\ViewMatterRequest;
use App\Filament\Mms\Resources\Matters\Pages\ViewMatter;
use App\Models\Matter;
use App\Models\MatterParty;
use App\Models\MatterRequest;
use App\Models\Party;
use App\Models\ReportReviewDelivery;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppTemplate;
use App\Services\MMS\Requests\ReportReviewWhatsApp;
use App\Services\MMS\Requests\RequestWhatsApp;
use App\Services\Notifications\NotificationPreferences;
use App\Services\WhatsAppService;
use App\Support\ScreenPermissions;
use BezhanSalleh\FilamentShield\Support\Utils;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * A request's WhatsApp messages: each one logged (to whom, by whom, Meta's id), its status moved on by Meta's
 * webhook (delivered, read, failed), sent again by hand from the request's page, and listed on the request and
 * in the matter's WhatsApp tab.
 */
class RequestWhatsAppMessagesTest extends TestCase
{
    use RefreshDatabase;

    private User $assistant;

    private User $reviewer;

    private User $admin;

    private Matter $matter;

    private MatterRequest $request;

    /** Whether Meta refuses the next messages. */
    private bool $refuse = false;

    private int $calls = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('attachments');
        Mail::fake();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => Utils::getSuperAdminName(), 'guard_name' => 'web']);
        config(['services.whatsapp.token' => 't', 'services.whatsapp.phone_id' => '99', 'services.whatsapp.app_secret' => 'secret']);

        Http::fake(function (Request $request) {
            $this->calls++;

            return match (true) {
                $this->refuse => Http::response(['error' => ['message' => 'Recipient not on WhatsApp', 'code' => 131026]], 400),
                str_ends_with($request->url(), '/media') => Http::response(['id' => 'media-1']),
                str_ends_with($request->url(), '/messages') => Http::response(['messages' => [['id' => 'wamid.'.$this->calls]]]),
                default => Http::response('', 404),
            };
        });

        $this->assistant = User::factory()->create(['name' => 'Assistant']);
        $assistantParty = Party::factory()->create(['user_id' => $this->assistant->id, 'phone' => ['0500000001']]);
        $this->reviewer = User::factory()->create(['name' => 'Reviewer']);
        Party::factory()->create(['user_id' => $this->reviewer->id, 'phone' => ['0501234567']]);
        $assistantParty->reportReviewers()->attach([$this->reviewer->id]);

        $this->admin = User::factory()->create(['name' => 'Admin']);
        Party::factory()->create(['user_id' => $this->admin->id, 'phone' => ['0507654321']]);
        $this->admin->assignRole('admin');
        NotificationPreferences::make()->saveUser($this->admin, [NotificationType::REQUEST_CREATED->value => ['whatsapp' => true]]);

        WhatsAppTemplate::create([
            'name' => 'Report review', 'purpose' => WhatsAppTemplate::REPORT_REVIEW, 'meta_name' => 'report_review', 'language' => 'ar',
            'header' => 'none', 'body' => 'Report {{matter}}', 'is_active' => true, 'is_default' => true,
            'parameters' => [['name' => 'matter', 'value' => '{{matter}}']],
        ]);

        $this->matter = Matter::factory()->create();
        MatterParty::create(['matter_id' => $this->matter->id, 'party_id' => $assistantParty->id, 'role' => 'expert', 'type' => 'assistant']);
        $this->request = MatterRequest::create(['matter_id' => $this->matter->id, 'request_by' => $this->assistant->id, 'type' => RequestType::REVIEW_REPORT, 'status' => RequestStatus::PENDING, 'comment' => 'Please review']);
    }

    /** Gate::before callbacks accumulate and the first answer wins: only the tests that are not about being refused add it. */
    private function allowEverything(): void
    {
        Gate::before(fn () => true);

        if (! auth()->check()) {
            $this->actingAs(User::factory()->create());
        }
    }

    private function webhook(array $statuses): void
    {
        $body = json_encode(['entry' => [['changes' => [['value' => ['statuses' => $statuses]]]]]]);

        $this->call('POST', '/webhooks/whatsapp', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'secret')], $body)->assertOk();
    }

    public function test_a_new_request_message_is_logged_with_metas_id_and_sent_on_its_own(): void
    {
        $message = WhatsAppService::notifyNewRequest($this->admin, $this->request);

        $this->assertSame(WhatsAppMessageStatus::SENT, $message->status);
        $this->assertStringStartsWith('wamid.', (string) $message->message_id);
        $this->assertSame([$this->matter->id, $this->request->id, $this->admin->id, '971507654321', WhatsAppMessage::NEW_REQUEST, WhatsAppService::NEW_REQUEST_TEMPLATE],
            [$message->matter_id, $message->matter_request_id, $message->user_id, $message->phone, $message->purpose, $message->template]);
        $this->assertNull($message->sent_by);
        $this->assertNotNull($message->sent_at);
    }

    public function test_a_message_meta_refuses_is_logged_as_failed_with_why(): void
    {
        $this->refuse = true;

        $message = WhatsAppService::notifyNewRequest($this->admin, $this->request);

        $this->assertSame(WhatsAppMessageStatus::FAILED, $message->status);
        $this->assertStringContainsString('Recipient not on WhatsApp', (string) $message->error);
        $this->assertNotNull($message->failed_at);
        $this->assertNull($message->message_id);
    }

    public function test_someone_without_a_number_is_logged_as_failed_and_nothing_is_sent(): void
    {
        $nobody = User::factory()->create();

        $message = WhatsAppService::notifyNewRequest($nobody, $this->request);

        $this->assertSame(WhatsAppMessageStatus::FAILED, $message->status);
        $this->assertSame(__('No valid WhatsApp number.'), $message->error);
        $this->assertSame(0, $this->calls);
    }

    public function test_the_report_sent_to_each_reviewer_is_logged(): void
    {
        $result = app(ReportReviewWhatsApp::class)->send($this->request);

        $this->assertSame(1, $result['sent']);
        $message = WhatsAppMessage::query()->where('matter_request_id', $this->request->id)->sole();
        $this->assertSame([$this->reviewer->id, WhatsAppMessage::REPORT_REVIEW, 'report_review', WhatsAppMessageStatus::SENT],
            [$message->user_id, $message->purpose, $message->template, $message->status]);
        // The same id as the delivery whose buttons come back.
        $this->assertSame($message->message_id, ReportReviewDelivery::query()->where('matter_request_id', $this->request->id)->sole()->message_id);
    }

    public function test_the_webhook_moves_a_message_on_to_delivered_then_read_never_back(): void
    {
        $message = WhatsAppService::notifyNewRequest($this->admin, $this->request);

        $this->webhook([['id' => $message->message_id, 'status' => 'delivered', 'timestamp' => '1764650000', 'recipient_id' => '971507654321']]);
        $this->assertSame(WhatsAppMessageStatus::DELIVERED, $message->refresh()->status);
        $this->assertSame(1764650000, $message->delivered_at->getTimestamp());

        $this->webhook([['id' => $message->message_id, 'status' => 'read', 'timestamp' => '1764650100']]);
        // Meta's "sent" arriving late: the message stays read.
        $this->webhook([['id' => $message->message_id, 'status' => 'sent', 'timestamp' => '1764649900']]);

        $message->refresh();
        $this->assertSame(WhatsAppMessageStatus::READ, $message->status);
        $this->assertSame(1764650100, $message->read_at->getTimestamp());
    }

    public function test_read_without_delivered_counts_as_delivered_too(): void
    {
        $message = WhatsAppService::notifyNewRequest($this->admin, $this->request);

        $this->webhook([['id' => $message->message_id, 'status' => 'read', 'timestamp' => '1764650100']]);

        $message->refresh();
        $this->assertSame(WhatsAppMessageStatus::READ, $message->status);
        $this->assertNotNull($message->delivered_at);
    }

    public function test_the_webhook_marks_a_message_failed_with_metas_reason(): void
    {
        $message = WhatsAppService::notifyNewRequest($this->admin, $this->request);

        $this->webhook([['id' => $message->message_id, 'status' => 'failed', 'timestamp' => '1764650000', 'errors' => [['code' => 131047, 'title' => 'Re-engagement message', 'error_data' => ['details' => 'More than 24 hours']]]]]);

        $message->refresh();
        $this->assertSame(WhatsAppMessageStatus::FAILED, $message->status);
        $this->assertStringContainsString('131047', (string) $message->error);
        $this->assertStringContainsString('More than 24 hours', (string) $message->error);
    }

    public function test_a_status_for_a_message_not_logged_here_is_ignored(): void
    {
        $this->webhook([['id' => 'wamid.unknown', 'status' => 'delivered', 'timestamp' => '1764650000']]);

        $this->assertSame(0, WhatsAppMessage::query()->count());
    }

    public function test_the_recipients_are_the_reviewers_and_the_admins_who_get_it_on_whatsapp(): void
    {
        // Admins hear of requests on matters they may view.
        $this->allowEverything();
        $recipients = RequestWhatsApp::recipients($this->request);

        $this->assertSame([$this->reviewer->id => RequestWhatsApp::REVIEWER, $this->admin->id => RequestWhatsApp::ADMIN],
            $recipients->map(fn (array $recipient): string => $recipient['role'])->all());
    }

    public function test_resending_from_the_request_page_logs_each_message_with_who_sent_it(): void
    {
        $this->actingAs($sender = User::factory()->create());
        $this->allowEverything();

        Livewire::test(ViewMatterRequest::class, ['record' => $this->request->id])
            ->assertActionVisible(ResendRequestWhatsAppAction::class)
            ->callAction(ResendRequestWhatsAppAction::class, data: ['recipients' => [$this->reviewer->id, $this->admin->id]])
            ->assertHasNoFormErrors()
            ->assertNotified(__('Sent on WhatsApp.'));

        $messages = WhatsAppMessage::query()->where('matter_request_id', $this->request->id)->orderBy('id')->get();
        $this->assertSame([WhatsAppMessage::REPORT_REVIEW, WhatsAppMessage::NEW_REQUEST], $messages->pluck('purpose')->all());
        $this->assertSame([$sender->id, $sender->id], $messages->pluck('sent_by')->all());
        $this->assertTrue($messages->every(fn (WhatsAppMessage $m): bool => $m->status === WhatsAppMessageStatus::SENT));
    }

    public function test_resending_to_one_person_only_sends_to_them(): void
    {
        $this->allowEverything();

        Livewire::test(ViewMatterRequest::class, ['record' => $this->request->id])
            ->callAction(ResendRequestWhatsAppAction::class, data: ['recipients' => [$this->admin->id]])
            ->assertHasNoFormErrors();

        $this->assertSame([$this->admin->id], WhatsAppMessage::query()->pluck('user_id')->all());
    }

    public function test_a_failed_resend_says_so(): void
    {
        $this->allowEverything();
        $this->refuse = true;

        Livewire::test(ViewMatterRequest::class, ['record' => $this->request->id])
            ->callAction(ResendRequestWhatsAppAction::class, data: ['recipients' => [$this->admin->id]])
            ->assertNotified(__('Some messages were not sent.'));

        $this->assertSame(WhatsAppMessageStatus::FAILED, WhatsAppMessage::query()->sole()->status);
    }

    public function test_resend_is_offered_only_while_the_request_waits_for_a_decision(): void
    {
        $this->allowEverything();
        $this->request->update(['status' => RequestStatus::APPROVED]);

        Livewire::test(ViewMatterRequest::class, ['record' => $this->request->id])
            ->assertActionHidden(ResendRequestWhatsAppAction::class);
    }

    public function test_resend_is_offered_only_to_the_requester_or_whoever_may_change_requests(): void
    {
        $this->assertTrue(RequestWhatsApp::canResend($this->request, $this->assistant));
        $this->assertFalse(RequestWhatsApp::canResend($this->request, User::factory()->create()));

        config(['services.whatsapp.token' => null]);
        $this->assertFalse(RequestWhatsApp::canResend($this->request, $this->assistant));
    }

    public function test_the_message_history_needs_its_own_permission(): void
    {
        $viewer = User::factory()->create();
        Permission::findOrCreate('View:Matter', 'web');
        $viewer->givePermissionTo('View:Matter');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($viewer);
        $this->assertFalse(WhatsAppMessagesRelationManager::canViewForRecord($this->matter, ViewMatter::class));

        Permission::findOrCreate(ScreenPermissions::MATTER_WHATSAPP_TAB, 'web');
        $viewer->givePermissionTo(ScreenPermissions::MATTER_WHATSAPP_TAB);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->assertTrue(WhatsAppMessagesRelationManager::canViewForRecord($this->matter->fresh(), ViewMatter::class));
    }

    public function test_the_history_lists_the_messages_on_the_request_and_on_the_matter(): void
    {
        $this->allowEverything();
        $sent = WhatsAppService::notifyNewRequest($this->admin, $this->request);
        $this->refuse = true;
        $failed = WhatsAppService::notifyNewRequest($this->admin, $this->request);
        $other = WhatsAppMessage::create(['matter_id' => Matter::factory()->create()->id, 'phone' => '971500000000', 'purpose' => WhatsAppMessage::NEW_REQUEST, 'status' => WhatsAppMessageStatus::SENT]);

        Livewire::test(WhatsAppMessagesRelationManager::class, ['ownerRecord' => $this->request, 'pageClass' => ViewMatterRequest::class])
            ->assertCanSeeTableRecords([$sent, $failed])
            ->assertCanNotSeeTableRecords([$other])
            ->assertTableColumnHidden('matter_request_id');

        Livewire::test(WhatsAppMessagesRelationManager::class, ['ownerRecord' => $this->matter, 'pageClass' => ViewMatter::class])
            ->assertCanSeeTableRecords([$sent, $failed])
            ->assertCanNotSeeTableRecords([$other])
            ->assertTableColumnVisible('matter_request_id')
            ->filterTable('status', WhatsAppMessageStatus::FAILED->value)
            ->assertCanSeeTableRecords([$failed])
            ->assertCanNotSeeTableRecords([$sent]);
    }
}
