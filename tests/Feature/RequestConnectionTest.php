<?php

namespace Tests\Feature;

use App\Enums\MatterDifficulty;
use App\Enums\RequestStatus;
use App\Enums\RequestType;
use App\Filament\Mms\Actions\Request\ReplaceRequestFileAction;
use App\Filament\Mms\Resources\MatterRequests\Pages\ViewMatterRequest;
use App\Filament\Mms\Resources\Matters\Pages\ViewMatter;
use App\Filament\Support\AttachmentFields;
use App\Models\Attachment;
use App\Models\Matter;
use App\Models\MatterRequest;
use App\Models\User;
use App\Services\MMS\Requests\RequestHistory;
use App\Services\MMS\Requests\RequestServiceFactory;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A request's files are kept (Azure, OneDrive: seconds each) with no database transaction open meanwhile — held,
 * MySQL dropped the idle connection ("2006 MySQL server has gone away"). A step that fails leaves nothing behind.
 */
class RequestConnectionTest extends TestCase
{
    use RefreshDatabase;

    private Matter $matter;

    /** The test's own transaction (RefreshDatabase): anything above it is the action's. */
    private int $baseline;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('attachments');
        Queue::fake();
        Filament::setCurrentPanel(Filament::getPanel('mms'));
        // Booted, as for a real page: it is there that the panel puts every action in a transaction.
        Filament::bootCurrentPanel();
        Gate::before(fn () => true);
        Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
        $this->actingAs(User::factory()->create()->assignRole('super-admin'));

        $this->matter = Matter::create(['number' => '1', 'year' => '2026', 'difficulty' => MatterDifficulty::EASY, 'review_count' => 2]);
        $this->baseline = DB::transactionLevel();
    }

    private function request(RequestStatus $status = RequestStatus::PENDING): MatterRequest
    {
        return MatterRequest::create(['matter_id' => $this->matter->id, 'request_by' => auth()->id(), 'type' => RequestType::REVIEW_REPORT, 'status' => $status, 'comment' => 'x']);
    }

    private function upload(string $name = 'notes.pdf'): string
    {
        Storage::disk('local')->put($path = AttachmentFields::DIRECTORY.'/up/'.$name, 'contents');

        return $path;
    }

    public function test_the_requests_actions_keep_their_files_outside_a_transaction(): void
    {
        $levels = [];
        Attachment::creating(function () use (&$levels): void {
            $levels[] = DB::transactionLevel() - $this->baseline;
        });

        Livewire::test(ViewMatter::class, ['record' => $this->matter->getRouteKey()])
            ->call('mountAction', 'add_request', [], ['recordKey' => (string) $this->matter->getKey(), 'schemaComponent' => 'infolist'])
            ->set('mountedActions.0.data.type', RequestType::REVIEW_REPORT->value)
            ->set('mountedActions.0.data.comment', 'Please review')
            ->set('mountedActions.0.data.attachments', [UploadedFile::fake()->create('report.docx', 5)])
            ->call('callMountedAction')
            ->assertHasNoErrors();
        $request = $this->matter->requests()->sole();

        $page = fn (MatterRequest $request) => Livewire::test(ViewMatterRequest::class, ['record' => $request->getKey()]);
        $file = fn (string $name): array => [UploadedFile::fake()->create($name, 5)];

        $page($request)->callAction('request_changes', ['approved_comment' => 'Fix it', 'attachments' => $file('a.pdf')])->assertHasNoFormErrors();
        $page($request)->callAction('resubmit_request', ['comment' => 'Fixed', 'attachments' => $file('b.docx')])->assertHasNoFormErrors();
        $page($request)->callAction('approve_request', ['attachments' => $file('c.pdf')])->assertHasNoFormErrors();

        $request = $this->request();
        $page($request)->callAction('reject_request', ['approved_comment' => 'No', 'attachments' => $file('d.pdf')])->assertHasNoFormErrors();

        $this->assertSame([0, 0, 0, 0, 0], $levels);
        $this->assertFalse(ReplaceRequestFileAction::make()->hasDatabaseTransactions());
    }

    public function test_a_decisions_files_are_of_the_decision_however_long_they_took(): void
    {
        $request = $this->request();
        // Each file takes a while to be stored: before the decision itself is saved.
        Attachment::created(fn () => $this->travel(10)->seconds());

        RequestServiceFactory::make($request)->requestChanges(['approved_comment' => 'Fix', 'attachments' => [$this->upload('changes.pdf')]]);
        RequestServiceFactory::make($request)->resubmit(['comment' => 'Fixed', 'attachments' => [$this->upload('fixed.docx')]]);
        RequestServiceFactory::make($request)->approve(['attachments' => [$this->upload('approved.pdf')]]);

        $request = $request->fresh();
        $this->assertSame([
            'changes.pdf' => RequestHistory::CHANGES_REQUESTED,
            'fixed.docx' => RequestHistory::RESUBMITTED,
            'approved.pdf' => RequestHistory::APPROVED,
        ], $request->attachments()->orderBy('id')->get()->mapWithKeys(fn (Attachment $file): array => [$file->name => RequestHistory::stageOf($request, $file)['step']])->all());
        $this->assertSame(['approved.pdf'], $request->decisionAttachments()->pluck('name')->all());
        $this->assertSame(1, $request->extra['modifications']);
        $this->assertSame(3, $this->matter->fresh()->review_count);
    }

    public function test_a_decision_that_cannot_be_saved_leaves_nothing_behind(): void
    {
        $request = $this->request();
        Matter::updating(fn () => throw new RuntimeException('MySQL server has gone away'));

        try {
            RequestServiceFactory::make($request)->approve(['attachments' => [$this->upload()]]);
            $this->fail('It was approved.');
        } catch (RuntimeException $e) {
            // The reason itself, not a failed rollback's.
            $this->assertSame('MySQL server has gone away', $e->getMessage());
        }

        $this->assertSame(RequestStatus::PENDING, $request->fresh()->status);
        $this->assertSame(0, Attachment::withTrashed()->count());
        $this->assertSame([], Storage::disk('attachments')->allFiles());
    }

    public function test_a_request_whose_files_cannot_be_kept_is_not_made(): void
    {
        Attachment::creating(fn () => throw new RuntimeException('Storage did not answer'));

        try {
            Livewire::test(ViewMatter::class, ['record' => $this->matter->getRouteKey()])
                ->call('mountAction', 'add_request', [], ['recordKey' => (string) $this->matter->getKey(), 'schemaComponent' => 'infolist'])
                ->set('mountedActions.0.data.type', RequestType::REVIEW_REPORT->value)
                ->set('mountedActions.0.data.comment', 'Please review')
                ->set('mountedActions.0.data.attachments', [UploadedFile::fake()->create('report.docx', 5)])
                ->call('callMountedAction');
            $this->fail('It was made.');
        } catch (RuntimeException $e) {
            $this->assertSame('Storage did not answer', $e->getMessage());
        }

        $this->assertSame(0, MatterRequest::count());
        $this->assertSame(2, $this->matter->fresh()->review_count);
    }

    public function test_a_file_that_cannot_be_replaced_stays_and_the_new_one_goes(): void
    {
        $request = $this->request();
        $old = AttachmentFields::attach($request, [$this->upload('old.pdf')], $request->attachmentCategories()[0])->sole();
        Attachment::deleting(fn (Attachment $file) => $file->is($old) ? throw new RuntimeException('gone') : null);

        try {
            ReplaceRequestFileAction::replace($old, $this->upload('new.pdf'));
            $this->fail('It was replaced.');
        } catch (RuntimeException) {
        }

        $this->assertSame(['old.pdf'], $request->attachments()->pluck('name')->all());
        $this->assertTrue($old->fileExists());
    }
}
