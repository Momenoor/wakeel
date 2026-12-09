<?php

namespace Tests\Feature\Letters;

use App\Filament\Mms\Pages\OneDriveSettings;
use App\Filament\Mms\Resources\Matters\Pages\ViewMatter;
use App\Filament\Mms\Resources\Matters\RelationManagers\MinutesRelationManager;
use App\Jobs\SaveMinutesToOneDrive;
use App\Models\LetterTemplate;
use App\Models\Matter;
use App\Models\MatterMinutes;
use App\Models\MatterOneDriveFolder;
use App\Models\Party;
use App\Models\Setting;
use App\Models\Type;
use App\Models\User;
use App\Services\MMS\Letters\MinutesService;
use App\Services\MMS\MatterOneDriveFolders;
use App\Services\MMS\OneDriveClient;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\MemoryOneDrive;
use Tests\TestCase;

/**
 * Finalised minutes' PDF put in the matter's minutes folder in OneDrive — the setting's, or its type's own — written
 * over when they are finalised again, and how it went kept on the PDF's attachment.
 */
class MinutesOneDriveTest extends TestCase
{
    use RefreshDatabase;

    private Matter $matter;

    private MemoryOneDrive $oneDrive;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Gate::before(fn () => true);
        Filament::setCurrentPanel(Filament::getPanel('mms'));
        $this->actingAs(User::factory()->create());

        $this->oneDrive = new MemoryOneDrive('root-3153');
        $this->app->instance(OneDriveClient::class, $this->oneDrive);
        Setting::set(MatterOneDriveFolders::ENABLED, true, 'onedrive');
        Setting::clearCache();

        $this->matter = Matter::factory()->create(['number' => '3153', 'year' => '2026']);
    }

    private function withFolder(): void
    {
        MatterOneDriveFolder::create([
            'matter_id' => $this->matter->id, 'folder_name' => '3153-2026', 'status' => MatterOneDriveFolder::CREATED, 'drive_item_id' => 'root-3153',
            'party_id' => Party::factory()->assistant()->create(['onedrive_email' => 'amr@firm.ae'])->id,
        ]);
    }

    private function finalise(?MatterMinutes $minutes = null): MatterMinutes
    {
        $minutes ??= MatterMinutes::create([
            'matter_id' => $this->matter->id,
            'letter_template_id' => LetterTemplate::query()->where('category', 'minutes')->value('id'),
            'number' => 1,
            'meeting_at' => '2026-09-30 16:00:00',
            'status' => MatterMinutes::DRAFT,
        ]);

        return app(MinutesService::class)->finalise($minutes, auth()->id());
    }

    public function test_finalised_minutes_are_saved_in_the_matters_minutes_folder_in_onedrive(): void
    {
        $this->withFolder();

        $minutes = $this->finalise();

        $attachment = $minutes->attachment;
        $path = MatterOneDriveFolders::DEFAULT_MINUTES.'/'.$attachment->name;
        $this->assertSame([$path], $this->oneDrive->files());
        $this->assertSame(Storage::disk('public')->get($attachment->path), $this->oneDrive->contents[array_key_last($this->oneDrive->contents)]);
        $this->assertSame(['saved', 'https://od/'.$path, null], [$attachment->onedrive_status, $attachment->onedrive_url, $attachment->onedrive_error]);

        // Opened from the minutes, where it was put.
        Livewire::test(MinutesRelationManager::class, ['ownerRecord' => $this->matter, 'pageClass' => ViewMatter::class])
            ->assertActionVisible(TestAction::make('onedrive')->table($minutes))
            ->assertActionHasUrl(TestAction::make('onedrive')->table($minutes), 'https://od/'.$path);
    }

    public function test_the_types_own_folder_is_used_and_finalising_again_writes_over_the_pdf(): void
    {
        $this->matter->update(['type_id' => Type::factory()->create(['onedrive_minutes' => '06 المحاضر/المعتمدة'])->id]);
        $this->withFolder();

        $minutes = $this->finalise();
        $first = $minutes->attachment;

        // Reopened, corrected and finalised again: one PDF there, the new one.
        $minutes->update(['status' => MatterMinutes::DRAFT]);
        $minutes = $this->finalise($minutes->fresh());

        $this->assertSame(['06 المحاضر/المعتمدة/'.$first->name], $this->oneDrive->files());
        $this->assertNotSame($first->id, $minutes->attachment_id);
        $this->assertSame('saved', $minutes->attachment->onedrive_status);
    }

    public function test_a_matter_without_a_onedrive_folder_is_finalised_and_says_why_its_pdf_is_not_there(): void
    {
        $minutes = $this->finalise();

        $this->assertTrue($minutes->isFinal());
        $this->assertSame([], $this->oneDrive->files());
        $this->assertSame(['failed', __('The matter has no OneDrive folder.')], [$minutes->attachment->onedrive_status, $minutes->attachment->onedrive_error]);
    }

    public function test_nothing_goes_to_onedrive_while_its_folders_are_off(): void
    {
        Queue::fake();
        Setting::set(MatterOneDriveFolders::ENABLED, false, 'onedrive');
        Setting::clearCache();
        $this->withFolder();

        $minutes = $this->finalise();

        Queue::assertNotPushed(SaveMinutesToOneDrive::class);
        $this->assertNull($minutes->attachment->onedrive_status);
    }

    public function test_the_minutes_folder_is_set_on_the_onedrive_settings(): void
    {
        $this->assertSame(MatterOneDriveFolders::DEFAULT_MINUTES, MatterOneDriveFolders::minutesFolderFor($this->matter));

        Livewire::test(OneDriveSettings::class)
            ->assertSee(__('Minutes folder'))
            ->fillForm([MatterOneDriveFolders::MINUTES => ' 06 المحاضر '])
            ->call('save')
            ->assertHasNoFormErrors();

        Setting::clearCache();
        $this->assertSame('06 المحاضر', MatterOneDriveFolders::minutesFolderFor($this->matter->fresh()));
    }
}
