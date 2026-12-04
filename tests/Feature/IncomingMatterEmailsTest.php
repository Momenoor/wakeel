<?php

namespace Tests\Feature;

use App\Enums\NotificationType as NType;
use App\Enums\ProgressType;
use App\Filament\Mms\Pages\UnfiledEmails;
use App\Filament\Mms\Resources\Matters\Pages\ViewMatter;
use App\Filament\Mms\Resources\Matters\RelationManagers\EmailsRelationManager;
use App\Jobs\EmailJob;
use App\Jobs\FileUnfiledEmail;
use App\Jobs\RegenerateEmail;
use App\Livewire\TabbedDatabaseNotifications;
use App\Models\MailSender;
use App\Models\Matter;
use App\Models\MatterCreditor;
use App\Models\MatterEmail;
use App\Models\MatterOneDriveFolder;
use App\Models\MatterParty;
use App\Models\MatterProgress;
use App\Models\Party;
use App\Models\Setting;
use App\Models\Type;
use App\Models\User;
use App\Services\MMS\Calendar\MatterReferenceMatcher;
use App\Services\MMS\CollectedEmailUndo;
use App\Services\MMS\EmailDownloadLinks;
use App\Services\MMS\ForwardedEmail;
use App\Services\MMS\IncomingEmailMatcher;
use App\Services\MMS\MatterOneDriveFolders;
use App\Services\MMS\MatterReplyCollector;
use App\Services\MMS\ReceivedEmailFiling;
use App\Services\MMS\SenderMailer;
use App\Services\MMS\SentFolder;
use App\Services\Notifications\NotificationPreferences as Prefs;
use App\Support\Tolerant;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Livewire\Livewire;
use Mockery;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\FakeOneDrive;
use Tests\Support\MailSenders;
use Tests\TestCase;

/**
 * Any email from a matter's party — not only replies — kept on its matter
 * when Wakeel is sure which: by its number in the subject or text, a party's
 * name in it, or the sender having only the one matter. Else it waits for a
 * person to choose.
 */
class IncomingMatterEmailsTest extends TestCase
{
    use RefreshDatabase;

    private Matter $first;

    private Matter $second;

    private Party $lawyer;

    private User $user;

    /** @var list<string> OneDrive files put */
    private array $uploads = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->withoutDefer();
        MailSenders::add('iflas', ['username' => 'iflas@jpa.ae', 'address' => 'iflas@jpa.ae', 'name' => 'JPA', 'password' => 'x', 'host' => 'mail.test', 'port' => 587, 'encryption' => 'tls']);
        config([
            'services.outlook' => ['tenant_id' => 'tenant', 'client_id' => 'client', 'client_secret' => 'secret'],
        ]);
        $this->app->instance(SentFolder::class, Mockery::spy(SentFolder::class));
        Gate::before(fn () => true);
        Filament::setCurrentPanel(Filament::getPanel('mms'));

        Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
        $this->user = User::factory()->create()->assignRole('super-admin');
        $this->actingAs($this->user);

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'login.microsoftonline.com')) {
                return Http::response(['access_token' => 'token']);
            }
            if ($request->method() === 'PUT') {
                $this->uploads[] = rawurldecode($request->url());
            }

            return Http::response(['id' => 'folder-id', 'webUrl' => 'https://od/x'], 201);
        });

        // A lawyer on two matters, each against someone else.
        $this->lawyer = Party::factory()->create(['name' => 'مكتب البنا', 'email' => ['Office@AlBanna.ae']]);
        $this->first = $this->matterWith('986', 'شركة المهاد للتجارة');
        $this->second = $this->matterWith('987', 'مؤسسة النخيل');
    }

    private function matterWith(string $number, string $against): Matter
    {
        $matter = Matter::factory()->create(['number' => $number, 'year' => '2026']);
        MatterParty::create(['matter_id' => $matter->id, 'party_id' => $this->lawyer->id, 'role' => 'representative', 'type' => 'plaintiff']);
        MatterParty::create(['matter_id' => $matter->id, 'party_id' => Party::factory()->create(['name' => $against])->id, 'role' => 'party', 'type' => 'defendant']);
        MatterOneDriveFolder::create([
            'matter_id' => $matter->id, 'folder_name' => $number.'-2026', 'status' => MatterOneDriveFolder::CREATED, 'drive_item_id' => 'root-'.$number,
            'party_id' => Party::factory()->assistant()->create(['onedrive_email' => 'amr@firm.ae'])->id,
        ]);

        return $matter;
    }

    private function email(array $attributes = []): array
    {
        return [
            'message_id' => '<m-'.uniqid().'@albanna.ae>', 'references' => [], 'subject' => 'مستندات', 'from' => 'office@albanna.ae', 'from_name' => 'مكتب البنا',
            'to' => ['iflas@jpa.ae'], 'cc' => [], 'at' => now()->toDateTimeString(), 'body' => '<p>مرفق المستندات.</p>',
            'attachments' => [['name' => 'عقد.pdf', 'contents' => '%PDF-contract', 'mime' => 'application/pdf']],
            ...$attributes,
        ];
    }

    private function collect(array ...$emails): int
    {
        return app(MatterReplyCollector::class)->handle($emails, collect(), 'iflas');
    }

    public function test_the_matter_number_in_the_subject_or_text_says_which(): void
    {
        $this->assertSame(2, $this->collect(
            $this->email(['subject' => 'مستندات القضية 987/2026']),
            $this->email(['body' => '<p>بخصوص الدعوى رقم 986 لسنة 2026 مرفق العقد.</p>']),
        ));

        $second = MatterEmail::query()->where('matter_id', $this->second->id)->sole();
        $this->assertSame([MatterEmail::FILED, MatterEmail::BY_SUBJECT], [$second->status, $second->matched_by]);
        $this->assertSame(MatterEmail::BY_BODY, MatterEmail::query()->where('matter_id', $this->first->id)->sole()->matched_by);

        // Its PDF on the matter and in OneDrive; the file it came with in OneDrive only — listed, not kept here.
        $this->assertSame([$second->files[0]['name']], $this->second->attachments()->pluck('name')->all());
        $this->assertStringContainsString(__('Incoming'), $second->files[0]['name']);
        $this->assertContains('عقد.pdf', array_column($second->files, 'name'));
        $this->assertNull(collect($second->files)->firstWhere('name', 'عقد.pdf')['path']);
        $this->assertTrue(collect($this->uploads)->contains(fn (string $url) => str_contains($url, 'عقد.pdf')));
        $this->assertSame([], array_values(array_filter(Storage::disk('public')->allFiles(), fn (string $p) => str_ends_with($p, '.pdf') && ! str_contains($p, 'attachments/emails'))));
        $step = $this->second->progress()->sole();
        $this->assertSame(ProgressType::EMAIL_RECEIVED, $step->type);
        $this->assertSame('مستندات القضية 987/2026', $step->title);

        // Read again: kept once.
        $this->assertSame(0, $this->collect($this->email(['message_id' => '<'.$second->message_id.'>'])));
    }

    public function test_the_other_partys_name_says_which(): void
    {
        $this->collect($this->email(['body' => '<p>ردنا على مذكرة مؤسسة  النخيل.</p>']));

        $email = MatterEmail::sole();
        $this->assertSame([$this->second->id, MatterEmail::BY_PARTY_NAME], [$email->matter_id, $email->matched_by]);
    }

    public function test_a_sender_on_several_matters_with_nothing_to_say_which_waits_for_a_person(): void
    {
        $this->collect($this->email());

        $email = MatterEmail::sole();
        $this->assertNull($email->matter_id);
        $this->assertSame(MatterEmail::PENDING, $email->status);
        $this->assertEqualsCanonicalizing([$this->first->id, $this->second->id], $email->candidates);
        // Nothing on either matter yet; its PDF and file kept aside.
        $this->assertSame(0, $this->first->attachments()->count() + $this->second->attachments()->count());
        $this->assertSame([], $this->uploads);
        $this->assertCount(2, $email->files);
        $this->assertTrue(Storage::disk('public')->exists($email->files[1]['path']));
        // Shown to whoever has one of its matters.
        $this->assertSame(1, MatterEmail::pending([$this->second->id])->count());
        $this->assertSame(0, MatterEmail::pending([$this->second->id + 100])->count());

        // The matters it may be about, as a bullet list — in the table and in the note to the people who can choose.
        Livewire::test(UnfiledEmails::class)
            ->assertTableColumnExists('candidates', fn ($column) => $column->isBulleted() && $column->isListWithLineBreaks() && ! $column->isBadge(), $email);
        $body = MatterReplyCollector::bullets(['Subject', new HtmlString('It may be about:'.MatterReplyCollector::bullets(['2026/1', '2026/2'])->toHtml())])->toHtml();
        $this->assertStringContainsString('<li>It may be about:<ul', $body);
        $this->assertSame(2, substr_count($body, '<ul'));

        // A person chooses.
        Livewire::test(UnfiledEmails::class)
            ->assertCanSeeTableRecords([$email])
            ->callAction(TestAction::make('file')->table($email), ['matter_id' => $this->first->id])
            ->assertHasNoFormErrors();

        $email->refresh();
        $this->assertSame([$this->first->id, MatterEmail::FILED, MatterEmail::BY_HAND], [$email->matter_id, $email->status, $email->matched_by]);
        // The PDF with the matter's attachments; the file it came with in OneDrive only.
        $this->assertNotContains('عقد.pdf', $this->first->attachments()->pluck('name')->all());
        $this->assertSame(1, $this->first->attachments()->count());
        $this->assertContains('عقد.pdf', array_column($email->files, 'name'));
        $this->assertSame(ProgressType::EMAIL_RECEIVED, $this->first->progress()->sole()->type);
        $this->assertCount(2, $this->uploads);
        $this->assertTrue(collect($this->uploads)->contains(fn (string $url) => str_contains($url, 'عقد.pdf')));
        // Moved, not copied.
        $this->assertSame([], Storage::disk('public')->allFiles('email-unfiled'));
    }

    public function test_one_about_no_matter_is_set_aside(): void
    {
        $this->collect($this->email());
        $email = MatterEmail::sole();

        Livewire::test(UnfiledEmails::class)->callAction(TestAction::make('dismiss')->table($email));

        $this->assertSame(MatterEmail::DISMISSED, $email->refresh()->status);
        $this->assertSame([], Storage::disk('public')->allFiles('email-unfiled'));
        Livewire::test(UnfiledEmails::class)->assertCanNotSeeTableRecords([$email]);
    }

    public function test_a_sender_with_one_matter_is_that_matters_unless_the_email_names_another(): void
    {
        MatterParty::query()->where('matter_id', $this->second->id)->where('party_id', $this->lawyer->id)->delete();

        $this->collect($this->email());
        $this->assertSame([$this->first->id, MatterEmail::BY_ADDRESS], [MatterEmail::sole()->matter_id, MatterEmail::sole()->matched_by]);

        // Its subject names a matter that is not theirs, the only one with that number: it is that matter's.
        $this->collect($this->email(['subject' => 'بخصوص 987/2026', 'message_id' => '<other-1@albanna.ae>']));
        $byNumber = MatterEmail::query()->latest('id')->first();
        $this->assertSame([$this->second->id, MatterEmail::FILED, MatterEmail::BY_SUBJECT], [$byNumber->matter_id, $byNumber->status, $byNumber->matched_by]);

        // Only in the text, the only one named: also that matter's.
        $this->collect($this->email(['body' => '<p>بخصوص 987/2026</p>', 'message_id' => '<other-2@albanna.ae>']));
        $byText = MatterEmail::query()->latest('id')->first();
        $this->assertSame([$this->second->id, MatterEmail::BY_BODY], [$byText->matter_id, $byText->matched_by]);

        // Two matters named in the text, neither theirs: not sure — a person decides.
        Matter::factory()->create(['number' => '1500', 'year' => '2026']);
        Matter::factory()->create(['number' => '1501', 'year' => '2026']);
        $this->collect($this->email(['body' => '<p>بخصوص 1500/2026 و 1501/2026</p>', 'message_id' => '<other-3@albanna.ae>']));
        $this->assertSame(MatterEmail::PENDING, MatterEmail::query()->latest('id')->first()->status);
    }

    /** An assistant (a user with a profile) on the matter. */
    private function assistantOn(Matter $matter): User
    {
        $user = User::factory()->create();
        $party = Party::factory()->assistant()->create(['user_id' => $user->id]);
        MatterParty::create(['matter_id' => $matter->id, 'party_id' => $party->id, 'role' => 'expert', 'type' => 'assistant']);

        return $user;
    }

    public function test_an_email_that_arrives_is_told_to_the_assistant_and_the_super_admins_by_default(): void
    {
        $assistant = $this->assistantOn($this->second);
        $otherAdmin = User::factory()->create()->assignRole('super-admin');
        $stranger = User::factory()->create();

        // Filed by itself: the number in the subject.
        $this->collect($this->email(['subject' => 'مستندات القضية 987/2026']));

        $this->assertSame(1, $assistant->notifications()->count());
        $this->assertSame(1, $this->user->notifications()->count());
        $this->assertSame(1, $otherAdmin->notifications()->count());
        $this->assertSame(0, $stranger->notifications()->count());

        // Waiting for a person to choose: the assistants of the matters it may be about, and the super admins, are asked.
        $this->assistantOn($this->first);
        $this->collect($this->email(['message_id' => '<pending-1@albanna.ae>']));
        $this->assertSame(2, $otherAdmin->notifications()->count());
        $this->assertTrue($otherAdmin->notifications()->get()->contains(fn ($note) => str_starts_with((string) ($note->data['title'] ?? ''), 'Which matter is this email from')));
    }

    public function test_an_email_is_told_only_to_those_who_want_it_in_the_bell(): void
    {
        $muted = $this->assistantOn($this->second);
        $kept = $this->assistantOn($this->second);
        Prefs::make()->saveUser($muted, [NType::MATTER_EMAIL_RECEIVED->value => ['bell' => false], NType::MATTER_EMAIL_UNFILED->value => ['bell' => false]]);
        Prefs::make()->saveUser($kept, [NType::MATTER_EMAIL_RECEIVED->value => ['bell' => false]]);
        // Mandatory for their role: told whatever they chose.
        $role = Role::create(['name' => 'assistants', 'guard_name' => 'web']);
        Prefs::make()->saveRole($role, [NType::MATTER_EMAIL_RECEIVED->value => ['bell' => Prefs::LOCKED]]);
        $kept->assignRole($role);

        $this->collect($this->email(['subject' => 'مستندات القضية 987/2026']));

        $this->assertSame(0, $muted->notifications()->count());
        $note = $kept->refresh()->notifications()->sole();
        $this->assertSame(NType::MATTER_EMAIL_RECEIVED->value, $note->data['viewData'][NType::DATA_KEY]);
        $this->assertSame(['View'], array_column($note->data['actions'], 'label'));
        // The super admins keep theirs, with the bullets as before.
        $this->assertStringContainsString('<li>', (string) $this->user->notifications()->sole()->data['body']);

        // Asked to choose a matter: the same for that type.
        $this->assistantOn($this->first);
        $this->collect($this->email(['message_id' => '<pending-1@albanna.ae>']));
        $this->assertSame(0, $muted->notifications()->count());
        $this->assertSame(NType::MATTER_EMAIL_UNFILED->value, $this->user->notifications()->get()->first(fn ($note) => str_starts_with((string) $note->data['title'], 'Which matter is this email from'))->data['viewData'][NType::DATA_KEY]);
    }

    public function test_filing_by_hand_tells_the_people_of_the_matter_and_keeps_it_in_the_filers_emails_tab(): void
    {
        $assistant = $this->assistantOn($this->first);
        $this->collect($this->email());
        $email = MatterEmail::sole();
        // Asked which matter it is about.
        $this->assertSame(1, $assistant->unreadNotifications()->count());
        $otherAdmin = User::factory()->create()->assignRole('super-admin');

        Livewire::test(UnfiledEmails::class)->callAction(TestAction::make('file')->table($email), ['matter_id' => $this->first->id]);

        // The question answered, for everyone; the email on its matter told, about emails.
        $emails = fn (User $user) => TabbedDatabaseNotifications::onlyEmails($user->notifications())
            ->where('data->viewData->'.NType::DATA_KEY, NType::MATTER_EMAIL_RECEIVED->value);
        $this->assertSame(1, $assistant->unreadNotifications()->count());
        $this->assertSame(1, $emails($assistant)->whereNull('read_at')->count());
        $this->assertSame(1, $emails($otherAdmin)->count());
        // $this->user filed it: in their Emails tab too, already read.
        $this->assertSame(1, $emails($this->user)->whereNotNull('read_at')->count());
        $this->assertSame(0, $this->user->unreadNotifications()->count());
    }

    public function test_filing_by_hand_runs_in_the_background_once_and_tells_who_filed_it(): void
    {
        $this->collect($this->email());
        $email = MatterEmail::sole();
        config(['queue.default' => 'database']);
        $queue = Queue::getFacadeRoot();
        Queue::fake();

        Livewire::test(UnfiledEmails::class)
            ->callAction(TestAction::make('file')->table($email), ['matter_id' => $this->first->id])
            ->assertNotified(__('Being filed on matter :matter: you are told in the bell when it is done.', ['matter' => $this->first->year.'/'.$this->first->number]))
            // Being filed: said so, and not filed twice.
            ->assertSee(__('Being filed…'))
            ->assertActionHidden(TestAction::make('file')->table($email));
        Queue::assertPushed(FileUnfiledEmail::class, 1);
        $this->assertSame(MatterEmail::PENDING, $email->fresh()->status);

        // Its turn: filed, and whoever filed it told.
        $job = Queue::pushed(FileUnfiledEmail::class)->sole();
        Queue::swap($queue);
        config(['queue.default' => 'sync']);
        $job->handle();

        $this->assertSame([MatterEmail::FILED, $this->first->id], [$email->fresh()->status, $email->fresh()->matter_id]);
        $this->assertNull(EmailJob::busy($email->id));
        $this->assertSame(1, $this->user->unreadNotifications()->where('data->title', __('Filed on matter :matter.', ['matter' => $this->first->year.'/'.$this->first->number]))->count());

        // Its PDF made again, in the background too: one thing at a time on an email.
        config(['queue.default' => 'database']);
        Queue::fake();
        Livewire::test(EmailsRelationManager::class, ['ownerRecord' => $this->first, 'pageClass' => ViewMatter::class])
            ->callAction(TestAction::make('regenerate')->table($email))
            ->assertNotified(__('Being made again: you are told in the bell when it is done.'))
            ->assertSee(__('PDF being made again…'))
            ->assertActionHidden(TestAction::make('regenerate')->table($email));
        Queue::assertPushed(RegenerateEmail::class, 1);
        $this->assertSame(EmailJob::BUSY, (new FileUnfiledEmail($email->id, $this->second->id, $this->user->id))->start());
    }

    public function test_the_emails_ticked_are_filed_set_aside_or_made_again_together(): void
    {
        // Four from a lawyer on both matters, nothing to say which: all waiting.
        $this->collect(
            $this->email(['message_id' => '<b1@albanna.ae>']),
            $this->email(['message_id' => '<b2@albanna.ae>']),
            $this->email(['message_id' => '<b3@albanna.ae>']),
            $this->email(['message_id' => '<b4@albanna.ae>']),
        );
        [$one, $two, $three, $four] = MatterEmail::orderBy('id')->get()->all();

        Livewire::test(UnfiledEmails::class)
            ->selectTableRecords([$one, $two])->callAction(TestAction::make('fileAll')->table()->bulk(), ['matter_id' => $this->first->id])
            ->selectTableRecords([$three])->callAction(TestAction::make('dismissAll')->table()->bulk());

        $this->assertSame([MatterEmail::FILED, MatterEmail::FILED, MatterEmail::DISMISSED], [$one->fresh()->status, $two->fresh()->status, $three->fresh()->status]);
        $this->assertSame([$this->first->id, $this->first->id], [$one->fresh()->matter_id, $two->fresh()->matter_id]);

        // Made again, each in the background.
        config(['queue.default' => 'database']);
        Queue::fake();
        Livewire::test(UnfiledEmails::class)->selectTableRecords([$four])->callAction(TestAction::make('regenerateAll')->table()->bulk());
        Queue::assertPushed(RegenerateEmail::class, 1);
    }

    public function test_each_sees_all_the_shared_mailboxes_unfiled_emails_or_only_those_of_their_matters_as_set(): void
    {
        $waiting = fn (array $candidates, string $id) => MatterEmail::create(['direction' => MatterEmail::RECEIVED, 'status' => MatterEmail::PENDING, 'sender_key' => 'iflas', 'subject' => 's', 'from' => 'x@y.ae', 'at' => now(), 'candidates' => $candidates, 'message_id' => $id]);
        $theirs = $waiting([$this->first->id], 'u1@y.ae');
        $notTheirs = $waiting([$this->second->id], 'u2@y.ae');
        $user = $this->assistantOn($this->first)->givePermissionTo(Permission::findOrCreate('View:UnfiledEmails'), Permission::findOrCreate('ViewAny:Matter'));

        // Seeing every matter: all of them, unless set otherwise.
        $this->actingAs($user->fresh());
        Livewire::test(UnfiledEmails::class)->assertCanSeeTableRecords([$theirs, $notTheirs]);

        $user->update(['unfiled_all' => false]);
        $this->actingAs($user->fresh());
        Livewire::test(UnfiledEmails::class)->assertCanSeeTableRecords([$theirs])->assertCanNotSeeTableRecords([$notTheirs]);

        // Set to all; but kept from the shared mailboxes, only theirs.
        $user->update(['unfiled_all' => true, 'shared_senders' => false]);
        $this->actingAs($user->fresh());
        Livewire::test(UnfiledEmails::class)->assertCanSeeTableRecords([$theirs])->assertCanNotSeeTableRecords([$notTheirs]);
    }

    public function test_one_kept_from_the_shared_mailboxes_has_no_mailbox_tabs(): void
    {
        $this->collect($this->email(['message_id' => '<t1@albanna.ae>']));
        MailSenders::add('other', ['username' => 'other@jpa.ae', 'address' => 'other@jpa.ae', 'name' => 'Other', 'password' => 'x', 'host' => 'mail.test', 'port' => 587, 'encryption' => 'tls']);

        $this->assertNotSame([], Livewire::test(UnfiledEmails::class)->instance()->getTabs());

        $this->user->update(['shared_senders' => false]);
        $this->actingAs($this->user->fresh());
        $this->assertSame([], Livewire::test(UnfiledEmails::class)->instance()->getTabs());
    }

    public function test_every_email_that_comes_in_filed_or_waiting_is_in_the_bells_emails_tab(): void
    {
        $admin = User::factory()->create()->assignRole('super-admin');
        // The assistant of both matters, seeing their own matters as an assistant does.
        $assistant = $this->assistantOn($this->first);
        MatterParty::create(['matter_id' => $this->second->id, 'party_id' => $assistant->party->id, 'role' => 'expert', 'type' => 'assistant']);
        $assistant->givePermissionTo(Permission::findOrCreate('ViewOwn:Matter'));
        (require database_path('migrations/2020_01_01_000183_assistants_told_of_unfiled_emails.php'))->up();
        $emails = fn (User $user) => TabbedDatabaseNotifications::onlyEmails($user->notifications())->count();
        $both = fn (int $count) => $this->assertSame([$count, $count], [$emails($admin), $emails($assistant->fresh())]);

        // Filed by itself, by the matter's number.
        $this->collect($this->email(['subject' => 'مستندات القضية 987/2026']));
        $both(1);

        // Its matter not certain (the lawyer is on both): waiting in Unfiled emails.
        $this->collect($this->email(['subject' => 'مستندات']));
        $both(2);

        // Filed by hand, and then moved to the other matter: each told.
        $waiting = MatterEmail::where('status', MatterEmail::PENDING)->sole();
        Livewire::test(UnfiledEmails::class)->callAction(TestAction::make('file')->table($waiting), ['matter_id' => $this->first->id]);
        $both(3);
        app(MatterReplyCollector::class)->move($waiting->fresh(), $this->second, $this->user->id);
        $both(4);

        // Nothing about emails out of the Emails tab.
        $this->assertSame($admin->notifications()->count(), $emails($admin));
    }

    public function test_an_email_to_the_wrong_assistant_is_filed_on_its_own_matter_and_told_to_its_assistant(): void
    {
        $theirs = $this->assistantOn($this->second);
        $wrong = $this->assistantOn($this->first);
        MailSenders::add('wrong', ['username' => 'wrong@jpa.ae', 'address' => 'wrong@jpa.ae', 'name' => 'Wrong', 'password' => 'x', 'host' => 'mail.test', 'port' => 587, 'encryption' => 'tls']);

        // To the first matter's assistant's mailbox, about the second matter.
        app(MatterReplyCollector::class)->handle([$this->email(['subject' => 'مستندات القضية 987/2026', 'to' => ['wrong@jpa.ae']])], collect(), 'wrong');

        $this->assertSame($this->second->id, MatterEmail::where('direction', MatterEmail::RECEIVED)->sole()->matter_id);
        $this->assertSame(1, TabbedDatabaseNotifications::onlyEmails($theirs->notifications())->count());
        $this->assertSame(0, $wrong->notifications()->count());
    }

    public function test_a_matter_of_an_old_year_is_named_too(): void
    {
        // Carried over from 2009: 571/2009 read, while years before it are still not matters.
        $old = Matter::factory()->create(['number' => '571', 'year' => '2009']);
        $this->assertSame(2009, MatterReferenceMatcher::firstYear());
        $this->assertSame([$old->id], MatterReferenceMatcher::matterIds('571/2009'));
        $this->assertSame([], MatterReferenceMatcher::references('571/2008'));

        $this->assertSame(1, $this->collect($this->email(['body' => '<p>571/2009</p><p>مرفق المستند.</p>'])));
        $this->assertSame($old->id, MatterEmail::where('direction', MatterEmail::RECEIVED)->sole()->matter_id);
    }

    public function test_one_email_sent_to_two_of_our_mailboxes_as_two_copies_is_kept_once(): void
    {
        MailSenders::add('assistant', ['username' => 'amr@jpa.ae', 'address' => 'amr@jpa.ae', 'name' => 'Amr', 'password' => 'x', 'host' => 'mail.test', 'port' => 587, 'encryption' => 'tls']);
        $email = $this->email(['subject' => 'مستندات القضية 987/2026', 'to' => ['amr@jpa.ae', 'iflas@jpa.ae'], 'at' => '2026-10-27T09:00:00+04:00']);

        // The sender's server made a copy for each address, each its own Message-ID, a minute apart.
        $this->assertSame(1, app(MatterReplyCollector::class)->handle([$email], collect(), 'assistant'));
        $copy = [...$email, 'message_id' => '<copy-'.uniqid().'@albanna.ae>', 'to' => ['iflas@jpa.ae', 'amr@jpa.ae'], 'at' => '2026-10-27T09:01:00+04:00'];
        $this->assertSame(0, $this->collect($copy));
        $this->assertSame(1, MatterEmail::where('direction', MatterEmail::RECEIVED)->count());

        // Sent again later, or to the same mailbox: another email, kept.
        $this->assertSame(1, $this->collect([...$copy, 'message_id' => '<again-'.uniqid().'@albanna.ae>', 'at' => '2026-10-27T10:00:00+04:00']));
        $this->assertSame(1, app(MatterReplyCollector::class)->handle([[...$email, 'message_id' => '<same-box-'.uniqid().'@albanna.ae>']], collect(), 'assistant'));
        $this->assertSame(3, MatterEmail::where('direction', MatterEmail::RECEIVED)->count());
    }

    public function test_an_email_waiting_in_two_mailboxes_tabs_is_done_once_its_copies_set_aside_with_it(): void
    {
        // One email kept twice — each mailbox read at the same moment — waiting in two tabs: kept from one
        // mailbox (as one mailbox keeps each email it has), then each put in the tab it came to.
        $email = $this->email(['at' => '2026-10-27T09:00:00+04:00', 'to' => ['iflas@jpa.ae', 'amr@jpa.ae']]);
        $boxes = [];
        $keep = function (array $message, string $box) use (&$boxes): MatterEmail {
            $this->collect($message);
            $kept = MatterEmail::query()->latest('id')->first();
            $boxes[$kept->id] = $box;

            return $kept;
        };
        $inTabs = function () use (&$boxes): void {
            foreach ($boxes as $id => $box) {
                MatterEmail::whereKey($id)->update(['sender_key' => $box]);
            }
        };
        $first = $keep($email, 'iflas');
        $copy = $keep([...$email, 'message_id' => '<copy-'.uniqid().'@albanna.ae>', 'to' => ['AMR@jpa.ae', 'iflas@jpa.ae'], 'at' => '2026-10-27T09:02:00+04:00'], 'assistant');
        // Not copies: other words, another file, another Cc, or received an hour later.
        $others = [
            $keep([...$email, 'message_id' => '<w-'.uniqid().'@albanna.ae>', 'body' => '<p>مرفق مستند آخر.</p>'], 'assistant'),
            $keep([...$email, 'message_id' => '<f-'.uniqid().'@albanna.ae>', 'attachments' => [['name' => 'عقد.pdf', 'contents' => '%PDF-other']]], 'assistant'),
            $keep([...$email, 'message_id' => '<c-'.uniqid().'@albanna.ae>', 'cc' => ['someone@albanna.ae']], 'assistant'),
            $keep([...$email, 'message_id' => '<t-'.uniqid().'@albanna.ae>', 'at' => '2026-10-27T10:00:00+04:00'], 'assistant'),
            // The same, twice in one mailbox: sent twice.
            $keep([...$email, 'message_id' => '<s-'.uniqid().'@albanna.ae>', 'at' => '2026-10-27T09:01:00+04:00'], 'iflas'),
        ];
        $inTabs();
        $first->refresh();
        $this->assertSame(7, MatterEmail::pending()->count());
        $this->assertSame([$copy->id], $first->copiesOf()->modelKeys());

        // Filed from one tab: gone from the other too, its kept files with it.
        app(MatterReplyCollector::class)->file($first, $this->first);

        $this->assertSame(MatterEmail::DISMISSED, $copy->fresh()->status);
        $this->assertSame([], $copy->fresh()->files);
        $this->assertSame(MatterEmail::FILED, $first->fresh()->status);
        $this->assertEqualsCanonicalizing(array_map(fn (MatterEmail $other) => $other->id, $others), MatterEmail::pending()->pluck('id')->all());

        // Set aside: its copies too.
        $again = $keep([...$email, 'message_id' => '<again-'.uniqid().'@albanna.ae>', 'at' => '2026-10-27T11:00:00+04:00'], 'iflas');
        $againCopy = $keep([...$email, 'message_id' => '<again-copy-'.uniqid().'@albanna.ae>', 'at' => '2026-10-27T11:00:30+04:00'], 'assistant');
        $inTabs();
        $again->refresh();
        app(MatterReplyCollector::class)->dismiss($again);
        $this->assertSame(MatterEmail::DISMISSED, $againCopy->fresh()->status);
    }

    public function test_one_email_in_two_of_our_mailboxes_is_kept_once(): void
    {
        MailSenders::add('assistant', ['username' => 'amr@jpa.ae', 'address' => 'amr@jpa.ae', 'name' => 'Amr', 'password' => 'x', 'host' => 'mail.test', 'port' => 587, 'encryption' => 'tls']);
        $email = $this->email(['subject' => 'مستندات القضية 987/2026', 'to' => ['amr@jpa.ae'], 'cc' => ['iflas@jpa.ae']]);

        // To the assistant, copied to the shared mailbox — and its Message-ID written another way in one of them.
        $this->assertSame(1, app(MatterReplyCollector::class)->handle([$email], collect(), 'assistant'));
        $this->assertSame(0, app(MatterReplyCollector::class)->handle([[...$email, 'message_id' => trim($email['message_id'], '<>')]], collect(), 'iflas'));
        $this->assertSame(1, MatterEmail::where('direction', MatterEmail::RECEIVED)->count());

        // Another run keeping one at this moment: left to it, not kept twice.
        $other = $this->email(['subject' => 'مستندات القضية 987/2026']);
        $lock = Cache::lock('matter-email:'.sha1(mb_strtolower(MatterEmail::messageId($other['message_id']))), 600);
        $lock->get();
        $this->assertSame(0, $this->collect($other));
        $lock->release();
        $this->assertSame(1, $this->collect($other));
        $this->assertSame(2, MatterEmail::where('direction', MatterEmail::RECEIVED)->count());
    }

    public function test_an_email_moved_to_another_matter_is_told_to_its_people(): void
    {
        $this->collect($this->email(['subject' => 'مستندات القضية 987/2026']));
        $email = MatterEmail::where('matter_id', $this->second->id)->sole();
        $assistant = $this->assistantOn($this->first);

        app(MatterReplyCollector::class)->move($email, $this->first, $this->user->id);

        $this->assertSame(1, TabbedDatabaseNotifications::onlyEmails($assistant->unreadNotifications())->count());
        $this->assertSame(0, $this->user->fresh()->unreadNotifications()->where('data->viewData->'.MatterReplyCollector::EMAIL_KEY, $email->id)->count());
    }

    public function test_the_matter_lists_its_emails_sent_and_received_each_to_open(): void
    {
        $this->collect($this->email(['subject' => 'مستندات القضية 987/2026']));
        MatterEmail::recordSent($this->second->id, null, 'iflas', 'sent-1', 'خطاب إلى المحكمة', ['court@dubai.ae'], $this->user->id);
        // Waiting for a matter, and set aside: not on any.
        $this->collect($this->email(['message_id' => '<pending-1@albanna.ae>']));
        $received = MatterEmail::where('direction', MatterEmail::RECEIVED)->where('matter_id', $this->second->id)->sole();
        $sent = MatterEmail::where('direction', MatterEmail::SENT)->sole();

        $page = Livewire::test(EmailsRelationManager::class, [
            'ownerRecord' => $this->second,
            'pageClass' => ViewMatter::class,
        ]);

        $page->assertCanSeeTableRecords([$received, $sent])
            ->assertCountTableRecords(2)
            ->filterTable('direction', MatterEmail::RECEIVED)
            ->assertCanSeeTableRecords([$received])
            ->assertCanNotSeeTableRecords([$sent])
            ->removeTableFilters();

        // What of each is in OneDrive: the PDF, the original (.eml), the files it came with.
        $page->assertTableColumnStateSet('pdf_saved', 'Saved', $received)
            ->assertTableColumnStateSet('eml_saved', 'Not saved', $received)
            ->assertTableColumnStateSet('attachments_saved', 'Saved', $received)
            // One that went out: its PDF and what it went with — not yet noted here; it has no original (.eml).
            ->assertTableColumnStateSet('pdf_saved', 'Not checked', $sent)
            ->assertTableColumnStateSet('eml_saved', null, $sent)
            ->assertTableColumnStateSet('attachments_saved', 'Not checked', $sent);

        // One that came with nothing; one not saved; one never checked.
        $plain = (new MatterEmail)->forceFill(['direction' => MatterEmail::RECEIVED, 'files' => [['name' => 'a.pdf', 'path' => 'x']], 'onedrive' => ['pdf' => true, 'eml' => false, 'attachments' => 0]]);
        $this->assertSame('Without attachment', $plain->oneDriveLabel('attachments'));
        $with = (clone $plain)->forceFill(['files' => [['name' => 'a.pdf', 'path' => 'x'], ['name' => 'b.pdf', 'path' => 'y'], ['name' => 'c.pdf', 'path' => 'z']]]);
        $this->assertSame('Not saved', $with->oneDriveLabel('attachments'));
        $this->assertSame('Partly saved', $with->forceFill(['onedrive' => ['attachments' => 1]])->oneDriveLabel('attachments'));
        $this->assertSame('Saved', $with->forceFill(['onedrive' => ['attachments' => 2]])->oneDriveLabel('attachments'));
        $this->assertSame('Not checked', $with->forceFill(['onedrive' => null])->oneDriveLabel('attachments'));
        $this->assertSame('Not checked', $with->oneDriveLabel('pdf'));
        // Attached files and links to more beside them: both said, in short.
        $links = ['links' => [['url' => 'https://drive.google.com/file/d/1AbC/view', 'label' => 'a'], ['url' => 'https://we.tl/t-x', 'label' => 'b']]];
        $this->assertSame('Saved · 2 links to save', (clone $with)->forceFill(['onedrive' => ['attachments' => 2], ...$links])->oneDriveLabel('attachments'));
        $this->assertSame('Not saved · 2 links to save', (clone $with)->forceFill(['onedrive' => ['attachments' => 0], ...$links])->oneDriveLabel('attachments'));
        // The PDF of one that came in opens; its details list the files it came with.
        $page->assertActionVisible(TestAction::make('open')->table($received))
            ->assertActionHidden(TestAction::make('open')->table($sent))
            ->assertActionExists(TestAction::make('view')->table($received));

        $page->mountAction(TestAction::make('view')->table($received))
            ->assertMountedActionModalSee([
                $received->files[0]['name'].' ('.__('the email as PDF').')',
                MatterEmail::fileUrl($received->files[0]['path'], $received->files[0]['name']),
                $received->from,
                'PDF in OneDrive', 'EML in OneDrive', 'Not saved', 'Attachments in OneDrive',
            ])
            ->assertMountedActionModalDontSee(__('No file was kept for this email.'));
        // Each OneDrive line with its own value, in order, inside the window.
        $modal = $page->getMountedActionModalHtml();
        $this->assertMatchesRegularExpression('/PDF in OneDrive.*?'.preg_quote((string) $received->oneDriveLabel('pdf'), '/')
            .'.*?EML in OneDrive.*?'.preg_quote((string) $received->oneDriveLabel('eml'), '/')
            .'.*?Attachments in OneDrive.*?'.preg_quote((string) $received->oneDriveLabel('attachments'), '/').'/s', $modal);
        $this->assertStringContainsString('/storage/attachments/emails/'.$this->second->id, Storage::disk('public')->url($received->files[0]['path']));
    }

    public function test_links_to_documents_are_found_and_never_a_signatures(): void
    {
        $signature = '<p>Best regards,<br>Ahmed Ali | <a href="https://albanna.ae">www.albanna.ae</a> | <a href="https://www.linkedin.com/company/albanna">LinkedIn</a>'
            .' | <a href="https://maps.app.goo.gl/abc">Our office</a> | <a href="https://apps.apple.com/app/id1">Download our app</a>'
            .' | <a href="https://albanna.ae/privacy-policy.pdf">Privacy policy</a> | <a href="mailto:office@albanna.ae">office@albanna.ae</a>'
            .' | <a href="'.config('app.url').'/storage/x.pdf">ours</a> | <a href="https://docs.google.com/forms/d/1/viewform">Feedback</a></p>';

        $this->assertSame([], EmailDownloadLinks::in('<p>Please see the attached.</p>'.$signature));

        $links = EmailDownloadLinks::in('<p>The documents:</p><ul>'
            .'<li><a href="https://drive.google.com/file/d/1AbC/view?usp=sharing">العقد الموقع</a></li>'
            .'<li><a href="https://eur01.safelinks.protection.outlook.com/?url='.rawurlencode('https://we.tl/t-XyZ').'&amp;data=05">https://we.tl/t-XyZ</a></li>'
            .'<li><a href="https://court.example.ae/files/%D8%AD%D9%83%D9%85.pdf">https://court.example.ae/files/حكم.pdf</a></li>'
            .'<li><a href="https://portal.example.ae/case/doc?id=7">اضغط هنا للتحميل</a></li></ul>'
            .'<p>Also at https://www.dropbox.com/scl/fi/abc/bundle.zip?dl=0.</p>'.$signature);

        $this->assertSame([
            ['url' => 'https://drive.google.com/file/d/1AbC/view?usp=sharing', 'label' => 'العقد الموقع'],
            ['url' => 'https://we.tl/t-XyZ', 'label' => 'we.tl'],
            ['url' => 'https://court.example.ae/files/%D8%AD%D9%83%D9%85.pdf', 'label' => 'حكم.pdf'],
            ['url' => 'https://portal.example.ae/case/doc?id=7', 'label' => 'اضغط هنا للتحميل'],
            ['url' => 'https://www.dropbox.com/scl/fi/abc/bundle.zip?dl=0', 'label' => 'bundle.zip'],
        ], $links);
    }

    public function test_a_reply_or_forward_does_not_carry_the_links_of_the_email_it_quotes(): void
    {
        $original = '<p>المستندات: <a href="https://drive.google.com/file/d/1AbC/view">ملف القضية</a></p>';
        $outlook = '<div id="appendonsend"></div><hr style="display:inline-block;width:98%"><div id="divRplyFwdMsg" dir="ltr"><font face="Calibri"><b>From:</b> Office Al Banna &lt;office@albanna.ae&gt;<br>'
            .'<b>Sent:</b> Thursday, October 22, 2026 9:15 AM<br><b>To:</b> JPA &lt;iflas@jpa.ae&gt;<br><b>Subject:</b> مستندات الدعوى</font></div>'.$original;
        $gmail = '<div class="gmail_quote"><div dir="ltr" class="gmail_attr">On Thu, 22 Oct 2026 at 09:15, Office Al Banna &lt;office@albanna.ae&gt; wrote:<br></div>'
            .'<blockquote class="gmail_quote">'.$original.'</blockquote></div>';
        $arabic = '<div dir="rtl"><b>من:</b> مكتب البنا<br><b>تاريخ الإرسال:</b> الخميس، 22 أكتوبر 2026<br><b>إلى:</b> JPA<br><b>الموضوع:</b> مستندات الدعوى</div>'.$original;

        // Answered or forwarded, from Outlook, Gmail, an Arabic Outlook: the quoted email's link is not theirs.
        foreach ([$outlook, $gmail, $arabic] as $quoted) {
            $this->assertSame([], EmailDownloadLinks::in(ForwardedEmail::ownPart('<p>تم الاستلام، شكراً.</p>'.$quoted)));
        }

        // Its own link above the quote: that one only.
        $this->assertSame(
            [['url' => 'https://we.tl/t-New', 'label' => 'الرد']],
            EmailDownloadLinks::in(ForwardedEmail::ownPart('<p>مرفق <a href="https://we.tl/t-New">الرد</a>.</p>'.$gmail)),
        );

        // Nothing quoted: all of it.
        $this->assertSame([['url' => 'https://drive.google.com/file/d/1AbC/view', 'label' => 'ملف القضية']], EmailDownloadLinks::in(ForwardedEmail::ownPart($original)));

        // Collected: the reply has none of the original's links.
        $this->collect($this->email(['subject' => 'RE: مستندات القضية 987/2026', 'attachments' => [], 'body' => '<p>تم الاستلام.</p>'.$gmail]));
        $this->assertSame([], MatterEmail::where('matter_id', $this->second->id)->sole()->downloadLinks());
    }

    public function test_an_email_with_its_documents_as_links_says_so_on_the_matters_emails_tab(): void
    {
        $this->collect(
            $this->email(['subject' => 'مستندات القضية 987/2026', 'attachments' => [], 'body' => '<p>المستندات: <a href="https://drive.google.com/file/d/1AbC/view">ملف القضية</a></p>'
                .'<p>Regards, <a href="https://albanna.ae">albanna.ae</a></p>']),
            // Its signature's links only: no download links.
            $this->email(['subject' => 'رد القضية 987/2026', 'attachments' => [], 'body' => '<p>تم الاستلام.</p><p><a href="https://albanna.ae">albanna.ae</a> <a href="https://www.instagram.com/albanna">Instagram</a></p>']),
        );
        [$linked, $plain] = MatterEmail::where('matter_id', $this->second->id)->orderBy('id')->get()->all();

        $this->assertSame([['url' => 'https://drive.google.com/file/d/1AbC/view', 'label' => 'ملف القضية']], $linked->downloadLinks());
        $this->assertSame([], $plain->downloadLinks());

        Livewire::test(EmailsRelationManager::class, ['ownerRecord' => $this->second, 'pageClass' => ViewMatter::class])
            ->assertTableColumnStateSet('attachments_saved', 'Without attachment, 1 download link', $linked)
            ->assertTableColumnStateSet('attachments_saved', 'Without attachment', $plain)
            ->mountAction(TestAction::make('view')->table($linked))
            ->assertMountedActionModalSee(['Download links', 'ملف القضية', 'https://drive.google.com/file/d/1AbC/view']);
    }

    public function test_an_unfiled_email_shows_its_download_links(): void
    {
        // Of no matter it can tell: waiting in Unfiled emails.
        $this->collect($this->email(['attachments' => [], 'body' => '<p>المستندات: <a href="https://we.tl/t-XyZ">رابط التحميل</a></p><p><a href="https://albanna.ae">albanna.ae</a></p>']));
        $this->collect($this->email(['attachments' => [], 'body' => '<p>شكراً</p><p><a href="https://albanna.ae">albanna.ae</a></p>']));
        [$linked, $plain] = MatterEmail::where('status', MatterEmail::PENDING)->orderBy('id')->get()->all();

        Livewire::test(UnfiledEmails::class)
            ->assertActionVisible(TestAction::make('downloadLinks')->table($linked))
            ->assertActionHidden(TestAction::make('downloadLinks')->table($plain))
            ->assertActionHasLabel(TestAction::make('downloadLinks')->table($linked), 'Download links (1)')
            ->mountAction(TestAction::make('downloadLinks')->table($linked))
            ->assertMountedActionModalSee(['رابط التحميل', 'https://we.tl/t-XyZ']);
    }

    public function test_a_collected_email_has_its_original_kept_as_eml(): void
    {
        $eml = "From: office@albanna.ae\r\nSubject: =?UTF-8?B?2YXYs9iq2YbYr9in2Ko=?=\r\n\r\nbody";

        // Filed by itself, waiting for a person, and not about any matter: only the first two are collected.
        $this->collect(
            $this->email(['subject' => 'مستندات 987/2026', 'raw' => fn () => $eml]),
            $this->email(['message_id' => '<held@albanna.ae>', 'raw' => fn () => $eml]),
            $this->email(['message_id' => '<stranger@x.com>', 'from' => 'nobody@x.com', 'raw' => fn () => $eml]),
        );

        // The original email goes to OneDrive only, beside its PDF — not into the system.
        $filed = MatterEmail::where('status', MatterEmail::FILED)->sole();
        $this->assertNull(collect($filed->files)->firstWhere('kind', MatterEmail::SOURCE));
        $this->assertSame([], $this->second->attachments()->where('name', 'like', '%.eml')->pluck('name')->all());
        // (Only the held one, aside for now.)
        $this->assertSame([], array_values(array_filter(Storage::disk('public')->allFiles(), fn (string $path) => str_ends_with($path, '.eml') && ! str_starts_with($path, 'email-unfiled'))));
        $this->assertTrue(collect($this->uploads)->contains(fn (string $url) => str_contains($url, '.eml:/content')));
        $this->assertCount(1, $filed->attachmentFiles());
        $this->assertSame(['pdf' => true, 'eml' => true, 'attachments' => 1], collect($filed->onedrive)->except('folder')->all());

        // Held: kept aside with it for the time being, and filed by hand, it goes to OneDrive and is gone from the system.
        $held = MatterEmail::where('status', MatterEmail::PENDING)->sole();
        $this->assertSame('source', collect($held->files)->last()['kind']);
        $uploads = count($this->uploads);
        Livewire::test(UnfiledEmails::class)->callAction(TestAction::make('file')->table($held), ['matter_id' => $this->first->id]);

        $held->refresh();
        $this->assertSame(['pdf' => true, 'eml' => true, 'attachments' => 1], collect($held->onedrive)->except('folder')->all());
        $this->assertNull(collect($held->files)->firstWhere('kind', 'source'));
        $this->assertSame([], $this->first->attachments()->where('name', 'like', '%.eml')->pluck('name')->all());
        $this->assertCount($uploads + 3, $this->uploads);
        $this->assertTrue(collect(array_slice($this->uploads, $uploads))->contains(fn (string $url) => str_contains($url, '.eml:/content')));
        $this->assertSame([], Storage::disk('public')->allFiles('email-unfiled'));
        $this->assertCount(1, $held->attachmentFiles());
    }

    public function test_a_number_written_with_a_backslash_or_beside_another_of_its_year_says_which(): void
    {
        // The lawyer is on both: only the number can say which.
        $this->collect($this->email(['message_id' => '<bs@albanna.ae>', 'subject' => 'Re: محضر اجتماع الخبرة في الدعوى 987\2026']));
        $this->assertSame($this->second->id, MatterEmail::where('message_id', 'bs@albanna.ae')->value('matter_id'));

        // "1000، 986/2026": 1000/2026 is no matter here, 986/2026 is.
        $this->collect($this->email(['message_id' => '<list@albanna.ae>', 'subject' => 'الدعوتين رقم 1000، 986/2026']));
        $this->assertSame($this->first->id, MatterEmail::where('message_id', 'list@albanna.ae')->value('matter_id'));
    }

    public function test_a_file_named_without_an_extension_is_still_saved_in_onedrive(): void
    {
        // OneDrive refused "Scan 21-10." ("illegal characters"): the dot added before a missing extension.
        $this->collect($this->email(['subject' => 'مستندات 987/2026', 'attachments' => [['name' => 'Scan 21-10', 'contents' => 'x', 'mime' => 'application/octet-stream']]]));

        $this->assertTrue(collect($this->uploads)->contains(fn (string $url) => str_contains($url, '/Scan 21-10:/content')));
        $this->assertFalse(collect($this->uploads)->contains(fn (string $url) => str_contains($url, '.:/content')));
    }

    public function test_a_copy_of_what_the_office_sent_from_wakeel_is_not_kept_from_the_other_mailbox(): void
    {
        MailSenders::add('assistant', ['username' => 'amr@jpa.ae', 'address' => 'amr@jpa.ae', 'name' => 'Amr', 'password' => 'x', 'host' => 'mail.test', 'port' => 587, 'encryption' => 'tls']);
        $copy = fn (array $attributes): array => $this->email(['from' => 'iflas@jpa.ae', 'from_name' => 'JPA', 'to' => ['office@albanna.ae'], 'cc' => ['amr@jpa.ae'], ...$attributes]);

        // A letter sent from Wakeel, copied to the assistant: known by its Message-ID.
        MatterEmail::create(['matter_id' => $this->second->id, 'direction' => MatterEmail::SENT, 'sender_key' => 'iflas', 'message_id' => 'letter-1@jpa.ae', 'subject' => 'خطاب — JPA/2026/987/1', 'to' => ['office@albanna.ae', 'amr@jpa.ae'], 'at' => now()]);
        $this->assertSame(0, app(MatterReplyCollector::class)->handle([$copy(['message_id' => '<letter-1@jpa.ae>', 'subject' => 'خطاب — JPA/2026/987/1'])], collect(), 'assistant'));

        // One sent through Microsoft 365, which gives it an id of its own: known by the mailbox it went from, its
        // subject and whom outside it went to, within minutes.
        MatterEmail::create(['matter_id' => $this->second->id, 'direction' => MatterEmail::SENT, 'sender_key' => 'iflas', 'message_id' => 'AAMkGraphOwnId', 'subject' => 'محضر — JPA/2026/987/2', 'to' => ['office@albanna.ae'], 'at' => now()]);
        $this->assertSame(0, app(MatterReplyCollector::class)->handle([$copy(['message_id' => '<smtp-made@jpa.ae>', 'subject' => 'محضر — JPA/2026/987/2', 'at' => now()->addMinute()->toDateTimeString()])], collect(), 'assistant'));

        // Nothing recorded: each is on its matter already.
        $this->assertSame(0, MatterEmail::query()->where('direction', MatterEmail::RECEIVED)->count());
        $this->assertSame(2, MatterEmail::query()->where('direction', MatterEmail::SENT)->count());
    }

    public function test_an_email_the_office_wrote_from_outlook_to_a_party_is_kept_on_its_matter_as_sent_and_its_reply_with_it(): void
    {
        $amr = User::factory()->create(['email' => 'amr@jpa.ae']);
        $email = $this->email([
            'message_id' => '<outlook-1@jpa.ae>', 'from' => 'amr@jpa.ae', 'from_name' => 'عمرو', 'subject' => 'طلب مستندات — القضية 987/2026',
            'to' => ['office@albanna.ae'], 'cc' => ['iflas@jpa.ae'],
            'attachments' => [['name' => 'طلب.pdf', 'contents' => '%PDF-request', 'mime' => 'application/pdf']],
        ]);

        // Read from the shared mailbox it was copied to: kept as sent on the matter its subject names.
        $this->assertSame(1, $this->collect($email));

        $sent = MatterEmail::query()->where('direction', MatterEmail::SENT)->sole();
        $this->assertSame($this->second->id, $sent->matter_id);
        $this->assertSame(MatterEmail::BY_SUBJECT, $sent->matched_by);
        $this->assertSame($amr->id, $sent->user_id);
        // Amr has no mailbox of his own read: its replies looked for where it was read.
        $this->assertSame('iflas', $sent->sender_key);
        $this->assertSame(['office@albanna.ae'], $sent->to);
        // Its PDF in the sent-emails folder, named as an outgoing email, with the file it went with.
        $this->assertTrue(collect($this->uploads)->contains(fn (string $url) => str_contains($url, __('Outgoing')) && str_contains($url, '.pdf:/content')));
        $this->assertTrue(collect($this->uploads)->contains(fn (string $url) => str_contains($url, 'طلب.pdf')));
        $this->assertSame(1, $this->second->progress()->where('type', ProgressType::EMAIL_SENT)->count());

        // The party's reply to it is kept as its reply.
        $reply = $this->email(['message_id' => '<reply-1@albanna.ae>', 'references' => ['<outlook-1@jpa.ae>'], 'subject' => 'RE: طلب مستندات — القضية 987/2026']);
        $this->assertSame(1, app(MatterReplyCollector::class)->handle([$reply], MatterEmail::query()->where('direction', MatterEmail::SENT)->get(), 'iflas'));
        $this->assertSame($sent->id, MatterEmail::query()->where('direction', MatterEmail::RECEIVED)->sole()->parent_id);

        // The same email read again (another of our mailboxes it was copied to): a copy of what is kept, not kept twice.
        $this->assertSame(0, $this->collect($email));
        $this->assertSame(1, MatterEmail::query()->where('direction', MatterEmail::SENT)->count());
    }

    public function test_an_email_between_office_people_or_about_no_certain_matter_is_left_alone(): void
    {
        // Between two of the office's addresses, though it names a matter.
        $this->assertSame(0, $this->collect($this->email(['from' => 'amr@jpa.ae', 'subject' => 'بخصوص 987/2026', 'to' => ['iflas@jpa.ae']])));
        // To someone outside, about no certain matter (the lawyer is on two).
        $this->assertSame(0, $this->collect($this->email(['from' => 'amr@jpa.ae', 'subject' => 'بخصوص القضيتين', 'to' => ['office@albanna.ae']])));

        $this->assertSame(0, MatterEmail::count());
    }

    public function test_onedrive_can_be_read_for_what_of_an_email_is_there(): void
    {
        $this->collect($this->email(['subject' => 'مستندات القضية 987/2026']));
        $email = MatterEmail::where('status', MatterEmail::FILED)->sole();
        $stem = pathinfo($email->files[0]['name'], PATHINFO_FILENAME);
        $received = MatterOneDriveFolders::receivedEmailsFolder();
        $email->update(['onedrive' => null]);

        // OneDrive has the PDF and the file it came with — not the original.
        Http::swap(new Factory);
        Http::fake(function (Request $request) use ($stem, $received) {
            $url = rawurldecode($request->url());

            return match (true) {
                str_contains($url, 'login.microsoftonline.com') => Http::response(['access_token' => 'token']),
                str_contains($url, '/items/root-987/children') => Http::response(['value' => [['id' => 'recv', 'name' => $received, 'folder' => ['childCount' => 2]]]]),
                str_contains($url, '/items/recv/children') => Http::response(['value' => [
                    ['id' => 'f1', 'name' => $stem.'.pdf', 'file' => ['mimeType' => 'application/pdf']],
                    ['id' => 'sub', 'name' => $stem, 'folder' => ['childCount' => 1]],
                ]]),
                str_contains($url, '/items/sub/children') => Http::response(['value' => [['id' => 'a1', 'name' => 'عقد.pdf', 'file' => ['mimeType' => 'application/pdf']]]]),
                default => Http::response(['value' => []]),
            };
        });

        $this->assertTrue(app(MatterOneDriveFolders::class)->checkEmails($this->second, [$email]));

        $email->refresh();
        $this->assertSame([true, false, 1], [$email->onedrive['pdf'], $email->onedrive['eml'], $email->onedrive['attachments']]);
        $this->assertNotNull($email->onedrive['checked_at']);
        $this->assertSame(['Saved', 'Not saved', 'Saved'], [$email->oneDriveLabel('pdf') === 'Saved' ? 'Saved' : 'x', $email->oneDriveLabel('eml'), $email->oneDriveLabel('attachments')]);

        // No OneDrive folder on the matter: nothing to read, nothing changed.
        MatterOneDriveFolder::query()->where('matter_id', $this->second->id)->get()->each->delete();
        $this->assertFalse(app(MatterOneDriveFolders::class)->checkEmails($this->second, [$email]));
    }

    public function test_an_email_is_saved_in_the_folder_structure_set_for_the_matter(): void
    {
        $this->second->update(['custom_fields' => ['phase' => 'التنفيذ']]);
        Setting::set(MatterOneDriveFolders::RECEIVED_EMAILS, '{{matter.custom.phase}}/01 system + 02/{{matter.plaintiff_capacity}}', 'onedrive');
        Setting::clearCache();

        $this->collect($this->email(['subject' => 'مستندات القضية 987/2026']));

        // The folders made inside the matter's folder, one in the other, in that order.
        $made = Http::recorded()
            ->filter(fn ($pair) => $pair[0]->method() === 'POST' && str_contains($pair[0]->url(), '/children'))
            ->map(fn ($pair) => $pair[0]->data()['name'] ?? null)
            ->values()
            ->all();
        $capacity = Type::sideLabel($this->second->type, 'plaintiff');
        $this->assertSame(['التنفيذ', '01 system + 02', $capacity], array_slice($made, 0, 3));

        // And what is saved there is found there.
        $email = MatterEmail::where('status', MatterEmail::FILED)->sole();
        $this->assertSame(['pdf' => true, 'eml' => false, 'attachments' => 1], collect($email->onedrive)->except('folder')->all());
    }

    public function test_emails_of_a_day_are_saved_in_that_days_folder(): void
    {
        Setting::set(MatterOneDriveFolders::RECEIVED_EMAILS, 'واردة/{{day}}', 'onedrive');
        Setting::clearCache();

        $this->collect(
            $this->email(['subject' => 'القضية 987/2026 أولى', 'at' => '2026-10-16 09:00:00']),
            $this->email(['subject' => 'القضية 987/2026 ثانية', 'at' => '2026-10-16 15:00:00', 'message_id' => '<two@albanna.ae>']),
            $this->email(['subject' => 'القضية 987/2026 ثالثة', 'at' => '2026-10-17 09:00:00', 'message_id' => '<three@albanna.ae>']),
        );

        $made = Http::recorded()
            ->filter(fn ($pair) => $pair[0]->method() === 'POST' && str_contains($pair[0]->url(), '/children'))
            ->map(fn ($pair) => $pair[0]->data()['name'] ?? null)
            ->unique()
            ->values()
            ->all();
        $this->assertContains('2026-10-16', $made);
        $this->assertContains('2026-10-17', $made);

        // Each in its day's folder when checked, too.
        $emails = MatterEmail::where('status', MatterEmail::FILED)->orderBy('at')->get();
        $this->assertSame(
            ['واردة/2026-10-16', 'واردة/2026-10-16', 'واردة/2026-10-17'],
            $emails->map(fn (MatterEmail $e) => MatterOneDriveFolders::receivedEmailsFolderFor($this->second, $e->at))->all(),
        );
    }

    public function test_with_only_the_day_as_the_structure_the_email_goes_in_that_days_folder_not_the_main_folder(): void
    {
        $od = (new FakeOneDrive)->install();
        // The matter's folder, really there.
        $main = $od->ensure('Work/Matters/2026-987');
        MatterOneDriveFolder::where('matter_id', $this->second->id)->update(['drive_item_id' => $main]);
        Setting::set(MatterOneDriveFolders::RECEIVED_EMAILS, '{{day}}', 'onedrive');
        Setting::clearCache();

        $this->collect($this->email(['subject' => 'مستندات القضية 987/2026', 'at' => '2026-10-16 09:00:00']));

        $files = array_values(array_filter($od->tree(), fn (string $path) => str_contains($path, '.pdf')));
        $this->assertNotEmpty($files, 'nothing was saved in OneDrive');
        // Every file is under that day's folder — none directly in the matter's folder.
        foreach ($files as $path) {
            $this->assertStringStartsWith('Work/Matters/2026-987/2026-10-16/', $path);
        }
    }

    public function test_with_no_onedrive_folder_the_file_it_came_with_is_kept_in_the_system_so_it_is_not_lost(): void
    {
        MatterOneDriveFolder::query()->where('matter_id', $this->second->id)->get()->each->delete();

        $this->collect($this->email(['subject' => 'مستندات القضية 987/2026']));

        $email = MatterEmail::where('matter_id', $this->second->id)->sole();
        $contract = collect($email->files)->firstWhere('name', 'عقد.pdf');
        $this->assertNotNull($contract['path']);
        $this->assertTrue(Storage::disk('public')->exists($contract['path']));
        $this->assertContains('عقد.pdf', $this->second->attachments()->pluck('name')->all());
        $this->assertSame('Not saved', $email->oneDriveLabel('attachments'));
    }

    public function test_a_matter_with_no_onedrive_folder_gets_the_email_to_download_by_hand(): void
    {
        Setting::set(MatterOneDriveFolders::ENABLED, true, 'onedrive');
        MatterOneDriveFolder::query()->where('matter_id', $this->second->id)->get()->each->delete();
        // Someone to tell: a person of the matter.
        $user = User::factory()->create();
        $party = Party::factory()->create(['user_id' => $user->id]);
        MatterParty::create(['matter_id' => $this->second->id, 'party_id' => $party->id, 'role' => 'expert', 'type' => 'certified']);

        $this->collect($this->email(['subject' => 'مستندات القضية 987/2026']));

        $notice = $user->notifications()->sole();
        $actions = array_column($notice->data['actions'], 'name');
        $this->assertContains('download', $actions);
        $download = collect($notice->data['actions'])->firstWhere('name', 'download');
        // Through the attachment controller (who may see the matter), not a public address.
        $urls = $this->second->attachments()->where('path', 'like', 'attachments/emails/'.$this->second->id.'/%')->get()->map->url()->all();
        $this->assertContains($download['url'], $urls);
        $this->assertStringContainsString('Not saved in OneDrive', $notice->data['body']);
    }

    public function test_a_sender_on_several_matters_writing_the_number_of_one_they_are_not_on_is_filed_there_by_the_subject(): void
    {
        $third = Matter::factory()->create(['number' => '1500', 'year' => '2026']);

        $this->collect($this->email(['subject' => 'رد: الدعوى رقم 1500 لسنة 2026 إجراءات الإعسار - دبي الابتدائية / إشعار بمأمورية الخبرة وطلب مستندات']));

        $email = MatterEmail::sole();
        $this->assertSame([$third->id, MatterEmail::FILED, MatterEmail::BY_SUBJECT], [$email->matter_id, $email->status, $email->matched_by]);

        // Two matters share the number and year: which? — a person decides, the sender's matters or not.
        Matter::factory()->create(['number' => '1500', 'year' => '2026']);
        $this->collect($this->email(['subject' => 'بخصوص 1500/2026', 'message_id' => '<dup@albanna.ae>']));
        $held = MatterEmail::query()->latest('id')->first();
        $this->assertSame(MatterEmail::PENDING, $held->status);
        // …among the matters with that number.
        $this->assertCount(2, $held->candidates);
        $this->assertContains($third->id, $held->candidates);
    }

    public function test_only_a_partys_emails_are_kept(): void
    {
        // A stranger; one of the office's experts; the office's own mailbox; one with no id.
        $expert = Party::factory()->create(['email' => ['expert@jpa.ae']]);
        MatterParty::create(['matter_id' => $this->first->id, 'party_id' => $expert->id, 'role' => 'expert', 'type' => 'certified']);

        $this->assertSame(0, $this->collect(
            $this->email(['from' => 'someone@gmail.com', 'subject' => 'مرحبا']),
            $this->email(['from' => 'expert@jpa.ae', 'subject' => '986/2026']),
            $this->email(['from' => 'iflas@jpa.ae', 'subject' => '986/2026']),
            $this->email(['message_id' => '', 'subject' => '986/2026']),
        ));
        $this->assertSame(0, MatterEmail::count());
    }

    public function test_someone_on_no_matter_naming_a_matter_is_filed_on_it(): void
    {
        $number = fn (Matter $m): string => $m->number.'/'.$m->year;

        // In the subject; else in the text.
        $this->collect(
            $this->email(['from' => 'clerk@court.ae', 'subject' => 'بخصوص الدعوى '.$number($this->first)]),
            $this->email(['from' => 'newlawyer@x.ae', 'subject' => 'مستندات', 'body' => '<p>الدعوى رقم '.$number($this->second).'</p>']),
        );
        $byFrom = fn (string $address) => MatterEmail::query()->where('from', 'like', '%'.$address.'%')->sole();
        $this->assertSame([$this->first->id, MatterEmail::FILED, MatterEmail::BY_SUBJECT], [$byFrom('clerk@court.ae')->matter_id, $byFrom('clerk@court.ae')->status, $byFrom('clerk@court.ae')->matched_by]);
        $this->assertSame([$this->second->id, MatterEmail::BY_BODY], [$byFrom('newlawyer@x.ae')->matter_id, $byFrom('newlawyer@x.ae')->matched_by]);

        // A number two matters share: a person picks among those two.
        $twin = Matter::factory()->create(['number' => $this->first->number, 'year' => $this->first->year]);
        $this->collect($this->email(['from' => 'other@court.ae', 'subject' => 'بخصوص '.$number($this->first)]));
        $held = $byFrom('other@court.ae');
        $this->assertSame(MatterEmail::PENDING, $held->status);
        $this->assertEqualsCanonicalizing([$this->first->id, $twin->id], array_map('intval', (array) $held->candidates));
    }

    public function test_someone_on_no_matter_naming_a_matters_party_by_name_or_email_is_filed_on_it(): void
    {
        // The defendant's name in the text.
        $this->collect($this->email(['from' => 'clerk@court.ae', 'subject' => 'إخطار', 'body' => '<p>بشأن شركة المهاد للتجارة</p>']));
        $byName = MatterEmail::query()->latest('id')->first();
        $this->assertSame([$this->first->id, MatterEmail::FILED, MatterEmail::BY_PARTY_NAME], [$byName->matter_id, $byName->status, $byName->matched_by]);

        // The defendant's email address in the text.
        $defendant = $this->second->parties()->wherePivot('role', 'party')->firstOrFail();
        $defendant->update(['email' => ['legal@nakheel.ae']]);
        $this->collect($this->email(['from' => 'bank@x.ae', 'subject' => 'كشف حساب', 'body' => '<p>المرسل إلى legal@nakheel.ae</p>', 'message_id' => '<bank@x.ae>']));
        $this->assertSame($this->second->id, MatterEmail::query()->latest('id')->first()->matter_id);

        // A name on both: a person picks among the two.
        MatterParty::create(['matter_id' => $this->second->id, 'party_id' => $this->first->parties()->wherePivot('role', 'party')->firstOrFail()->id, 'role' => 'party', 'type' => 'defendant']);
        $this->collect($this->email(['from' => 'other@court.ae', 'subject' => 'إخطار', 'body' => '<p>شركة المهاد للتجارة</p>', 'message_id' => '<two@court.ae>']));
        $held = MatterEmail::query()->latest('id')->first();
        $this->assertSame(MatterEmail::PENDING, $held->status);
        $this->assertEqualsCanonicalizing([$this->first->id, $this->second->id], array_map('intval', (array) $held->candidates));
    }

    public function test_an_email_filed_on_the_wrong_matter_is_moved_with_its_files_and_progress(): void
    {
        $od = (new FakeOneDrive)->install();
        MatterOneDriveFolder::where('matter_id', $this->first->id)->update(['drive_item_id' => $od->ensure('Work/2026-986')]);
        MatterOneDriveFolder::where('matter_id', $this->second->id)->update(['drive_item_id' => $od->ensure('Work/2026-987')]);
        Setting::set(MatterOneDriveFolders::RECEIVED_EMAILS, 'واردة', 'onedrive');
        Setting::clearCache();

        $this->collect($this->email(['subject' => 'مستندات القضية 986/2026']));
        $email = MatterEmail::sole();
        $this->assertSame($this->first->id, $email->matter_id);
        $inFirst = $od->names('Work/2026-986/واردة');
        $this->assertNotEmpty($inFirst);

        Livewire::test(EmailsRelationManager::class, [
            'ownerRecord' => $this->first,
            'pageClass' => ViewMatter::class,
        ])->callAction(TestAction::make('move')->table($email), ['matter_id' => $this->second->id])->assertHasNoFormErrors();

        $email->refresh();
        $this->assertSame([$this->second->id, MatterEmail::BY_HAND], [$email->matter_id, $email->matched_by]);
        // Its OneDrive files: out of the first matter's folder, into the other's.
        $this->assertSame([], $od->names('Work/2026-986/واردة'));
        $this->assertSame($inFirst, $od->names('Work/2026-987/واردة'));
        $this->assertTrue($email->onedrive['pdf']);
        // Its PDF with the other matter's attachments; its step in the other's progress.
        $this->assertSame(0, $this->first->attachments()->where('path', $email->files[0]['path'])->count());
        $this->assertSame(1, $this->second->attachments()->where('path', $email->files[0]['path'])->count());
        $this->assertSame([$this->second->id], MatterProgress::query()->where('source_id', $email->id)->where('source_type', $email->getMorphClass())->pluck('matter_id')->all());
    }

    public function test_emails_collected_in_the_last_hours_are_undone_and_read_again_from_then(): void
    {
        $od = (new FakeOneDrive)->install();
        MatterOneDriveFolder::where('matter_id', $this->first->id)->update(['drive_item_id' => $od->ensure('Work/2026-986')]);
        Setting::set(MatterOneDriveFolders::RECEIVED_EMAILS, 'واردة', 'onedrive');
        Setting::clearCache();

        // One that was unread in the mailbox, one already read, one collected long ago.
        $this->collect(
            $this->email(['subject' => 'مستندات 986/2026', 'message_id' => '<unread@albanna.ae>']),
            $this->email(['subject' => 'ملاحظات 986/2026', 'message_id' => '<read@albanna.ae>', 'at' => now()->subDays(3)->toDateTimeString()]),
        );
        $this->collect($this->email(['subject' => 'قديم 986/2026', 'message_id' => '<old@albanna.ae>']));
        $old = MatterEmail::where('message_id', 'old@albanna.ae')->sole();
        $old->forceFill(['created_at' => now()->subHours(5)])->saveQuietly();
        $unread = MatterEmail::where('message_id', 'unread@albanna.ae')->sole();
        // Kept now, the mailbox is not touched, so nothing is noted for an undo to put back.
        $this->assertNull($unread->was_unread);
        // Noted on those kept when the system still marked what it kept as read.
        $unread->forceFill(['was_unread' => true])->saveQuietly();
        MatterEmail::where('message_id', 'read@albanna.ae')->sole()->forceFill(['was_unread' => false])->saveQuietly();
        $this->assertNotEmpty($od->names('Work/2026-986/واردة'));
        Setting::set(MatterReplyCollector::checkedKey('iflas'), now()->toDateTimeString(), 'mail');

        // Made unread again: only the one that was unread.
        $collector = Mockery::mock(MatterReplyCollector::class);
        $collector->shouldReceive('markUnread')->once()->withArgs(fn (MatterEmail $e) => $e->message_id === 'unread@albanna.ae')->andReturn(true);
        $this->app->instance(MatterReplyCollector::class, $collector);

        $result = app(CollectedEmailUndo::class)->undo(2);

        $this->assertSame(['undone' => 2, 'unread' => 1, 'errors' => []], $result);
        // The two gone, with their files, attachments and steps; the old one kept.
        $this->assertSame([$old->id], MatterEmail::pluck('id')->all());
        $this->assertSame(1, $this->first->attachments()->count());
        $this->assertSame(1, MatterProgress::query()->where('source_type', $old->getMorphClass())->count());
        // In OneDrive only the old one's PDF is left.
        $pdfs = array_values(array_filter($od->names('Work/2026-986/واردة'), fn ($n) => str_ends_with($n, '.pdf')));
        $this->assertCount(1, $pdfs);
        $this->assertStringContainsString('قديم', $pdfs[0]);
        // Read again from when the oldest of them arrived (three days back, a backlog), and at once.
        $this->assertTrue(now()->subDays(3)->subMinute()->lt(Setting::get(MatterReplyCollector::checkedKey('iflas'))));
        $this->assertTrue(now()->subDays(3)->addMinute()->gt(Setting::get(MatterReplyCollector::checkedKey('iflas'))));
        $this->assertTrue(MatterReplyCollector::isDue());
    }

    public function test_the_automatic_run_with_nobody_signed_in_still_keeps_the_pdf_with_the_matter(): void
    {
        Auth::forgetGuards();
        $this->assertNull(auth()->id());

        $this->collect($this->email(['subject' => 'مستندات القضية 986/2026']));

        $email = MatterEmail::sole();
        $this->assertNotNull($email->files[0]['path']);
        $attachment = $this->first->attachments()->where('path', $email->files[0]['path'])->sole();
        $this->assertNull($attachment->user_id);
    }

    public function test_a_library_warning_over_an_odd_email_does_not_lose_it(): void
    {
        // What the IMAP decoder and mPDF do with an odd byte or tag: warn — let pass, the work done.
        $this->assertIsString(Tolerant::run(fn () => iconv('UTF-8', 'ASCII//IGNORE', "caf\xE9 ok")));
        $this->assertNull(Tolerant::run(function () {
            $part = [];

            return $part['type'];
        }));

        // Outside it, Laravel still turns a warning into an error.
        $this->expectException(\ErrorException::class);
        $part = [];
        $part['type'];
    }

    public function test_set_to_keep_every_email_a_strangers_goes_to_unfiled_to_file_on_any_matter(): void
    {
        MailSender::query()->where('key', 'iflas')->first()->update(['keep_all_inbox' => true]);
        MailSenders::add('noreply', ['keep_all_inbox' => true]);

        // A stranger's; still never the office's own mailbox's, nor one with no id.
        $this->collect(
            $this->email(['from' => 'someone@gmail.com', 'subject' => 'استفسار']),
            $this->email(['from' => 'iflas@jpa.ae', 'subject' => 'استفسار', 'message_id' => '<own@jpa.ae>']),
            $this->email(['from' => 'other@gmail.com', 'message_id' => '']),
        );

        $email = MatterEmail::sole();
        $this->assertSame([MatterEmail::PENDING, []], [$email->status, (array) $email->candidates]);
        $this->assertStringContainsString('someone@gmail.com', $email->from);
        Livewire::test(UnfiledEmails::class)->assertCanSeeTableRecords([$email]);

        // A tab for each mailbox of the senders list — the one that received the email.
        $other = app(MatterReplyCollector::class);
        $other->handle([$this->email(['from' => 'third@gmail.com', 'message_id' => '<third@gmail.com>'])], collect(), 'noreply');
        $third = MatterEmail::query()->where('sender_key', 'noreply')->sole();
        Livewire::test(UnfiledEmails::class)
            ->assertSee('third@gmail.com')
            // Filament's tabs: each opens its mailbox.
            ->assertSeeHtml('fi-tabs-item')->assertSee('noreply')
            ->set('activeTab', 'noreply')->assertCanSeeTableRecords([$third])->assertCanNotSeeTableRecords([$email])
            ->set('activeTab', 'iflas')->assertCanSeeTableRecords([$email])->assertCanNotSeeTableRecords([$third])
            ->set('activeTab', UnfiledEmails::ALL)->assertCanSeeTableRecords([$email, $third]);
        $tabs = Livewire::test(UnfiledEmails::class)->instance()->mailboxTabs();
        $this->assertSame([2, 1, 1], [$tabs[UnfiledEmails::ALL]['count'], $tabs['iflas']['count'], $tabs['noreply']['count']]);
        // Set aside on the page: the counts follow at once, not on the next visit.
        $page = Livewire::test(UnfiledEmails::class);
        $this->assertEquals(2, $page->instance()->getCachedTabs()[UnfiledEmails::ALL]->getBadge());
        $page->callAction(TestAction::make('dismiss')->table($third));
        $this->assertEquals(1, $page->instance()->getCachedTabs()[UnfiledEmails::ALL]->getBadge());
        $third->refresh();
        // Every mailbox of the list has its tab, with nothing waiting in it too.
        MailSender::create(['driver' => MailSender::MICROSOFT, 'address' => 'empty@jpa.ae', 'name' => 'Empty box', 'key' => 'empty', 'is_active' => true]);
        $this->assertSame(['label' => 'Empty box', 'count' => 0], Livewire::test(UnfiledEmails::class)->instance()->mailboxTabs()['empty']);
        $third->delete();

        // Filed by hand on any matter.
        Livewire::test(UnfiledEmails::class)->callAction(TestAction::make('file')->table($email), ['matter_id' => $this->second->id]);
        $this->assertSame([$this->second->id, MatterEmail::FILED], [$email->refresh()->matter_id, $email->status]);

        // Switched off for the mailbox: a stranger's is left in it again.
        MailSender::query()->where('key', 'iflas')->first()->update(['keep_all_inbox' => false]);
        $this->collect($this->email(['from' => 'someone@gmail.com', 'message_id' => '<later@gmail.com>']));
        $this->assertSame(1, MatterEmail::count());
    }

    public function test_keeping_every_email_is_each_mailboxs_own_choice(): void
    {
        // The shared mailbox keeps everything; the other only what concerns a matter.
        MailSender::query()->where('key', 'iflas')->first()->update(['keep_all_inbox' => true]);
        MailSenders::add('personal', ['address' => 'momen@jpa.ae']);

        $this->assertTrue(MatterReplyCollector::keepsAll('iflas'));
        $this->assertFalse(MatterReplyCollector::keepsAll('personal'));
        // Any one keeping everything: the Unfiled page says so.
        $this->assertTrue(MatterReplyCollector::keepsAll());

        $collector = app(MatterReplyCollector::class);
        $collector->handle([$this->email(['from' => 'stranger@gmail.com', 'message_id' => '<to-shared@gmail.com>'])], collect(), 'iflas');
        $collector->handle([$this->email(['from' => 'stranger@gmail.com', 'message_id' => '<to-personal@gmail.com>', 'to' => ['momen@jpa.ae']])], collect(), 'personal');

        $this->assertSame(['iflas'], MatterEmail::query()->pluck('sender_key')->all());
    }

    public function test_someones_own_mailbox_set_to_only_matters_keeps_no_strangers_email_for_a_party_named_in_it(): void
    {
        $momen = User::factory()->create(['email' => 'momen@jpa.ae']);
        $momen->update(['mailbox_reads' => true, 'mailbox_keeps_all' => false]);
        $own = (string) MailSender::query()->where('user_id', $momen->id)->value('key');
        $collector = app(MatterReplyCollector::class);
        $to = ['to' => ['momen@jpa.ae']];

        // A newsletter naming a company that is a party somewhere: left in the mailbox.
        $collector->handle([$this->email(['from' => 'news@bank.ae', 'subject' => 'عروض', 'body' => '<p>شركة المهاد للتجارة</p>', 'message_id' => '<news@bank.ae>', ...$to])], collect(), $own);
        $this->assertSame(0, MatterEmail::count());

        // One writing a matter's number still is about it; a party's own email still is too.
        $collector->handle([
            $this->email(['from' => 'clerk@court.ae', 'subject' => 'بخصوص 986/2026', 'message_id' => '<clerk@court.ae>', ...$to]),
            $this->email(['subject' => 'مستندات 987/2026', ...$to]),
        ], collect(), $own);
        $this->assertEqualsCanonicalizing([$this->first->id, $this->second->id], MatterEmail::query()->pluck('matter_id')->map(fn ($id) => (int) $id)->all());

        // Set to every email: the name is enough again (and a stranger's waits for them in Unfiled emails).
        $momen->update(['mailbox_keeps_all' => true]);
        $collector->handle([$this->email(['from' => 'news@bank.ae', 'subject' => 'عروض', 'body' => '<p>شركة المهاد للتجارة</p>', 'message_id' => '<news2@bank.ae>', ...$to])], collect(), $own);
        $this->assertSame($this->first->id, (int) MatterEmail::query()->where('message_id', 'news2@bank.ae')->value('matter_id'));

        // The office's shared mailboxes keep naming a matter by its party's name, as before.
        $this->collect($this->email(['from' => 'clerk2@court.ae', 'subject' => 'إخطار', 'body' => '<p>مؤسسة النخيل</p>', 'message_id' => '<clerk2@court.ae>']));
        $this->assertSame($this->second->id, (int) MatterEmail::query()->where('message_id', 'clerk2@court.ae')->value('matter_id'));
    }

    public function test_someones_own_mailbox_added_as_a_shared_one_too_keeps_only_what_they_chose(): void
    {
        // Added in Mail senders to keep every email, before it was theirs; then theirs, set to only matters.
        MailSenders::add('momen-shared', ['address' => 'Momen@jpa.ae', 'keep_all_inbox' => true]);
        $momen = User::factory()->create(['email' => 'momen@jpa.ae']);
        $momen->update(['mailbox_reads' => true, 'mailbox_keeps_all' => false]);

        $this->assertFalse(MatterReplyCollector::keepsAll('momen-shared'));
        app(MatterReplyCollector::class)->handle([
            $this->email(['from' => 'stranger@gmail.com', 'message_id' => '<stranger@gmail.com>', 'to' => ['momen@jpa.ae']]),
            $this->email(['from' => 'news@bank.ae', 'subject' => 'عروض', 'body' => '<p>شركة المهاد للتجارة</p>', 'message_id' => '<news@bank.ae>', 'to' => ['momen@jpa.ae']]),
        ], collect(), 'momen-shared');
        $this->assertSame(0, MatterEmail::count());

        // Their choice to keep every email holds there too; a shared mailbox of its own address alone keeps its own.
        $momen->update(['mailbox_keeps_all' => true]);
        $this->assertTrue(MatterReplyCollector::keepsAll('momen-shared'));
        $momen->update(['mailbox_reads' => false]);
        $this->assertTrue(MatterReplyCollector::keepsAll('momen-shared'));
        MailSender::query()->where('key', 'momen-shared')->update(['keep_all_inbox' => false]);
        SenderMailer::forget();
        $this->assertFalse(MatterReplyCollector::keepsAll('momen-shared'));
    }

    public function test_where_the_one_switch_was_on_every_mailbox_starts_on(): void
    {
        MailSenders::add('second');
        MailSender::query()->update(['keep_all_inbox' => false]);
        Setting::set('mail_keep_all_inbox', true, 'mail');
        $migration = require database_path('migrations/2020_01_01_000175_keep_all_inbox_per_sender.php');

        $migration->down();
        $migration->up();

        $this->assertSame([true, true], MailSender::query()->orderBy('key')->pluck('keep_all_inbox')->all());
    }

    public function test_a_sender_on_the_ignore_list_is_never_read_again(): void
    {
        MailSender::query()->where('key', 'iflas')->first()->update(['keep_all_inbox' => true]);

        // Two from a stranger wait on the Unfiled page; one from their colleague too.
        $this->collect(
            $this->email(['from' => 'News@Shop.com', 'from_name' => 'Shop']),
            $this->email(['from' => 'news@shop.com']),
            $this->email(['from' => 'sales@shop.com']),
        );
        $this->assertSame(3, MatterEmail::pending()->count());

        // "Ignore sender": theirs set aside, the colleague's left.
        $first = MatterEmail::query()->where('from', 'like', '%News@Shop.com%')->firstOrFail();
        Livewire::test(UnfiledEmails::class)->callAction(TestAction::make('ignore')->table($first));
        $this->assertSame(['news@shop.com'], MatterReplyCollector::ignoredSenders());
        $this->assertSame(['sales@shop.com'], MatterEmail::pending()->pluck('from')->map(fn ($from) => MatterEmail::addressOf($from))->all());

        // New ones from them are not read at all — not kept — even a reply or a party's.
        $this->assertSame(0, $this->collect($this->email(['from' => 'NEWS@shop.com'])));
        $this->lawyer->update(['email' => ['news@shop.com']]);
        $this->assertSame(0, $this->collect($this->email(['from' => 'news@shop.com', 'subject' => '986/2026'])));
        $this->assertSame(3, MatterEmail::count());

        // A whole domain.
        Setting::set(MatterReplyCollector::IGNORED, ['@shop.com'], 'mail');
        $this->assertTrue(MatterReplyCollector::isIgnored('anyone@shop.com'));
        $this->assertFalse(MatterReplyCollector::isIgnored('anyone@workshop.com'));
        $this->assertSame('a@b.com', MatterEmail::addressOf('Name <A@b.com>'));
    }

    public function test_names_are_compared_however_the_arabic_is_written(): void
    {
        $this->assertSame(
            IncomingEmailMatcher::normal('مؤسسة  إبراهيم للتجارة'),
            IncomingEmailMatcher::normal('مؤسسه ابراهيم لِلتجارة'),
        );
    }

    public function test_each_user_sees_which_emails_they_have_not_read_and_who_read_each(): void
    {
        $this->collect($this->email(['subject' => 'مستندات القضية 987/2026']));
        $received = MatterEmail::where('direction', MatterEmail::RECEIVED)->sole();
        $sent = MatterEmail::recordSent($this->second->id, null, 'iflas', 'sent-1', 'خطاب إلى المحكمة', ['court@dubai.ae'], $this->user->id);
        $colleague = $this->assistantOn($this->second);

        // Unread by me: the one that came in; the one I sent, I have read. The tab says how many.
        $this->assertSame('1', EmailsRelationManager::getBadge($this->second, ViewMatter::class));
        $page = Livewire::test(EmailsRelationManager::class, ['ownerRecord' => $this->second, 'pageClass' => ViewMatter::class]);
        $page->filterTable('unread_by_me', true)
            ->assertCanSeeTableRecords([$received])
            ->assertCanNotSeeTableRecords([$sent])
            ->removeTableFilters();

        // Its details opened: read by me, and I am listed as its reader.
        $page->mountAction(TestAction::make('view')->table($received));
        $this->assertTrue($received->fresh()->isReadBy($this->user));
        $this->assertNull(EmailsRelationManager::getBadge($this->second, ViewMatter::class));
        Livewire::test(EmailsRelationManager::class, ['ownerRecord' => $this->second, 'pageClass' => ViewMatter::class])
            ->assertTableColumnStateSet('read_by', [$this->user->name], $received)
            ->assertTableColumnStateSet('read_by', [$this->user->name.' ('.__('sent it').')'], $sent)
            // Unread again, for me alone.
            ->callAction(TestAction::make('markUnread')->table($received));
        $this->assertFalse($received->fresh()->isReadBy($this->user));

        // The colleague has their own: both unread, till they mark one read or open the other from the list.
        $this->actingAs($colleague);
        $this->assertSame('2', EmailsRelationManager::getBadge($this->second, ViewMatter::class));
        Livewire::test(EmailsRelationManager::class, ['ownerRecord' => $this->second, 'pageClass' => ViewMatter::class])
            ->callAction(TestAction::make('markRead')->table($sent))
            ->call('markEmailRead', $received->id);
        $this->assertNull(EmailsRelationManager::getBadge($this->second, ViewMatter::class));
        $this->assertEqualsCanonicalizing([$colleague->id], $received->fresh()->reads->pluck('user_id')->all());
    }

    public function test_the_emails_of_a_day_are_numbered_under_their_folder_when_the_structure_says_so(): void
    {
        Setting::set(MatterOneDriveFolders::RECEIVED_EMAILS, 'واردة/{{day}}/{{serial}}', 'onedrive');
        Setting::clearCache();

        $this->collect(
            $this->email(['subject' => 'القضية 987/2026 أولى', 'at' => '2026-10-16 09:00:00']),
            $this->email(['subject' => 'القضية 987/2026 ثانية', 'at' => '2026-10-16 15:00:00', 'message_id' => '<two@albanna.ae>']),
            $this->email(['subject' => 'القضية 987/2026 ثالثة', 'at' => '2026-10-17 09:00:00', 'message_id' => '<three@albanna.ae>']),
        );

        $this->assertSame(
            ['واردة/2026-10-16/1', 'واردة/2026-10-16/2', 'واردة/2026-10-17/1'],
            MatterEmail::where('status', MatterEmail::FILED)->orderBy('at')->get()->map(fn (MatterEmail $email): string => (string) $email->onedrive['folder'])->all(),
        );
        // To compare with where an email already is, the number is left out.
        $this->assertSame('واردة/2026-10-16', MatterOneDriveFolders::receivedEmailsFolderFor($this->second, Carbon::parse('2026-10-16 10:00', config('app.timezone')), nextSerial: false));
    }

    public function test_the_files_an_email_came_with_go_to_the_sides_attachments_folder_while_its_pdf_stays_with_the_emails(): void
    {
        Setting::set(MatterOneDriveFolders::RECEIVED_EMAILS, 'المراسلات', 'onedrive');
        Setting::set(ReceivedEmailFiling::ATTACHMENTS_SETTINGS[ReceivedEmailFiling::PLAINTIFF], '02 المستندات/{{side}}', 'onedrive');
        Setting::clearCache();
        $made = fn (): array => Http::recorded()
            ->filter(fn ($pair) => $pair[0]->method() === 'POST' && str_contains($pair[0]->url(), '/children'))
            ->map(fn ($pair) => $pair[0]->data()['name'] ?? null)
            ->values()
            ->all();

        // The lawyer stands for the plaintiff: its file goes to the plaintiff's documents; the email stays in the correspondence.
        $this->collect($this->email(['subject' => 'مستندات القضية 987/2026']));
        $email = MatterEmail::where('status', MatterEmail::FILED)->sole();
        $capacity = Type::sideLabel($this->second->type, 'plaintiff');
        $this->assertSame('المراسلات', $email->onedrive['folder']);
        $this->assertSame('02 المستندات/'.$capacity, $email->onedrive['attachments_folder']);
        $this->assertSame(['pdf' => true, 'eml' => false, 'attachments' => 1], collect($email->onedrive)->only(['pdf', 'eml', 'attachments'])->all());
        $this->assertContains('02 المستندات', $made());
        $this->assertContains($capacity, $made());
        // No folder of the PDF's name beside it.
        $this->assertNotContains(pathinfo($email->files[0]['name'], PATHINFO_FILENAME), $made());
        Livewire::test(EmailsRelationManager::class, ['ownerRecord' => $this->second, 'pageClass' => ViewMatter::class])
            ->mountAction(TestAction::make('view')->table($email))
            ->assertMountedActionModalSee([__('Attachments folder'), '02 المستندات/'.$capacity]);

        // From no side: the general attachments folder — named for who sent it.
        Setting::set(ReceivedEmailFiling::ATTACHMENTS_SETTINGS[ReceivedEmailFiling::GENERAL], 'المستندات/{{party}}', 'onedrive');
        Setting::clearCache();
        $this->collect($this->email(['from' => 'clerk@court.ae', 'from_name' => 'المحكمة', 'subject' => 'إخطار 987/2026', 'message_id' => '<court@court.ae>']));
        $court = MatterEmail::where('from', 'like', '%clerk@court.ae%')->sole();
        $this->assertSame('المستندات/المحكمة', $court->onedrive['attachments_folder']);

        // Nothing set: beside the PDF, in a folder of its name, as always.
        Setting::set(ReceivedEmailFiling::ATTACHMENTS_SETTINGS[ReceivedEmailFiling::GENERAL], '', 'onedrive');
        Setting::clearCache();
        $this->collect($this->email(['from' => 'other@court.ae', 'from_name' => 'أخرى', 'subject' => 'إخطار ثانٍ 987/2026', 'message_id' => '<other@court.ae>']));
        $other = MatterEmail::where('from', 'like', '%other@court.ae%')->sole();
        $this->assertArrayNotHasKey('attachments_folder', $other->onedrive);
        $this->assertContains(pathinfo($other->files[0]['name'], PATHINFO_FILENAME), $made());
    }

    public function test_a_reply_written_from_outlook_to_an_email_that_came_in_is_kept_beside_it(): void
    {
        Setting::set(MatterOneDriveFolders::RECEIVED_EMAILS, 'واردة/{{day}}', 'onedrive');
        Setting::set(MatterOneDriveFolders::SENT_EMAILS, 'صادرة', 'onedrive');
        Setting::clearCache();
        User::factory()->create(['email' => 'amr@jpa.ae']);

        $this->collect($this->email(['message_id' => '<claim-1@albanna.ae>', 'subject' => 'مطالبة في القضية 987/2026', 'at' => '2026-10-16 09:00:00']));
        $received = MatterEmail::where('direction', MatterEmail::RECEIVED)->sole();
        $this->assertSame('واردة/2026-10-16', $received->onedrive['folder']);

        // Written from Outlook in reply to it, with no matter number in it: the matter is that email's, and it
        // sits beside it, not in the sent folder.
        $this->assertSame(1, $this->collect($this->email([
            'message_id' => '<reply-1@jpa.ae>', 'references' => ['<claim-1@albanna.ae>'], 'from' => 'amr@jpa.ae', 'from_name' => 'عمرو',
            'subject' => 'RE: مطالبة', 'to' => ['office@albanna.ae'], 'cc' => ['iflas@jpa.ae'], 'at' => '2026-10-18 11:00:00', 'attachments' => [],
        ])));
        $sent = MatterEmail::where('direction', MatterEmail::SENT)->sole();
        $this->assertSame([$received->matter_id, MatterEmail::BY_REPLY, 'واردة/2026-10-16'], [$sent->matter_id, $sent->matched_by, $sent->onedrive['folder']]);
        $this->assertSame(__('a reply to an email that came in on it'), MatterEmail::matchedByLabel($sent->matched_by));

        // Not a reply: where the sent emails go.
        $this->assertSame(1, $this->collect($this->email(['message_id' => '<new-1@jpa.ae>', 'from' => 'amr@jpa.ae', 'subject' => 'طلب — القضية 987/2026', 'to' => ['office@albanna.ae'], 'cc' => ['iflas@jpa.ae'], 'attachments' => []])));
        $this->assertSame('صادرة', MatterEmail::where('message_id', 'new-1@jpa.ae')->sole()->onedrive['folder']);
    }

    public function test_a_reply_written_from_outlook_to_a_creditors_email_goes_under_its_outgoing_folder_not_beside_it(): void
    {
        MatterCreditor::assign($this->second, null, 'مكتب البنا', 'office@albanna.ae');
        Setting::set(MatterOneDriveFolders::SENT_EMAILS, '03 الإجراءات/صادر', 'onedrive');
        Setting::set(ReceivedEmailFiling::FOLDER_SETTINGS[ReceivedEmailFiling::CREDITOR], '04 مطالبات الدائنين/{{creditor}}/الوارد/{{serial}}', 'onedrive');
        Setting::set(MatterOneDriveFolders::SENT_TO_CREDITORS, '04 مطالبات الدائنين/{{creditor}}/الصادر', 'onedrive');
        Setting::clearCache();
        User::factory()->create(['email' => 'amr@jpa.ae']);

        $this->collect($this->email(['message_id' => '<claim-1@albanna.ae>', 'subject' => 'مطالبة في القضية 987/2026', 'at' => '2026-10-16 09:00:00']));
        $received = MatterEmail::where('direction', MatterEmail::RECEIVED)->sole();
        $this->assertSame('04 مطالبات الدائنين/مكتب البنا/الوارد/1', $received->onedrive['folder']);

        $this->collect($this->email([
            'message_id' => '<reply-1@jpa.ae>', 'references' => ['<claim-1@albanna.ae>'], 'from' => 'amr@jpa.ae', 'from_name' => 'عمرو',
            'subject' => 'RE: مطالبة', 'to' => ['office@albanna.ae'], 'cc' => ['iflas@jpa.ae'], 'at' => '2026-10-18 11:00:00', 'attachments' => [],
        ]));
        $this->assertSame('04 مطالبات الدائنين/مكتب البنا/الصادر', MatterEmail::where('direction', MatterEmail::SENT)->sole()->onedrive['folder']);
    }

    public function test_an_email_from_someone_with_two_capacities_is_saved_in_each_capacitys_folders(): void
    {
        // The lawyer stands for the plaintiff — and is a creditor on the matter too.
        MatterCreditor::assign($this->second, null, 'مكتب البنا', 'office@albanna.ae');
        Setting::set(MatterOneDriveFolders::RECEIVED_EMAILS, 'المراسلات', 'onedrive');
        Setting::set(ReceivedEmailFiling::FOLDER_SETTINGS[ReceivedEmailFiling::PLAINTIFF], 'وارد المدعي/{{serial}}', 'onedrive');
        Setting::set(ReceivedEmailFiling::ATTACHMENTS_SETTINGS[ReceivedEmailFiling::PLAINTIFF], '02 المدعي', 'onedrive');
        Setting::set(ReceivedEmailFiling::FOLDER_SETTINGS[ReceivedEmailFiling::CREDITOR], 'المطالبات/{{creditor}}/{{serial}}', 'onedrive');
        Setting::clearCache();
        $made = fn (): array => Http::recorded()
            ->filter(fn ($pair) => $pair[0]->method() === 'POST' && str_contains($pair[0]->url(), '/children'))
            ->map(fn ($pair) => $pair[0]->data()['name'] ?? null)
            ->values()
            ->all();

        $this->assertSame([ReceivedEmailFiling::CREDITOR, ReceivedEmailFiling::PLAINTIFF], ReceivedEmailFiling::sidesOf($this->second, 'Office@AlBanna.ae'));

        $this->collect($this->email(['subject' => 'مطالبة في القضية 987/2026']));
        $email = MatterEmail::where('status', MatterEmail::FILED)->sole();

        // Filed as a creditor's, with its claim — and a copy, files and all, in the plaintiff's folders.
        $this->assertSame('المطالبات/مكتب البنا/1', $email->onedrive['folder']);
        $this->assertSame([['side' => 'plaintiff', 'folder' => 'وارد المدعي/1', 'attachments_folder' => '02 المدعي', 'pdf' => true, 'eml' => false, 'attachments' => 1]], $email->onedrive['copies']);
        $this->assertContains('وارد المدعي', $made());
        $this->assertContains('02 المدعي', $made());
        // The copy's number counts: the next email's copy is 2.
        $this->collect($this->email(['subject' => 'مطالبة ثانية 987/2026', 'message_id' => '<two@albanna.ae>']));
        $this->assertSame('وارد المدعي/2', MatterEmail::where('message_id', 'two@albanna.ae')->sole()->onedrive['copies'][0]['folder']);

        // Said in its details.
        Livewire::test(EmailsRelationManager::class, ['ownerRecord' => $this->second, 'pageClass' => ViewMatter::class])
            ->mountAction(TestAction::make('view')->table($email))
            ->assertMountedActionModalSee([__('Also saved as'), 'وارد المدعي/1']);

        // The folder renamed: the copy's record follows.
        $this->assertSame(['folders' => 0, 'emails' => 2, 'files' => 0, 'reports' => 0, 'links' => 0], app(MatterOneDriveFolders::class)->renameWithin($this->second, 'وارد المدعي', 'بريد المدعي'));
        $this->assertSame('بريد المدعي/1', $email->fresh()->onedrive['copies'][0]['folder']);
    }

    public function test_a_reply_that_comes_to_another_of_our_mailboxes_is_kept_as_the_reply_and_one_kept_as_new_is_linked_by_hand(): void
    {
        // Sent from the assistant's mailbox; the reply read first from the shared one it was copied to.
        $sent = MatterEmail::recordSent($this->second->id, null, 'assistant', '<sent-1@jpa.ae>', 'طلب مستندات', ['office@albanna.ae', 'iflas@jpa.ae'], $this->user->id);
        $reply = $this->email(['message_id' => '<reply-x@albanna.ae>', 'references' => ['<sent-1@jpa.ae>'], 'subject' => 'RE: طلب مستندات', 'to' => ['amr@jpa.ae'], 'cc' => ['iflas@jpa.ae']]);

        $this->assertSame(1, $this->collect($reply));
        $this->assertSame($sent->id, MatterEmail::query()->where('message_id', 'reply-x@albanna.ae')->sole()->parent_id);

        // One kept as a new email (it named nothing the system knew): linked by hand to the one it answers,
        // the likeliest chosen to begin with.
        $loose = $this->email(['message_id' => '<loose@albanna.ae>', 'subject' => 'RE: طلب مستندات — القضية 987/2026', 'references' => ['<exchange-own@jpa.ae>']]);
        MatterEmail::query()->whereKey($sent->id)->update(['sender_key' => 'gone']);
        app(MatterReplyCollector::class)->handle([$loose], collect(), 'iflas');
        $new = MatterEmail::query()->where('message_id', 'loose@albanna.ae')->sole();
        // Linked across mailboxes by its subject too.
        $this->assertSame($sent->id, $new->parent_id);

        $new->update(['parent_id' => null]);
        $this->assertSame([$sent->id], $new->fresh()->mayAnswer()->modelKeys());
        Livewire::test(EmailsRelationManager::class, ['ownerRecord' => $this->second, 'pageClass' => ViewMatter::class])
            ->mountAction(TestAction::make('linkReply')->table($new))
            ->assertSchemaStateSet(['sent_id' => $sent->id])
            ->callMountedAction()
            ->assertHasNoFormErrors();
        $this->assertSame($sent->id, $new->fresh()->parent_id);
        Livewire::test(EmailsRelationManager::class, ['ownerRecord' => $this->second, 'pageClass' => ViewMatter::class])
            ->assertActionHidden(TestAction::make('linkReply')->table($new));
    }

    public function test_an_email_written_from_outlook_cut_off_half_way_is_kept_again_not_taken_for_a_copy(): void
    {
        User::factory()->create(['email' => 'amr@jpa.ae']);
        $email = $this->email([
            'message_id' => '<outlook-1@jpa.ae>', 'from' => 'amr@jpa.ae', 'from_name' => 'عمرو', 'subject' => 'طلب مستندات — القضية 987/2026',
            'to' => ['office@albanna.ae'], 'cc' => ['iflas@jpa.ae'],
        ]);
        // Its row made as sent, its files never kept — a moment ago: another run may still be keeping it, so it is left.
        $half = MatterEmail::create([
            'matter_id' => $this->second->id, 'direction' => MatterEmail::SENT, 'status' => MatterEmail::FILED, 'matched_by' => MatterEmail::BY_SUBJECT,
            'sender_key' => 'iflas', 'message_id' => 'outlook-1@jpa.ae', 'subject' => 'طلب مستندات — القضية 987/2026', 'to' => ['office@albanna.ae'], 'at' => now(),
        ]);
        $this->assertSame(0, $this->collect($email));
        $this->assertNull($half->fresh()->files);

        // Abandoned: kept again, whole — once.
        $half->forceFill(['created_at' => now()->subMinutes(30)])->saveQuietly();
        $this->assertSame(1, $this->collect($email));
        $sent = MatterEmail::query()->where('direction', MatterEmail::SENT)->sole();
        $this->assertNotNull($sent->files);
        $this->assertSame(1, $this->second->progress()->where('type', ProgressType::EMAIL_SENT)->count());
        $this->assertSame(0, $this->collect($email));

        // An email sent from Wakeel has its source and may have no files: never taken for one cut off.
        $ours = MatterEmail::create([
            'matter_id' => $this->second->id, 'direction' => MatterEmail::SENT, 'source_type' => 'letter', 'source_id' => 1,
            'sender_key' => 'iflas', 'message_id' => 'wakeel-1@jpa.ae', 'subject' => 'خطاب', 'to' => ['office@albanna.ae'], 'at' => now(),
        ]);
        $ours->forceFill(['created_at' => now()->subMinutes(30)])->saveQuietly();
        $this->assertSame(0, $this->collect($this->email(['message_id' => '<wakeel-1@jpa.ae>', 'from' => 'iflas@jpa.ae', 'subject' => 'خطاب', 'to' => ['office@albanna.ae']])));
        $this->assertNull($ours->fresh()->files);
    }
}
