<?php

namespace Tests\Feature;

use App\Filament\Shared\Resources\JsPlugins\JsPluginResource;
use App\Filament\Shared\Resources\JsPlugins\Pages\ManageJsPlugins;
use App\Models\JsPlugin;
use App\Models\User;
use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Support\Utils;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Settings → Plugins: JavaScript files the super administrator uploads and turns on or off, run on every page for
 * everyone signed in while on.
 */
class JsPluginsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(JsPlugin::DISK);
        Filament::setCurrentPanel('mms');
    }

    private function superAdmin(): User
    {
        return User::factory()->create()->assignRole(Role::findOrCreate(Utils::getSuperAdminName(), 'web'));
    }

    private function plugin(array $attributes = []): JsPlugin
    {
        $file = JsPlugin::DIRECTORY.'/'.fake()->unique()->lexify('????????').'.js';
        Storage::disk(JsPlugin::DISK)->put($file, 'window.wkTest = 1;');

        return JsPlugin::create(['name' => 'Test', 'file' => $file, 'file_name' => 'test.js', 'is_enabled' => true, ...$attributes]);
    }

    public function test_the_super_admin_uploads_a_plugin(): void
    {
        $this->actingAs($this->superAdmin());

        Livewire::test(ManageJsPlugins::class)
            ->callAction('create', ['name' => 'Snow', 'file' => UploadedFile::fake()->createWithContent('snow.js', 'window.snow = true;'), 'is_enabled' => true])
            ->assertHasNoFormErrors();

        $plugin = JsPlugin::sole();
        $this->assertSame(['Snow', 'snow.js', true], [$plugin->name, $plugin->file_name, $plugin->is_enabled]);
        $this->assertSame('window.snow = true;', Storage::disk(JsPlugin::DISK)->get($plugin->file));
        $this->assertTrue(Activity::query()->where('subject_type', $plugin->getMorphClass())->where('subject_id', $plugin->id)->exists());
    }

    /** @return array<string, array{string, string}> */
    public static function otherFiles(): array
    {
        return [
            'another extension' => ['script.php', 'window.a = 1;'],
            'a page saved as .js' => ['page.js', '<!DOCTYPE html><html></html>'],
            'PHP named .js' => ['code.js', '<?php echo 1;'],
            'not text' => ['image.js', "\x89PNG\0\0"],
        ];
    }

    #[DataProvider('otherFiles')]
    public function test_a_file_that_is_not_javascript_is_refused(string $name, string $content): void
    {
        $this->actingAs($this->superAdmin());

        Livewire::test(ManageJsPlugins::class)
            ->callAction('create', ['name' => 'X', 'file' => UploadedFile::fake()->createWithContent($name, $content)])
            ->assertHasFormErrors(['file']);

        $this->assertSame(0, JsPlugin::count());
    }

    public function test_a_plugin_runs_on_the_pages_of_both_panels_only_while_it_is_on(): void
    {
        $on = $this->plugin();
        $off = $this->plugin(['is_enabled' => false]);
        Gate::before(fn () => true);
        $this->actingAs(User::factory()->create());

        foreach (['mms', 'pms'] as $panel) {
            $this->get(Filament::getPanel($panel)->getUrl())->assertOk()
                ->assertSee('src="'.$on->url().'"', false)
                ->assertDontSee($off->url(), false);
        }

        $this->get($on->url())->assertOk()
            ->assertHeader('Content-Type', 'text/javascript; charset=utf-8')
            ->assertStreamedContent('window.wkTest = 1;');
        $this->get($off->url())->assertNotFound();
    }

    public function test_the_switch_turns_it_off_and_on(): void
    {
        $this->actingAs($this->superAdmin());
        $plugin = $this->plugin();

        $page = Livewire::test(ManageJsPlugins::class)->call('updateTableColumnState', 'is_enabled', (string) $plugin->id, false);
        $this->assertFalse($plugin->refresh()->is_enabled);

        $page->call('updateTableColumnState', 'is_enabled', (string) $plugin->id, true);
        $this->assertTrue($plugin->refresh()->is_enabled);
    }

    public function test_the_plugins_page_and_the_sign_in_page_run_none(): void
    {
        $plugin = $this->plugin();

        $this->get(Filament::getPanel('mms')->getLoginUrl())->assertOk()->assertDontSee('data-wk-plugin', false);
        $this->get($plugin->url())->assertForbidden();

        $this->actingAs($this->superAdmin());
        $this->get(JsPluginResource::getUrl())->assertOk()->assertSee('Test')->assertDontSee('data-wk-plugin', false);
    }

    public function test_nobody_else_can_open_it_whatever_their_permissions(): void
    {
        $plugin = $this->plugin();
        // Every permission there is, without the super administrator's role.
        Gate::before(fn () => true);
        $this->actingAs(User::factory()->create());

        $this->get(JsPluginResource::getUrl())->assertForbidden();
        Livewire::test(ManageJsPlugins::class)->assertForbidden();

        // Nor through a page left open after the role was taken away.
        $admin = $this->superAdmin();
        $this->actingAs($admin);
        $page = Livewire::test(ManageJsPlugins::class);
        $admin->removeRole(Utils::getSuperAdminName());
        $page->call('updateTableColumnState', 'is_enabled', (string) $plugin->id, false);
        $this->assertTrue($plugin->refresh()->is_enabled);

        // And the role editor does not offer it.
        $this->assertArrayNotHasKey(JsPluginResource::class, FilamentShield::getResources());
    }

    public function test_a_new_file_gets_a_new_address_and_the_old_one_is_removed(): void
    {
        $this->actingAs($this->superAdmin());
        $plugin = $this->plugin();
        [$oldFile, $oldUrl] = [$plugin->file, $plugin->url()];

        Livewire::test(ManageJsPlugins::class)
            ->mountAction(TestAction::make('edit')->table($plugin))
            // As the field does: the file there is taken out, then the new one put in.
            ->fillForm(['file' => []])
            ->fillForm(['file' => UploadedFile::fake()->createWithContent('v2.js', 'window.wkTest = 2;')])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $plugin->refresh();
        $this->assertNotSame($oldUrl, $plugin->url());
        $this->assertSame('v2.js', $plugin->file_name);
        Storage::disk(JsPlugin::DISK)->assertMissing($oldFile)->assertExists($plugin->file);

        Livewire::test(ManageJsPlugins::class)->callAction(TestAction::make('delete')->table($plugin));
        Storage::disk(JsPlugin::DISK)->assertMissing($plugin->file);
        $this->assertSame(0, JsPlugin::count());
    }

    public function test_the_pages_open_before_the_table_is_there(): void
    {
        Schema::drop('js_plugins');
        Gate::before(fn () => true);

        $this->actingAs(User::factory()->create())->get(Filament::getPanel('mms')->getUrl())->assertOk();
    }
}
